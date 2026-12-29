"""ACME account unregistration processing (Celery task).

When an ACME account is deleted through the API
(DELETE ``/api/acme_accounts/{id}``), Symfony publishes
``{"accountId": ...}`` to the ``acme_accounts_to_unregister`` queue
without touching the database row. The Celery worker consumer-step
(see ``tasks.py``) converts each raw message into the
``tasks.unregister_acme_account`` task handled here.

The task loads the account (email, account key type, server) from the
database, restores its ``account.json``/key files from the stored
contents when they are missing on disk, then runs::

    lego accounts unregister --account-id <email> --email <email>
        --server <directory URL or shortcode>
        --key-type <account key type> --path <LEGO_PATH>

feeding ``y`` on stdin to answer lego's interactive confirmation
prompt. Lego deactivates the account at the CA and archives its files
under ``<LEGO_PATH>/archives/accounts/``. Only on success is the
database row deleted; if every attempt fails the row is kept and its
status is set to ``error``. A CA reply reporting the account as
already deactivated counts as success (idempotent replay after a lost
acknowledgement), as does an account that is already gone from the
database.

The command is attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3),
spaced by ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt
limited to ``LEGO_TIMEOUT_SECONDS`` (default 120 s).

Environment variables:

- ``DATABASE_URL`` : ``postgresql://lego:lego@localhost:5433/lego``
  (inside the Docker network: ``postgresql://lego:lego@database:5432/lego``)
- ``LEGO_BINARY`` : ``lego`` (path of the lego binary; >= 5.10.0 required
  for ``accounts unregister``)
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

from account_registration import (
    _env_int,
    _lego_max_attempts,
    _lego_retry_delay_seconds,
)

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)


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

MARK_ERROR_SQL = """
UPDATE acme_accounts SET status = 'error', error = %(error)s WHERE id = %(account_id)s
"""

DELETE_ACCOUNT_SQL = """
DELETE FROM acme_accounts WHERE id = %(account_id)s
"""

MARK_UNREGISTERED_SQL = """
UPDATE acme_accounts SET status = 'unregistered', error = %(error)s WHERE id = %(account_id)s
"""

class TransientUnregistrationError(RuntimeError):
    """Transient failure restoring account files: retry the task."""


ALREADY_DEACTIVATED_MARKERS = (
    "already deactivated",
    "already unregistered",
    "already revoked",
)


def validate_unregistration(payload: Any) -> dict[str, Any]:
    """Validate an unregistration message (already-decoded or raw).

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
        raise ValueError(f"Unreadable unregistration message: {payload!r}")

    account_id = payload.get("accountId")
    # bool est une sous-classe de int : le rejeter explicitement.
    if (
        isinstance(account_id, bool)
        or not isinstance(account_id, int)
        or account_id <= 0
    ):
        raise ValueError(
            f"accountId: positive integer not found in {payload!r}"
        )

    return {"accountId": account_id}


def extract_unregistration(body: bytes) -> dict[str, Any]:
    """Validate the unregistration request contained in a raw body."""
    return validate_unregistration(body)


def lookup_account(account_id: int) -> dict[str, Any] | None:
    """Load the account with its key type and server, or ``None``."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(LOAD_ACCOUNT_SQL, {"account_id": account_id})
            return cursor.fetchone()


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

    Lego needs the existing account files on disk to unregister the
    account. When they are missing (e.g. storage volume reset) but the
    database still holds them, write them back under
    ``<LEGO_PATH>/accounts/<server host>/<email>/`` (``account.json``
    and ``<email>.key``); missing files without stored contents are
    left for lego to fail on. Write failures are transient.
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
        raise TransientUnregistrationError(
            f"Cannot restore account files ({directory}): {exc}"
        ) from exc


def mark_error(account_id: int, error: str | None = None) -> None:
    """Set the account status to ``error`` (row kept for retry/inspection)."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(MARK_ERROR_SQL, {"account_id": account_id, "error": error[:2000] if error else None})


def delete_account_row(account_id: int) -> None:
    """Delete the account row (after a successful unregistration)."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(DELETE_ACCOUNT_SQL, {"account_id": account_id})


def mark_unregistered(account_id: int, error: str | None = None) -> None:
    """Set the account status to ``unregistered`` (row kept).

    Only used by account recovery to restore the previous status
    after a failed recovery attempt.
    """
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(MARK_UNREGISTERED_SQL, {"account_id": account_id, "error": error[:2000] if error else None})


def unregister_with_lego(details: dict[str, Any]) -> bool:
    """Run ``lego accounts unregister`` for the account.

    Attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3), spaced by
    ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt limited
    to ``LEGO_TIMEOUT_SECONDS`` (default 120 s). ``y`` is fed on stdin
    to answer lego's interactive confirmation prompt. A CA reply
    reporting the account as already deactivated counts as success.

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
        "unregister",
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
            output = ""
        except subprocess.TimeoutExpired:
            failure = f"timeout after {timeout}s"
            output = ""
        except OSError as exc:
            failure = str(exc)
            output = ""
        else:
            if result.stdout.strip():
                print(result.stdout, end="" if result.stdout.endswith("\n") else "\n", flush=True)
            if result.stderr.strip():
                print(result.stderr, end="" if result.stderr.endswith("\n") else "\n", file=sys.stderr, flush=True)

            if result.returncode == 0:
                return True

            output = f"{result.stdout}\n{result.stderr}"
            failure = (
                f"code {result.returncode}: "
                f"{(result.stderr or result.stdout).strip()}"
            )

        if any(marker in output.lower() for marker in ALREADY_DEACTIVATED_MARKERS):
            print(
                "Account already deactivated at the CA, treating as success",
                flush=True,
            )
            return True

        print(
            f"Lego unregistration failed (attempt {attempt}/{max_attempts}) "
            f"for {email}: {failure}",
            file=sys.stderr,
            flush=True,
        )
        if attempt < max_attempts and retry_delay > 0:
            print(f"Retrying in {retry_delay}s...", flush=True)
            time.sleep(retry_delay)

    return False


def process_unregistration(payload: Any) -> dict[str, Any]:
    """Unregister an ACME account via lego, then delete its row.

    On success the account row is deleted. On failure (lego attempts
    exhausted, missing catalogue data, or the row cannot be deleted
    because certificate requests still reference it) the row is kept
    with status ``error``. An account already ``unregistered`` (legacy
    rows kept by an earlier behavior) is deleted right away without
    re-running lego, and an account already gone from the database is
    an idempotent success. Transient ``psycopg.Error`` errors
    propagate (except the foreign-key case above) so the Celery task
    retries.
    """
    request = validate_unregistration(payload)
    account_id = request["accountId"]

    details = lookup_account(account_id)
    if details is None:
        print(
            f"ACME account {account_id} already gone, nothing to do",
            flush=True,
        )
        return {"status": "deleted", "account_id": account_id, "already_deleted": True}

    if details.get("status") == "unregistered":
        delete_account_row(account_id)
        print(
            f"ACME account {account_id} already unregistered, row deleted",
            flush=True,
        )
        return {"status": "deleted", "account_id": account_id, "already_unregistered": True}

    email = str(details.get("email") or "").strip()
    server = str(details.get("directory_url") or details.get("server_shortcode") or "").strip()
    account_key_type = str(details.get("account_key_type") or "").strip()
    if not email or not server or not account_key_type:
        reason = (
            "account email, server or key type missing, "
            "unregistration impossible"
        )
        mark_error(account_id, reason)
        print(
            f"Unregistration of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    ensure_account_files(details)

    if not unregister_with_lego(details):
        reason = (
            f"lego accounts unregister failed after "
            f"{_lego_max_attempts()} attempts for {email}"
        )
        mark_error(account_id, reason)
        print(
            f"Unregistration of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    try:
        delete_account_row(account_id)
    except psycopg.errors.IntegrityError as exc:
        # Certificate requests still reference this account.
        reason = f"account deletion rejected by the database: {exc}"
        mark_error(account_id, reason)
        print(
            f"Unregistration of account {account_id} failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {"status": "error", "account_id": account_id, "reason": reason}

    print(f"ACME account {account_id} ({email}) unregistered and deleted", flush=True)
    return {"status": "deleted", "account_id": account_id, "email": email}
