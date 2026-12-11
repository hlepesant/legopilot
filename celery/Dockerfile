FROM python:alpine3.25

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

WORKDIR /app

RUN addgroup -S celery && \
    adduser -S -G celery -h /app celery

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY --chown=celery:celery . .

USER celery

ENV CELERY_APP=tasks:app \
    CELERY_LOG_LEVEL=INFO \
    CELERY_CONCURRENCY=2 \
    CELERY_QUEUE=task_queue_1

CMD ["sh", "-c", "exec celery -A ${CELERY_APP} worker --loglevel=${CELERY_LOG_LEVEL} --concurrency=${CELERY_CONCURRENCY} --prefetch-multiplier=1 --queues=${CELERY_QUEUE}"]

