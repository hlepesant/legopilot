"""Deletion of a certificate request (Celery task).

When a certificate request that still has ``valid`` certificates is
deleted through the API (DELETE ``/api/certificate_requests/{id}``),
PHP publishes ``{"requestId": ...}`` to the
``acme_certificate_requests_to_delete`` queue and marks the request
``processing`` instead of deleting anything. The Celery worker
consumer-step (see ``tasks.py``) converts each raw message into the
``tasks.delete_certificate_request`` task handled here.

The task revokes every still-valid certificate of the request at the
CA first (via ``certificate_revocation.process_revocation``, restoring
each certificate's own files from the stored contents when several
share the same file name), and only then deletes the certificate rows
and the request row, in one transaction. If a revocation fails, the
deletion is aborted: the request status is restored (to ``valid`` when
it was merely ``processing`` for this deletion) and nothing is
removed, so the deletion can simply be retried. Requests without any
valid certificate never reach this task (PHP deletes them directly).

Environment variables:

- ``DATABASE_URL`` : ``postgresql://lego:lego@localhost:5433/lego``
  (inside the Docker network: ``postgresql://lego:lego@database:5432/lego``)
- the revocation variables (``LEGO_BINARY``, ``LEGO_TIMEOUT_SECONDS``,
  ``LEGO_MAX_ATTEMPTS``, ``LEGO_RETRY_DELAY_SECONDS``, ``LEGO_PATH``),
  see ``certificate_revocation.py``.
"""

import json
import os
import sys
from typing import Any

import psycopg
from psycopg.rows import dict_row

from certificate_creation import set_request_status
from certificate_revocation import (
    PermanentRevocationError,
    TransientRevocationError,
    certificate_name,
    ensure_certificate_files,
    lookup_certificate,
    process_revocation,
)

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)


def validate_deletion(payload: Any) -> dict[str, Any]:
    """Validate a request-deletion message (already-decoded or raw).

    The format published by Symfony is ``{"requestId": 1}``; an
    envelope ``{"body": ..., "headers": ...}`` is also tolerated.
    Raises ``ValueError`` if the id is missing or invalid.
    """
    if isinstance(payload, (bytes, bytearray)):
        payload = json.loads(payload.decode("utf-8"))

    while (
        isinstance(payload, dict)
        and "requestId" not in payload
        and "body" in payload
    ):
        payload = (
            json.loads(payload["body"])
            if isinstance(payload["body"], str)
            else payload["body"]
        )

    if not isinstance(payload, dict):
        raise ValueError(f"Unreadable deletion message: {payload!r}")

    request_id = payload.get("requestId")
    # bool est une sous-classe de int : le rejeter explicitement.
    if (
        isinstance(request_id, bool)
        or not isinstance(request_id, int)
        or request_id <= 0
    ):
        raise ValueError(
            f"requestId: positive integer not found in {payload!r}"
        )

    return {"requestId": request_id}


def extract_deletion(body: bytes) -> dict[str, Any]:
    """Validate the deletion request contained in a raw body."""
    return validate_deletion(body)


def lookup_request_status(request_id: int) -> str | None:
    """Current status of the request, or ``None`` when it is gone."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(
                "SELECT status FROM acme_certificate_requests WHERE id = %(request_id)s",
                {"request_id": request_id},
            )
            row = cursor.fetchone()
            return row["status"] if row is not None else None


def list_valid_certificate_ids(request_id: int) -> list[int]:
    """Ids of the request's certificates currently ``valid``."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(
                "SELECT id FROM acme_certificates "
                "WHERE certificate_request_id = %(request_id)s AND status = 'valid' "
                "ORDER BY id",
                {"request_id": request_id},
            )
            return [row["id"] for row in cursor.fetchall()]


def delete_request_rows(request_id: int) -> None:
    """Delete the request's certificates, then the request itself."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(
                "DELETE FROM acme_certificates WHERE certificate_request_id = %(request_id)s",
                {"request_id": request_id},
            )
            cursor.execute(
                "DELETE FROM acme_certificate_requests WHERE id = %(request_id)s",
                {"request_id": request_id},
            )


def _abort(request_id: int, previous_status: str | None, reason: str) -> dict[str, Any]:
    # Restore a non-processing status so the request does not look stuck.
    restored = previous_status if previous_status not in (None, "processing") else "valid"
    set_request_status(request_id, restored)
    print(
        f"Deletion of certificate request {request_id} aborted: {reason}",
        file=sys.stderr,
        flush=True,
    )
    return {
        "status": "error",
        "request_id": request_id,
        "reason": reason,
    }


def process_deletion(payload: Any) -> dict[str, Any]:
    """Revoke every valid certificate, then delete request + certificates.

    Already-deleted requests are an idempotent success. If a
    revocation fails (lego attempts exhausted, permanent error on a
    still-valid certificate), nothing is deleted and the previous
    request status is restored. Transient ``psycopg.Error`` errors
    propagate (the Celery task retries; already-revoked certificates
    are skipped on the next run).
    """
    request = validate_deletion(payload)
    request_id = request["requestId"]

    previous_status = lookup_request_status(request_id)
    if previous_status is None:
        print(
            f"Certificate request {request_id} already deleted, nothing to do",
            flush=True,
        )
        return {"status": "deleted", "request_id": request_id, "already_deleted": True}

    revoked = 0
    for certificate_id in list_valid_certificate_ids(request_id):
        try:
            details = lookup_certificate(certificate_id)
            if details is None or details["status"] != "valid":
                continue
            ensure_certificate_files(
                details, certificate_name(details), force=True
            )
            outcome = process_revocation({"certificateId": certificate_id})
            if outcome["status"] != "revoked":
                return _abort(
                    request_id,
                    previous_status,
                    f"revocation of certificate {certificate_id} failed: "
                    f"{outcome.get('reason')}",
                )
            revoked += 1
        except PermanentRevocationError as exc:
            # The certificate may have evolved (expired/revoked by a
            # concurrent revocation): only abort when it is still valid.
            fresh = lookup_certificate(certificate_id)
            if fresh is not None and fresh["status"] == "valid":
                return _abort(request_id, previous_status, str(exc))
        except TransientRevocationError as exc:
            return _abort(request_id, previous_status, str(exc))

    delete_request_rows(request_id)
    print(
        f"Deleted certificate request {request_id} "
        f"({revoked} certificate(s) revoked first)",
        flush=True,
    )
    return {
        "status": "deleted",
        "request_id": request_id,
        "revoked": revoked,
    }
