"""Single Celery worker: one task per type of processing.

Symfony producers publish raw messages (DTO JSON), not the Celery
protocol. The ``SymfonyBridgeStep`` consumer-step below therefore
subscribes to the business queues, validates each payload, converts it
into a Celery task (published to the internal ``celery`` queue) and
acknowledges the raw message only after that publication:

===========================  ======================================
RabbitMQ queue               Celery task
===========================  ======================================
``acme_accounts``            ``tasks.register_acme_account``
``acme_accounts_to_unregister``  ``tasks.unregister_acme_account``
``acme_accounts_to_rollover``  ``tasks.rollover_acme_account_key``
``acme_accounts_to_recover``  ``tasks.recover_acme_account``
``acme_accounts_to_import``  ``tasks.import_acme_account``
``acme_accounts_to_delete``  ``tasks.delete_acme_account_files``
``acme_certificate_requests``  ``tasks.acme_certificate_requests``
``acme_certificates_to_revoke``  ``tasks.revoke_certificate``
``acme_certificates_to_renew``  ``tasks.renew_certificate``
``acme_certificate_requests_to_delete``  ``tasks.delete_certificate_request``
===========================  ======================================

Launch: ``celery -A tasks worker`` (single container, see the ``celery``
service in ``compose.yaml``).

Automatic renewals: Celery Beat (the separate ``celery-beat`` service)
fires ``tasks.schedule_certificate_renewals`` every Monday at 03:00
UTC (see ``beat_schedule`` below). That scanner task queues the usual
``tasks.renew_certificate`` task for every ``valid`` request whose
latest certificate expires within ``CERT_RENEWAL_THRESHOLD_DAYS``
days (default 30) — see ``certificate_renewal_scan.py``.
"""

import os
import uuid
from contextlib import suppress
from datetime import datetime, timezone
from typing import Any, Callable

import psycopg
from celery import Celery
from celery.schedules import crontab
from kombu import Consumer, Exchange, Queue

try:  # Celery >= 5.4
    from celery.bootsteps import ConsumerStep
except ImportError:  # pragma: no cover - anciens Celery
    from celery.worker.consumer import ConsumerStep

from account_deletion import (
    AccountDeletionError,
    process_delete_request,
    validate_delete_request,
)
from account_import import (
    PermanentImportError,
    TransientImportError,
    discard_pending_copy as discard_import_pending_copy,
    process_import,
    validate_import,
)
from account_key_rollover import (
    PermanentRolloverError,
    TransientRolloverError,
    process_rollover,
    validate_rollover,
)
from account_recovery import (
    PermanentRecoveryError,
    TransientRecoveryError,
    process_recovery,
    validate_recovery,
)
from account_unregistration import (
    TransientUnregistrationError,
    process_unregistration,
    validate_unregistration,
)
from account_registration import (
    PermanentRegistrationError,
    TransientAccountProcessingError,
    _lego_retry_delay_seconds,
    discard_pending_copy,
    process_registration,
    validate_registration,
)
from certificate_creation import (
    PermanentCertificateError,
    TransientCertificateProcessingError,
    process_certificate_request,
    validate_certificate_request,
)
from certificate_renewal_scan import (
    claim_request_for_renewal,
    find_renewal_candidates,
    release_request_claim,
    renewal_threshold_days,
)
from certificate_request_deletion import (
    process_deletion,
    validate_deletion,
)
from certificate_revocation import (
    PermanentRevocationError,
    TransientRevocationError,
    process_revocation,
    validate_revocation,
)

app = Celery(
    "myworker",
    broker=os.environ["CELERY_BROKER_URL"]
)

app.conf.update(
    task_serializer="json",
    accept_content=["json"],
    result_serializer="json",
    # Only the internal queue of converted tasks is a classic Celery task
    # queue; the raw business queues are consumed by SymfonyBridgeStep below.
    task_queues=(Queue("celery"),),
    task_default_delivery_mode="persistent",
    worker_prefetch_multiplier=1,
    task_acks_late=True,
    task_reject_on_worker_lost=True,
    broker_connection_retry_on_startup=True,
    # Celery Beat (separate celery-beat service, single instance):
    # automatic-renewal scan every Monday at 03:00 UTC.
    timezone="UTC",
    beat_schedule={
        "schedule-certificate-renewals-weekly": {
            "task": "tasks.schedule_certificate_renewals",
            "schedule": crontab(hour=3, minute=0, day_of_week="mon"),
        },
    },
)


def _retry_countdown() -> int:
    return _lego_retry_delay_seconds()


@app.task(name="tasks.register_acme_account", bind=True)
def register_acme_account(
    self, registration: dict[str, Any], correlation_id: str | None = None
) -> dict[str, Any]:
    """Register an ACME account via lego, then insert it into the database.

    Returns the created account (status ``ready`` or ``error``). Permanent
    failures are returned as ``{"status": "rejected", ...}`` without
    retry; transient failures (account files not found after a successful
    lego run, database error) are retried after the configured delay.
    """
    try:
        result = process_registration(registration)
    except PermanentRegistrationError as exc:
        print(f"Registration impossible, giving up: {exc}", flush=True)
        discard_pending_copy(correlation_id)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientAccountProcessingError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )

    discard_pending_copy(correlation_id)
    return result


@app.task(name="tasks.rollover_acme_account_key", bind=True)
def rollover_acme_account_key(self, data: dict[str, Any]) -> dict[str, Any]:
    """Roll over an account private key via lego and store the new key.

    Permanent failures (unknown or non-ready account) are returned as
    ``{"status": "rejected", ...}`` without retry; transient failures
    (unreadable new key files, database error) are retried after the
    configured delay. Lego failures after all attempts are returned by
    the processing as an ``error`` result (status set to ``error``).
    """
    try:
        return process_rollover(data)
    except PermanentRolloverError as exc:
        print(f"Key rollover impossible, giving up: {exc}", flush=True)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientRolloverError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


@app.task(name="tasks.import_acme_account", bind=True)
def import_acme_account(
    self, data: dict[str, Any], correlation_id: str | None = None
) -> dict[str, Any]:
    """Import an account from a private key via lego accounts recover.

    Permanent failures (unknown catalogue, FK rejection) are returned
    as ``{"status": "rejected", ...}`` without retry; transient
    failures (account files missing after a successful recover,
    database error) are retried after the configured delay. Lego
    failures after all attempts insert the account with status
    ``error`` (registration-style). The visibility copy is discarded
    on every terminal outcome.
    """
    try:
        result = process_import(data)
    except PermanentImportError as exc:
        print(f"Account import impossible, giving up: {exc}", flush=True)
        discard_import_pending_copy(correlation_id)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientImportError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )
    discard_import_pending_copy(correlation_id)
    return result


@app.task(name="tasks.recover_acme_account", bind=True)
def recover_acme_account(self, data: dict[str, Any]) -> dict[str, Any]:
    """Recover an unregistered account from its stored private key.

    Restores the key file, runs `lego accounts recover`, then stores
    the refreshed account data (status back to ``ready``). Permanent
    failures are returned as ``{"status": "rejected", ...}``; transient
    failures are retried after the configured delay. Lego failures
    after all attempts restore the ``unregistered`` status.
    """
    try:
        return process_recovery(data)
    except PermanentRecoveryError as exc:
        print(f"Account recovery impossible, giving up: {exc}", flush=True)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientRecoveryError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


@app.task(name="tasks.delete_acme_account_files", bind=True)
def delete_acme_account_files(self, request: dict[str, Any]) -> dict[str, Any]:
    """Permanently delete an unregistered account's files, then its row.

    File deletion failures and database errors are retried after the
    configured delay; missing files are tolerated (idempotent).
    """
    try:
        deleted = process_delete_request(request)
    except (AccountDeletionError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )
    return {"email": request.get("email"), "deleted": deleted}


@app.task(name="tasks.unregister_acme_account", bind=True)
def unregister_acme_account(self, data: dict[str, Any]) -> dict[str, Any]:
    """Unregister an ACME account via lego, then delete its database row.

    On lego failure the processing itself sets the account status to
    ``error`` and returns an ``error`` result (row kept); transient
    database failures are retried after the configured delay.
    """
    try:
        return process_unregistration(data)
    except (TransientUnregistrationError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


@app.task(name="tasks.acme_certificate_requests", bind=True)
def acme_certificate_requests(self, data: dict[str, Any]) -> dict[str, Any]:
    """Create a certificate via lego for a persisted certificate request.

    Permanent failures are returned as ``{"status": "rejected", ...}``
    (unknown request — known requests are set to ``error`` by the
    processing itself) without retry; transient failures (certificate
    file missing after a successful lego run, database error) are
    retried after the configured delay.
    """
    try:
        return process_certificate_request(data)
    except PermanentCertificateError as exc:
        print(f"Certificate creation impossible, giving up: {exc}", flush=True)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientCertificateProcessingError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


@app.task(name="tasks.renew_certificate", bind=True)
def renew_certificate(self, data: dict[str, Any]) -> dict[str, Any]:
    """Renew the latest certificate of a request via lego run --renew-force.

    Same processing as certificate creation, except that an existing
    certificate does not short-circuit: a fresh certificate is appended
    as a new row, and a failure restores the request to ``valid`` (the
    previous certificate is kept). Permanent failures are returned as
    ``{"status": "rejected", ...}`` without retry; transient failures
    are retried after the configured delay.
    """
    try:
        return process_certificate_request(data, renew=True)
    except PermanentCertificateError as exc:
        print(f"Certificate renewal impossible, giving up: {exc}", flush=True)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientCertificateProcessingError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


@app.task(name="tasks.schedule_certificate_renewals", bind=True)
def schedule_certificate_renewals(self, data: Any = None) -> dict[str, Any]:
    """Queue automatic renewals for certificates expiring soon.

    Fired weekly by Celery Beat (Monday 03:00 UTC, see
    ``beat_schedule``). Selects the ``valid`` requests whose latest
    certificate expires within ``CERT_RENEWAL_THRESHOLD_DAYS`` days
    (default 30, see ``certificate_renewal_scan.py``), claims each one
    atomically (``valid`` -> ``processing``, like the PHP manual
    renewal endpoint) and queues the usual ``tasks.renew_certificate``
    task for it. A request that can no longer be claimed (manual
    renewal in progress) is skipped. If publishing a renewal fails,
    the claim is released and this scan is retried after the usual
    delay — already-claimed requests stay ``processing`` and are not
    queued twice.
    """
    try:
        candidates = find_renewal_candidates()
    except psycopg.Error as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )

    enqueued: list[int] = []
    skipped = 0
    for candidate in candidates:
        request_id = candidate["request_id"]
        try:
            claimed = claim_request_for_renewal(request_id)
        except psycopg.Error as exc:
            raise self.retry(
                exc=exc, countdown=_retry_countdown(), max_retries=None
            )
        if not claimed:
            skipped += 1
            continue
        try:
            renew_certificate.apply_async(
                args=(
                    {
                        "requestId": request_id,
                        "requestedAt": datetime.now(timezone.utc).isoformat(),
                    },
                ),
                ignore_result=True,
            )
        except Exception as exc:
            release_request_claim(request_id)
            print(
                f"Could not queue automatic renewal for request "
                f"{request_id}, claim released, scan retried: {exc}",
                flush=True,
            )
            raise self.retry(
                exc=exc, countdown=_retry_countdown(), max_retries=None
            )
        enqueued.append(request_id)
        print(
            f"Automatic renewal queued for request {request_id} "
            f"({candidate.get('domain')}, expires "
            f"{candidate.get('expires_at')})",
            flush=True,
        )

    print(
        f"Renewal scan done (threshold {renewal_threshold_days()} days): "
        f"{len(candidates)} candidate(s), {len(enqueued)} queued, "
        f"{skipped} skipped",
        flush=True,
    )
    return {
        "candidates": len(candidates),
        "enqueued": enqueued,
        "skipped": skipped,
    }


@app.task(name="tasks.delete_certificate_request", bind=True)
def delete_certificate_request(self, data: dict[str, Any]) -> dict[str, Any]:
    """Revoke the valid certificates of a request, then delete it.

    Lego failures are returned by the processing as an ``error`` result
    (nothing deleted, request status restored); transient failures
    (database error) are retried after the configured delay — already
    revoked certificates are skipped on the next run.
    """
    try:
        return process_deletion(data)
    except psycopg.Error as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


@app.task(name="tasks.revoke_certificate", bind=True)
def revoke_certificate(self, data: dict[str, Any]) -> dict[str, Any]:
    """Revoke a certificate via lego, then mark it revoked in the database.

    Permanent failures (unknown or non-valid certificate) are returned
    as ``{"status": "rejected", ...}`` without retry; transient
    failures (database error, restoring certificate files) are retried
    after the configured delay. Lego failures after all attempts are
    returned by the processing as an ``error`` result (status left
    ``valid`` in the database).
    """
    try:
        return process_revocation(data)
    except PermanentRevocationError as exc:
        print(f"Certificate revocation impossible, giving up: {exc}", flush=True)
        return {"status": "rejected", "reason": str(exc)}
    except (TransientRevocationError, psycopg.Error) as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )


class SymfonyBridgeStep(ConsumerStep):
    """Convert raw Symfony messages into Celery tasks."""

    def get_consumers(self, *args):
        channel = args[-1]
        return [
            Consumer(
                channel,
                queues=[Queue(
                    "acme_accounts",
                    Exchange("acme_accounts", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_registration_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_accounts_to_unregister",
                    Exchange("acme_accounts_to_unregister", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_unregistration_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_accounts_to_rollover",
                    Exchange("acme_accounts_to_rollover", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_rollover_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_accounts_to_recover",
                    Exchange("acme_accounts_to_recover", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_recovery_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_accounts_to_import",
                    Exchange("acme_accounts_to_import", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_import_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_accounts_to_delete",
                    Exchange("acme_accounts_to_delete", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_account_deletion_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_certificate_requests",
                    Exchange("acme_certificate_requests", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_certificate_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_certificates_to_revoke",
                    Exchange("acme_certificates_to_revoke", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_revocation_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_certificates_to_renew",
                    Exchange("acme_certificates_to_renew", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_renewal_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
            Consumer(
                channel,
                queues=[Queue(
                    "acme_certificate_requests_to_delete",
                    Exchange("acme_certificate_requests_to_delete", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_deletion_message,
                on_decode_error=self._on_decode_error,
                accept=["json"],
                prefetch_count=1,
            ),
        ]

    def _on_registration_message(self, message) -> None:
        self._forward(
            "tasks.register_acme_account", "acme_accounts",
            message, validate_registration,
        )

    def _on_unregistration_message(self, message) -> None:
        self._forward(
            "tasks.unregister_acme_account", "acme_accounts_to_unregister",
            message, validate_unregistration,
        )

    def _on_rollover_message(self, message) -> None:
        self._forward(
            "tasks.rollover_acme_account_key", "acme_accounts_to_rollover",
            message, validate_rollover,
        )

    def _on_recovery_message(self, message) -> None:
        self._forward(
            "tasks.recover_acme_account", "acme_accounts_to_recover",
            message, validate_recovery,
        )

    def _on_import_message(self, message) -> None:
        self._forward(
            "tasks.import_acme_account", "acme_accounts_to_import",
            message, validate_import,
        )

    def _on_account_deletion_message(self, message) -> None:
        self._forward(
            "tasks.delete_acme_account_files", "acme_accounts_to_delete",
            message, validate_delete_request,
        )

    def _on_certificate_message(self, message) -> None:
        self._forward(
            "tasks.acme_certificate_requests", "acme_certificate_requests",
            message, validate_certificate_request,
        )

    def _on_revocation_message(self, message) -> None:
        self._forward(
            "tasks.revoke_certificate", "acme_certificates_to_revoke",
            message, validate_revocation,
        )

    def _on_renewal_message(self, message) -> None:
        self._forward(
            "tasks.renew_certificate", "acme_certificates_to_renew",
            message, validate_certificate_request,
        )

    def _on_deletion_message(self, message) -> None:
        self._forward(
            "tasks.delete_certificate_request", "acme_certificate_requests_to_delete",
            message, validate_deletion,
        )

    @staticmethod
    def _on_decode_error(message, exc) -> None:
        print(
            f"Unreadable message (decode), rejected without requeue: {exc}",
            flush=True,
        )
        with suppress(Exception):
            message.reject(requeue=False)

    @staticmethod
    def _forward(
        task_name: str,
        queue_name: str,
        message,
        validate: Callable[[Any], dict[str, Any]],
    ) -> None:
        try:
            payload = message.decode()
        except Exception as exc:
            print(
                f"Unreadable {queue_name} message, rejected without requeue: {exc}",
                flush=True,
            )
            message.reject(requeue=False)
            return

        try:
            validated = validate(payload)
        except (UnicodeDecodeError, ValueError) as exc:
            print(
                f"Unreadable {queue_name} message, rejected without requeue: {exc}",
                flush=True,
            )
            message.reject(requeue=False)
            return
        except Exception as exc:  # unexpected validation error: retry later
            print(
                f"Validation of {queue_name} message failed, requeued: {exc}",
                flush=True,
            )
            message.reject(requeue=True)
            return

        # Registration and import requests get a visibility copy in a
        # pending queue (acme_accounts_pending / acme_accounts_import_pending):
        # the raw message is acknowledged right away and the Celery task
        # message becomes unacked while running (invisible to management
        # peeks), so this copy — removed by the task on completion — is
        # what the pending-accounts endpoint reads to keep the account
        # displayed as "(queue)"/"pending (import)". Import copies are
        # sanitized: the private key never enters the visibility queue.
        visibility_copy: tuple[str, str, dict[str, Any]] | None = None
        if task_name == "tasks.register_acme_account":
            visibility_copy = ("acme_accounts_pending", "registration", validated)
        elif task_name == "tasks.import_acme_account":
            visibility_copy = (
                "acme_accounts_import_pending",
                "import",
                {k: v for k, v in validated.items() if k != "privateKey"},
            )
        correlation_id = uuid.uuid4().hex if visibility_copy else None

        try:
            if correlation_id:
                app.tasks[task_name].apply_async(
                    args=(validated, correlation_id), ignore_result=True
                )
            else:
                app.tasks[task_name].apply_async(
                    args=(validated,), ignore_result=True
                )
        except Exception as exc:
            print(
                f"Could not publish task {task_name}, "
                f"{queue_name} message requeued: {exc}",
                flush=True,
            )
            message.reject(requeue=True)
            return

        if correlation_id and visibility_copy:
            copy_queue, copy_key, copy_payload = visibility_copy
            try:
                with app.producer_or_acquire() as producer:
                    # The visibility queue has no consumer/transport of
                    # its own: declare and bind it explicitly, otherwise
                    # the fanout copy is dropped (no bound queue).
                    bound_queue = Queue(
                        copy_queue,
                        Exchange(copy_queue, type="fanout"),
                        routing_key="",
                        durable=True,
                    ).bind(producer.channel)
                    bound_queue.declare()
                    producer.publish(
                        {
                            "correlation_id": correlation_id,
                            copy_key: copy_payload,
                        },
                        exchange=bound_queue.exchange,
                        routing_key="",
                        serializer="json",
                        delivery_mode=2,
                    )
            except Exception as exc:
                print(
                    f"Could not publish pending copy for {task_name} "
                    f"(visibility only): {exc}",
                    flush=True,
                )

        message.ack()
        print(
            f"{queue_name} message converted to task {task_name} "
            f"and acknowledged",
            flush=True,
        )


app.steps["consumer"].add(SymfonyBridgeStep)
