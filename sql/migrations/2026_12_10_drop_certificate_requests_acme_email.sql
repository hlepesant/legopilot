-- Migration : suppression de la colonne acme_email de
-- acme_certificate_requests (l'email ACME est celui du compte associé,
-- acme_accounts.email). Rejouable.

BEGIN;

ALTER TABLE acme_certificate_requests DROP COLUMN IF EXISTS acme_email;

COMMIT;
