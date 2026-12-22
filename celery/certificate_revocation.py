"""ACME certificate revocation processing (Celery task).

Symfony publishes ``App\\Message\\CertificateRevocationRequested``
(``{"certificateId": ...}``) to the ``acme_certificates_to_revoke``
queue when revocation is requested from the UI. The Celery worker
consumer-step (see ``tasks.py``) converts each raw message into the
``tasks.revoke_certificate`` task handled here.

Revoking requires the ACME account key and the certificate files,
which only the worker can access (lego storage volume): the task loads
the certificate joined with its request, account and server from the
database, restores the ``.crt``/``.key`` files from the stored contents
when they are missing on disk, then runs::

    lego certificates revoke --email <account email> --server <shortcode>
        --key-type <account key type> --path <LEGO_PATH>
        --cert.name <certificate name>

(attempted up to ``LEGO_MAX_ATTEMPTS`` times, spaced by
``LEGO_RETRY_DELAY_SECONDS``, each attempt limited to
``LEGO_TIMEOUT_SECONDS``). Only after lego succeeds (or reports the
certificate as already revoked) is the row's status set to ``revoked``.
If every attempt fails, the status is left untouched and the task
returns an ``error`` result. The stored file contents remain in the
database either way (history/downloads keep working).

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

import psycopg
from psycopg.rows import dict_row

from account_registration import (
    _env_int,
    _lego_max_attempts,
    _lego_retry_delay_seconds,
)
from certificate_creation import _sanitized_cert_name, set_certificate_error

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)


class PermanentRevocationError(RuntimeError):
    """Permanent failure (unknown certificate, not valid): dropped."""


class TransientRevocationError(RuntimeError):
    """Transient failure while restoring certificate files: retry."""


LOAD_CERTIFICATE_SQL = """
SELECT
    c.id                       AS certificate_id,
    c.status,
    c.storage_path,
    c.crt_content,
    c.key_content,
    r.domain,
    a.email                    AS account_email,
    akt.type                   AS account_key_type,
    s.shortcode                AS server_shortcode
FROM acme_certificates c
INNER JOIN acme_certificate_requests r
    ON r.id = c.certificate_request_id
INNER JOIN acme_accounts a
    ON a.id = r.account_id
INNER JOIN acme_key_types akt
    ON akt.id = a.key_type_id
INNER JOIN acme_servers s
    ON s.id = a.server_id
WHERE c.id = %(certificate_id)s
"""

MARK_REVOKED_SQL = """
UPDATE acme_certificates
SET status = 'revoked', error = NULL, updated_at = now()
WHERE id = %(certificate_id)s
"""


def validate_revocation(payload: Any) -> dict[str, Any]:
    """Validate a revocation message (already-decoded or raw).

    The format published by Symfony is ``{"certificateId": 1}``; an
    envelope ``{"body": ..., "headers": ...}`` is also tolerated.
    Raises ``ValueError`` if the id is missing or invalid.
    """
    if isinstance(payload, (bytes, bytearray)):
        payload = json.loads(payload.decode("utf-8"))

    while (
        isinstance(payload, dict)
        and "certificateId" not in payload
        and "body" in payload
    ):
        payload = (
            json.loads(payload["body"])
            if isinstance(payload["body"], str)
            else payload["body"]
        )

    if not isinstance(payload, dict):
        raise ValueError(f"Unreadable revocation message: {payload!r}")

    certificate_id = payload.get("certificateId")
    # bool est une sous-classe de int : le rejeter explicitement.
    if (
        isinstance(certificate_id, bool)
        or not isinstance(certificate_id, int)
        or certificate_id <= 0
    ):
        raise ValueError(
            f"certificateId: positive integer not found in {payload!r}"
        )

    return {"certificateId": certificate_id}


def extract_revocation(body: bytes) -> dict[str, Any]:
    """Validate the revocation request contained in a raw body."""
    return validate_revocation(body)


def lookup_certificate(certificate_id: int) -> dict[str, Any] | None:
    """Load the certificate with its request, account and server."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(
                LOAD_CERTIFICATE_SQL, {"certificate_id": certificate_id}
            )
            return cursor.fetchone()


def mark_revoked(certificate_id: int) -> None:
    """Set the certificate status to ``revoked``."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(
                MARK_REVOKED_SQL, {"certificate_id": certificate_id}
            )


def certificate_name(details: dict[str, Any]) -> str:
    """Lego certificate name for the stored certificate.

    Derived from the ``.crt`` file name in ``storage_path`` when
    available, otherwise from the request's domain (lego sanitizes it
    the same way when looking files up).
    """
    base = Path(details.get("storage_path") or "").name
    if base.endswith(".crt"):
        base = base[: -len(".crt")]
    if base:
        return base
    domain = details.get("domain") or ""
    return _sanitized_cert_name(domain) if domain else ""


def ensure_certificate_files(
    details: dict[str, Any], cert_name: str, *, force: bool = False
) -> None:
    """Restore the ``.crt``/``.key`` files from the stored contents.

    Lego needs the certificate (and the account key, in its own
    storage) on disk to revoke. When the worker already revoked the
    certificate once but died before updating the database, lego
    archived the files: restoring them from ``crt_content`` /
    ``key_content`` lets the retry run (lego then reports the
    certificate as already revoked, which is treated as success).
    With ``force=True`` the files are overwritten even when present:
    several certificates of a request share the same file name on
    disk, so revoking a specific one first requires putting its own
    contents back.
    """
    certificates_dir = (
        Path(os.getenv("LEGO_PATH", "/app/.lego")) / "certificates"
    )
    try:
        certificates_dir.mkdir(parents=True, exist_ok=True)
    except OSError as exc:
        raise TransientRevocationError(
            f"Cannot create certificates directory ({certificates_dir}): {exc}"
        ) from exc

    for suffix, content in (
        (".crt", details.get("crt_content")),
        (".key", details.get("key_content")),
    ):
        path = certificates_dir / f"{cert_name}{suffix}"
        if (path.is_file() and not force) or not content:
            continue
        try:
            path.write_text(content, encoding="utf-8")
            if suffix == ".key":
                path.chmod(0o600)
        except OSError as exc:
            raise TransientRevocationError(
                f"Cannot restore certificate file ({path}): {exc}"
            ) from exc
        print(f"Restored certificate file from database: {path}", flush=True)


def revoke_with_lego(
    *, email: str, server_shortcode: str, account_key_type: str, cert_name: str
) -> tuple[bool, str | None]:
    """Run ``lego certificates revoke`` for the certificate.

    Attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3), spaced by
    ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt limited
    to ``LEGO_TIMEOUT_SECONDS`` (default 120 s). A CA reply reporting
    the certificate as already revoked counts as success (idempotent
    replay after a lost acknowledgement).

    Returns ``(True, None)`` as soon as an attempt succeeds, or
    ``(False, <last failure message>)`` if all attempts failed (the
    caller then stamps that message on the certificate's ``error``
    column and leaves its status untouched).
    """
    lego_binary = os.getenv("LEGO_BINARY", "lego")
    timeout = _env_int("LEGO_TIMEOUT_SECONDS", 120, 1)
    max_attempts = _lego_max_attempts()
    retry_delay = _lego_retry_delay_seconds()
    lego_path = Path(os.getenv("LEGO_PATH", "/app/.lego"))

    command = [
        lego_binary,
        "certificates",
        "revoke",
        "--email", email,
        "--server", server_shortcode,
        "--key-type", account_key_type,
        "--path", str(lego_path),
        "--cert.name", cert_name,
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
                return True, None

            output = f"{result.stdout}\n{result.stderr}"
            failure = (
                f"code {result.returncode}: "
                f"{(result.stderr or result.stdout).strip()}"
            )

        if "already revoked" in output.lower():
            print(
                "Certificate already revoked at the CA, treating as success",
                flush=True,
            )
            return True, None

        last_failure = failure
        print(
            f"Lego revocation failed (attempt {attempt}/{max_attempts}) "
            f"for {cert_name}: {failure}",
            file=sys.stderr,
            flush=True,
        )
        if attempt < max_attempts and retry_delay > 0:
            print(f"Retrying in {retry_delay}s...", flush=True)
            time.sleep(retry_delay)

    return False, last_failure


def process_revocation(payload: Any) -> dict[str, Any]:
    """Revoke a certificate via lego and update its status.

    Already-revoked certificates are an idempotent success. A
    certificate that is not ``valid`` (e.g. ``expired``) raises
    ``PermanentRevocationError``. If every lego attempt fails, the
    database status is left unchanged and an ``error`` result is
    returned. Transient ``psycopg.Error`` errors propagate so the
    Celery task retries.
    """
    request = validate_revocation(payload)
    certificate_id = request["certificateId"]

    details = lookup_certificate(certificate_id)
    if details is None:
        raise PermanentRevocationError(
            f"Certificate not found: {certificate_id}"
        )

    if details["status"] == "revoked":
        set_certificate_error(certificate_id, None)
        print(
            f"Certificate {certificate_id} already revoked, nothing to do",
            flush=True,
        )
        return {
            "status": "revoked",
            "certificate_id": certificate_id,
            "already_revoked": True,
        }

    if details["status"] != "valid":
        reason = (
            f"Certificate {certificate_id} is {details['status']!r}, "
            "only valid certificates can be revoked"
        )
        set_certificate_error(certificate_id, reason)
        raise PermanentRevocationError(reason)

    cert_name = certificate_name(details)
    email = str(details.get("account_email") or "").strip()
    server_shortcode = str(details.get("server_shortcode") or "").strip()
    account_key_type = str(details.get("account_key_type") or "").strip()
    if not cert_name or not email or not server_shortcode or not account_key_type:
        reason = (
            f"Account email, server, account key type or certificate "
            f"name missing for certificate {certificate_id}"
        )
        set_certificate_error(certificate_id, reason)
        raise PermanentRevocationError(reason)

    ensure_certificate_files(details, cert_name)

    revoked, revoke_failure = revoke_with_lego(
        email=email,
        server_shortcode=server_shortcode,
        account_key_type=account_key_type,
        cert_name=cert_name,
    )
    if not revoked:
        reason = (
            f"lego certificates revoke failed after "
            f"{_lego_max_attempts()} attempts for {cert_name}: {revoke_failure}"
        )
        set_certificate_error(certificate_id, reason)
        print(
            f"Certificate {certificate_id} revocation failed: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {
            "status": "error",
            "certificate_id": certificate_id,
            "reason": reason,
        }

    mark_revoked(certificate_id)
    print(
        f"Certificate {certificate_id} ({cert_name}) revoked",
        flush=True,
    )
    return {
        "status": "revoked",
        "certificate_id": certificate_id,
        "domain": details.get("domain"),
        "cert_name": cert_name,
    }
