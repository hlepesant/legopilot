-- Migration : ajout du compte ACME aux demandes de certificats.
-- account_id est nullable : les demandes existantes n'ont pas encore de compte.
-- Supprimer un compte ACME encore référencé est bloqué (ON DELETE RESTRICT).
-- Rejouable.

BEGIN;

ALTER TABLE acme_certificate_requests ADD COLUMN IF NOT EXISTS account_id integer;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'acme_certificate_requests_account_id_fkey') THEN
    ALTER TABLE acme_certificate_requests ADD CONSTRAINT acme_certificate_requests_account_id_fkey
      FOREIGN KEY (account_id) REFERENCES acme_accounts (id) ON DELETE RESTRICT;
  END IF;
END
$$;

CREATE INDEX IF NOT EXISTS acme_certificate_requests_account_id_idx ON acme_certificate_requests (account_id);

COMMIT;
