"""ACME account import processing (Celery task).

The import form (organization accounts page) submits an existing
private key; Symfony publishes ``{"organizationId": ..., "keyTypeId":
..., "serverId": ..., "email": ..., "privateKey": ...}`` to the
``acme_accounts_to_import`` queue without persisting anything. The
Celery worker consumer-step (see ``tasks.py``) converts each raw
message into the ``tasks.import_acme_account`` task handled here.

The task resolves the catalogue labels, writes the private key to
``<LEGO_PATH>/accounts/<server host>/<email>/<email>.key``, runs
``lego accounts recover`` with it (stdin ``y`` for the confirmation
prompt, same attempts policy as registration), reads back the account
JSON/key files lego saved, and only then inserts the
``acme_accounts`` row (``ready`` on success, ``error`` if every attempt
failed). The private key is never logged.

Note: ``lego accounts recover`` *resolves* an existing account by its
key (only-return-existing) — a key unknown to the CA fails with
``accountDoesNotExist`` and the imported row ends in ``error``; import
is for accounts already registered with the selected CA.

Environment variables (see ``account_recovery.py`` for lego attempts):
``DATABASE_URL``, ``LEGO_BINARY``, ``LEGO_TIMEOUT_SECONDS``,
``LEGO_MAX_ATTEMPTS``, ``LEGO_RETRY_DELAY_SECONDS``, ``LEGO_PATH``.
"""

import json
import os
import sys
from pathlib import Path
from typing import Any

import psycopg

from account_recovery import recover_with_lego
from account_registration import (
    AccountJsonError,
    AccountKeyError,
    PermanentRegistrationError,
    TransientAccountProcessingError,
    discard_pending_copy as _discard_pending_copy,
    insert_account,
    load_account_json,
    load_account_key,
    lookup_catalog,
)

PENDING_VISIBILITY_QUEUE = "acme_accounts_import_pending"


def discard_pending_copy(correlation_id: str | None) -> None:
    """Remove this import's visibility copy from the pending queue.

    The bridge publishes a sanitized copy of each raw import message
    (without the private key) to ``acme_accounts_import_pending`` so
    the pending-accounts endpoint can display the account as
    ``pending (import)`` while the task runs; the task calls this on
    terminal completion. Best effort, like registration.
    """
    _discard_pending_copy(correlation_id, PENDING_VISIBILITY_QUEUE)


class PermanentImportError(RuntimeError):
    """Permanent failure (unknown catalogue, invalid key): message dropped."""


class TransientImportError(RuntimeError):
    """Transient failure after a successful recover (files unreadable)."""


def validate_import(payload: Any) -> dict[str, Any]:
    """Validate an import message (already-decoded or raw).

    The format published by Symfony is ``{"organizationId": 1,
    "keyTypeId": 2, "serverId": 3, "email": "...", "privateKey":
    "-----BEGIN PRIVATE KEY-----..."}``; an envelope
    ``{"body": ..., "headers": ...}`` is also tolerated.
    Raises ``ValueError`` if a field is missing or invalid.
    """
    if isinstance(payload, (bytes, bytearray)):
        payload = json.loads(payload.decode("utf-8"))

    while (
        isinstance(payload, dict)
        and "organizationId" not in payload
        and "body" in payload
    ):
        payload = (
            json.loads(payload["body"])
            if isinstance(payload["body"], str)
            else payload["body"]
        )

    if not isinstance(payload, dict):
        raise ValueError(f"Unreadable import message: {payload!r}")

    import_data: dict[str, Any] = {}
    for field in ("organizationId", "keyTypeId", "serverId"):
        value = payload.get(field)
        # bool est une sous-classe de int : le rejeter explicitement.
        if isinstance(value, bool) or not isinstance(value, int) or value <= 0:
            raise ValueError(f"{field}: positive integer not found in {payload!r}")
        import_data[field] = value

    email = payload.get("email")
    if not isinstance(email, str) or not email.strip() or "/" in email or "\\" in email:
        raise ValueError(f"Invalid email in message: {payload!r}")
    import_data["email"] = email.strip()

    private_key = payload.get("privateKey")
    if (
        not isinstance(private_key, str)
        or "-----BEGIN PRIVATE KEY-----" not in private_key
    ):
        raise ValueError(f"Invalid privateKey in message: {payload!r}")
    import_data["privateKey"] = private_key

    return import_data


def extract_import(body: bytes) -> dict[str, Any]:
    """Validate the import data contained in a raw body."""
    return validate_import(body)


def restore_private_key(
    email: str, directory_api: str | None, private_key: str
) -> Path:
    """Write the imported private key to its lego location.

    Location: ``<LEGO_PATH>/accounts/<directory_api>/<email>/<email>.key``
    (mode ``0600``). Returns the written path.
    """
    lego_path = Path(os.getenv("LEGO_PATH", "/app/.lego"))
    host = directory_api or ""
    directory = (
        lego_path / "accounts" / host / email
        if host
        else lego_path / "accounts" / email
    )
    key_path = directory / f"{email}.key"
    content = private_key if private_key.endswith("\n") else private_key + "\n"
    try:
        directory.mkdir(parents=True, exist_ok=True)
        key_path.write_text(content, encoding="utf-8")
        key_path.chmod(0o600)
    except OSError as exc:
        raise TransientImportError(
            f"Cannot restore imported private key ({key_path}): {exc}"
        ) from exc

    print(f"Restored imported account private key: {key_path}", flush=True)
    return key_path


def process_import(payload: Any) -> dict[str, Any]:
    """Import an account from a private key and insert its row.

    Sequence: validation, catalogue resolution, key restoration,
    ``lego accounts recover``, reading back the account files,
    database insertion (``ready`` or ``error``). Raises
    ``PermanentImportError`` for permanent failures (unknown
    catalogue, FK rejection on insertion) and
    ``TransientImportError`` when recovery succeeded but the account
    files are missing/unreadable. Transient ``psycopg.Error`` errors
    are propagated as-is.
    """
    import_data = validate_import(payload)

    registration = {
        "organizationId": import_data["organizationId"],
        "keyTypeId": import_data["keyTypeId"],
        "serverId": import_data["serverId"],
        "email": import_data["email"],
        "acceptTos": True,
    }

    try:
        catalog = lookup_catalog(registration)
    except PermanentRegistrationError as exc:
        raise PermanentImportError(str(exc)) from exc

    key_path = restore_private_key(
        import_data["email"],
        catalog.get("directory_api"),
        import_data["privateKey"],
    )

    recovered, recover_failure = recover_with_lego(
        {
            "email": import_data["email"],
            "server_shortcode": catalog["server_shortcode"],
            # lookup_catalog only returns the directory host, not the
            # full URL: pass an empty directory_url so the shortcode
            # is used as --server.
            "directory_url": "",
            "account_key_type": catalog["key_type"],
        },
        key_path,
    )

    try:
        account_json = load_account_json(
            import_data["email"], catalog["server_shortcode"]
        )
        account_key = load_account_key(
            import_data["email"], catalog.get("directory_api")
        )
    except (AccountJsonError, AccountKeyError) as exc:
        raise TransientImportError(str(exc)) from exc

    if recovered and (account_json is None or account_key is None):
        raise TransientImportError(
            "Recover succeeded but account JSON file and/or key "
            f"not found for {import_data['email']}"
        )

    try:
        account = insert_account(
            registration,
            status="ready" if recovered else "error",
            account_json=account_json,
            account_key=account_key,
            error=None if recovered else recover_failure,
        )
    except psycopg.errors.IntegrityError as exc:
        raise PermanentImportError(
            f"Import rejected by the database: {exc}"
        ) from exc

    if recovered:
        print(f"Account imported for {import_data['email']}:", flush=True)
    else:
        print(
            "Lego recover impossible, account inserted in error "
            f"for {import_data['email']}:",
            file=sys.stderr,
            flush=True,
        )
    for key, value in {
        "email": account["email"],
        "status": account["account_status"],
        "organization_id": account["organization_id"],
        "organization_name": account["organization_name"],
        "key_type": account["key_type"],
        "server_shortcode": account["server_shortcode"],
    }.items():
        print(f"    {key}: {value}", flush=True)

    return {
        "email": account["email"],
        "status": account["account_status"],
        "organization_id": account["organization_id"],
        "organization_name": account["organization_name"],
        "key_type": account["key_type"],
        "server_shortcode": account["server_shortcode"],
    }
