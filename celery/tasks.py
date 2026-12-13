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
``acme_accounts_to_delete``  ``tasks.delete_acme_account_files``
``acme_certificate_requests``  ``tasks.acme_certificate_requests``
===========================  ======================================

Launch: ``celery -A tasks worker`` (single container, see the ``celery``
service in ``compose.yaml``).
"""

import os
import uuid
from contextlib import suppress
from typing import Any, Callable

import psycopg
from celery import Celery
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
from account_registration import (
    PermanentRegistrationError,
    TransientAccountProcessingError,
    _lego_retry_delay_seconds,
    discard_pending_copy,
    process_registration,
    validate_registration,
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


@app.task(name="tasks.delete_acme_account_files", bind=True)
def delete_acme_account_files(self, request: dict[str, Any]) -> dict[str, Any]:
    """Delete the lego files of a deleted account.

    Returns the deleted paths; deletion failures are retried after the
    configured delay.
    """
    try:
        deleted = process_delete_request(request)
    except AccountDeletionError as exc:
        raise self.retry(
            exc=exc, countdown=_retry_countdown(), max_retries=None
        )
    return {"email": request.get("email"), "deleted": deleted}


@app.task(name="tasks.acme_certificate_requests")
def acme_certificate_requests(data):
    print(f"Executing acme_certificate_requests: {data}", flush=True)
    # Processing 2
    return {"status": "processed"}


def _validate_certificate_request(payload: Any) -> dict[str, Any]:
    if not isinstance(payload, dict):
        raise ValueError(f"Unreadable certificate request: {payload!r}")
    return payload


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
                    "acme_accounts_to_delete",
                    Exchange("acme_accounts_to_delete", type="fanout"),
                    routing_key="",
                    durable=True,
                )],
                on_message=self._on_deletion_message,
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
        ]

    def _on_registration_message(self, message) -> None:
        self._forward(
            "tasks.register_acme_account", "acme_accounts",
            message, validate_registration,
        )

    def _on_deletion_message(self, message) -> None:
        self._forward(
            "tasks.delete_acme_account_files", "acme_accounts_to_delete",
            message, validate_delete_request,
        )

    def _on_certificate_message(self, message) -> None:
        self._forward(
            "tasks.acme_certificate_requests", "acme_certificate_requests",
            message, _validate_certificate_request,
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

        # Registration requests get a visibility copy in the
        # acme_accounts_pending queue: the raw message is acknowledged
        # right away and the Celery task message becomes unacked while
        # running (invisible to management peeks), so this copy — removed
        # by the task on completion — is what the pending-accounts
        # endpoint reads to keep the account displayed as "(queue)".
        correlation_id = (
            uuid.uuid4().hex if task_name == "tasks.register_acme_account" else None
        )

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

        if correlation_id:
            try:
                with app.producer_or_acquire() as producer:
                    producer.publish(
                        {
                            "correlation_id": correlation_id,
                            "registration": validated,
                        },
                        exchange=Exchange(
                            "acme_accounts_pending", type="fanout"
                        ),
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
