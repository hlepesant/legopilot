-- Migration : plusieurs certificats par demande de certificat.
-- Le renouvellement d'un certificat produit une nouvelle ligne dans
-- acme_certificates (avec ses contenus .crt/.key/…) au lieu d'écraser
-- l'ancien certificat : la contrainte d'unicité sur
-- certificate_request_id est donc supprimée et remplacée par un index.
-- Rejouable.

BEGIN;

ALTER TABLE acme_certificates DROP CONSTRAINT IF EXISTS acme_certificates_certificate_request_id_key;
CREATE INDEX IF NOT EXISTS acme_certificates_certificate_request_id_idx
  ON acme_certificates (certificate_request_id);

COMMIT;
