-- Migration : séparation des demandes de certificats et des certificats.
--
-- L'ancienne table acme_certificates mélangeait la demande ACME (domaine, SANs,
-- email, type de clé, provider, statut de la demande) et le certificat obtenu
-- (dates, chemin de stockage, statut). Elle est scindée en :
--   - acme_certificate_requests : la demande ;
--   - acme_certificates          : le résultat obtenu pour une demande.
--
-- Rejouable : ne fait rien si la séparation est déjà appliquée.

BEGIN;

CREATE TABLE IF NOT EXISTS acme_certificate_requests (
  id                        integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id           integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  organization_provider_id  integer     NOT NULL,
  domain                    text        NOT NULL CHECK (domain = lower(domain)),
  sans                      text[]      NOT NULL DEFAULT '{}',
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

DO $migration$
BEGIN
  -- Ancienne structure ? La colonne organization_id n'existe plus après migration.
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = 'public' AND table_name = 'acme_certificates' AND column_name = 'organization_id'
  ) THEN
    RAISE NOTICE 'acme_certificates already split, nothing to do';
    RETURN;
  END IF;

  -- Une demande par ancien certificat, en conservant les ids.
  INSERT INTO acme_certificate_requests
    (id, organization_id, organization_provider_id, domain, sans, acme_email, key_type, status, created_at, updated_at)
  OVERRIDING SYSTEM VALUE
  SELECT id, organization_id, organization_provider_id, domain, sans, acme_email, key_type,
         CASE status
           WHEN 'pending' THEN 'pending'
           WHEN 'error'   THEN 'error'
           ELSE 'valid'
         END,
         created_at, updated_at
  FROM acme_certificates
  ON CONFLICT (id) DO NOTHING;

  PERFORM setval(
    pg_get_serial_sequence('acme_certificate_requests', 'id'),
    COALESCE((SELECT max(id) FROM acme_certificate_requests), 0) + 1,
    false
  );

  -- Reconstruit acme_certificates comme simple résultat d'une demande.
  CREATE TABLE acme_certificates_new (
    id                      integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    certificate_request_id  integer     NOT NULL UNIQUE REFERENCES acme_certificate_requests (id) ON DELETE CASCADE,
    status                  text        NOT NULL DEFAULT 'valid'
                            CHECK (status IN ('valid', 'expired', 'revoked')),
    storage_path            text,
    issued_at               timestamptz,
    expires_at              timestamptz,
    created_at              timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    CHECK (expires_at IS NULL OR issued_at IS NULL OR expires_at > issued_at)
  );

  INSERT INTO acme_certificates_new
    (certificate_request_id, status, storage_path, issued_at, expires_at, created_at, updated_at)
  SELECT id,
         CASE status WHEN 'expired' THEN 'expired' WHEN 'revoked' THEN 'revoked' ELSE 'valid' END,
         storage_path, issued_at, expires_at, created_at, updated_at
  FROM acme_certificates;

  DROP TABLE acme_certificates;
  ALTER TABLE acme_certificates_new RENAME TO acme_certificates;
  CREATE INDEX IF NOT EXISTS acme_certificates_expires_at_idx ON acme_certificates (expires_at) WHERE status = 'valid';
END
$migration$;

COMMIT;
