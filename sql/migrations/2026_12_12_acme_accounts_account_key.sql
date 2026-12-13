-- Migration : ajout de la clé du compte aux comptes ACME.
-- Null tant qu'aucune clé n'est associée au compte.
-- Rejouable.

BEGIN;

ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS account_key text;

COMMIT;
