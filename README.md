# Lego Web Management API

API to manage **organizations** and **users**, built with
[API Platform](https://api-platform.com/) on Symfony. The data model is the one
described in [`sql/lego.sql`](sql/lego.sql): that SQL file remains the
source of truth for the database schema.

## Stack

| Component     | Version |
|---------------|---------|
| PHP           | 8.4     |
| Symfony       | 7.4 LTS |
| API Platform  | 5.0     |
| Doctrine ORM  | 3.x     |
| PostgreSQL    | 17      |
| RabbitMQ      | latest (compose service) |

## Features

- Full CRUD for `Organization` and `User` (GET, POST, PUT, PATCH, DELETE).
- Certificate management: `CertificateRequest` (the ACME order: domain, SANs,
  email, key type, provider) and `Certificate` (the obtained certificate:
  status, storage path, issue/expiration dates), plus the provider catalog
  (`Provider`, read-only) and per-organization DNS provider configurations
  (`OrganizationProvider`).
- Creating a certificate request publishes it to RabbitMQ (see
  [RabbitMQ](#rabbitmq)).
- Role-based access: only administrators can create organizations; the web UI
  lands admins on the organizations list and members on the certificate
  requests of their organization.
- Organizations are soft-deleted (`organizations.status = 'deleted'`) and
  hidden from the API instead of being removed with their data.
- JWT authentication: `POST /api/login` checks the email + password against the
  `users` table and returns a signed token; every other API route requires
  `Authorization: Bearer <token>` (see [Authentication](#authentication)).
- Validation: unique organization name, username and email, non-blank fields,
  `role` restricted to `admin` / `member`, organization required for a user.
- Passwords are hashed (bcrypt) before storage, are write-only, and are never
  returned by the API.
- Filtering and sorting:
  - organizations: `?name=`, `?order[name]=desc`, `?order[createdAt]=...`
  - users: `?username=`, `?email=`, `?role=`, `?organization=/api/organizations/1`
- Pagination and OpenAPI documentation with Swagger UI.
- Deleting an organization deletes its users (database `ON DELETE CASCADE`).

## Getting started

Requirements: Docker with Compose.

```bash
docker compose up --build -d
```

- Web UI (Vue): <http://localhost:5173>
- API: <http://localhost:8000/api>
- Swagger UI: <http://localhost:8000/api/docs>
- OpenAPI JSON: `curl -H 'Accept: application/vnd.openapi+json' http://localhost:8000/api/docs`

The PostgreSQL database is initialized on first start from
`sql/lego.sql` (schema + seed data) and `sql/providers_seed.sql` (DNS
provider catalog, see below). `sql/zz-init-test-db.sh` additionally creates the
`lego_test` database used by PHPUnit.

### Reset the database

The init scripts only run when the database volume is created:

```bash
docker compose down -v
docker compose up -d
```

## RabbitMQ

`POST /api/certificate_requests` publishes the created request to RabbitMQ
through Symfony Messenger (`php-amqp` extension, AMQP transport). The message
`App\Message\CertificateRequestCreated` is routed to the `messages` queue as
JSON:

```json
{"requestId":2,"domain":"mq.example.com","sans":["www.mq.example.com"],
 "acmeEmail":"admin@example.com","keyType":"ec256",
 "organizationId":1,"organizationProviderId":3,
 "createdAt":"2026-12-07T16:17:00+00:00"}
```

- Broker: `rabbitmq` service of `compose.yaml` (durable queue, persistent
  messages, `rabbitmq-lib` volume). Management UI on
  <http://localhost:15672> (`lego` / `lego`).
- DSN: `MESSENGER_TRANSPORT_DSN` in `.env`
  (`amqp://lego:lego@rabbitmq:5672/%2f/messages`).
- If the broker is unreachable the request creation fails: the request is
  never silently lost.
- In tests the transport is `in-memory://`
  (`when@test` in `config/packages/messenger.yaml`), so PHPUnit asserts the
  published message without a broker.

Inspect the queue:

```bash
docker compose exec rabbitmq rabbitmqctl list_queues name messages
# or the management API
curl -u lego:lego http://localhost:15672/api/queues/%2F/messages
```

## Frontend (Vue)

The `frontend/` directory contains a [Vue 3](https://vuejs.org/) single-page
application (Vite + Vue Router) to manage organizations and users from the
browser:

- Login page: sign in with the email/password of a `users` row; the JWT is kept
  in `localStorage` and sent as a Bearer token, with a Log out button. Any
  `401` clears the session and returns to the login page.
- Organizations page: list, filter, create, edit and delete organizations;
  each row has a **Users** action that opens the users page filtered on that
  organization.
- Users page: list, filter by role, search by username/email, create, edit and
  delete users; each user is assigned to an organization and a role, and the
  password is only sent on creation/change (it is never displayed).
- Certificates page (also reachable from the **Certificates** action of an
  organization row): manage certificate requests (domain, SANs, ACME email,
  key type, DNS provider) and their certificates (status, storage path,
  issue/expiration dates). The request form offers to configure a DNS provider
  inline when the organization has none.
- Validation errors returned by the API (`422`) are shown next to the fields.

### Navigation

- The top bar only links to **Organizations** and **Providers**; users and
  certificate requests are reached from an organization row.
- The **Providers** page lists the provider catalog 20 per page, in catalog
  order (by id, not alphabetically). Each row has an **Info** button opening
  the provider parameters page (`/providers/:id/parameters`), which lists the
  environment variables expected by lego (name, required, secret) with a
  **Back to providers** button.
- After login, an **admin** lands on the organizations list; a **member**
  lands on the certificate requests of their organization.
- Only administrators can create an organization (`POST /api/organizations`
  returns `403` otherwise). The creation form is a dedicated page
  (`/organizations/new`) that redirects to the list once created.
- Each organization row offers **Edit**, **Users**, **Certificates** and
  **Delete**; deleting is a soft delete (the organization disappears from the
  list but keeps its users and data).
- The certificate requests page shows a **New organization** button for
  administrators.
- The users page lists users with a **New user** button leading to the creation
  page (`/users/new`, organization field hidden and taken from the context).
  An active user row offers **Edit** and **Disable**; a disabled user is shown
  greyed out with **Enable** and **Delete** (permanent) instead. Disabled users
  cannot log in (`App\Security\UserChecker`).

It runs in its own container (`frontend` service, Node 22 + Vite dev server on
port 5173). The Vite dev server proxies `/api` to the `php` service, so the
browser only talks to `http://localhost:5173` and no CORS configuration is
needed. Source changes are hot-reloaded thanks to the bind mount; dependencies
live in the `frontend_node_modules` volume.

Useful commands:

```bash
# Rebuild the frontend image after changing package.json
docker compose build frontend && docker compose up -d frontend

# Install a new npm package
docker compose exec frontend npm install <package>

# Production build (output in frontend/dist)
docker compose exec frontend npm run build
```

## Endpoints

| Method | URI | Description |
|--------|-----|-------------|
| POST | `/api/login` | Email + password → JWT (`{"token": "..."}`) |
| GET | `/api/me` | Current authenticated user |
| GET/POST | `/api/organizations` | List / create organizations |
| GET/PUT/PATCH/DELETE | `/api/organizations/{id}` | Read / update / delete |
| GET/POST | `/api/users` | List / create users |
| GET/PUT/PATCH/DELETE | `/api/users/{id}` | Read / update / delete |
| GET | `/api/providers` | lego DNS provider catalog (read-only) |
| GET/POST/PATCH/DELETE | `/api/organization_providers` | DNS provider configured per organization |
| GET/POST/PUT/PATCH/DELETE | `/api/certificate_requests` | Certificate requests (ACME orders) |
| GET/POST/PUT/PATCH/DELETE | `/api/certificates` | Issued certificates (one per request) |

All routes except `/api/login` and `/api/docs` require a valid Bearer token.

### Examples

Plain JSON (`application/json`) and JSON-LD (`application/ld+json`) are both
accepted. PATCH accepts `application/json` or `application/merge-patch+json`.

```bash
# Log in (seeded admin, see below) and keep the token
TOKEN=$(curl -s -X POST http://localhost:8000/api/login \
     -H 'Content-Type: application/json' \
     -d '{"email":"hugues@example.com","password":"changeme"}' | sed -E 's/.*"token":"([^"]+)".*/\1/')

# Who am I?
curl http://localhost:8000/api/me -H "Authorization: Bearer $TOKEN"

# Create an organization
curl -X POST http://localhost:8000/api/organizations \
     -H "Authorization: Bearer $TOKEN" \
     -H 'Content-Type: application/json' \
     -d '{"name":"Acme"}'

# Create a user in that organization (organization is an IRI).
# password is written only, hashed server-side and never returned.
curl -X POST http://localhost:8000/api/users \
     -H "Authorization: Bearer $TOKEN" \
     -H 'Content-Type: application/json' \
     -d '{"username":"alice","email":"alice@example.com","password":"s3cret-pass","role":"member","organization":"/api/organizations/3"}'

# Promote the user
curl -X PATCH http://localhost:8000/api/users/2 \
     -H "Authorization: Bearer $TOKEN" \
     -H 'Content-Type: application/json' \
     -d '{"role":"admin"}'

# Users of an organization
curl 'http://localhost:8000/api/users?organization=/api/organizations/3' \
     -H "Authorization: Bearer $TOKEN"
```

Validation errors return `422` with the violated constraints; unknown
resources return `404`; missing/invalid credentials or token return `401`.

## Authentication

- Login: `POST /api/login` with `{"email": "...", "password": "..."}`. The
  credentials are checked against the `users` table (entity provider on
  `email`, bcrypt hash in `password`) by Symfony's `json_login` firewall.
- The response contains a signed JWT (HS256, payload: `sub`, `email`, `iat`,
  `exp`). Send it as `Authorization: Bearer <token>`.
- Configuration (`.env`):
  - `APP_JWT_SECRET`: signing secret (32 random bytes, hex). **Change it for
    each environment**; generate one with
    `php -r 'echo bin2hex(random_bytes(32));'`.
  - `APP_JWT_TTL`: token lifetime in seconds (default `3600`).
- A token is invalid after `APP_JWT_TTL`, if the secret changed, or if the user
  was deleted. Roles (`ROLE_ADMIN` / `ROLE_MEMBER`) are read from the database
  on each request, not from the token.
- The frontend stores the token in `localStorage` and redirects to `/login` on
  `401`.

## Data model

`Organization` maps the `organizations` table and `User` the `users` table of
`sql/lego.sql`:

```
organizations (id, name UNIQUE, status CHECK IN ('active','deleted'), created_at)
users (id, organization_id → organizations.id ON DELETE CASCADE,
       username UNIQUE, email UNIQUE, password (hash), role CHECK IN ('admin','member'),
       status CHECK IN ('active','disabled'), created_at)
```

The seeded administrator is `Hugues` (`hugues@example.com`), with the demo
password `changeme` (bcrypt hash in the SQL file). It is the login account of
the web UI and API. Change it before any real use.

### Schema changes on an existing database

`sql/lego.sql` only creates missing objects; it never alters an existing
table. When the model changes on a database that already exists, apply the
matching script from `sql/migrations/` (e.g.
`sql/migrations/2026_12_06_users_add_email_password.sql`):

```bash
docker compose exec -T database psql -U lego -d lego -v ON_ERROR_STOP=1 \
    < sql/migrations/2026_12_06_users_add_email_password.sql
```

A fresh database (`docker compose down -v`) gets the up-to-date schema directly
from `sql/lego.sql`.

The SQL file also defines `acme_providers`, `acme_provider_parameters`,
`organization_acme_providers`, `organization_acme_provider_parameters`,
`acme_certificate_requests` and `acme_certificates`. The API exposes `acme_providers`
(read-only), `organization_acme_providers`, `acme_certificate_requests` and
`acme_certificates`; `acme_provider_parameters` and
`organization_acme_provider_parameters` (secret values) are not exposed yet.

### Certificate requests and certificates

A certificate request is the ACME order; a certificate is its result (at most
one per request):

```
acme_certificate_requests (id, organization_id → organizations ON DELETE CASCADE,
                      organization_provider_id → organization_acme_providers,
                      domain, sans text[], acme_email, key_type,
                      status CHECK IN ('pending','processing','valid','error'),
                      created_at, updated_at)
acme_certificates (id, certificate_request_id UNIQUE → acme_certificate_requests ON DELETE CASCADE,
              status CHECK IN ('valid','expired','revoked'),
              storage_path, issued_at, expires_at, created_at, updated_at)
```

The request is serialized inside the certificate (`certificateRequest`), so a
certificate response contains the domain, SANs, organization and provider.

### DNS provider catalog

`acme_providers` and `acme_provider_parameters` are populated from the official lego
documentation (<https://go-acme.github.io/lego/dns/>): 252 DNS providers and
1594 environment variables. The generated data lives in
`sql/providers_seed.sql` and is applied by the Docker init scripts.

- Credentials listed in a provider's *Credentials* table are marked
  `required = true`; variables from *Additional Configuration* (TTL, timeout,
  endpoint, ...) are `required = false`.
- The documentation does not flag sensitive values, so `is_secret` is a
  heuristic: names containing `TOKEN`, `SECRET`, `PASSWORD`, `KEY`, `APIKEY`,
  `ACCESSKEY` or `CREDENTIAL(S)` are considered secret, unless they are file
  paths (`FILE`, `PATH`, `DIR`, `URL`, `URI`, `ENDPOINT`).
- The `providers` table only stores a code and a display name; the website URL
  and the minimum lego version shown in the documentation are not represented
  in the schema.

To refresh the catalog (Node 22+, pages are cached in `var/lego-dns-cache`):

```bash
docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -e CACHE_DIR=/app/var/lego-dns-cache \
    -v "$PWD":/app -w /app node:22-alpine \
    node tools/fetch-lego-providers.mjs
```

Doctrine does not manage the schema: migrations are not used and the tables
come from the SQL file. The mapping can be checked with:

```bash
docker compose exec php php bin/console doctrine:schema:validate --skip-sync
```

(`--skip-sync` is required because the full schema contains a PostgreSQL
`text[]` column that Doctrine cannot introspect.)

## Tests

```bash
docker compose exec php php bin/phpunit
```

Functional tests run against the `lego_test` database in the test environment
(`APP_ENV=test`, see `phpunit.dist.xml` and `when@test` in
`config/packages/doctrine.yaml`).

## Project structure

```
sql/lego.sql        Database schema + seed data (source of truth)
sql/migrations/         Incremental schema changes for existing databases
sql/providers_seed.sql  Generated lego DNS provider catalog
tools/                  Data generation scripts (lego provider scraper)
frontend/               Vue 3 + Vite application (containerized on port 5173)
src/Entity/             Organization, User (Doctrine entities + API resources)
src/Repository/         Doctrine repositories
src/Doctrine/           Custom Doctrine type for PostgreSQL timestamptz
src/State/              UserPasswordProcessor (password hashing)
src/Controller/         "/" redirects to the API docs
tests/Api/              Functional API tests
Dockerfile              PHP 8.4 CLI image (pdo_pgsql, intl, amqp) for the dev server
compose.yaml            PHP dev server + Vue dev server + PostgreSQL 17
config/packages/        Symfony/API Platform/Doctrine configuration
```

## Notes

- This API has **no authentication**. It is intended for local/trusted use;
  add security (JWT, API key, network restrictions, ...) before exposing it.
- The dev server is PHP's built-in server (`php -S`), started by
  `compose.yaml`; use a real web server (e.g. FrankenPHP or nginx + PHP-FPM)
  in production.
