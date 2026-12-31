FROM python:alpine3.25

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

WORKDIR /app

# Official lego binary, pinned: the Alpine package (5.5.x) does not support
# the MLDSA key types present in the acme_key_types catalogue.
# 5.10.3+ is required for `lego accounts unregister` (account deactivation).

# wget -O /tmp/lego.tar.gz \
#   "https://github.com/go-acme/lego/releases/download/v${LEGO_VERSION}/lego_v${LEGO_VERSION}_linux_${lego_arch}.tar.gz"; \

ARG LEGO_VERSION=5.10.3
ARG TARGETARCH
RUN apk update && \
    apk add curl
RUN set -eu; \
    case "${TARGETARCH:-$(uname -m)}" in \
      amd64|x86_64) lego_arch=amd64 ;; \
      arm64|aarch64) lego_arch=arm64 ;; \
      arm) lego_arch=armv7 ;; \
      *) echo "unsupported architecture: ${TARGETARCH:-$(uname -m)}" >&2; exit 1 ;; \
    esac; \
    curl -s -L -o /tmp/lego.tar.gz \
      "https://github.com/go-acme/lego/releases/download/v${LEGO_VERSION}/lego_v${LEGO_VERSION}_linux_${lego_arch}.tar.gz"; \
    # wget -O /tmp/lego.tar.gz \
    #   "https://github.com/go-acme/lego/releases/download/v${LEGO_VERSION}/lego_v${LEGO_VERSION}_linux_${lego_arch}.tar.gz"; \
    tar -xzf /tmp/lego.tar.gz -C /usr/local/bin lego; \
    rm -f /tmp/lego.tar.gz; \
    lego --version

RUN addgroup -S celery && \
    adduser -S -G celery -h /app celery

# Storage of the lego account data (keys): persisted via the lego_data
# volume in compose.yaml; pre-create it with the right owner so the
# named volume inherits celery ownership on first mount.
RUN mkdir -p /app/.lego /app/beat-data && chown celery:celery /app/.lego /app/beat-data

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY --chown=celery:celery . .

USER celery

ENV CELERY_APP=tasks:app \
    CELERY_LOG_LEVEL=INFO \
    CELERY_CONCURRENCY=2

# No --queues flag: the worker subscribes the internal celery queue
# (task_queues in tasks.py) plus, via SymfonyBridgeStep, the business
# queues acme_accounts, acme_accounts_to_unregister and acme_certificate_requests.
CMD ["sh", "-c", "exec celery -A ${CELERY_APP} worker --loglevel=${CELERY_LOG_LEVEL} --concurrency=${CELERY_CONCURRENCY} --prefetch-multiplier=1"]

