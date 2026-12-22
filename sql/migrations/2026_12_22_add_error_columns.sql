-- Migration : colonnes error (dernier message d'erreur d'opération)
-- sur les comptes ACME et les certificats. Renseignées par le worker
-- Celery en cas d'échec (inscription, rollover, désinscription,
-- recover/import, révocation/renouvellement), remises à NULL en cas
-- de succès. Null tant qu'aucune opération n'a échoué.
-- Rejouable.

BEGIN;

ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS error text;
ALTER TABLE acme_certificates ADD COLUMN IF NOT EXISTS error text;

COMMIT;
