<p align="center">
  <img src="logos/LetsgoPilot.png" alt="Let'sgo Pilot logo" width="200">
</p>

<h1 align="center">Let'sgo Pilot</h1>

<p align="center">🇫🇷 <a href="README.md">Version française</a> — a French version of this document exists.</p>

ACME certificate management application (Let's Encrypt type) based on
[lego](https://go-acme.github.io/lego/) using **DNS-01**:

- creation and administration of **organizations** and **users**;
- per-organization configuration of a **DNS provider** (lego catalog:
  252 providers) and its authentication parameters (secrets encrypted);
- management of **ACME accounts** per organization: registration with a
  certificate authority, key rollover, unregistration;
- **certificate requests** (domains + SANs) processed in the background by
  a worker running `lego run`, with renewal and revocation;
- **organization API keys** allowing an external system to download a
  certificate and its key with a simple authenticated cURL request.

The web interface adapts access to the signed-in user's role: an
**administrator** sees every organization and the Administration page
(reference data: ACME servers, key types, provider catalog); a **manager**
lands on their organization's page (tiles: Accounts, Users, Providers,
Certificates, Tokens) with no access to Administration; a **member** only
accesses their organization's certificates.

## Architecture

| Component | Role | Access |
|---|---|---|
| **Frontend** (`frontend/`) | Vue 3 + Vite + Vue Router SPA (AdminLTE style, persisted light/dark themes): organizations, users, ACME accounts, requests/certificates, tokens. Also acts as the `/api` termination point in dev (proxy to the backend). | http://localhost:5173 |
| **Backend** (`src/`, `config/`) | Symfony 7.4 + API Platform 5 API: entity CRUD, JWT, validation, publishing of business messages to RabbitMQ. It never touches the lego storage. | http://localhost:8000/api (Swagger: `/api/docs`) |
| **PostgreSQL 17** | Single database. The schema of record is `sql/lego.sql` (Doctrine does not manage the schema: no Doctrine migrations, see `sql/migrations/` for existing databases). | host: `localhost:5433` |
| **RabbitMQ** | Bus between the backend and the worker: one fanout exchange/queue per type of asynchronous operation (see the queue table below). Management UI: http://localhost:15672 (`lego`/`lego`). | `localhost:5672` |
| **Celery** (`celery/`) | Single Python worker (pinned lego **5.10.3** in the image). It actually runs lego (register, run/renew/revoke, keyrollover, unregister, recover, import), reads/writes the `lego_data` volume (`/app/.lego`: accounts, certificates, archives) and updates the database. Provider variables are read from the database and decrypted at execution time. A separate **Celery Beat** service (`celery-beat`, single instance) fires the weekly automatic-renewal scan. | logs: `docker compose logs -f celery celery-beat` |

Flow of an asynchronous operation (certificate creation, for example):

```text
Browser ──JWT──► PHP backend ──publishes──► RabbitMQ ──► Celery (lego run)
   ▲                      │                                    │
   │                      └──────── PostgreSQL ◄───────────────┘
   └────────── polling / refresh of statuses ──────────┘
```

The backend and the worker share the same database; the worker converts
each raw Symfony message into an internal Celery task (the
`SymfonyBridgeStep` bridge in `celery/tasks.py`), then re-reads the data
from the database by id.

## How it works

### Organizations, users, DNS providers

- Organizations are **soft-deleted** (`status = 'deleted'`, hidden by the
  API); only administrators can create them.
- Users, active or disabled (a disabled account cannot log in); roles
  `admin`, `manager`, `member` (see the access rules above); passwords are
  bcrypt-hashed and never returned by the API.
- Lego DNS provider catalog: every provider has an `enable`/`disable`
  status (Enable/Disable button on the Administration providers page; a
  disabled provider is no longer offered when associating a provider to an
  organization); per organization, a provider configuration can be
  associated with parameter values: secret values are **encrypted at rest**
  (libsodium secretbox, `APP_ENCRYPTION_KEY` shared between backend and
  worker).

### ACME accounts

Registration persists nothing on the PHP side: the form publishes a message
and the worker runs `lego accounts register`, reads back the account files
and inserts the row (`ready`, or `error` after exhausted attempts). Accounts
waiting in the queue remain visible in the accounts list (marked "(queue)").
For a server with **EAB** (e.g. Actalis, ZeroSSL), registration runs
**without an email address** (`--email` omitted, which some CAs reject):
the default `noemail@example.com` address is pre-filled and read-only in
the creation and import forms, and the worker reads the effective address
back from the created `account.json` before inserting the row. In the
list, hovering an `error` status shows the last failure message (the
`error` field, exposed read-only by the API).

- **Key rollover** (list button): the account goes to `pending`, the worker
  runs `lego accounts keyrollover` (same key type), stores the new key and
  flips the status back to `ready` + sets `updated_at`; on failure, status
  `error`.
- **Unregister** (list button): the worker first restores the
  `account.json`/`<email>.key` files from `account_json`/`account_key` when
  missing, then runs `lego accounts unregister --path /app/.lego`
  (deactivation at the CA + file archiving); on success the row is
  **deleted**, on failure it is kept with status `error`. An account used
  by a certificate request is refused (`409`).
- **Import** (list button): import an account already registered at the CA
  from its private key (pasted in the form) — asynchronous processing like
  registration, row inserted afterwards as `ready` or `error`.
- **`unregistered` account** (legacy rows kept by an earlier behavior): the
  only action offered is **Delete** (permanent deletion: `.lego/accounts`
  files, then the row, via the worker). The recover endpoint
  (`POST /api/acme_accounts/{id}/recover`, key restored from the database +
  `lego accounts recover`) remains available via the API for accounts still
  active at the CA, but is no longer exposed in the list — a CA
  deactivation is irreversible at Let's Encrypt.

### Certificates

A **request** (`acme_certificate_requests`) describes the ACME order:
domain, SANs, key type, ACME account, DNS provider and organization. On
creation, the worker runs `lego run` with DNS-01 using the provider
parameters decrypted from the database, then stores the **contents** of the
produced files (`.crt`, `.issuer.crt`, `.key`, `.json`) in the corresponding
`acme_certificates` row and sets the request to `valid` (or `error`).

A request can accumulate **several certificates** (each renewal appends a
row; previous contents are kept):

- **Renew** (detail page): issues a new certificate
  (`lego run --renew-force`) without touching the previous ones;
- **Automatic renewal**: every Monday at 03:00 UTC, a separate Celery Beat
  service (`celery-beat`) checks the `valid` requests whose latest certificate
  expires within 30 days (`CERT_RENEWAL_THRESHOLD_DAYS`) and queues their
  renewal — the same processing as the Renew button, with no UI action;
- **Revoke** (per row): real revocation at the CA
  (`lego certificates revoke`), then status `revoked`; download buttons
  disappear for those rows, and a **Delete** button then permanently removes
  the row;
- **Request deletion**: if `valid` certificates exist, they are revoked
  first (asynchronous task, request in `processing`), then the request and
  its certificates are deleted; if a revocation fails, nothing is deleted.

The request detail page shows the request (SANs, provider, account, status,
dates) and the list of its certificates (status, issue/expiration), with
file contents displayed in a popup, download of a ZIP archive of all the
certificate files, revocation and deletion of revoked certificates.

### API keys and cURL download

An **API key** belongs to an organization (`enable`/`disable` status,
optional expiration) and only authorizes the **certificate requests**
explicitly linked to it (`api_key_certificate_requests`, with composite
foreign keys guaranteeing both belong to the same organization). Only the
SHA-256 hash of the token is stored; the plain token is shown only at
creation (from the organization page, **Token** button; the Administration
page is for moderation: enable/disable, delete).

Download, authenticated by the `X-API-Key` header (invalid, missing,
disabled or expired token → `401`; key not linked to the request → `403`;
no `valid` certificate → `409`):

```bash
# Complete ZIP archive of the latest valid certificate of the request
curl -H "X-API-Key: <token>" http://localhost:8000/api/certificate-downloads/<requestId> -o certificate.zip

# Or a single file (?file=crt|issuer-crt|key|json)
curl -H "X-API-Key: <token>" "http://localhost:8000/api/certificate-downloads/<requestId>?file=key" -o certificate.key
```

Each successful download increments the key's `counter` and updates
`last_used_at` (visible in the tokens list). The **cURL** button on each
valid certificate row of the request detail page shows the corresponding
command in a popup.

## RabbitMQ queues and Celery tasks

| Queue | Task | Effect |
|---|---|---|
| `acme_accounts` | `tasks.register_acme_account` | `lego accounts register`, then inserts the account |
| `acme_accounts_to_rollover` | `tasks.rollover_acme_account_key` | `lego accounts keyrollover`, new key stored in the database |
| `acme_accounts_to_unregister` | `tasks.unregister_acme_account` | `lego accounts unregister`, row deleted on success |
| `acme_accounts_to_recover` | `tasks.recover_acme_account` | key restored from the database + `lego accounts recover`, status `ready` |
| `acme_accounts_to_import` | `tasks.import_acme_account` | import of an existing account from its private key (`lego accounts recover`), row inserted as `ready`/`error` |
| `acme_accounts_to_delete` | `tasks.delete_acme_account_files` | permanent deletion (files, then the row) |
| `acme_certificate_requests` | `tasks.acme_certificate_requests` | `lego run` (creation), certificate inserted |
| `acme_certificates_to_renew` | `tasks.renew_certificate` | `lego run --renew-force`, new certificate row appended |
| `acme_certificates_to_revoke` | `tasks.revoke_certificate` | `lego certificates revoke`, status `revoked` |
| `acme_certificate_requests_to_delete` | `tasks.delete_certificate_request` | revocation of valid certificates, then request deletion |

## Getting started

Requirements: Docker with Compose.

```bash
docker compose up --build -d
```

- Web UI: http://localhost:5173
- API: http://localhost:8000/api — Swagger UI: http://localhost:8000/api/docs
- RabbitMQ management: http://localhost:15672 (`lego`/`lego`)

The PostgreSQL database is initialized on first volume start from
`sql/lego.sql` (schema + seed data) and `sql/providers_seed.sql` (lego
catalog). To reset it:

```bash
docker compose down -v && docker compose up -d
```

Seeded administrator account: `hugues@example.com` / `changeme` (change it).
After changing `celery/`: `docker compose build celery && docker compose up -d celery`.

## Important environment variables

| Variable | Where | Role |
|---|---|---|
| `APP_ENCRYPTION_KEY` | backend **and** celery (interpolated from the project `.env`) | Encryption/decryption of DNS provider secrets (secretbox) |
| `APP_JWT_SECRET`, `APP_JWT_TTL` | backend | JWT signing and lifetime |
| `DATABASE_URL` | backend, celery | PostgreSQL database |
| `MESSENGER_TRANSPORT_DSN` / `CELERY_BROKER_URL` | backend, celery | RabbitMQ connection |
| `LEGO_DNS_RESOLVERS` | celery | Public resolvers for DNS-01 propagation checks (`1.1.1.1:53,8.8.8.8:53` by default: the Docker embedded resolver negative-caches `_acme-challenge` NXDOMAINs) |
| `LEGO_BINARY`, `LEGO_MAX_ATTEMPTS`, `LEGO_RETRY_DELAY_SECONDS`, `LEGO_TIMEOUT_SECONDS`, `LEGO_RUN_TIMEOUT_SECONDS` | celery | Lego execution (attempts, delays, timeouts) |

## Data model (summary)

```text
organizations (id, name UNIQUE, status active|deleted, created_at)
users         (organization_id FK, username/email UNIQUE, password hash,
               role admin|manager|member, status active|disabled)
acme_providers (code, name, status enable|disable) + acme_provider_parameters
                                              -- lego catalog (252 providers)
organization_acme_providers (+ parameters)  -- DNS configuration per organization;
                                              -- secrets encrypted (value XOR encrypted_value)
acme_servers (shortcode, directory_url/api, status enable|disable,
              eab = EAB required at registration)
acme_key_types (type EC256/RSA2048…, status enable|disable)
acme_accounts (organization, key_type, server, email, accepttos,
               status pending|ready|error|unregistered, account_json, account_key,
               eab_kid, eab_hmac (encrypted), error = last failure message,
               created_at, updated_at = last key rollover)
acme_certificate_requests (organization, organization_provider, account,
               domain, sans[], key_type, status pending|processing|valid|error)
acme_certificates (certificate_request_id FK, status valid|expired|revoked,
               storage_path, issued_at, expires_at,
               crt_content, issuer_crt_content, key_content, json_content)
api_keys      (organization, created_by, name, key_hash UNIQUE,
               status enable|disable, expires_at, last_used_at,
               counter = number of successful downloads)
api_key_certificate_requests (api_key, certificate_request, organization_id)
```

Full detail and source of truth: `sql/lego.sql`; changes for existing
databases in `sql/migrations/` (to be applied manually, see file headers).

## Main endpoints

| Method | URI | Description |
|---|---|---|
| POST | `/api/login` | Email + password → JWT |
| GET | `/api/me` | Current user |
| CRUD | `/api/organizations`, `/api/users` | Organizations / users |
| GET/POST/PATCH/DELETE | `/api/providers` | Lego catalog (with `enable`/`disable` status, toggled via PATCH) |
| GET/POST | `/api/provider_parameters` | Catalog provider parameters |
| CRUD | `/api/organization_providers`, `/api/organization_provider_parameters` | DNS configuration per organization |
| CRUD | `/api/acme_servers`, `/api/acme_key_types` | CA / key type reference data (with status) |
| GET/POST/DELETE | `/api/acme_accounts` (+ `rollover-key`, `recover`, `import`) | ACME accounts; creation/rollover/recover/import via queue, asynchronous unregistration, then deletion of the row on success, permanent deletion of an unregistered account via queue |
| GET | `/api/pending_acme_accounts` | Accounts waiting in the queues (list "pending" display) |
| CRUD | `/api/certificate_requests` (+ `POST …/{id}/renew`) | Certificate requests; asynchronous renewal |
| CRUD | `/api/certificates` (+ `POST …/{id}/revoke`, `GET …/{id}/download/{file}`, `GET …/{id}/download-archive`) | Issued certificates |
| CRUD | `/api/api_keys`, `/api/api_key_certificate_requests` | Organization API keys and their links |
| GET | `/api/certificate-downloads/{requestId}` | Download authenticated by API key (`X-API-Key` header) |

All routes (except `/api/login`, `/api/docs` and API-key downloads) require a
JWT (`Authorization: Bearer …`). See the Swagger UI for field details.

## Tests

```bash
docker compose exec php php bin/phpunit
```

Functional tests use the `lego_test` database and an in-memory Messenger
transport (no RabbitMQ required). The Celery worker has no automated suite
in the repository; its behavior is covered by code reviews and manual tests
documented in `celery/README_us.md`.

## Project structure

```text
frontend/                 Vue 3 application (one page per screen, API in src/api.js)
src/Entity/               Doctrine entities = API Platform resources
src/State/                Custom processors (RabbitMQ publishing, hashing, deletions)
src/Message/              DTOs published to the worker (JSON)
src/Controller/           Non-CRUD endpoints (downloads, renew/revoke/rollover, status…)
src/Encryption/           Provider secret encryption (libsodium)
celery/                   Celery worker: tasks.py (bridge + tasks), one module per operation
sql/lego.sql              Reference PostgreSQL schema + seed data
sql/migrations/           Migrations for existing databases
sql/providers_seed.sql    Generated lego DNS provider catalog
tools/                    Catalog generation (lego documentation scraper)
config/packages/          Symfony/API Platform/Messenger/Security configuration
rabbitmq/                 Pre-declared RabbitMQ definitions
tests/Api/                Functional API tests
```

## Operational notes

- **Lego logs**: `docker compose logs -f celery` (the executed command and
  its output are logged; provider secret values never are).
- **Lego storage**: the `lego_data` volume holds the worker's accounts,
  certificates and archives; essential contents are also stored in the
  database (`account_key`, certificate `*_content` columns), which lets the
  worker restore missing files before a rollover/revocation/unregistration.
- **Schema synchronization**: `sql/lego.sql` only creates missing objects;
  on an existing database, apply the matching script from `sql/migrations/`
  instead of recreating the volume.
