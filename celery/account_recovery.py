"""ACME account recovery processing (Celery task).

When the recovery of an ``unregistered`` account is requested from the
UI (POST ``/api/acme_accounts/{id}/recover``), Symfony publishes
``{"accountId": ...}`` to the ``acme_accounts_to_recover`` queue and
marks the account ``pending``. The Celery worker consumer-step (see
``tasks.py``) converts each raw message into the
``tasks.recover_acme_account`` task handled here.

The task restores the account private key from the database content
into ``<LEGO_PATH>/accounts/<server host>/<email>/<email>.key``, then
runs::

    lego accounts recover --account-id <email> --email <email>
        --server <directory URL or shortcode>
        --key-type <account key type>
        --private-key <restored key path> --path <LEGO_PATH>

feeding ``y`` on stdin to answer lego's interactive confirmation
prompt. Lego resolves the account by key at the CA and saves the
account files; the task then stores the refreshed
``account_json``/``account_key`` back into the database and flips the
status back to ``ready``. If every attempt fails (for example an
account deactivated at the CA, which Let's Encrypt refuses to
resolve), the status is restored to ``unregistered`` so the account
remains recoverable/deletable, and nothing else changes.

The command is attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3),
spaced by ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt
limited to ``LEGO_TIMEOUT_SECONDS`` (default 120 s).

Environment variables:

- ``DATABASE_URL`` : ``postgresql://lego:lego@localhost:5433/lego``
  (inside the Docker network: ``postgresql://lego:lego@database:5432/lego``)
- ``LEGO_BINARY`` : ``lego`` (path of the lego binary)
- ``LEGO_TIMEOUT_SECONDS`` : ``120`` (maximum duration of one attempt)
- ``LEGO_MAX_ATTEMPTS`` : ``3`` (maximum number of command executions)
- ``LEGO_RETRY_DELAY_SECONDS`` : ``20`` (spacing between attempts)
- ``LEGO_PATH`` : ``/app/.lego`` (lego data)
"""

import json
import os
import subprocess
import sys
import time
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

import psycopg
from psycopg.rows import dict_row
from psycopg.types.json import Jsonb

from account_registration import (
    AccountJsonError,
    AccountKeyError,
    _env_int,
    _lego_max_attempts,
    _lego_retry_delay_seconds,
    load_account_json,
    load_account_key,
)
from account_unregistration import mark_unregistered

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)


class PermanentRecoveryError(RuntimeError):
    """Permanent failure (unknown account, not unregistered/pending)."""


class TransientRecoveryError(RuntimeError):
    """Transient failure while restoring files or reading back the
    recovered account: retry the task."""


LOAD_ACCOUNT_SQL = """
SELECT
    a.id                AS account_id,
    a.email,
    a.status,
    a.account_json,
    a.account_key,
    akt.type            AS account_key_type,
    s.shortcode         AS server_shortcode,
    s.directory_url,
    s.directory_api
FROM acme_accounts a
INNER JOIN acme_key_types akt
    ON akt.id = a.key_type_id
INNER JOIN acme_servers s
    ON s.id = a.server_id
WHERE a.id = %(account_id)s
"""

UPDATE_RECOVERED_SQL = """
UPDATE acme_accounts
SET account_json = %(account_json)s,
    account_key = %(account_key)s,
    status = 'ready',
    error = NULL
WHERE id = %(account_id)s
"""


def validate_recovery(payload: Any) -> dict[str, Any]:
    """Validate a recovery message (already-decoded or raw).

    The format published by Symfony is ``{"accountId": 1}``; an
    envelope ``{"body": ..., "headers": ...}`` is also tolerated.
    Raises ``ValueError`` if the id is missing or invalid.
    """
    if isinstance(payload, (bytes, bytearray)):
        payload = json.loads(payload.decode("utf-8"))

    while (
        isinstance(payload, dict)
        and "accountId" not in payload
        and "body" in payload
    ):
        payload = (
            json.loads(payload["body"])
            if isinstance(payload["body"], str)
            else payload["body"]
        )

    if not isinstance(payload, dict):
        raise ValueError(f"Unreadable recovery message: {payload!r}")

    account_id = payload.get("accountId")
    # bool est une sous-classe de int : le rejeter explicitement.
    if (
        isinstance(account_id, bool)
        or not isinstance(account_id, int)
        or account_id <= 0
    ):
        raise ValueError(f"accountId: positive integer not found in {payload!r}")

    return {"accountId": account_id}


def extract_recovery(body: bytes) -> dict[str, Any]:
    """Validate the recovery request contained in a raw body."""
    return validate_recovery(body)


def lookup_account(account_id: int) -> dict[str, Any] | None:
    """Load the account with its key material, key type and server."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(LOAD_ACCOUNT_SQL, {"account_id": account_id})
            return cursor.fetchone()


def update_recovered(
    account_id: int, account_json: dict[str, Any], account_key: str
) -> None:
    """Store the recovered account data and flip the status to ready."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(
                UPDATE_RECOVERED_SQL,
                {
                    "account_id": account_id,
                    "account_json": Jsonb(account_json),
                    "account_key": account_key,
                },
            )


def restore_private_key(details: dict[str, Any]) -> Path:
    """Write the stored private key to its lego location, return the path.

    Location: ``<LEGO_PATH>/accounts/<server host>/<email>/<email>.key``
    (server host = ``directory_api``, falling back to the host part of
    ``directory_url``, then to any existing ``accounts/*/<email>/``
    directory). Raises ``TransientRecoveryError`` on write failure and
    ``PermanentRecoveryError`` when no key material is stored.
    """
    account_key = details.get("account_key")
    if not account_key:
        raise PermanentRecoveryError(
            f"ACME account {details['account_id']} has no stored private key"
        )

    email = details["email"]
    lego_path = Path(os.getenv("LEGO_PATH", "/app/.lego"))
    host = details.get("directory_api") or ""
    if not host and details.get("directory_url"):
        host = urlparse(details["directory_url"]).hostname or ""

    if host:
        directory = lego_path / "accounts" / host / email
    else:
        candidates = sorted((lego_path / "accounts").glob(f"*/{email}"))
        directory = candidates[0] if candidates else lego_path / "accounts" / email

    key_path = directory / f"{email}.key"
    content = account_key if account_key.endswith("\n") else account_key + "\n"
    try:
        directory.mkdir(parents=True, exist_ok=True)
        key_path.write_text(content, encoding="utf-8")
        key_path.chmod(0o600)
    except OSError as exc:
        raise TransientRecoveryError(
            f"Cannot restore account private key ({key_path}): {exc}"
        ) from exc

    print(f"Restored account private key from database: {key_path}", flush=True)
    return key_path


def recover_with_lego(details: dict[str, Any], key_path: Path) -> tuple[bool, str | None]:
    """Run ``lego accounts recover`` with the restored private key.

    Attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3), spaced by
    ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt limited
    to ``LEGO_TIMEOUT_SECONDS`` (default 120 s). ``y`` is fed on stdin
    to answer lego's interactive confirmation prompt.

    Returns ``(True, None)`` as soon as an attempt succeeds, or
    ``(False, <last failure message>)`` if all attempts failed (the
    caller then restores the ``unregistered`` status and stores that
    message in the account's ``error`` column).
    """
    lego_binary = os.getenv("LEGO_BINARY", "lego")
    timeout = _env_int("LEGO_TIMEOUT_SECONDS", 120, 1)
    max_attempts = _lego_max_attempts()
    retry_delay = _lego_retry_delay_seconds()
    lego_path = Path(os.getenv("LEGO_PATH", "/app/.lego"))

    email = details["email"]
    server = (details.get("directory_url") or "").strip() or details["server_shortcode"]

    command = [
        lego_binary,
        "accounts",
        "recover",
        "--account-id", email,
        "--email", email,
        "--server", server,
        "--key-type", details["account_key_type"],
        "--private-key", str(key_path),
        "--path", str(lego_path),
    ]

    last_failure: str | None = None
    for attempt in range(1, max_attempts + 1):
        print(
            f"Executing (attempt {attempt}/{max_attempts}): {' '.join(command)}",
            flush=True,
        )

        try:
            result = subprocess.run(
                command,
                input="y\n",
                capture_output=True,
                text=True,
                timeout=timeout,
                check=False,
            )
        except FileNotFoundError as exc:
            failure = f"lego binary not found ({lego_binary}): {exc}"
        except subprocess.TimeoutExpired:
            failure = f"timeout after {timeout}s"
        except OSError as exc:
            failure = str(exc)
        else:
            if result.stdout.strip():
                print(result.stdout, end="" if result.stdout.endswith("\n") else "\n", flush=True)
            if result.stderr.strip():
                print(result.stderr, end="" if result.stderr.endswith("\n") else "\n", file=sys.stderr, flush=True)

            if result.returncode == 0:
                return True, None

            failure = (
                f"code {result.returncode}: "
                f"{(result.stderr or result.stdout).strip()}"
            )

        print(
            f"Lego account recovery failed (attempt {attempt}/{max_attempts}) "
            f"for {email}: {failure}",
            file=sys.stderr,
            flush=True,
        )
        last_failure = failure
        if attempt < max_attempts and retry_delay > 0:
            print(f"Retrying in {retry_delay}s...", flush=True)
            time.sleep(retry_delay)

    return False, last_failure


def process_recovery(payload: Any) -> dict[str, Any]:
    """Recover an unregistered account from its stored private key.

    Restores the key file, runs ``lego accounts recover``, then stores
    the refreshed account data and flips the status to ``ready``. On
    lego failure the status is restored to ``unregistered`` (the
    account remains recoverable/deletable) and an ``error`` result is
    returned. Transient failures after a successful recovery
    (unreadable account files, database error) propagate/raise
    ``TransientRecoveryError`` so the Celery task retries; the retry
    resolves the same account by key again.
    """
    request = validate_recovery(payload)
    account_id = request["accountId"]

    details = lookup_account(account_id)
    if details is None:
        raise PermanentRecoveryError(f"ACME account not found: {account_id}")

    if details["status"] not in ("unregistered", "pending"):
        raise PermanentRecoveryError(
            f"ACME account {account_id} is {details['status']!r}, "
            "only unregistered/pending accounts can be recovered"
        )

    email = str(details.get("email") or "").strip()
    server = str(details.get("directory_url") or details.get("server_shortcode") or "").strip()
    account_key_type = str(details.get("account_key_type") or "").strip()
    if not email or not server or not account_key_type:
        reason = "account email, server or key type missing, recovery impossible"
        mark_unregistered(account_id, reason)
        print(
            f"Recovery of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    try:
        key_path = restore_private_key(details)
    except PermanentRecoveryError as exc:
        mark_unregistered(account_id, str(exc))
        raise

    recovered, recover_failure = recover_with_lego(details, key_path)
    if not recovered:
        reason = (
            f"lego accounts recover failed after "
            f"{_lego_max_attempts()} attempts for {email}: {recover_failure}"
        )
        mark_unregistered(account_id, reason)
        print(
            f"Recovery of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    try:
        account_json = load_account_json(email, details["server_shortcode"])
        account_key = load_account_key(email, details.get("directory_api"))
    except (AccountJsonError, AccountKeyError) as exc:
        raise TransientRecoveryError(str(exc)) from exc

    if account_json is None or account_key is None:
        raise TransientRecoveryError(
            f"Recovery succeeded but account JSON/key not found for {email}"
        )

    update_recovered(account_id, account_json, account_key)
    print(
        f"ACME account {account_id} ({email}) recovered and stored",
        flush=True,
    )
    return {"status": "recovered", "account_id": account_id, "email": email}
