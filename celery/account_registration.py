"""ACME account registration processing (Celery task).

The creation form persists nothing: Symfony publishes the form data to the
``acme_accounts`` queue (JSON ``{"organizationId": ..., "keyTypeId": ...,
"serverId": ..., "email": ..., "acceptTos": ...}``). The Celery worker
consumer-step (see ``tasks.py``) converts each raw message into the
``tasks.register_acme_account`` task; it resolves the catalogue labels
(key type, server shortcode and ``directory_api``), runs
``lego accounts register`` (without ``--email`` for EAB servers, whose
address is read back from the created account JSON), reads the account
JSON file and key file created by lego under ``/app/.lego/accounts/``,
and only then inserts the
corresponding row into ``acme_accounts`` (with that JSON in
``account_json`` and that key in ``account_key``). Lego registration is
attempted up to 3 times, 20 seconds apart; on success the row is inserted
with status ``ready``, if all attempts fail it is inserted with status
``error``.

Environment variables:

- ``DATABASE_URL`` : ``postgresql://lego:lego@localhost:5433/lego``
  (inside the Docker network: ``postgresql://lego:lego@database:5432/lego``)
- ``LEGO_BINARY`` : ``lego`` (path of the lego binary used for ACME
  registration)
- ``LEGO_TIMEOUT_SECONDS`` : ``120`` (maximum duration of the lego command)
- ``LEGO_MAX_ATTEMPTS`` : ``3`` (maximum number of command executions)
- ``LEGO_RETRY_DELAY_SECONDS`` : ``20`` (spacing between attempts)
- ``LEGO_PATH`` : ``/app/.lego`` (lego data; the account JSON is read from
  ``<LEGO_PATH>/accounts/...`` after registration)
"""

import hashlib
import json
import os
import subprocess
import sys
import time
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

import psycopg
from kombu import Connection as KombuConnection
from nacl.secret import SecretBox
from psycopg.rows import dict_row
from psycopg.types.json import Jsonb

PENDING_VISIBILITY_QUEUE = "acme_accounts_pending"

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)

class PermanentRegistrationError(RuntimeError):
    """Permanent failure (TOS not accepted, unknown catalogue): message dropped."""


class AccountJsonError(RuntimeError):
    """Lego account JSON file unreadable or invalid after registration."""


class AccountKeyError(RuntimeError):
    """Lego account key file unreadable or empty after registration."""


class TransientAccountProcessingError(RuntimeError):
    """Transient failure after lego registration (missing file...): retry the task."""


def _env_int(name: str, default: int, minimum: int) -> int:
    try:
        return max(minimum, int(os.getenv(name, str(default))))
    except ValueError:
        return default


def _lego_max_attempts() -> int:
    return _env_int("LEGO_MAX_ATTEMPTS", 3, 1)


def _lego_retry_delay_seconds() -> int:
    return _env_int("LEGO_RETRY_DELAY_SECONDS", 20, 0)


# Labels needed for the lego command, resolved from the numeric IDs in
# the message, before any registration and any insertion.
CATALOG_BY_IDS_SQL = """
SELECT
    (SELECT type FROM acme_key_types WHERE id = %(key_type_id)s) AS key_type,
    (SELECT shortcode FROM acme_servers WHERE id = %(server_id)s) AS server_shortcode,
    (SELECT directory_api FROM acme_servers WHERE id = %(server_id)s) AS directory_api,
    (SELECT directory_url FROM acme_servers WHERE id = %(server_id)s) AS directory_url,
    (SELECT eab FROM acme_servers WHERE id = %(server_id)s) AS server_eab,
    EXISTS (SELECT 1 FROM organizations WHERE id = %(organization_id)s) AS organization_exists
"""

# The message no longer carries an account identifier: the insertion and
# the read-back of the joined labels happen in a single statement, on the
# row just inserted (RETURNING CTE), without referencing its key.
INSERT_AND_RETURN_ACCOUNT_SQL = """
WITH inserted AS (
    INSERT INTO acme_accounts (organization_id, key_type_id, server_id, email, accepttos, status, account_json, account_key, eab_kid, eab_hmac, error)
    VALUES (%(organization_id)s, %(key_type_id)s, %(server_id)s, %(email)s, %(accepttos)s, %(status)s, %(account_json)s, %(account_key)s, %(eab_kid)s, %(eab_hmac)s, %(error)s)
    RETURNING organization_id, key_type_id, server_id, email, accepttos, status, created_at
)
SELECT
    inserted.email,
    inserted.accepttos,
    inserted.status        AS account_status,
    inserted.created_at    AS account_created_at,
    organizations.id       AS organization_id,
    organizations.name     AS organization_name,
    acme_key_types.type    AS key_type,
    acme_servers.shortcode AS server_shortcode,
    acme_servers.status    AS server_status
FROM inserted
INNER JOIN organizations
    ON inserted.organization_id = organizations.id
INNER JOIN acme_key_types
    ON inserted.key_type_id = acme_key_types.id
INNER JOIN acme_servers
    ON inserted.server_id = acme_servers.id
"""


def validate_registration(payload: Any) -> dict[str, Any]:
    """Validate registration data (already-decoded or raw payload).

    The format published by Symfony is a direct JSON object
    ``{"organizationId": 1, "keyTypeId": 2, "serverId": 3,
    "email": "...", "acceptTos": true}``; an envelope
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
        raise ValueError(f"Unreadable registration message: {payload!r}")

    registration: dict[str, Any] = {}
    for field in ("organizationId", "keyTypeId", "serverId"):
        value = payload.get(field)
        # bool est une sous-classe de int : le rejeter explicitement.
        if isinstance(value, bool) or not isinstance(value, int) or value <= 0:
            raise ValueError(f"{field}: positive integer not found in {payload!r}")
        registration[field] = value

    # The email may be empty: for EAB servers the registration runs
    # without one and the address is recovered from the created
    # account.json (see process_registration). Non-EAB servers are
    # checked against the catalogue below.
    email = payload.get("email")
    if email is None:
        email = ""
    if not isinstance(email, str):
        raise ValueError(f"Invalid email in message: {payload!r}")
    registration["email"] = email.strip()

    accept_tos = payload.get("acceptTos")
    if not isinstance(accept_tos, bool):
        raise ValueError(f"acceptTos: boolean not found in {payload!r}")
    registration["acceptTos"] = accept_tos

    # Optional EAB credentials: both or neither.
    eab_kid = payload.get("eabKid")
    eab_hmac = payload.get("eabHmac")
    if eab_kid is not None and (not isinstance(eab_kid, str) or not eab_kid.strip()):
        raise ValueError(f"Invalid eabKid in message: {payload!r}")
    if eab_hmac is not None and (not isinstance(eab_hmac, str) or not eab_hmac.strip()):
        raise ValueError(f"Invalid eabHmac in message: {payload!r}")
    if (eab_kid is None) != (eab_hmac is None):
        raise ValueError(f"EAB credentials must both be present: {payload!r}")
    if eab_kid is not None:
        registration["eabKid"] = eab_kid.strip()
        registration["eabHmac"] = eab_hmac.strip()

    return registration


def extract_registration(body: bytes) -> dict[str, Any]:
    """Validate the registration data contained in a raw body."""
    return validate_registration(body)


def lookup_catalog(registration: dict[str, Any]) -> dict[str, Any]:
    """Resolve ``key_type`` and ``server_shortcode`` from the message IDs.

    Raises ``PermanentRegistrationError`` if the organization, key type or
    server disappeared between the POST and consumption.
    """
    parameters = {
        "organization_id": registration["organizationId"],
        "key_type_id": registration["keyTypeId"],
        "server_id": registration["serverId"],
    }

    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(CATALOG_BY_IDS_SQL, parameters)
            catalog = cursor.fetchone()

    if (
        catalog is None
        or not catalog["organization_exists"]
        or not catalog["key_type"]
        or not catalog["server_shortcode"]
    ):
        raise PermanentRegistrationError(
            f"Organization, key type or server not found: {registration}"
        )

    return catalog


def encrypt_eab_hmac(plaintext: str) -> bytes:
    """Encrypt an EAB HMAC key for storage (libsodium secretbox).

    Same format as the PHP ``SecretValueEncryptor``: key is SHA-256 of
    ``APP_ENCRYPTION_KEY``, stored value is nonce (24 bytes, generated
    by PyNaCl's ``encrypt``) followed by MAC + ciphertext.
    """
    material = os.getenv("APP_ENCRYPTION_KEY", "")
    if not material.strip():
        raise PermanentRegistrationError(
            "APP_ENCRYPTION_KEY is not configured: cannot store the EAB HMAC key"
        )
    key = hashlib.sha256(material.encode("utf-8")).digest()
    return SecretBox(key).encrypt(plaintext.encode("utf-8"))


def register_account(
    *,
    email: str,
    key_type: str,
    server_shortcode: str,
    accept_tos: bool,
    eab_kid: str | None = None,
    eab_hmac: str | None = None,
) -> tuple[bool, str | None]:
    """Run ``lego accounts register`` for the account to create.

    Called before the database insertion. ``--accept-tos`` is only passed
    if the form accepted the TOS; otherwise
    ``PermanentRegistrationError`` is raised before any execution. The
    command is attempted up to ``LEGO_MAX_ATTEMPTS`` times (default 3),
    spaced by ``LEGO_RETRY_DELAY_SECONDS`` (default 20 s).

    Returns ``(True, None)`` as soon as an attempt succeeds, or
    ``(False, <last failure message>)`` if all attempts failed (the
    caller then inserts the row with status ``error`` and that
    message in its ``error`` column).
    """
    label = email or server_shortcode
    if not accept_tos:
        raise PermanentRegistrationError(
            f"TOS not accepted for {label}: registration impossible"
        )

    lego_binary = os.getenv("LEGO_BINARY", "lego")
    timeout = _env_int("LEGO_TIMEOUT_SECONDS", 120, 1)
    max_attempts = _lego_max_attempts()
    retry_delay = _lego_retry_delay_seconds()

    command = [
        lego_binary,
        "accounts",
        "register",
        "--accept-tos",
        "--key-type", key_type,
        "--server", server_shortcode,
    ]
    # No --email for EAB registrations (empty email): some CAs (e.g.
    # Actalis) identify the account from the EAB credentials alone and
    # reject an explicit email. The address is read back afterwards
    # from the created account.json.
    if email:
        command += ["--email", email]
    if eab_kid is not None and eab_hmac is not None:
        command += ["--eab", "--eab.kid", eab_kid, "--eab.hmac", eab_hmac]

    # The command is logged for diagnosis: redact the EAB HMAC value.
    display_command = list(command)
    if "--eab.hmac" in display_command:
        display_command[display_command.index("--eab.hmac") + 1] = "***"

    last_failure: str | None = None
    for attempt in range(1, max_attempts + 1):
        print(
            f"Executing (attempt {attempt}/{max_attempts}): {' '.join(display_command)}",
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
            f"Lego registration failed (attempt {attempt}/{max_attempts}) "
            f"for {label}: {failure}",
            file=sys.stderr,
            flush=True,
        )
        last_failure = failure
        if attempt < max_attempts and retry_delay > 0:
            print(f"Retrying in {retry_delay}s...", flush=True)
            time.sleep(retry_delay)

    return False, last_failure


def load_account_json(email: str, server_shortcode: str) -> dict[str, Any] | None:
    """Read the JSON of the account created by lego, or ``None`` if absent.

    Locations checked, in order, under ``<LEGO_PATH>/accounts/``
    (default ``/app/.lego/accounts/``):

    - ``<server_shortcode>/<email>/account.json``;
    - ``<server_shortcode>/<email>.json``;
    - ``<CA server host>/<email>/account.json`` (real lego layout: the
      folder is named after the host of the server URL, e.g.
      ``acme-staging-v02.api.letsencrypt.org``);
    - ``<CA server host>/<email>.json``.

    Raises ``AccountJsonError`` if a candidate file exists but is
    unreadable, invalid, or not a JSON object.
    """
    accounts_root = Path(os.getenv("LEGO_PATH", "/app/.lego")) / "accounts"
    escaped_email = _glob_escape(email)
    candidates = [
        accounts_root / server_shortcode / email / "account.json",
        accounts_root / server_shortcode / f"{email}.json",
        *sorted(accounts_root.glob(f"*/{escaped_email}/account.json")),
        *sorted(accounts_root.glob(f"*/{escaped_email}.json")),
    ]

    path = next(
        (candidate for candidate in dict.fromkeys(candidates) if candidate.is_file()),
        None,
    )
    if path is None:
        return None

    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise AccountJsonError(f"Unreadable account JSON ({path}): {exc}") from exc

    if not isinstance(data, dict):
        raise AccountJsonError(f"Invalid account JSON, object expected ({path})")

    print(f"Read lego account file: {path}", flush=True)
    return data


def load_account_key(email: str, directory_api: str | None) -> str | None:
    """Read the private key of the account created by lego, or ``None`` if absent.

    Exact expected location, under ``<LEGO_PATH>/accounts/``
    (default ``/app/.lego/accounts/``):
    ``<directory_api>/<email>/<email>.key`` — ``directory_api`` is the host
    part of the Directory URL, stored in ``acme_servers``.
    Otherwise (server without ``directory_api``), the file is looked up
    under any server folder: ``<host>/<email>/<email>.key``.

    The content is returned without surrounding whitespace. Raises
    ``AccountKeyError`` if a candidate file exists but is unreadable,
    not UTF-8, or empty.
    """
    accounts_root = Path(os.getenv("LEGO_PATH", "/app/.lego")) / "accounts"
    candidates = []
    if directory_api:
        candidates.append(accounts_root / directory_api / email / f"{email}.key")
    candidates += sorted(
        accounts_root.glob(f"*/{_glob_escape(email)}/{_glob_escape(email)}.key")
    )

    path = next(
        (candidate for candidate in dict.fromkeys(candidates) if candidate.is_file()),
        None,
    )
    if path is None:
        return None

    try:
        content = path.read_text(encoding="utf-8").strip()
    except (OSError, UnicodeDecodeError) as exc:
        raise AccountKeyError(f"Unreadable account key ({path}): {exc}") from exc

    if not content:
        raise AccountKeyError(f"Empty account key ({path})")

    print(f"Read lego account key file: {path}", flush=True)
    return content


def _glob_escape(value: str) -> str:
    return "".join(f"[{char}]" if char in "*?[]" else char for char in value)


def _account_json_candidates(catalog: dict[str, Any]) -> list[Path]:
    """Existing ``account.json`` files under the server folder(s), newest first."""
    accounts_root = Path(os.getenv("LEGO_PATH", "/app/.lego")) / "accounts"
    host = catalog.get("directory_api") or ""
    if not host and catalog.get("directory_url"):
        host = urlparse(catalog["directory_url"]).hostname or ""
    roots = []
    if host:
        roots.append(accounts_root / host)
    if catalog.get("server_shortcode"):
        roots.append(accounts_root / catalog["server_shortcode"])

    paths: list[Path] = []
    for root in dict.fromkeys(roots):
        if root.is_dir():
            paths.extend(root.glob("*/account.json"))

    return sorted(set(paths), key=_modified_at, reverse=True)


def _modified_at(path: Path) -> float:
    try:
        return path.stat().st_mtime
    except OSError:
        return 0.0


def _recover_email(
    catalog: dict[str, Any],
    known_paths: dict[Path, float],
    allow_fallback: bool,
) -> str | None:
    """Email of the account just created by lego, read from its JSON file.

    EAB registrations run without ``--email``, so the account folder is
    unknown beforehand: look at the ``account.json`` files created or
    modified since ``known_paths`` ({path: mtime} taken before registering)
    and return their ``email`` (or ``id``) field. Only on success
    (``allow_fallback``) may the most recently modified pre-existing file
    be used; on failure, attributing an older account's address to this
    attempt would insert an error row for the wrong account.
    """
    candidates = [
        path
        for path in _account_json_candidates(catalog)
        if known_paths.get(path) != _modified_at(path)
    ]
    if not candidates and allow_fallback:
        candidates = _account_json_candidates(catalog)
    for path in candidates:
        try:
            data = json.loads(path.read_text(encoding="utf-8"))
        except (OSError, UnicodeDecodeError, json.JSONDecodeError):
            continue
        if not isinstance(data, dict):
            continue
        email = str(data.get("email") or data.get("id") or "").strip()
        if email:
            print(f"Recovered account email from {path}: {email}", flush=True)
            return email
    return None


def insert_account(
    registration: dict[str, Any],
    status: str,
    account_json: dict[str, Any] | None = None,
    account_key: str | None = None,
    eab_kid: str | None = None,
    eab_hmac_encrypted: bytes | None = None,
    error: str | None = None,
) -> dict[str, Any]:
    """Insert the ``acme_accounts`` row and return the created account, joined.

    ``status`` is ``ready`` if lego registration succeeded, ``error`` if it
    failed after all attempts. ``account_json`` receives the content of the
    JSON file of the account created by lego (or ``NULL``) and
    ``account_key`` that of its key file (or ``NULL``). A single SQL
    statement (``INSERT ... RETURNING`` joined to the catalogue tables):
    no account identifier is supplied by the message, read back from the
    database, or used to find the row.
    """
    if status not in ("ready", "error"):
        raise ValueError(f"Invalid insertion status: {status!r}")

    parameters = {
        "organization_id": registration["organizationId"],
        "key_type_id": registration["keyTypeId"],
        "server_id": registration["serverId"],
        "email": registration["email"],
        "accepttos": registration["acceptTos"],
        "status": status,
        "account_json": Jsonb(account_json) if account_json is not None else None,
        "account_key": account_key,
        "eab_kid": eab_kid,
        "eab_hmac": psycopg.Binary(eab_hmac_encrypted) if eab_hmac_encrypted is not None else None,
        "error": error[:2000] if error else None,
    }

    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(INSERT_AND_RETURN_ACCOUNT_SQL, parameters)
            account = cursor.fetchone()

    # The FKs validated at insertion guarantee the joined rows.
    if account is None:
        raise RuntimeError(f"Created account unreadable for {registration['email']}")

    return account


def display_account(account: dict[str, Any]) -> None:
    for key, value in account.items():
        print(f"    {key}: {value}", flush=True)


def discard_pending_copy(
    correlation_id: str | None,
    queue: str = PENDING_VISIBILITY_QUEUE,
) -> None:
    """Remove this request's visibility copy from a pending queue.

    The bridge publishes a copy of each raw registration message to
    ``acme_accounts_pending`` so the pending-accounts endpoint can keep
    displaying the account while the task runs (the raw message is
    acknowledged at conversion time and the task message is unacked —
    hence invisible to management peeks — while executing). On terminal
    completion the task calls this to delete its copy, leaving the others
    untouched (requeued). Best effort: failures only leave an orphan copy
    visible in the pending list, they never fail the task. The ``queue``
    parameter also serves the import visibility queue
    (``acme_accounts_import_pending``, see ``account_import.py``).
    """
    if not correlation_id:
        return

    broker_url = os.getenv("CELERY_BROKER_URL") or os.getenv("RABBITMQ_URL")
    try:
        with KombuConnection(broker_url) as connection:
            channel = connection.channel()
            declared = channel.queue_declare(
                queue=queue, passive=True
            )
            to_requeue: list[int] = []
            for _ in range(declared.message_count):
                message = channel.basic_get(
                    queue=queue, no_ack=False
                )
                if message is None:
                    break
                try:
                    wrapper = json.loads(message.body)
                except (TypeError, ValueError):
                    wrapper = None
                if (
                    isinstance(wrapper, dict)
                    and wrapper.get("correlation_id") == correlation_id
                ):
                    channel.basic_ack(message.delivery_tag)
                else:
                    to_requeue.append(message.delivery_tag)
            for delivery_tag in to_requeue:
                channel.basic_nack(delivery_tag, requeue=True)
    except Exception as exc:
        print(
            f"Could not discard pending copy {correlation_id} "
            f"(visibility only): {exc}",
            file=sys.stderr,
            flush=True,
        )


def process_registration(payload: Any) -> dict[str, Any]:
    """Process a registration request and return the created account.

    Sequence: validation, catalogue resolution, ``lego accounts register``
    (with its internal retries), reading the account JSON and key files,
    database insertion (``ready`` or ``error``).

    Raises ``PermanentRegistrationError`` for permanent failures (TOS,
    disappeared catalogue, FK rejection on insertion) and
    ``TransientAccountProcessingError`` when registration succeeded but
    the account files are missing/unreadable — in both cases nothing is
    inserted (except the planned ``error`` status after lego attempts are
    exhausted). Transient ``psycopg.Error`` errors are propagated as-is.
    """
    registration = validate_registration(payload)

    eab_kid = registration.get("eabKid")
    eab_hmac = registration.get("eabHmac")
    if eab_hmac is not None and not os.getenv("APP_ENCRYPTION_KEY", "").strip():
        raise PermanentRegistrationError(
            "APP_ENCRYPTION_KEY is not configured: cannot store the EAB HMAC key"
        )

    catalog = lookup_catalog(registration)
    requires_eab = bool(catalog.get("server_eab"))
    if requires_eab:
        # Register without --email (EAB credentials identify the
        # account) and read the address back from the account.json
        # created by lego, below.
        registration["email"] = ""
    elif not registration["email"]:
        raise PermanentRegistrationError(
            "email is required for a server that does not require EAB: "
            f"{registration}"
        )

    # Snapshot before registering so the EAB recovery below can tell the
    # newly created account.json from pre-existing accounts.
    known_account_jsons = (
        {path: _modified_at(path) for path in _account_json_candidates(catalog)}
        if requires_eab
        else {}
    )

    registered, registration_failure = register_account(
        email=registration["email"],
        key_type=catalog["key_type"],
        server_shortcode=catalog["server_shortcode"],
        accept_tos=registration["acceptTos"],
        eab_kid=eab_kid,
        eab_hmac=eab_hmac,
    )

    if requires_eab:
        recovered_email = _recover_email(
            catalog, known_account_jsons, allow_fallback=registered
        )
        if recovered_email:
            registration["email"] = recovered_email
        elif registered:
            raise TransientAccountProcessingError(
                "Lego registration succeeded but no account JSON/email "
                f"found for EAB server {catalog['server_shortcode']}"
            )
        else:
            # No email to key the error row on (email is NOT NULL).
            raise PermanentRegistrationError(
                "Lego registration failed after "
                f"{_lego_max_attempts()} attempts for EAB server "
                f"{catalog['server_shortcode']}: {registration_failure}"
            )

    try:
        account_json = load_account_json(
            registration["email"], catalog["server_shortcode"]
        )
        account_key = load_account_key(
            registration["email"], catalog.get("directory_api")
        )
    except (AccountJsonError, AccountKeyError) as exc:
        raise TransientAccountProcessingError(str(exc)) from exc

    if registered and (account_json is None or account_key is None):
        raise TransientAccountProcessingError(
            "Lego registration succeeded but account JSON file and/or key "
            f"not found for {registration['email']}"
        )

    try:
        account = insert_account(
            registration,
            status="ready" if registered else "error",
            account_json=account_json,
            account_key=account_key,
            eab_kid=eab_kid,
            eab_hmac_encrypted=(
                encrypt_eab_hmac(eab_hmac) if eab_hmac is not None else None
            ),
            error=None if registered else registration_failure,
        )
    except psycopg.errors.IntegrityError as exc:
        raise PermanentRegistrationError(
            f"Registration rejected by the database: {exc}"
        ) from exc

    if registered:
        print(f"Account created for {registration['email']}:", flush=True)
    else:
        print(
            f"Lego registration impossible after {_lego_max_attempts()} attempts, "
            f"account inserted in error for {registration['email']}:",
            flush=True,
        )
    display_account(account)

    created_at = account.get("account_created_at")
    return {
        "email": account["email"],
        "status": account["account_status"],
        "organization_id": account["organization_id"],
        "organization_name": account["organization_name"],
        "key_type": account["key_type"],
        "server_shortcode": account["server_shortcode"],
        "server_status": account["server_status"],
        "account_created_at": created_at.isoformat() if created_at is not None else None,
    }
