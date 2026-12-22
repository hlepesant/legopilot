"""ACME account key rollover processing (Celery task).

When a key rollover is requested from the UI
(POST ``/api/acme_accounts/{id}/rollover-key``), Symfony publishes
``{"accountId": ...}`` to the ``acme_accounts_to_rollover`` queue and
marks the account ``pending``. The Celery worker consumer-step (see
``tasks.py``) converts each raw message into the
``tasks.rollover_acme_account_key`` task handled here.

The task loads the account from the database, restores its
``account.json``/key files from the stored contents when they are
missing on disk, then runs::

    lego accounts keyrollover --account-id <email> --email <email>
        --server <directory URL or shortcode>
        --key-type <current account key type> --path <LEGO_PATH>

feeding ``y`` on stdin to answer lego's interactive confirmation
prompt. The new private key is of the same type as the current one.
On success the new key material read back from the lego storage is
stored into ``account_key``/``account_json`` and the status flips back
to ``ready``; if every attempt fails the status is set to ``error``
(like unregistration) and the stored key material is left untouched.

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
from account_unregistration import mark_error

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)


class PermanentRolloverError(RuntimeError):
    """Permanent failure (unknown account, not ready/pending): dropped."""


class TransientRolloverError(RuntimeError):
    """Transient failure after a successful rollover (files unreadable,
    restoring account files): retry the task."""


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

UPDATE_KEY_MATERIAL_SQL = """
UPDATE acme_accounts
SET account_json = %(account_json)s,
    account_key = %(account_key)s,
    status = 'ready',
    error = NULL,
    updated_at = now()
WHERE id = %(account_id)s
"""


def validate_rollover(payload: Any) -> dict[str, Any]:
    """Validate a rollover message (already-decoded or raw).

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
        raise ValueError(f"Unreadable rollover message: {payload!r}")

    account_id = payload.get("accountId")
    # bool est une sous-classe de int : le rejeter explicitement.
    if (
        isinstance(account_id, bool)
        or not isinstance(account_id, int)
        or account_id <= 0
    ):
        raise ValueError(f"accountId: positive integer not found in {payload!r}")

    return {"accountId": account_id}


def extract_rollover(body: bytes) -> dict[str, Any]:
    """Validate the rollover request contained in a raw body."""
    return validate_rollover(body)


def lookup_account(account_id: int) -> dict[str, Any] | None:
    """Load the account with its key material, key type and server."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(LOAD_ACCOUNT_SQL, {"account_id": account_id})
            return cursor.fetchone()


def update_key_material(
    account_id: int, account_json: dict[str, Any], account_key: str
) -> None:
    """Store the rolled-over key material and flip the status to ready."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(
                UPDATE_KEY_MATERIAL_SQL,
                {
                    "account_id": account_id,
                    "account_json": Jsonb(account_json),
                    "account_key": account_key,
                },
            )


def _account_directory(details: dict[str, Any]) -> Path:
    lego_path = Path(os.getenv("LEGO_PATH", "/app/.lego"))
    host = details.get("directory_api") or ""
    if not host and details.get("directory_url"):
        host = urlparse(details["directory_url"]).hostname or ""
    email = details["email"]
    if host:
        return lego_path / "accounts" / host / email
    candidates = sorted((lego_path / "accounts").glob(f"*/{email}"))
    return candidates[0] if candidates else lego_path / "accounts" / email


def ensure_account_files(details: dict[str, Any]) -> None:
    """Restore ``account.json``/key files from the stored contents.

    Lego needs the existing account files on disk to roll the key over.
    When they are missing (e.g. storage volume reset) but the database
    still holds them, write them back; missing files without stored
    contents are left for lego to fail on (marked ``error`` upstream).
    """
    directory = _account_directory(details)
    json_path = directory / "account.json"
    key_path = directory / f"{details['email']}.key"

    try:
        if not json_path.is_file() and details.get("account_json") is not None:
            directory.mkdir(parents=True, exist_ok=True)
            json_path.write_text(
                json.dumps(details["account_json"], indent="\t") + "\n",
                encoding="utf-8",
            )
            print(f"Restored account file from database: {json_path}", flush=True)
        if not key_path.is_file() and details.get("account_key"):
            directory.mkdir(parents=True, exist_ok=True)
            key_path.write_text(details["account_key"], encoding="utf-8")
            key_path.chmod(0o600)
            print(f"Restored account key file from database: {key_path}", flush=True)
    except OSError as exc:
        raise TransientRolloverError(
            f"Cannot restore account files ({directory}): {exc}"
        ) from exc


def rollover_with_lego(details: dict[str, Any]) -> bool:
    """Run ``lego accounts keyrollover`` (same key type) for the account.

    Attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3), spaced by
    ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt limited
    to ``LEGO_TIMEOUT_SECONDS`` (default 120 s). ``y`` is fed on stdin
    to answer lego's interactive confirmation prompt.

    Returns ``True`` as soon as an attempt succeeds, ``False`` if all
    attempts failed (the caller then marks the account as ``error``).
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
        "keyrollover",
        "--account-id", email,
        "--email", email,
        "--server", server,
        "--key-type", details["account_key_type"],
        "--path", str(lego_path),
    ]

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
                return True

            failure = (
                f"code {result.returncode}: "
                f"{(result.stderr or result.stdout).strip()}"
            )

        print(
            f"Lego key rollover failed (attempt {attempt}/{max_attempts}) "
            f"for {email}: {failure}",
            file=sys.stderr,
            flush=True,
        )
        if attempt < max_attempts and retry_delay > 0:
            print(f"Retrying in {retry_delay}s...", flush=True)
            time.sleep(retry_delay)

    return False


def process_rollover(payload: Any) -> dict[str, Any]:
    """Roll over an account's private key via lego and store the new key.

    Only ``ready``/``pending`` accounts can roll over (``pending`` is
    set by the API while the rollover is queued/in progress). On lego
    failure the account status is set to ``error`` (like
    unregistration) and the stored key material is left untouched. On
    success the new key material is stored and the status flips back
    to ``ready``. Transient failures after a successful rollover
    (unreadable new files, database error) raise
    ``TransientRolloverError``/propagate ``psycopg.Error`` so the task
    retries; the retry rolls over again from the then-current key.
    """
    request = validate_rollover(payload)
    account_id = request["accountId"]

    details = lookup_account(account_id)
    if details is None:
        raise PermanentRolloverError(f"ACME account not found: {account_id}")

    if details["status"] not in ("ready", "pending"):
        raise PermanentRolloverError(
            f"ACME account {account_id} is {details['status']!r}, "
            "only ready/pending accounts can roll over"
        )

    email = str(details.get("email") or "").strip()
    server = str(details.get("directory_url") or details.get("server_shortcode") or "").strip()
    account_key_type = str(details.get("account_key_type") or "").strip()
    if not email or not server or not account_key_type:
        reason = "account email, server or key type missing, rollover impossible"
        mark_error(account_id, reason)
        print(
            f"Key rollover of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    ensure_account_files(details)

    if not rollover_with_lego(details):
        reason = (
            f"lego accounts keyrollover failed after "
            f"{_lego_max_attempts()} attempts for {email}"
        )
        mark_error(account_id, reason)
        print(
            f"Key rollover of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    try:
        account_json = load_account_json(email, details["server_shortcode"])
        account_key = load_account_key(email, details.get("directory_api"))
    except (AccountJsonError, AccountKeyError) as exc:
        raise TransientRolloverError(str(exc)) from exc

    if account_json is None or account_key is None:
        raise TransientRolloverError(
            f"Rollover succeeded but account JSON/key not found for {email}"
        )

    update_key_material(account_id, account_json, account_key)
    print(
        f"Private key of account {account_id} ({email}) rolled over "
        f"({account_key_type}) and stored",
        flush=True,
    )
    return {
        "status": "rolled-over",
        "account_id": account_id,
        "email": email,
        "key_type": account_key_type,
    }
