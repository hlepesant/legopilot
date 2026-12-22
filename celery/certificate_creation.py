"""ACME certificate creation processing (Celery task).

A certificate request is persisted by Symfony (status ``pending``) which
then publishes ``App\\Message\\CertificateRequestCreated`` to the
``acme_certificate_requests`` queue. The Celery worker consumer-step (see
``tasks.py``) converts each raw message into the
``tasks.acme_certificate_requests`` task handled here. Unlike account
registration nothing is queued unpersisted: the request row already exists,
so this task re-reads it (and its account, server and DNS provider) from
the database by ``requestId`` — the message is only a notification.

Sequence (mirroring ``account_registration.py``):

1. Load the request joined with its ACME account (must be ``ready``), its
   server (shortcode) and its DNS provider (code). A request that already
   has a certificate is an idempotent success; an ``error`` request is
   terminal and is not retried.
2. Resolve the DNS provider parameters configured for the organization:
   plain values are taken as-is, secret values are decrypted from
   ``encrypted_value`` (libsodium secretbox, see
   ``App\\Encryption\\SecretValueEncryptor`` in PHP). A required parameter
   without a value is a permanent failure.
3. Set the request to ``processing``, then run
   ``lego run --accept-tos --email <account email> --server <shortcode>
   --dns <provider code> --key-type <KEY> --force-cert-domains
   --dns.resolvers <resolvers> -d <domain> -d <san>...`` with the provider
   parameters in the subprocess environment (never on the command line,
   never logged). ``--force-cert-domains`` makes an existing certificate
   for the same name with different domains be re-obtained for exactly
   the requested domains instead of merging them. ``--dns.resolvers``
   defaults to public resolvers (``1.1.1.1:53,8.8.8.8:53``): the Docker
   embedded resolver (127.0.0.11) negative-caches the ``_acme-challenge``
   NXDOMAIN obtained while locating the zone, so DNS-01 propagation
   checks against it always time out. The command is attempted up to
   ``LEGO_MAX_ATTEMPTS`` times (default 3), spaced by
   ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s).
4. On success, read back the produced certificate under
   ``<LEGO_PATH>/certificates/`` (matched by its SANs), parse its PEM to
   obtain the issue/expiration dates, read the contents of the four
   files written by lego (``.crt``, ``.issuer.crt``, ``.key``, ``.json``)
   into the ``crt_content`` / ``issuer_crt_content`` / ``key_content`` /
   ``json_content`` columns, insert the ``acme_certificates`` row and set
   the request to ``valid``, in one transaction. The file contents are
   never logged. If every
   lego attempt failed, the request is set to ``error`` and no
   certificate is inserted. If the run succeeded but the certificate
   file cannot be found/read, ``TransientCertificateProcessingError``
   is raised so the Celery task retries (the request stays
   ``processing``).

Environment variables:

- ``DATABASE_URL`` : ``postgresql://lego:lego@localhost:5433/lego``
  (inside the Docker network: ``postgresql://lego:lego@database:5432/lego``)
- ``APP_ENCRYPTION_KEY`` : same value as on the PHP side; used to decrypt
  secret provider parameters (SHA-256 of the raw string is the secretbox
  key, as in ``SecretValueEncryptor``).
- ``LEGO_BINARY`` : ``lego`` (path of the lego binary)
- ``LEGO_RUN_TIMEOUT_SECONDS`` : ``600`` (maximum duration of one
  ``lego run`` attempt; DNS-01 propagation routinely takes minutes, so
  this is separate from the account-registration timeout)
- ``LEGO_DNS_RESOLVERS`` : ``1.1.1.1:53,8.8.8.8:53`` (comma-separated
  ``host:port`` list passed as ``--dns.resolvers``; empty disables the
  flag and falls back to the system resolvers)
- ``LEGO_MAX_ATTEMPTS`` : ``3`` (maximum number of command executions)
- ``LEGO_RETRY_DELAY_SECONDS`` : ``20`` (spacing between attempts)
- ``LEGO_PATH`` : ``/app/.lego`` (lego data; certificates are read from
  ``<LEGO_PATH>/certificates/``)
"""

import hashlib
import json
import os
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import psycopg
from cryptography import x509
from cryptography.x509.oid import NameOID
from nacl.exceptions import CryptoError
from nacl.secret import SecretBox
from psycopg.rows import dict_row
from psycopg.types.json import Jsonb

from account_registration import (
    _env_int,
    _lego_max_attempts,
    _lego_retry_delay_seconds,
)

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)

LEGO_KEY_TYPES = {"EC256", "EC384", "RSA2048", "RSA3072", "RSA4096", "RSA8192"}

# libsodium secretbox: 24-byte nonce followed by MAC + ciphertext.
SECRETBOX_NONCE_BYTES = 24
SECRETBOX_MAC_BYTES = 16


class PermanentCertificateError(RuntimeError):
    """Permanent failure (unknown request, unready account, missing
    parameter...): the message/task is dropped, never retried. When the
    request row is known the caller sets its status to ``error`` first.
    """


class CertificateFileError(RuntimeError):
    """Lego certificate file unreadable, invalid or not matching the
    requested domains after a successful run."""


class TransientCertificateProcessingError(RuntimeError):
    """Transient failure after a successful lego run (certificate file
    missing/unreadable): retry the task."""


def _lego_run_timeout_seconds() -> int:
    return _env_int("LEGO_RUN_TIMEOUT_SECONDS", 600, 1)


def _lego_dns_resolvers() -> str:
    # Default to public resolvers: in Docker, /etc/resolv.conf points at
    # the embedded resolver (127.0.0.11), which negative-caches the
    # _acme-challenge NXDOMAIN seen while the DNS provider locates the
    # zone — every DNS-01 propagation check then times out. An empty
    # value disables the flag (system resolvers).
    return os.getenv("LEGO_DNS_RESOLVERS", "1.1.1.1:53,8.8.8.8:53").strip()


def _normalize_domain_name(value: str) -> str:
    return value.strip().lower().rstrip(".")


LOAD_REQUEST_SQL = """
SELECT
    r.id                         AS request_id,
    r.domain,
    r.sans,
    r.key_type,
    r.status                     AS request_status,
    r.organization_id,
    r.organization_provider_id,
    r.account_id,
    a.email                      AS account_email,
    a.accepttos                  AS account_accept_tos,
    a.status                     AS account_status,
    s.shortcode                  AS server_shortcode,
    s.directory_api,
    p.code                       AS provider_code,
    existing.id                  AS existing_certificate_id,
    existing.status              AS existing_certificate_status,
    existing.storage_path        AS existing_storage_path,
    existing.issued_at           AS existing_issued_at,
    existing.expires_at          AS existing_expires_at,
    existing.created_at          AS existing_created_at
FROM acme_certificate_requests r
INNER JOIN acme_accounts a
    ON a.id = r.account_id
INNER JOIN acme_servers s
    ON s.id = a.server_id
INNER JOIN organization_acme_providers op
    ON op.id = r.organization_provider_id
    AND op.organization_id = r.organization_id
INNER JOIN acme_providers p
    ON p.id = op.provider_id
LEFT JOIN LATERAL (
    SELECT c.id, c.status, c.storage_path, c.issued_at, c.expires_at, c.created_at
    FROM acme_certificates c
    WHERE c.certificate_request_id = r.id
    ORDER BY c.created_at DESC, c.id DESC
    LIMIT 1
) existing ON true
WHERE r.id = %(request_id)s
"""

# Every catalogue parameter of the provider, joined with the configured
# value when there is one: this also detects required parameters for
# which no row was ever created.
LOAD_PROVIDER_PARAMETERS_SQL = """
SELECT
    pp.name,
    pp.required,
    opp.is_secret,
    opp.value,
    opp.encrypted_value
FROM acme_provider_parameters pp
INNER JOIN organization_acme_providers op
    ON op.provider_id = pp.provider_id
    AND op.id = %(organization_provider_id)s
LEFT JOIN organization_acme_provider_parameters opp
    ON opp.organization_provider_id = op.id
    AND opp.provider_parameter_id = pp.id
ORDER BY pp.name
"""

UPDATE_REQUEST_STATUS_SQL = """
UPDATE acme_certificate_requests
SET status = %(status)s, updated_at = now()
WHERE id = %(request_id)s
"""

INSERT_CERTIFICATE_SQL = """
INSERT INTO acme_certificates (certificate_request_id, status, storage_path, issued_at, expires_at, crt_content, issuer_crt_content, key_content, json_content)
VALUES (%(request_id)s, %(status)s, %(storage_path)s, %(issued_at)s, %(expires_at)s, %(crt_content)s, %(issuer_crt_content)s, %(key_content)s, %(json_content)s)
RETURNING id, status, storage_path, issued_at, expires_at
"""


def validate_certificate_request(payload: Any) -> dict[str, Any]:
    """Validate a certificate-request message (already-decoded or raw).

    The format published by Symfony is a direct JSON object
    ``{"requestId": 1, "domain": "...", "sans": [...], "keyType": "ec256",
    "organizationId": 1, "organizationProviderId": 2, "createdAt": "..."}``;
    an envelope ``{"body": ..., "headers": ...}`` is also tolerated. Only
    ``requestId`` is required: the authoritative data (domain, SANs, key
    type, account, provider) is re-read from the database by the task.
    Raises ``ValueError`` if a present field is invalid.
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
        raise ValueError(f"Unreadable certificate request: {payload!r}")

    request_id = payload.get("requestId")
    # bool est une sous-classe de int : le rejeter explicitement.
    if isinstance(request_id, bool) or not isinstance(request_id, int) or request_id <= 0:
        raise ValueError(f"requestId: positive integer not found in {payload!r}")

    request: dict[str, Any] = {"requestId": request_id}

    domain = payload.get("domain")
    if domain is not None:
        if not isinstance(domain, str) or not domain.strip():
            raise ValueError(f"Invalid domain in message: {payload!r}")
        request["domain"] = domain

    sans = payload.get("sans")
    if sans is not None:
        if not isinstance(sans, list) or any(
            not isinstance(san, str) or not san.strip() for san in sans
        ):
            raise ValueError(f"Invalid sans in message: {payload!r}")
        request["sans"] = sans

    key_type = payload.get("keyType")
    if key_type is not None:
        if not isinstance(key_type, str) or not key_type.strip():
            raise ValueError(f"Invalid keyType in message: {payload!r}")
        request["keyType"] = key_type

    for field in ("organizationId", "organizationProviderId"):
        value = payload.get(field)
        if value is not None and (
            isinstance(value, bool) or not isinstance(value, int) or value <= 0
        ):
            raise ValueError(f"Invalid {field} in message: {payload!r}")
        if value is not None:
            request[field] = value

    created_at = payload.get("createdAt")
    if created_at is not None:
        if not isinstance(created_at, str) or not created_at.strip():
            raise ValueError(f"Invalid createdAt in message: {payload!r}")
        request["createdAt"] = created_at

    # Renewal messages carry the dispatch time (idempotent replay guard).
    requested_at = payload.get("requestedAt")
    if requested_at is not None:
        if not isinstance(requested_at, str) or _parse_requested_at(requested_at) is None:
            raise ValueError(f"Invalid requestedAt in message: {payload!r}")
        request["requestedAt"] = requested_at

    return request


def extract_certificate_request(body: bytes) -> dict[str, Any]:
    """Validate the certificate request contained in a raw body."""
    return validate_certificate_request(body)


def lookup_request(request_id: int) -> dict[str, Any] | None:
    """Load the request with its account, server and provider, or None."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(LOAD_REQUEST_SQL, {"request_id": request_id})
            return cursor.fetchone()


def set_request_status(request_id: int, status: str) -> None:
    """Set the request status (``processing`` / ``valid`` / ``error``)."""
    if status not in ("processing", "valid", "error"):
        raise ValueError(f"Invalid request status: {status!r}")
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(
                UPDATE_REQUEST_STATUS_SQL,
                {"status": status, "request_id": request_id},
            )


def set_certificate_error(certificate_id: int, error: str | None) -> None:
    """Stamp (or clear, with ``None``) a certificate's last error message."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(
                "UPDATE acme_certificates SET error = %(error)s WHERE id = %(certificate_id)s",
                {
                    "certificate_id": certificate_id,
                    "error": error[:2000] if error else None,
                },
            )


def decrypt_secret_value(encrypted_value: Any) -> str:
    """Decrypt a secret provider parameter stored by the PHP encryptor.

    Stored format (see ``SecretValueEncryptor``): 24-byte nonce followed
    by the secretbox ciphertext, key = SHA-256 of ``APP_ENCRYPTION_KEY``.
    """
    material = os.getenv("APP_ENCRYPTION_KEY", "")
    if not material.strip():
        raise PermanentCertificateError(
            "APP_ENCRYPTION_KEY is not configured: cannot decrypt secret "
            "DNS provider parameters"
        )

    ciphertext = bytes(encrypted_value)
    if len(ciphertext) < SECRETBOX_NONCE_BYTES + SECRETBOX_MAC_BYTES:
        raise PermanentCertificateError(
            f"Encrypted secret value too short ({len(ciphertext)} bytes)"
        )

    key = hashlib.sha256(material.encode("utf-8")).digest()
    try:
        plaintext = SecretBox(key).decrypt(
            ciphertext[SECRETBOX_NONCE_BYTES:],
            nonce=ciphertext[:SECRETBOX_NONCE_BYTES],
        )
    except CryptoError as exc:
        raise PermanentCertificateError(
            "Unable to decrypt secret DNS provider parameter "
            "(wrong APP_ENCRYPTION_KEY?)"
        ) from exc

    try:
        return plaintext.decode("utf-8")
    except UnicodeDecodeError as exc:
        raise PermanentCertificateError(
            "Decrypted secret DNS provider parameter is not valid UTF-8"
        ) from exc


def resolve_provider_environment(
    organization_provider_id: int,
) -> dict[str, str]:
    """Return the environment variables for ``lego run``.

    Plain parameters are used as-is, secret ones are decrypted. Empty
    optional parameters are skipped; an empty/missing required parameter
    is a permanent failure.
    """
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(
                LOAD_PROVIDER_PARAMETERS_SQL,
                {"organization_provider_id": organization_provider_id},
            )
            rows = cursor.fetchall()

    environment: dict[str, str] = {}
    for row in rows:
        name = row["name"]
        if row["is_secret"]:
            encrypted = row["encrypted_value"]
            value = decrypt_secret_value(encrypted) if encrypted is not None else None
        else:
            value = row["value"]

        if value is None or value == "":
            if row["required"]:
                raise PermanentCertificateError(
                    f"Required DNS provider parameter {name} has no value "
                    f"for organization provider {organization_provider_id}"
                )
            continue

        environment[name] = value

    return environment


def obtain_certificate(
    *,
    email: str,
    server_shortcode: str,
    provider_code: str,
    key_type: str,
    domains: list[str],
    provider_env: dict[str, str],
    renew_force: bool = False,
) -> tuple[bool, str | None]:
    """Run ``lego run`` for the certificate to create.

    The provider parameters are passed in the subprocess environment
    only — never on the command line and never printed. Public DNS
    resolvers are passed via ``--dns.resolvers`` (see
    ``_lego_dns_resolvers``) so propagation checks do not go through the
    Docker embedded resolver. The command is
    attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3), spaced by
    ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s), each attempt limited to
    ``LEGO_RUN_TIMEOUT_SECONDS`` (default 600 s).

    Returns ``(True, None)`` as soon as an attempt succeeds, or
    ``(False, <last failure message>)`` if all attempts failed (the
    caller then sets the request to ``error`` — or stamps the failure
    on the previous certificate when renewing).
    """
    lego_binary = os.getenv("LEGO_BINARY", "lego")
    timeout = _lego_run_timeout_seconds()
    max_attempts = _lego_max_attempts()
    retry_delay = _lego_retry_delay_seconds()
    lego_path = Path(os.getenv("LEGO_PATH", "/app/.lego"))

    command = [
        lego_binary,
        "run",
        "--accept-tos",
        "--email", email,
        "--server", server_shortcode,
        "--dns", provider_code,
        "--key-type", key_type,
        "--path", str(lego_path),
        "--force-cert-domains",
    ]
    resolvers = _lego_dns_resolvers()
    if resolvers:
        command += ["--dns.resolvers", resolvers]
    if renew_force:
        # Renewal: issue a fresh certificate even though the stored one
        # is not due yet (and skip lego's random renewal sleep).
        command += ["--renew-force", "--no-random-sleep"]
    for domain in domains:
        command += ["-d", domain]

    child_env = {**os.environ, **provider_env}

    last_failure: str | None = None
    for attempt in range(1, max_attempts + 1):
        # The command itself holds no secret (credentials are in the
        # environment), so it is safe to log, as for account registration.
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
                env=child_env,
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
            f"Lego certificate run failed (attempt {attempt}/{max_attempts}) "
            f"for {domains[0]}: {failure}",
            file=sys.stderr,
            flush=True,
        )
        last_failure = failure
        if attempt < max_attempts and retry_delay > 0:
            print(f"Retrying in {retry_delay}s...", flush=True)
            time.sleep(retry_delay)

    return False, last_failure


def _sanitized_cert_name(name: str) -> str:
    """Replicate lego's ``SanitizedName`` for the default cert name.

    ``*`` (wildcards) and ``:`` are replaced first, non-ASCII labels are
    punycoded, then every character that is not a letter, digit, ``-``,
    ``_``, ``.`` or ``@`` is dropped.
    """
    replaced = name.replace(":", "-").replace("*", "_")
    labels = []
    for label in replaced.split("."):
        if label and not label.isascii():
            try:
                label = label.encode("idna").decode("ascii")
            except (UnicodeError, ValueError):
                pass
        labels.append(label)

    safe = ".".join(labels)
    return "".join(
        char
        for char in safe
        if char.isascii() and (char.isalnum() or char in "-_.@")
    )


def parse_certificate_file(
    path: Path,
) -> tuple[set[str], datetime, datetime]:
    """Parse the leaf certificate of a lego ``.crt`` bundle.

    Returns the (normalized) DNS names it covers and its
    issued/expiration dates. Raises ``CertificateFileError`` if the file
    cannot be read or parsed.
    """
    try:
        data = path.read_bytes()
    except OSError as exc:
        raise CertificateFileError(f"Unreadable certificate file ({path}): {exc}") from exc

    try:
        certificates = x509.load_pem_x509_certificates(data)
    except (TypeError, ValueError) as exc:
        raise CertificateFileError(f"Invalid certificate file ({path}): {exc}") from exc

    if not certificates:
        raise CertificateFileError(f"No certificate in file ({path})")

    cert = certificates[0]

    issued_utc = getattr(cert, "not_valid_before_utc", None)
    issued_at = (
        issued_utc
        if issued_utc is not None
        else cert.not_valid_before.replace(tzinfo=timezone.utc)
    )
    expires_utc = getattr(cert, "not_valid_after_utc", None)
    expires_at = (
        expires_utc
        if expires_utc is not None
        else cert.not_valid_after.replace(tzinfo=timezone.utc)
    )

    try:
        san = cert.extensions.get_extension_for_class(
            x509.SubjectAlternativeName
        ).value
        dns_names = san.get_values_for_type(x509.DNSName)
    except x509.ExtensionNotFound:
        dns_names = []

    names = {_normalize_domain_name(name) for name in dns_names if name.strip()}
    if not names:
        cn_attributes = cert.subject.get_attributes_for_oid(NameOID.COMMON_NAME)
        names = {
            _normalize_domain_name(attr.value)
            for attr in cn_attributes
            if isinstance(attr.value, str) and attr.value.strip()
        }

    print(f"Read lego certificate file: {path}", flush=True)
    return names, issued_at, expires_at


def load_certificate(
    domains: list[str],
) -> tuple[Path, datetime, datetime]:
    """Find the certificate produced by lego for exactly ``domains``.

    Lego stores certificates flat under ``<LEGO_PATH>/certificates/`` as
    ``<sanitized first domain>.crt`` (plus ``.issuer.crt``, ``.key`` and
    ``.json`` companions). The exact-name candidate is tried first, then
    every other ``.crt`` file (newest first); a candidate only matches
    when its SANs are exactly the requested domains. Raises
    ``CertificateFileError`` when nothing matches.
    """
    certificates_root = Path(os.getenv("LEGO_PATH", "/app/.lego")) / "certificates"
    if not certificates_root.is_dir():
        raise CertificateFileError(
            f"Certificates directory not found: {certificates_root}"
        )

    expected = {_normalize_domain_name(domain) for domain in domains}

    exact = certificates_root / f"{_sanitized_cert_name(domains[0])}.crt"
    candidates: list[Path] = []
    if exact.is_file():
        candidates.append(exact)

    others = [
        path
        for path in certificates_root.rglob("*.crt")
        if not path.name.endswith(".issuer.crt") and path != exact
    ]
    try:
        others.sort(key=lambda path: path.stat().st_mtime, reverse=True)
    except OSError:
        others.sort(key=lambda path: str(path))
    candidates.extend(others)

    errors: list[str] = []
    for candidate in candidates:
        try:
            names, issued_at, expires_at = parse_certificate_file(candidate)
        except CertificateFileError as exc:
            errors.append(str(exc))
            continue
        if names == expected:
            return candidate, issued_at, expires_at

    detail = f" ({errors[0]})" if errors else ""
    raise CertificateFileError(
        f"No lego certificate covering exactly {sorted(expected)} "
        f"under {certificates_root}{detail}"
    )


def _read_optional_text(path: Path) -> str | None:
    """Content of ``path`` as text, or ``None`` when the file is absent."""
    if not path.is_file():
        return None
    try:
        return path.read_text(encoding="utf-8")
    except (OSError, UnicodeDecodeError) as exc:
        raise CertificateFileError(f"Unreadable certificate file ({path}): {exc}") from exc


def load_certificate_contents(cert_path: Path) -> dict[str, Any]:
    """Read the contents of the four files produced by ``lego run``.

    Lego writes ``<name>.crt``, ``<name>.issuer.crt``, ``<name>.key`` and
    ``<name>.json`` side by side; this reads them next to the matched
    ``.crt`` file. The ``.crt`` content is required; a missing companion
    yields ``None`` for its field, while an unreadable companion or an
    invalid ``.json`` raises ``CertificateFileError``. The contents are
    never printed (the ``.key`` companion is private key material).
    """
    try:
        crt_content = cert_path.read_text(encoding="utf-8")
    except OSError as exc:
        raise CertificateFileError(
            f"Unreadable certificate file ({cert_path}): {exc}"
        ) from exc
    except UnicodeDecodeError as exc:
        raise CertificateFileError(
            f"Certificate file is not valid UTF-8 ({cert_path}): {exc}"
        ) from exc

    base_name = (
        cert_path.name[: -len(".crt")]
        if cert_path.name.endswith(".crt")
        else cert_path.stem
    )
    issuer_crt_content = _read_optional_text(
        cert_path.parent / f"{base_name}.issuer.crt"
    )
    key_content = _read_optional_text(cert_path.parent / f"{base_name}.key")

    json_raw = _read_optional_text(cert_path.parent / f"{base_name}.json")
    json_content: dict[str, Any] | None = None
    if json_raw is not None:
        try:
            parsed = json.loads(json_raw)
        except ValueError as exc:
            raise CertificateFileError(
                f"Invalid JSON in certificate resource "
                f"({base_name}.json): {exc}"
            ) from exc
        if not isinstance(parsed, dict):
            raise CertificateFileError(
                f"Invalid certificate resource, object expected "
                f"({base_name}.json)"
            )
        json_content = parsed

    print(
        f"Read lego certificate contents for {cert_path.name} "
        f"(issuer/key/json companions: "
        f"{'present' if issuer_crt_content is not None else 'absent'}/"
        f"{'present' if key_content is not None else 'absent'}/"
        f"{'present' if json_content is not None else 'absent'})",
        flush=True,
    )
    return {
        "crt_content": crt_content,
        "issuer_crt_content": issuer_crt_content,
        "key_content": key_content,
        "json_content": json_content,
    }


def insert_certificate(
    *,
    request_id: int,
    status: str,
    storage_path: Path,
    issued_at: datetime,
    expires_at: datetime,
    crt_content: str | None = None,
    issuer_crt_content: str | None = None,
    key_content: str | None = None,
    json_content: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """Insert the ``acme_certificates`` row and mark the request valid.

    Both writes happen in one transaction. A request may accumulate
    several certificates (renewals), so this always inserts a new row;
    replay protection lives upstream: ``process_certificate_request``
    returns early when a certificate already exists for the request.
    """
    if status not in ("valid", "expired"):
        raise ValueError(f"Invalid certificate status: {status!r}")

    parameters = {
        "request_id": request_id,
        "status": status,
        "storage_path": str(storage_path),
        "issued_at": issued_at,
        "expires_at": expires_at,
        "crt_content": crt_content,
        "issuer_crt_content": issuer_crt_content,
        "key_content": key_content,
        "json_content": Jsonb(json_content) if json_content is not None else None,
    }

    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(INSERT_CERTIFICATE_SQL, parameters)
            certificate = cursor.fetchone()
            cursor.execute(
                UPDATE_REQUEST_STATUS_SQL,
                {"status": "valid", "request_id": request_id},
            )

    if certificate is None:
        raise TransientCertificateProcessingError(
            f"Created certificate unreadable for request {request_id}"
        )

    return certificate


def _requested_domains(details: dict[str, Any]) -> list[str]:
    raw_domains = [details.get("domain"), *(details.get("sans") or [])]
    domains: list[str] = []
    for raw in raw_domains:
        if not isinstance(raw, str):
            raise PermanentCertificateError(
                f"Invalid domain in certificate request {details['request_id']}: {raw!r}"
            )
        name = _normalize_domain_name(raw)
        if not name:
            continue
        if any(char.isspace() or char in "/\\" or char == "\0" for char in name):
            raise PermanentCertificateError(
                f"Invalid domain in certificate request {details['request_id']}: {raw!r}"
            )
        if name not in domains:
            domains.append(name)
    if not domains:
        raise PermanentCertificateError(
            f"Certificate request {details['request_id']} has no domain"
        )
    return domains


def _parse_requested_at(value: Any) -> datetime | None:
    if not isinstance(value, str) or not value.strip():
        return None
    try:
        parsed = datetime.fromisoformat(value.strip().replace("Z", "+00:00"))
    except ValueError:
        return None
    return parsed if parsed.tzinfo is not None else parsed.replace(tzinfo=timezone.utc)


def process_certificate_request(
    payload: Any, *, renew: bool = False
) -> dict[str, Any]:
    """Process a certificate request and return its outcome.

    With ``renew=True`` (the renewal task) an existing certificate does
    not short-circuit: a fresh certificate is issued (``--renew-force``)
    and appended as a new row, the previous certificates being kept.
    A renewal that already produced a certificate at/after the
    message's ``requestedAt`` is an idempotent replay and returns that
    certificate without re-issuing. Renewal failures likewise leave the
    previous certificate (and a ``valid`` request status) untouched.

    Permanent failures (unknown request, unready account, TOS not
    accepted, missing provider parameter, lego attempts exhausted) set
    the request to ``error`` (when the row exists) and return
    ``{"status": "error", ...}`` without a certificate. A successful
    lego run whose certificate file cannot be found/read raises
    ``TransientCertificateProcessingError``; transient ``psycopg.Error``
    errors are propagated as-is — in both cases the Celery task retries
    and the request stays ``processing``.
    """
    request = validate_certificate_request(payload)
    request_id = request["requestId"]
    details = lookup_request(request_id)
    if details is None:
        raise PermanentCertificateError(
            f"Certificate request not found: {request_id}"
        )

    has_existing_certificate = details.get("existing_certificate_id") is not None

    def fail(reason: str) -> dict[str, Any]:
        # A failed renewal keeps the previous certificate valid: restore
        # the request to `valid` instead of marking it in error, and
        # stamp the reason on that previous certificate.
        if renew and has_existing_certificate:
            set_certificate_error(details["existing_certificate_id"], reason)
            set_request_status(request_id, "valid")
        else:
            set_request_status(request_id, "error")
        print(
            f"Certificate request {request_id} failed permanently: {reason}",
            file=sys.stderr,
            flush=True,
        )
        return {
            "status": "error",
            "request_id": request_id,
            "domain": details.get("domain"),
            "submitted_as_renewal": renew,
            "reason": reason,
        }

    def existing_result() -> dict[str, Any]:
        if details.get("request_status") != "valid":
            set_request_status(request_id, "valid")
        return {
            "status": "valid",
            "request_id": request_id,
            "domain": details.get("domain"),
            "certificate_status": details.get("existing_certificate_status"),
            "storage_path": details.get("existing_storage_path"),
            "issued_at": _iso_or_none(details.get("existing_issued_at")),
            "expires_at": _iso_or_none(details.get("existing_expires_at")),
        }

    if has_existing_certificate:
        if not renew:
            # Idempotency: a certificate row already exists (task
            # replayed after a lost acknowledgement) — nothing to redo.
            return existing_result()
        # Renewal replay guard: this message already produced the
        # latest certificate (created at/after its dispatch time).
        requested_at = _parse_requested_at(request.get("requestedAt"))
        existing_created_at = details.get("existing_created_at")
        if (
            requested_at is not None
            and existing_created_at is not None
            and existing_created_at >= requested_at
        ):
            print(
                f"Certificate request {request_id} already renewed for "
                f"this message, nothing to redo",
                flush=True,
            )
            return existing_result()

    if not renew and details.get("request_status") == "error":
        print(
            f"Certificate request {request_id} already in error, not retried",
            flush=True,
        )
        return {
            "status": "error",
            "request_id": request_id,
            "domain": details.get("domain"),
            "reason": "certificate request already in error",
        }

    if details.get("account_status") != "ready":
        return fail(
            f"ACME account {details.get('account_id')} is not ready "
            f"(status {details.get('account_status')!r})"
        )
    if not details.get("account_accept_tos"):
        return fail(
            f"TOS not accepted by ACME account {details.get('account_id')}: "
            "certificate creation impossible"
        )

    try:
        domains = _requested_domains(details)
        key_type = str(details.get("key_type") or "").upper()
        if key_type not in LEGO_KEY_TYPES:
            raise PermanentCertificateError(
                f"Unsupported key type {details.get('key_type')!r} "
                f"for certificate request {request_id}"
            )
        email = str(details.get("account_email") or "").strip()
        server_shortcode = str(details.get("server_shortcode") or "").strip()
        provider_code = str(details.get("provider_code") or "").strip()
        if not email or not server_shortcode or not provider_code:
            raise PermanentCertificateError(
                f"Account email, ACME server or DNS provider missing "
                f"for certificate request {request_id}"
            )
        provider_env = resolve_provider_environment(
            details["organization_provider_id"]
        )
    except PermanentCertificateError as exc:
        return fail(str(exc))

    set_request_status(request_id, "processing")

    obtained, obtain_failure = obtain_certificate(
        email=email,
        server_shortcode=server_shortcode,
        provider_code=provider_code,
        key_type=key_type,
        domains=domains,
        provider_env=provider_env,
        renew_force=renew,
    )
    if not obtained:
        return fail(
            f"lego run failed after {_lego_max_attempts()} attempts "
            f"for {domains[0]}: {obtain_failure}"
        )

    try:
        path, issued_at, expires_at = load_certificate(domains)
        contents = load_certificate_contents(path)
    except CertificateFileError as exc:
        raise TransientCertificateProcessingError(str(exc)) from exc

    certificate_status = (
        "expired" if expires_at <= datetime.now(timezone.utc) else "valid"
    )
    try:
        certificate = insert_certificate(
            request_id=request_id,
            status=certificate_status,
            storage_path=path,
            issued_at=issued_at,
            expires_at=expires_at,
            crt_content=contents["crt_content"],
            issuer_crt_content=contents["issuer_crt_content"],
            key_content=contents["key_content"],
            json_content=contents["json_content"],
        )
    except psycopg.errors.IntegrityError as exc:
        return fail(f"Certificate rejected by the database: {exc}")

    print(
        f"Certificate {'renewed' if renew else 'created'} for {domains[0]}:",
        flush=True,
    )
    for key, value in {
        "storage_path": str(path),
        "issued_at": issued_at.isoformat(),
        "expires_at": expires_at.isoformat(),
        "certificate_status": certificate["status"],
    }.items():
        print(f"    {key}: {value}", flush=True)

    return {
        "status": "valid",
        "request_id": request_id,
        "domain": domains[0],
        "provider_code": provider_code,
        "server_shortcode": server_shortcode,
        "issued_at": _iso_or_none(certificate.get("issued_at")) or issued_at.isoformat(),
        "expires_at": _iso_or_none(certificate.get("expires_at")) or expires_at.isoformat(),
        "storage_path": str(certificate.get("storage_path") or path),
        "certificate_status": certificate.get("status") or certificate_status,
    }


def _iso_or_none(value: Any) -> str | None:
    return value.isoformat() if value is not None else None
