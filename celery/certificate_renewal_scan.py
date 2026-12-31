"""Weekly scan for certificates due for automatic renewal.

Celery Beat (the ``celery-beat`` service, see ``compose.yaml``) fires
``tasks.schedule_certificate_renewals`` every Monday at 03:00 UTC
(``beat_schedule`` in ``tasks.py``). This module only *selects* and
*claims* the requests due for renewal; the task in ``tasks.py`` then
publishes the usual renewal task (``tasks.renew_certificate``, i.e.
``lego run --renew-force`` appending a new certificate row), exactly
like a manual renewal from the UI.

A request is due when all of the following hold:

- the request itself is ``valid`` (a ``processing`` request is already
  being handled — possibly by a manual renewal — and an ``error``
  request is terminal for the automatic path too);
- its latest certificate (by ``created_at``, then ``id`` — the same
  ordering as ``LOAD_REQUEST_SQL`` in ``certificate_creation.py``)
  exists, is not ``revoked``, and expires within
  ``CERT_RENEWAL_THRESHOLD_DAYS`` days (default 30; already-expired
  certificates are included, so a missed week is caught up by the
  next scan);
- the ACME account is ``ready`` with its TOS accepted (the renewal
  task would refuse anything else).

Candidates are claimed with an atomic ``valid`` -> ``processing``
transition before being queued, mirroring what the PHP renewal
endpoint does for manual renewals: a racing manual renewal or a
second scan cannot enqueue the same request twice. If publishing
fails, the claim is released (back to ``valid``) so the retry of the
scan task — or the next weekly scan — can pick the request up again.

Environment variables:

- ``DATABASE_URL`` : ``postgresql://lego:lego@localhost:5433/lego``
  (inside the Docker network: ``postgresql://lego:lego@database:5432/lego``)
- ``CERT_RENEWAL_THRESHOLD_DAYS`` : ``30`` (renew when the latest
  certificate expires within this many days)
- ``CERT_RENEWAL_BATCH_SIZE`` : ``50`` (maximum candidates queued by
  one scan, most urgent expiry first)
"""

import os
from typing import Any

import psycopg
from psycopg.rows import dict_row

from account_registration import _env_int

DATABASE_URL = os.getenv(
    "DATABASE_URL", "postgresql://lego:lego@localhost:5433/lego"
)


def renewal_threshold_days() -> int:
    return _env_int("CERT_RENEWAL_THRESHOLD_DAYS", 30, 1)


def renewal_batch_size() -> int:
    return _env_int("CERT_RENEWAL_BATCH_SIZE", 50, 1)


FIND_RENEWAL_CANDIDATES_SQL = """
SELECT
    r.id        AS request_id,
    r.domain,
    latest.id   AS certificate_id,
    latest.expires_at
FROM acme_certificate_requests r
INNER JOIN acme_accounts a
    ON a.id = r.account_id
INNER JOIN LATERAL (
    SELECT c.id, c.status, c.expires_at
    FROM acme_certificates c
    WHERE c.certificate_request_id = r.id
    ORDER BY c.created_at DESC, c.id DESC
    LIMIT 1
) latest ON true
WHERE r.status = 'valid'
  AND a.status = 'ready'
  AND a.accepttos IS TRUE
  AND latest.status <> 'revoked'
  AND latest.expires_at <= now() + make_interval(days => %(threshold_days)s)
ORDER BY latest.expires_at ASC, r.id ASC
LIMIT %(batch_size)s
"""

CLAIM_REQUEST_SQL = """
UPDATE acme_certificate_requests
SET status = 'processing', updated_at = now()
WHERE id = %(request_id)s AND status = 'valid'
RETURNING id
"""

RELEASE_REQUEST_SQL = """
UPDATE acme_certificate_requests
SET status = 'valid', updated_at = now()
WHERE id = %(request_id)s AND status = 'processing'
RETURNING id
"""


def find_renewal_candidates() -> list[dict[str, Any]]:
    """Requests whose latest certificate expires within the threshold."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor(row_factory=dict_row) as cursor:
            cursor.execute(
                FIND_RENEWAL_CANDIDATES_SQL,
                {
                    "threshold_days": renewal_threshold_days(),
                    "batch_size": renewal_batch_size(),
                },
            )
            return cursor.fetchall()


def claim_request_for_renewal(request_id: int) -> bool:
    """Atomically move a request ``valid`` -> ``processing``.

    Returns False when the request is no longer ``valid`` (already
    claimed by a manual renewal or another scan), in which case the
    caller must not queue a renewal for it.
    """
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(CLAIM_REQUEST_SQL, {"request_id": request_id})
            return cursor.fetchone() is not None


def release_request_claim(request_id: int) -> None:
    """Undo a claim (``processing`` -> ``valid``) after a publish failure."""
    with psycopg.connect(DATABASE_URL) as connection:
        with connection.cursor() as cursor:
            cursor.execute(RELEASE_REQUEST_SQL, {"request_id": request_id})
