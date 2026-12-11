import os
from celery import Celery
from kombu import Queue

app = Celery(
    "myworker",
    broker=os.environ["CELERY_BROKER_URL"]
)

app.conf.update(
    task_serializer="json",
    accept_content=["json"],
    result_serializer="json",
    task_queues=(
        Queue("acme_accounts"),
        Queue("acme_certificate_requests"),
    ),
    task_default_delivery_mode="persistent",
    worker_prefetch_multiplier=1,
    task_acks_late=True,
)

@app.task(name="tasks.acme_accounts")
def acme_accounts(data):
    print(f"Execution acme_accounts: {data}")
    # Traitement 1

@app.task(name="tasks.acme_certificate_requests")
def acme_certificate_requests(data):
    print(f"Execution acme_certificate_requests: {data}")
    # Traitement 2

