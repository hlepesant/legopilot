"""Deletion of the lego files of a deleted ACME account (Celery task).

When an ACME account is deleted through the API (DELETE
``/api/acme_accounts/{id}``), the PHP container — which has no access to
the lego storage — publishes a message ``{"accountId": ..., "email": ...,
"serverId": ..., "directoryApi": ...}`` to the
``acme_accounts_to_delete`` queue, then deletes the database row. The
Celery worker consumer-step (see ``tasks.py``) converts each raw message
into the ``tasks.delete_acme_account_files`` task; it deletes the account
files under ``<LEGO_PATH>/accounts/``:

- ``<directory_api>/<email>/account.json``
- ``<directory_api>/<email>/<email>.key``

Missing files are tolerated (idempotent deletion); the account folder is
removed when it becomes empty.

Environment variables:

- ``LEGO_PATH`` : ``/app/.lego`` (lego storage shared with the
  registration processing)
"""

import json
import os
from contextlib import suppress
from pathlib import Path
from typing import Any


class AccountDeletionError(RuntimeError):
    """Deletion of an account file impossible (requeue)."""


def _is_single_path_segment(value: Any) -> bool:
    return (
        isinstance(value, str)
        and value not in ("", ".", "..")
        and "/" not in value
        and "\\" not in value
        and "\0" not in value
    )


def validate_delete_request(payload: Any) -> dict[str, Any]:
    """Validate the deletion request (already-decoded or raw payload).

    Format published by Symfony: ``{"accountId": 20, "email": "...",
    "serverId": 3, "directoryApi": "acme-v02.api.letsencrypt.org"}``
    (``serverId``/``directoryApi`` may be ``null``); an envelope
    ``{"body": ..., "headers": ...}`` is also tolerated.
    Raises ``ValueError`` if a field is missing or invalid.
    """
    if isinstance(payload, (bytes, bytearray)):
        payload = json.loads(payload.decode("utf-8"))

    while (
        isinstance(payload, dict)
        and "email" not in payload
        and "body" in payload
    ):
        payload = (
            json.loads(payload["body"])
            if isinstance(payload["body"], str)
            else payload["body"]
        )

    if not isinstance(payload, dict):
        raise ValueError(f"Unreadable deletion message: {payload!r}")

    email = payload.get("email")
    if not _is_single_path_segment(email):
        raise ValueError(f"Invalid email in message: {payload!r}")

    directory_api = payload.get("directoryApi")
    if directory_api is not None and not _is_single_path_segment(directory_api):
        raise ValueError(f"Invalid directoryApi in message: {payload!r}")

    request: dict[str, Any] = {"email": email, "directoryApi": directory_api}
    for field in ("accountId", "serverId"):
        value = payload.get(field)
        # bool est une sous-classe de int : le rejeter explicitement.
        if value is not None and (
            isinstance(value, bool) or not isinstance(value, int) or value <= 0
        ):
            raise ValueError(f"Invalid {field} in message: {payload!r}")
        request[field] = value

    return request


def delete_account_files(email: str, directory_api: str | None) -> list[Path]:
    """Delete ``account.json`` and ``<email>.key``, return the deleted paths.

    Exact location under ``<LEGO_PATH>/accounts/`` (default
    ``/app/.lego/accounts/``): ``<directory_api>/<email>/``. If
    ``directory_api`` is absent, the account folder is looked up under
    any server host: ``<host>/<email>/``. Missing files are tolerated;
    the account folder is removed when empty. Raises
    ``AccountDeletionError`` if a deletion actually fails.
    """
    accounts_root = Path(os.getenv("LEGO_PATH", "/app/.lego")) / "accounts"

    if directory_api:
        directories = [accounts_root / directory_api / email]
    else:
        directories = sorted(
            accounts_root.glob(f"*/{_glob_escape(email)}")
        )

    deleted: list[Path] = []
    for directory in directories:
        for filename in ("account.json", f"{email}.key"):
            path = directory / filename
            if not path.is_file():
                continue
            try:
                path.unlink()
            except OSError as exc:
                raise AccountDeletionError(
                    f"Suppression impossible ({path}): {exc}"
                ) from exc
            deleted.append(path)

        # Clean up the per-account folder, only if it is empty.
        with suppress(OSError):
            directory.rmdir()

    return deleted


def _glob_escape(value: str) -> str:
    return "".join(f"[{char}]" if char in "*?[]" else char for char in value)


def extract_delete_request(body: bytes) -> dict[str, Any]:
    """Validate the deletion request contained in a raw body."""
    return validate_delete_request(body)


def process_delete_request(payload: Any) -> list[str]:
    """Delete the lego files of the account described by the payload.

    Returns the deleted paths. Raises ``ValueError`` if the payload is
    invalid and ``AccountDeletionError`` on deletion failure
    (transient: the task will be retried).
    """
    request = validate_delete_request(payload)
    deleted = delete_account_files(request["email"], request["directoryApi"])

    if deleted:
        print(
            f"Deleted files for account {request['email']}: "
            + ", ".join(str(path) for path in deleted),
            flush=True,
        )
    else:
        print(
            f"No lego files for {request['email']} "
            "(already absent), nothing to delete",
            flush=True,
        )

    return [str(path) for path in deleted]
