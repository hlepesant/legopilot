-- lego-web-mgmt : schéma PostgreSQL (>= 13)
-- Installation sur base vide. Ce n'est PAS une migration depuis une version
-- antérieure du schéma.
-- Rejouable : CREATE ... IF NOT EXISTS et INSERT ... ON CONFLICT DO NOTHING
-- (une table existante n'est jamais modifiée : changer une définition exige une migration).
-- Tout le script tourne dans une seule transaction : en cas d'erreur, rien n'est appliqué.

BEGIN;

-- ---------------------------------------------------------------------------
-- Organisations et utilisateurs
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS organizations (
  id          integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  name        text        NOT NULL UNIQUE,
  status      text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'deleted')),
  created_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS users (
  id               integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id  integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  username         text        NOT NULL UNIQUE,
  email            text        NOT NULL UNIQUE,  -- adresse de connexion / notification
  password         text        NOT NULL,         -- hash (bcrypt/argon2), jamais le mot de passe en clair
  role             text        NOT NULL DEFAULT 'member' CHECK (role IN ('admin', 'member')),
  status           text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'disabled')),
  created_at       timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS users_organization_id_idx ON users (organization_id);

-- ---------------------------------------------------------------------------
-- Catalogue des providers DNS (référentiel, commun à toutes les organisations)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS acme_providers (
  id    integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code  text NOT NULL UNIQUE,  -- valeur passée à `lego --dns <code>`
  name  text NOT NULL UNIQUE   -- libellé affiché
);

-- Variables d'environnement attendues par lego pour le provider.
-- is_secret : la valeur est sensible (token, clé d'API) et doit être chiffrée.
CREATE TABLE IF NOT EXISTS acme_provider_parameters (
  id           integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  provider_id  integer NOT NULL REFERENCES acme_providers (id) ON DELETE CASCADE,
  name         text    NOT NULL,  -- nom de la variable d'environnement lego
  is_secret    boolean NOT NULL DEFAULT false,
  required     boolean NOT NULL DEFAULT true,
  UNIQUE (provider_id, name),
  UNIQUE (id, provider_id, is_secret)  -- cible de la FK composite de organization_provider_parameters
);

-- ---------------------------------------------------------------------------
-- Configuration par organisation
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS organization_acme_providers (
  id               integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id  integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  provider_id      integer     NOT NULL REFERENCES acme_providers (id) ON DELETE RESTRICT,
  created_at       timestamptz NOT NULL DEFAULT now(),
  UNIQUE (organization_id, provider_id),
  UNIQUE (id, organization_id),  -- cible de la FK composite de certificates
  UNIQUE (id, provider_id)       -- cible de la FK composite de organization_provider_parameters
);
CREATE INDEX IF NOT EXISTS organization_acme_providers_provider_id_idx ON organization_acme_providers (provider_id);

-- Valeurs des paramètres par organisation.
-- FK composites : le paramètre appartient au provider de la configuration, et
-- is_secret est recopié du catalogue (toute modification de is_secret dans le
-- catalogue est bloquée tant que des valeurs existent).
-- CHECK : un secret est stocké uniquement chiffré (encrypted_value, chiffré par
-- l'application avant insertion), une valeur non secrète uniquement en clair.
CREATE TABLE IF NOT EXISTS organization_acme_provider_parameters (
  id                        integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_provider_id  integer     NOT NULL,
  provider_parameter_id     integer     NOT NULL,
  provider_id               integer     NOT NULL,
  is_secret                 boolean     NOT NULL,
  value                     text,
  encrypted_value           bytea,
  updated_at                timestamptz NOT NULL DEFAULT now(),
  UNIQUE (organization_provider_id, provider_parameter_id),
  FOREIGN KEY (organization_provider_id, provider_id)
    REFERENCES organization_acme_providers (id, provider_id) ON DELETE CASCADE,
  FOREIGN KEY (provider_parameter_id, provider_id, is_secret)
    REFERENCES acme_provider_parameters (id, provider_id, is_secret) ON DELETE RESTRICT,
  CONSTRAINT organization_acme_provider_parameters_value_check CHECK (
    (is_secret     AND encrypted_value IS NOT NULL AND value IS NULL) OR
    (NOT is_secret AND value IS NOT NULL AND encrypted_value IS NULL)
  )
);
CREATE INDEX IF NOT EXISTS organization_acme_provider_parameters_parameter_idx
  ON organization_acme_provider_parameters (provider_parameter_id, provider_id, is_secret);

-- Types de clé EC / RSA / post-quantique supportés par les ACME.
CREATE TABLE IF NOT EXISTS acme_key_types (
  id   integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  type text NOT NULL UNIQUE
);

INSERT INTO acme_key_types (type) VALUES
  ('EC256'), ('EC384'), ('RSA2048'), ('RSA3072'), ('RSA4096'), ('RSA8192'), ('MLDSA44'), ('MLDSA65'), ('MLDSA87')
ON CONFLICT (type) DO NOTHING;

-- Serveurs ACME (autorités de certification / fournisseurs de CA).
CREATE TABLE IF NOT EXISTS acme_servers (
  id        integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  shortcode varchar NOT NULL UNIQUE
);

INSERT INTO acme_servers (shortcode) VALUES
  ('actalis'), ('digicert'), ('freessl'), ('globalsign'), ('googletrust'), ('googletrust-staging'),
  ('letsencrypt'), ('letsencrypt-staging'), ('litessl'), ('peeringhub'), ('sslcomecc'), ('sslcomrsa'),
  ('sectigo'), ('sectigoev'), ('sectigoov'), ('zerossl')
ON CONFLICT (shortcode) DO NOTHING;

-- Comptes ACME : correspondance email / acceptation des conditions générales.
CREATE TABLE IF NOT EXISTS acme_accounts (
  id              integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id integer NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  key_type_id     integer NOT NULL REFERENCES acme_key_types (id) ON DELETE RESTRICT,
  server_id       integer NOT NULL REFERENCES acme_servers (id) ON DELETE RESTRICT,
  email          text        NOT NULL,  -- adresse de l'ACME (ex. Let's Encrypt)
  accepttos      boolean     NOT NULL DEFAULT false,  -- conditions générales acceptées
  created_at     timestamptz NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------------
-- Demandes de certificats et certificats obtenus
-- Une demande décrit ce qui est envoyé à l'ACME (domaine, SANs, email, type de
-- clé, provider). Le certificat est le résultat obtenu pour une demande.
-- organization_id + FK composite : la configuration provider doit appartenir
-- à la même organisation que la demande.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS acme_certificate_requests (
  id                        integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id           integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  organization_provider_id  integer     NOT NULL,
  domain                    text        NOT NULL CHECK (domain = lower(domain)),  -- nom principal (premier -d)
  sans                      text[]      NOT NULL DEFAULT '{}',  -- noms supplémentaires (-d)
  acme_email                text        NOT NULL,
  key_type                  text        NOT NULL DEFAULT 'ec256'
                            CHECK (key_type IN ('rsa2048', 'rsa3072', 'rsa4096', 'rsa8192', 'ec256', 'ec384')),
  status                    text        NOT NULL DEFAULT 'pending'
                            CHECK (status IN ('pending', 'processing', 'valid', 'error')),
  created_at                timestamptz NOT NULL DEFAULT now(),
  updated_at                timestamptz NOT NULL DEFAULT now(),
  FOREIGN KEY (organization_provider_id, organization_id)
    REFERENCES organization_acme_providers (id, organization_id) ON DELETE RESTRICT
);
CREATE INDEX IF NOT EXISTS acme_certificate_requests_organization_id_idx ON acme_certificate_requests (organization_id);
CREATE INDEX IF NOT EXISTS acme_certificate_requests_domain_idx ON acme_certificate_requests (domain);
CREATE INDEX IF NOT EXISTS acme_certificate_requests_org_provider_idx ON acme_certificate_requests (organization_provider_id, organization_id);

-- Un certificat par demande.
CREATE TABLE IF NOT EXISTS acme_certificates (
  id                      integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  certificate_request_id  integer     NOT NULL UNIQUE REFERENCES acme_certificate_requests (id) ON DELETE CASCADE,
  status                  text        NOT NULL DEFAULT 'valid'
                          CHECK (status IN ('valid', 'expired', 'revoked')),
  storage_path            text,       -- emplacement du certificat et de sa clé, pas la clé elle-même
  issued_at               timestamptz,
  expires_at              timestamptz,
  created_at              timestamptz NOT NULL DEFAULT now(),
  updated_at              timestamptz NOT NULL DEFAULT now(),
  CHECK (expires_at IS NULL OR issued_at IS NULL OR expires_at > issued_at)
);
CREATE INDEX IF NOT EXISTS acme_certificates_expires_at_idx ON acme_certificates (expires_at) WHERE status = 'valid';

-- ---------------------------------------------------------------------------
-- Données initiales (références par nom, pas par id)
-- ---------------------------------------------------------------------------

INSERT INTO organizations (name)
VALUES ('Lepesant'), ('Mist')
ON CONFLICT (name) DO NOTHING;

INSERT INTO users (organization_id, username, email, password, role)
SELECT o.id, 'Hugues', 'hugues@example.com',
       -- mot de passe de démonstration : "changeme" (hash bcrypt), à changer
       '$2y$12$20YPiWOGtvnFuprG6EKZO.1kEs/DR8HilYtVUI.KSSMHAmLva96Ju', 'admin'
FROM organizations o WHERE o.name = 'Lepesant'
ON CONFLICT (username) DO NOTHING;

INSERT INTO acme_providers (code, name)
VALUES
  ('infomaniak', 'Infomaniak'),
  ('gandiv5',    'Gandi v5'),
  ('route53',    'Amazon Route 53')
ON CONFLICT (code) DO NOTHING;

INSERT INTO acme_provider_parameters (provider_id, name, is_secret, required)
SELECT p.id, v.name, v.is_secret, v.required
FROM (VALUES
  ('infomaniak', 'INFOMANIAK_ACCESS_TOKEN',       true,  true),
  ('gandiv5',    'GANDIV5_PERSONAL_ACCESS_TOKEN', true,  true),
  ('route53',    'AWS_ACCESS_KEY_ID',             true,  true),
  ('route53',    'AWS_SECRET_ACCESS_KEY',         true,  true),
  ('route53',    'AWS_REGION',                    false, true),
  ('route53',    'AWS_HOSTED_ZONE_ID',            false, false)
) AS v (code, name, is_secret, required)
JOIN acme_providers p ON p.code = v.code
ON CONFLICT (provider_id, name) DO NOTHING;

COMMIT;
