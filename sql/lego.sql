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
  role             text        NOT NULL DEFAULT 'member' CHECK (role IN ('admin', 'manager', 'member')),
  status           text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'disabled')),
  created_at       timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS users_organization_id_idx ON users (organization_id);

-- ---------------------------------------------------------------------------
-- Catalogue des providers DNS (référentiel, commun à toutes les organisations)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS acme_providers (
  id     integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code   text NOT NULL UNIQUE,  -- valeur passée à `lego --dns <code>`
  name   text NOT NULL UNIQUE,  -- libellé affiché
  status varchar(10) NOT NULL DEFAULT 'enable' CHECK (status IN ('enable', 'disable'))
);

-- Variables d'environnement attendues par lego pour le provider.
-- is_secret : la valeur est sensible (token, clé d'API) et doit être chiffrée.
CREATE TABLE IF NOT EXISTS acme_provider_parameters (
  id           integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  provider_id  integer NOT NULL REFERENCES acme_providers (id) ON DELETE CASCADE,
  name         text    NOT NULL,  -- nom de la variable d'environnement lego
  is_secret    boolean NOT NULL DEFAULT false,
  required     boolean NOT NULL DEFAULT true,
  UNIQUE (provider_id, name)
);

-- ---------------------------------------------------------------------------
-- Configuration par organisation
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS organization_acme_providers (
  id               integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id  integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  provider_id      integer     NOT NULL REFERENCES acme_providers (id) ON DELETE RESTRICT,
  name             varchar(255),
  created_at       timestamptz NOT NULL DEFAULT now(),
  UNIQUE (id, organization_id)  -- cible de la FK composite de certificates
);
CREATE INDEX IF NOT EXISTS organization_acme_providers_provider_id_idx ON organization_acme_providers (provider_id);

-- Valeurs des paramètres par organisation.
-- is_secret est recopié du catalogue par l'application à l'insertion.
-- CHECK : un secret est stocké uniquement chiffré (encrypted_value, chiffré par
-- l'application avant insertion), une valeur non secrète uniquement en clair.
CREATE TABLE IF NOT EXISTS organization_acme_provider_parameters (
  id                        integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_provider_id  integer     NOT NULL REFERENCES organization_acme_providers (id) ON DELETE CASCADE,
  provider_parameter_id     integer     NOT NULL REFERENCES acme_provider_parameters (id) ON DELETE RESTRICT,
  is_secret                 boolean     NOT NULL,
  value                     text,
  encrypted_value           bytea,
  updated_at                timestamptz NOT NULL DEFAULT now(),
  UNIQUE (organization_provider_id, provider_parameter_id),
  CONSTRAINT organization_acme_provider_parameters_value_check CHECK (
    (is_secret     AND encrypted_value IS NOT NULL AND value IS NULL) OR
    (NOT is_secret AND value IS NOT NULL AND encrypted_value IS NULL)
  )
);
CREATE INDEX IF NOT EXISTS organization_acme_provider_parameters_parameter_idx
  ON organization_acme_provider_parameters (provider_parameter_id, is_secret);

-- Types de clé EC / RSA / post-quantique supportés par les ACME.
CREATE TABLE IF NOT EXISTS acme_key_types (
  id     integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  type   text NOT NULL UNIQUE,
  status varchar(10) NOT NULL DEFAULT 'disable'
);

INSERT INTO acme_key_types (type) VALUES
  ('EC256'), ('EC384'), ('RSA2048'), ('RSA3072'), ('RSA4096'), ('RSA8192'), ('MLDSA44'), ('MLDSA65'), ('MLDSA87')
ON CONFLICT (type) DO NOTHING;

-- Serveurs ACME (autorités de certification / fournisseurs de CA).
CREATE TABLE IF NOT EXISTS acme_servers (
  id            integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  shortcode     varchar NOT NULL UNIQUE,
  directory_url text,
  directory_api text,
  status        varchar(10) NOT NULL DEFAULT 'disable',
  eab           boolean NOT NULL DEFAULT false  -- EAB requis à l'enregistrement (meta.externalAccountRequired)
);

-- Directory URLs relevées dans https://go-acme.github.io/lego/advanced/caservers/
-- directory_api : partie hôte de la Directory URL.
-- eab : meta.externalAccountRequired du directory de la CA.
INSERT INTO acme_servers (shortcode, directory_url, directory_api, eab) VALUES
  ('actalis', 'https://acme-api.actalis.com/acme/directory', 'acme-api.actalis.com', true),
  ('digicert', 'https://one.digicert.com/mpki/api/v1/acme/v2/directory', 'one.digicert.com', true),
  ('freessl', 'https://acmepro.freessl.cn/v2/DV', 'acmepro.freessl.cn', true),
  ('globalsign', 'https://emea.acme.atlas.globalsign.com/directory', 'emea.acme.atlas.globalsign.com', true),
  ('googletrust', 'https://dv.acme-v02.api.pki.goog/directory', 'dv.acme-v02.api.pki.goog', true),
  ('googletrust-staging', 'https://dv.acme-v02.test-api.pki.goog/directory', 'dv.acme-v02.test-api.pki.goog', true),
  ('letsencrypt', 'https://acme-v02.api.letsencrypt.org/directory', 'acme-v02.api.letsencrypt.org', false),
  ('letsencrypt-staging', 'https://acme-staging-v02.api.letsencrypt.org/directory', 'acme-staging-v02.api.letsencrypt.org', false),
  ('litessl', 'https://acme.litessl.com/acme/v2/directory', 'acme.litessl.com', true),
  ('peeringhub', 'https://stica.peeringhub.io/acme', 'stica.peeringhub.io', false),
  ('sslcomecc', 'https://acme.ssl.com/sslcom-dv-ecc', 'acme.ssl.com', false),
  ('sslcomrsa', 'https://acme.ssl.com/sslcom-dv-rsa', 'acme.ssl.com', false),
  ('sectigo', 'https://acme.sectigo.com/v2/DV', 'acme.sectigo.com', true),
  ('sectigoev', 'https://acme.sectigo.com/v2/EV', 'acme.sectigo.com', true),
  ('sectigoov', 'https://acme.sectigo.com/v2/OV', 'acme.sectigo.com', true),
  ('zerossl', 'https://acme.zerossl.com/v2/DV90', 'acme.zerossl.com', true)
ON CONFLICT (shortcode) DO NOTHING;

-- Comptes ACME : correspondance email / acceptation des conditions générales.
CREATE TABLE IF NOT EXISTS acme_accounts (
  id              integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id integer NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  key_type_id     integer NOT NULL REFERENCES acme_key_types (id) ON DELETE RESTRICT,
  server_id       integer NOT NULL REFERENCES acme_servers (id) ON DELETE RESTRICT,
  email          text        NOT NULL,  -- adresse de l'ACME (ex. Let's Encrypt)
  accepttos      boolean     NOT NULL DEFAULT false,  -- conditions générales acceptées
  status         varchar(20) NOT NULL DEFAULT 'pending',
  account_json   json,                    -- données du compte au format JSON
  account_key    text,                    -- clé du compte (matériel sensible)
  eab_kid        text,                    -- identifiant EAB (si le serveur l'exige)
  eab_hmac       bytea,                   -- HMAC EAB chiffré (secretbox, comme les secrets des providers)
  error          text,                    -- dernier message d'erreur d'opération (inscription, rollover, …)
  created_at     timestamptz NOT NULL DEFAULT now(),
  updated_at     timestamptz              -- horodatage du dernier rollover de clé (null tant qu'aucun rollover)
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
  account_id                integer     NOT NULL REFERENCES acme_accounts (id) ON DELETE RESTRICT,
  domain                    text        NOT NULL CHECK (domain = lower(domain)),  -- nom principal (premier -d)
  sans                      text[]      NOT NULL DEFAULT '{}',  -- noms supplémentaires (-d)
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
CREATE INDEX IF NOT EXISTS acme_certificate_requests_account_id_idx ON acme_certificate_requests (account_id);

-- Un certificat obtenu pour une demande. Plusieurs lignes possibles par
-- demande : chaque renouvellement ajoute une ligne (historique).
CREATE TABLE IF NOT EXISTS acme_certificates (
  id                      integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  certificate_request_id  integer     NOT NULL REFERENCES acme_certificate_requests (id) ON DELETE CASCADE,
  status                  text        NOT NULL DEFAULT 'valid'
                          CHECK (status IN ('valid', 'expired', 'revoked')),
  storage_path            text,       -- emplacement du certificat et de sa clé
  issued_at               timestamptz,
  expires_at              timestamptz,
  crt_content             text,       -- contenu du fichier .crt produit par lego run (chaîne complète)
  issuer_crt_content      text,       -- contenu du fichier .issuer.crt
  key_content             text,       -- contenu du fichier .key (clé privée, sensible : jamais exposée par l'API)
  json_content            json,       -- contenu du fichier .json (ressource certificat lego)
  error                   text,       -- dernier message d'erreur d'opération (révocation, renouvellement, …)
  created_at              timestamptz NOT NULL DEFAULT now(),
  updated_at              timestamptz NOT NULL DEFAULT now(),
  CHECK (expires_at IS NULL OR issued_at IS NULL OR expires_at > issued_at)
);
CREATE INDEX IF NOT EXISTS acme_certificates_expires_at_idx ON acme_certificates (expires_at) WHERE status = 'valid';
CREATE INDEX IF NOT EXISTS acme_certificates_certificate_request_id_idx ON acme_certificates (certificate_request_id);

-- Clés API d'organisation (téléchargement cURL de certificats) et leurs
-- liaisons aux demandes autorisées. UNIQUE (id, organization_id) sur les
-- demandes : cible des FK composites de la table de liaison.
DO $$
BEGIN
    ALTER TABLE acme_certificate_requests
        ADD CONSTRAINT acme_certificate_requests_id_organization_id_key
        UNIQUE (id, organization_id);
EXCEPTION WHEN duplicate_object THEN NULL;
END $$;

CREATE TABLE IF NOT EXISTS api_keys (
  id              integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  created_by_id   integer     REFERENCES users (id) ON DELETE SET NULL,
  name            text        NOT NULL,
  key_hash        text        NOT NULL UNIQUE,
  status          varchar(10) NOT NULL DEFAULT 'disable'
                    CHECK (status IN ('enable', 'disable')),
  expires_at      timestamptz,          -- null = pas d'expiration
  last_used_at    timestamptz,          -- mis à jour à chaque téléchargement réussi
  counter         integer     NOT NULL DEFAULT 0,
  created_at      timestamptz NOT NULL DEFAULT now(),
  updated_at      timestamptz,
  UNIQUE (id, organization_id)
);
CREATE INDEX IF NOT EXISTS api_keys_organization_id_idx ON api_keys (organization_id);

CREATE TABLE IF NOT EXISTS api_key_certificate_requests (
  id                      integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  api_key_id              integer NOT NULL,
  certificate_request_id  integer NOT NULL,
  organization_id         integer NOT NULL,
  created_at              timestamptz NOT NULL DEFAULT now(),
  UNIQUE (api_key_id, certificate_request_id),
  FOREIGN KEY (api_key_id, organization_id)
    REFERENCES api_keys (id, organization_id) ON DELETE CASCADE,
  FOREIGN KEY (certificate_request_id, organization_id)
    REFERENCES acme_certificate_requests (id, organization_id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS api_key_certificate_requests_request_idx
  ON api_key_certificate_requests (certificate_request_id);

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
