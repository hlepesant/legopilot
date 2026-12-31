# Celery / RabbitMQ Worker

<p align="center">🇫🇷 <a href="README.md">Version française</a> — a French version of this document exists.</p>

This directory contains the Python code for the **single Celery worker**
(`celery` service in `compose.yaml`, one container):

- `tasks.py`: Celery application, the tasks (one per type of processing)
  and the consumer-step that converts raw Symfony messages into tasks;
- `account_registration.py`: ACME account registration logic
  (catalog lookup, lego command, JSON/key read-back, insertion);
- `account_deletion.py`: permanent deletion of an unregistered account
  (`.lego/accounts` files, then the database row);
- `account_import.py`: import of an existing account from a supplied
  private key (key file restoration + `lego accounts recover`);
- `account_recovery.py`: restoration of the private key from the database +
  `lego accounts recover`;
- `account_unregistration.py`: lego ACME account unregistration
  (`lego accounts unregister`, row deleted on success);
- `account_key_rollover.py`: account private-key rollover
  (`lego accounts keyrollover`, new key stored in the database);
- `certificate_creation.py`: lego certificate creation for a persisted
  request (account/provider resolution, DNS parameter decryption,
  `lego run` command, certificate insertion);
- `certificate_revocation.py`: lego certificate revocation
  (`lego certificates revoke`, `revoked` status in the database);
- `certificate_renewal_scan.py`: weekly automatic-renewal scan
  (selection and atomic claim of requests whose latest certificate
  expires within the configured threshold);
- `certificate_request_deletion.py`: revocation of a request's valid
  certificates, then deletion of the request and its certificates;
- `requirements.txt`: Python dependencies (`celery`, `psycopg[binary]`,
  `PyNaCl` to decrypt secrets, `cryptography` to parse certificates);
- `Dockerfile`: `python:alpine` image for the `celery` service (pinned
  official lego binary 5.10.3 included), `lego_data` volume for `/app/.lego`.

## Queues and tasks

Symfony publishes raw messages (DTO JSON, not the Celery protocol).
The `SymfonyBridgeStep` consumer-step (in `tasks.py`) subscribes to the
business queues, validates each payload, converts it into a Celery task
published to the internal `celery` queue, then acknowledges the raw
message:

| RabbitMQ queue            | Celery task                        | Processing |
|---------------------------|-------------------------------------|------------|
| `acme_accounts`           | `tasks.register_acme_account`       | Lego registration + database insertion |
| `acme_accounts_to_unregister` | `tasks.unregister_acme_account` | Lego account unregistration, row deleted on success |
| `acme_accounts_to_recover` | `tasks.recover_acme_account` | key restoration + `lego accounts recover`, `ready` status |
| `acme_accounts_to_import` | `tasks.import_acme_account` | import of an existing account from its private key (`lego accounts recover`), row inserted as `ready`/`error` |
| `acme_accounts_to_delete` | `tasks.delete_acme_account_files` | permanent deletion (files, then the database row) |
| `acme_accounts_to_rollover` | `tasks.rollover_acme_account_key` | account private-key rollover + database storage |
| `acme_certificate_requests` | `tasks.acme_certificate_requests` | Lego certificate creation + database insertion |
| `acme_certificates_to_revoke` | `tasks.revoke_certificate`   | Lego certificate revocation, `revoked` status |
| `acme_certificates_to_renew` | `tasks.renew_certificate`    | Lego renewal (`--renew-force`), new certificate row |
| *(Celery Beat, Monday 03:00 UTC)* | `tasks.schedule_certificate_renewals` | Weekly scan: queues the renewals of certificates expiring within the threshold (see "Certificate renewal") |
| `acme_certificate_requests_to_delete` | `tasks.delete_certificate_request` | Revocation of the valid certificates, then deletion of the request |

An invalid raw message (unreadable JSON, invalid fields) is rejected
without requeueing; if publishing the task fails, the raw message is
requeued.

## Processing account creation requests

The ACME account creation form **writes nothing to the database**. On
submission, Symfony publishes an
`App\Message\AcmeAccountRegistrationRequested` message (see
`../src/Message/AcmeAccountRegistrationRequested.php`) to the
`acme_accounts` fanout exchange, routed to the durable queue of the same
name (Messenger transport `acme_accounts`, see
`../config/packages/messenger.yaml`). The `POST /api/acme_accounts`
answers `201` with a DTO whose `id` is `null` (see
`../src/Dto/AcmeAccountRegistrationResponse.php`): the id only exists
after insertion by the task.

The message body contains the form data, by numeric identifiers:

```json
{"organizationId": 1, "keyTypeId": 2, "serverId": 3, "email": "name@example.com", "acceptTos": true}
```

Until the account is inserted into the database, the pending request
remains visible in the frontend accounts list: the
`GET /api/pending_acme_accounts` endpoint inspects **without consuming**
(RabbitMQ Management API, `ack_requeue_true`) the `acme_accounts` queue
(not yet converted by the bridge) **and** the `acme_accounts_pending`
visibility queue — the bridge publishes a correlated copy of each request
there as soon as it converts it into a task, and the task removes its copy
when it finishes; this copy stays readable for the whole execution, while
the raw message (already acknowledged) and the task message (unacknowledged)
are invisible to peeks. The responses carry the `pending` status; the
frontend merges them with the accounts from the `acme_accounts` table
(marked "(queue)", not deletable).

The `tasks.register_acme_account` task (`account_registration.py`):

1. **Catalog resolution**: the numeric identifiers are resolved into
   labels (`key_type`, `server_shortcode`, `directory_api`) and the
   existence of the organization is checked, before any registration.
2. **ACME registration**: the following command is executed (without a
   shell), with the resolved values, and its output is shown in the logs:

   ```text
   lego accounts register --accept-tos --email <email> --key-type <key_type> --server <server_shortcode>
   ```

   `--accept-tos` is only passed if the form accepted the TOS;
   otherwise registration is impossible, the command is not executed
   and nothing is inserted. If EAB credentials (`eabKid`/`eabHmac`) are
   present in the message, `--eab --eab.kid … --eab.hmac …` is added
   (HMAC redacted in the logs) and the HMAC is stored **encrypted** in
   `acme_accounts.eab_hmac`. The binary (`LEGO_BINARY`, default `lego`) is
   limited by `LEGO_TIMEOUT_SECONDS` (default 120 s per attempt). On
   failure (non-zero exit code, timeout exceeded, missing binary), the
   command is retried up to `LEGO_MAX_ATTEMPTS` executions in total
   (default: 3), spaced by `LEGO_RETRY_DELAY_SECONDS` (default: 20 s).
3. **Account file read-back**: after the command, the account JSON
   (`load_account_json`) and its private key (`load_account_key`) are
   read under `<LEGO_PATH>/accounts/` (default `/app/.lego/accounts/`):
   JSON looked up first under `<server_shortcode>/<email>/account.json`,
   then under lego's real folder named after the CA server host
   (e.g. `acme-staging-v02.api.letsencrypt.org/<email>/account.json`);
   key read at the exact location
   `<directory_api>/<email>/<email>.key` (falling back to the
   host-based lookup if `directory_api` is absent).
4. **Database insertion** (`insert_account`): the row is inserted into
   `acme_accounts` with status `ready` if lego succeeded, or `error`
   if all attempts failed, with the read JSON in `account_json`
   and the key in `account_key` (when they exist), in a single
   `INSERT ... RETURNING` statement whose labels come from the three
   `INNER JOIN`s of the catalog tables. No `acme_accounts.id` is
   referenced.
5. **Task outcome**: success or exhaustion of the lego attempts (an
   `error` row inserted) → the task succeeds and the message is
   acknowledged. Permanent failures (refused TOS, catalog not found,
   FK rejection at insertion) → the task returns a `rejected` status
   without inserting anything. Account files not found/unreadable after a
   successful lego run, or transient database error → the task is retried
   after `LEGO_RETRY_DELAY_SECONDS` (without a maximum number of retries).

Warning: if the worker dies between the lego registration (or the
insertion) and the acknowledgement of the task, it will be retried —
registration and insertion can then create a second identical row
(no uniqueness constraint prevents it).

## ACME account unregistration

The PHP container cannot run lego: deleting an account from the accounts
page (`DELETE /api/acme_accounts/{id}`) therefore publishes a
`{"accountId": ...}` message to the `acme_accounts_to_unregister` queue
**without deleting the row** (409 if the account is used by a certificate
request). The `tasks.unregister_acme_account` task
(`account_unregistration.py`, lego binary >= 5.10) loads the account from
the database then executes:

```text
lego accounts unregister --account-id <email> --email <email>
    --server <directory_url or shortcode>
    --key-type <account key type> --path <LEGO_PATH>
```

answering `y` to the interactive confirmation prompt on stdin.
Lego deactivates the account at the CA and archives its files under
`<LEGO_PATH>/archives/accounts/`. The command is retried up to
`LEGO_MAX_ATTEMPTS` times (default 3, spaced by
`LEGO_RETRY_DELAY_SECONDS`):

- **success** (or account already deactivated as reported by the CA):
  the `acme_accounts` row is **deleted**;
- **failure**: the row is kept with status `error`, and unregistration
  can be retried from the accounts page.

An account already absent from the database is an immediate success
(idempotent).

## Recovery and permanent deletion of an unregistered account

On an `unregistered` account (a legacy row kept by an earlier behavior),
the only action offered in the list is **Delete**; recover remains
available through the API:

- **Recover** (`POST /api/acme_accounts/{id}/recover`,
  `acme_accounts_to_recover` queue, `tasks.recover_acme_account` task,
  `account_recovery.py` module): the private key stored in the database
  is restored to
  `<LEGO_PATH>/accounts/<directory_api>/<email>/<email>.key` (mode
  `0600`), then the worker runs `lego accounts recover`, answering `y`
  to the prompt:

  ```text
  lego accounts recover --account-id <email> --email <email>
      --server <directory_url or shortcode>
      --key-type <account key type>
      --private-key <path of the restored key> --path <LEGO_PATH>
  ```

  On success, the account data read back from disk is stored in the
  database and the status goes back to `ready` (PENDING during the
  operation on the API side). On failure after all attempts, the status
  is restored to `unregistered`. Warning: an account deactivated at the
  CA (via `unregister`) cannot be "reactivated" by recover at Let's
  Encrypt (`403 … is deactivated`) — recover serves accounts still
  active at the CA whose files were lost.

- **Delete** (`DELETE /api/acme_accounts/{id}` on an `unregistered`
  account, `acme_accounts_to_delete` queue,
  `tasks.delete_acme_account_files` task, `account_deletion.py`
  module): permanent deletion — the account files under
  `<LEGO_PATH>/accounts/<directory_api>/<email>/` are deleted
  (tolerance for missing files, idempotent deletion), then the
  `acme_accounts` row is deleted. The `409` refusal for an account used
  by a request applies to both actions.

## ACME account import

The **Import account** button on an organization's accounts page opens a
form (email, enabled server, enabled key type, pasted PEM private key).
Submission publishes
`{"organizationId": ..., "keyTypeId": ..., "serverId": ..., "email": ...,
"privateKey": ...}` to the `acme_accounts_to_import` queue without
persisting anything (registration pattern). The
`tasks.import_acme_account` task (`account_import.py`) writes the key to
`<LEGO_PATH>/accounts/<directory_api>/<email>/<email>.key` (mode `0600`),
runs `lego accounts recover` with this file (prompt confirmed on stdin,
same attempts as registration), reads back the account files saved by lego
and inserts the row (`ready`, or `error` if all attempts fail). The private
key is never logged.

`recover` **resolves** an existing account by its key (only-return-existing):
an unknown key at the CA fails (`accountDoesNotExist`) and produces an
`error` row — the import targets accounts already registered with the
chosen server.

## Certificate creation

Unlike accounts, the certificate request is **persisted in the database**
by Symfony (`acme_certificate_requests`, status `pending`) before the
`CertificateRequestCreated` message is published to the
`acme_certificate_requests` fanout exchange. The message is therefore
only a notification (`requestId`, domain, SANs, key type…): the
`tasks.acme_certificate_requests` task (`certificate_creation.py`)
re-reads the request from the database by `requestId`, joined with its
associated ACME account, its server and the DNS provider configured for
the organization.

The task:

1. **Idempotency / terminal states**: if a certificate already exists
   for the request, the task succeeds without rerunning lego (replay
   after a lost acknowledgement) and sets the request back to `valid`
   if needed; a request already in `error` is terminal and is not
   processed again.
2. **Permanent guards**: ACME account not `ready`, TOS not accepted,
   invalid key type or domain, missing email/server/provider →
   the request goes to `error`, no certificate is created.
3. **DNS parameters**: every parameter of the provider catalog is joined
   with the values configured for the organization (which also detects
   required parameters that were never configured). Plain values are
   taken as-is; secrets are decrypted from `encrypted_value` (libsodium
   secretbox format on the PHP side: 24-byte nonce + ciphertext, key =
   SHA-256 of `APP_ENCRYPTION_KEY` — PyNaCl decryption). An empty/missing
   required parameter is a permanent failure (`error`); empty optional
   ones are ignored. Values are only passed as environment variables of
   the lego subprocess, never on the command line nor in the logs.
4. **Creation**: the request goes to `processing`, then the following
   command is executed (with the resolved values, without a shell):

   ```text
   lego run --accept-tos --email <account email> --server <shortcode>
       --dns <provider code> --key-type <EC256|…> --path <LEGO_PATH>
       --force-cert-domains --dns.resolvers <resolvers>
       -d <domain> -d <san1> …
   ```

   `--dns.resolvers` defaults to `1.1.1.1:53,8.8.8.8:53`
   (`LEGO_DNS_RESOLVERS`): inside Docker, the embedded resolver
   (`127.0.0.11`) negative-caches the `_acme-challenge` `NXDOMAIN`
   observed while locating the zone, and DNS-01 propagation checks
   against that resolver always fail by timeout. `--force-cert-domains`
   guarantees that if a certificate already exists on disk for the same
   name with other domains, the new certificate covers exactly the
   requested domains (instead of a union), and that a replay of the task
   with the same domains succeeds without reissuing. As for account
   registration, the command is retried up to `LEGO_MAX_ATTEMPTS`
   executions (default 3), spaced by `LEGO_RETRY_DELAY_SECONDS`
   (default 20 s), each attempt being limited by
   `LEGO_RUN_TIMEOUT_SECONDS` (default 600 s, separate from the account
   timeout because DNS-01 propagation often takes several minutes).
5. **Read-back and insertion**: after a successful run, the certificate
   is looked up under `<LEGO_PATH>/certificates/` (first
   `<first sanitized domain>.crt` — `*` becomes `_` for wildcards — then
   the other `.crt` files, exact match on the SANs), its issue/expiry
   dates are extracted from the PEM (`cryptography` library), and the
   `acme_certificates` row (`storage_path` = path of the `.crt`) as well
   as the transition of the request to `valid` are written in a single
   transaction (`ON CONFLICT DO NOTHING` on replay). If the run
   succeeded but the file is not found/unreadable, the task is retried
   after `LEGO_RETRY_DELAY_SECONDS` (without a maximum) and the request
   stays `processing`.
6. **Definitive failure**: if all lego attempts fail, the request goes
   to `error` and no certificate is inserted; the task succeeds
   (message acknowledged).

## Certificate revocation

The **Revoke** button on a request's detail page calls
`POST /api/certificates/{id}/revoke`, which publishes
`{"certificateId": ...}` to the `acme_certificates_to_revoke` queue
(202 Accepted; 409 if the certificate is not `valid`). The
`tasks.revoke_certificate` task (`certificate_revocation.py`):

1. loads the certificate joined with its request, its ACME account
   (email, account key type) and its server — an already `revoked`
   certificate is an immediate success (idempotent), any status other
   than `valid` is rejected;
2. restores the `<name>.crt`/`<name>.key` files from the
   `crt_content`/`key_content` columns if lego archived them or they
   are missing (key written with mode `0600`);
3. executes, with the same attempts as creation (`LEGO_MAX_ATTEMPTS`,
   `LEGO_RETRY_DELAY_SECONDS`, `LEGO_TIMEOUT_SECONDS`):

   ```text
   lego certificates revoke --email <account email>
       --server <shortcode> --key-type <account key type>
       --path <LEGO_PATH> --cert.name <certificate name>
   ```

   An "already revoked" answer from the CA counts as success;
4. only after lego succeeds, moves the row to `revoked` (the stored
   contents are kept for history and downloads). If all attempts fail,
   the status stays `valid` and the task returns an `error` result.

## Certificate renewal

The **Renew** button on a request's detail page calls
`POST /api/certificate_requests/{id}/renew`: 409 if an operation is
already in progress (`processing`, status set by the endpoint) or if
the request has no certificate yet, otherwise publication of
`{"requestId": ..., "requestedAt": ...}` to the
`acme_certificates_to_renew` queue (202 Accepted). The
`tasks.renew_certificate` task reuses the creation processing in
renewal mode:

- `lego run … --renew-force --no-random-sleep` issues a new
  certificate even if the existing one is not due yet;
- the new certificate is **added** as a new row (the previous one and
  its stored contents are kept) and the request goes back to `valid`;
- a replay of the same message (certificate created after
  `requestedAt`) does not reissue;
- on failure, the previous certificate is kept as-is and the request
  is restored to `valid` (never `error` for a renewal).

**Automatic renewal**: the `celery-beat` service (single instance,
schedule persisted on the `celery_beat_data` volume) fires the
`tasks.schedule_certificate_renewals` task
(`certificate_renewal_scan.py`) every Monday at 03:00 UTC. It selects
the `valid` requests whose latest certificate (not revoked) expires
within `CERT_RENEWAL_THRESHOLD_DAYS` days (default 30; already-expired
certificates are included, a missed Monday is caught up by the next
one), with an account that is `ready` and has accepted the TOS, claims
them atomically (`valid` → `processing`, like the manual endpoint) then
publishes the same `tasks.renew_certificate` task as the **Renew**
button (batch bounded by `CERT_RENEWAL_BATCH_SIZE`, default 50,
soonest expiry first). On publishing failure, the claim is released
and the scan is retried.

## Certificate request deletion

Deleting a request that still has `valid` certificates
(DELETE `/api/certificate_requests/{id}`) deletes nothing immediately:
PHP marks the request `processing` and publishes
`{"requestId": ...}` to the `acme_certificate_requests_to_delete`
queue. The `tasks.delete_certificate_request` task
(`certificate_request_deletion.py`) first revokes each still-valid
certificate at the CA (same processing as the Revoke button, files
restored from the stored contents), then deletes the
`acme_certificates` rows and the request in a single transaction. If
a revocation fails, the deletion is abandoned (nothing is deleted,
the original status is restored) and can be relaunched. A request
with no valid certificate is deleted directly by PHP, as before.

## Account key rollover

The **Rollover key** button on the accounts page (after confirmation)
calls `POST /api/acme_accounts/{id}/rollover-key` (409 if the account
is not `ready`): PHP publishes `{"accountId": ...}` to the
`acme_accounts_to_rollover` queue and moves the account to `pending`.
The `tasks.rollover_acme_account_key` task
(`account_key_rollover.py`) restores the account files from the stored
contents if needed, answers `y` to the lego prompt and executes, with
the same attempts as registration:

```text
lego accounts keyrollover --account-id <email> --email <email>
    --server <directory_url or shortcode>
    --key-type <current account key type> --path <LEGO_PATH>
```

The new key type is therefore **the account's own type** (no UI
choice). On success, the new key read from disk is stored in
`account_key`/`account_json`, `updated_at` is set to the rollover
timestamp and the status goes back to `ready`; on failure after all
attempts, the status goes to `error` (like unregistration) and the
former key stored is kept.

## Environment variables

| Variable               | Default / Docker value                     | Role |
|------------------------|--------------------------------------------|------|
| `CELERY_BROKER_URL`    | `amqp://lego:lego@rabbitmq:5672//`          | Broker of the worker and the bridge |
| `DATABASE_URL`         | `postgresql://lego:lego@database:5432/lego`| Database of the registration and certificate tasks |
| `APP_ENCRYPTION_KEY`   | (interpolated from the project `.env`)     | Decryption of the DNS secrets of certificates (same value as PHP) |
| `LEGO_BINARY`          | `lego`                                     | Lego binary (installed in the image) |
| `LEGO_TIMEOUT_SECONDS` | `120`                                      | Maximum delay per lego attempt (accounts only) |
| `LEGO_RUN_TIMEOUT_SECONDS` | `600`                                  | Maximum delay per `lego run` attempt (certificates) |
| `LEGO_DNS_RESOLVERS`   | `1.1.1.1:53,8.8.8.8:53`                    | Public resolvers for DNS-01 propagation checks (empty = system resolvers) |
| `LEGO_MAX_ATTEMPTS`    | `3`                                        | Maximum number of lego executions |
| `LEGO_RETRY_DELAY_SECONDS` | `20`                                   | Spacing of lego attempts and task retries |
| `LEGO_PATH`            | `/app/.lego` (`lego_data` volume)          | Lego data (accounts, certificates, keys) |
| `CERT_RENEWAL_THRESHOLD_DAYS` | `30`                              | Automatic renewal if the latest certificate expires within this delay (days) |
| `CERT_RENEWAL_BATCH_SIZE` | `50`                                | Maximum number of renewals queued per weekly scan |

## Launch

A single container, from the project root:

```bash
docker compose up -d database rabbitmq
docker compose build celery celery-beat
docker compose up -d celery celery-beat
```

The worker subscribes to the internal `celery` queue (converted tasks)
and, via the consumer-step, to the business queues (`acme_accounts`,
`acme_accounts_to_unregister`, `acme_certificate_requests`, …). The
container logs (`docker compose logs -f celery`) show the conversion of
raw messages into tasks and their execution.

From the host (Docker services started, `lego` binary in the `PATH`):

```bash
pip install -r celery/requirements.txt
cd celery
CELERY_BROKER_URL=amqp://lego:lego@localhost:5672// \
DATABASE_URL=postgresql://lego:lego@localhost:5433/lego \
celery -A tasks worker --loglevel=INFO
```

Example output for a successful creation:

```
acme_accounts message converted to task tasks.register_acme_account and acknowledged
Executing (attempt 1/3): lego accounts register --accept-tos --email name@example.com --key-type EC384 --server letsencrypt-staging
<lego command output>
Read lego account file: /app/.lego/accounts/acme-staging-v02.api.letsencrypt.org/name@example.com/account.json
Read lego account key file: /app/.lego/accounts/acme-staging-v02.api.letsencrypt.org/name@example.com/name@example.com.key
Account created for name@example.com:
    email: name@example.com
    accepttos: True
    account_status: ready
    account_created_at: 2026-12-11 10:45:17+00:00
    organization_id: 1
    organization_name: Example
    key_type: EC384
    server_shortcode: letsencrypt-staging
    server_status: enable
```
