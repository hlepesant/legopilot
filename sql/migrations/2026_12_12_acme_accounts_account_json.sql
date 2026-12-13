-- Migration : ajout du champ JSON du compte aux comptes ACME.
-- Null tant qu'aucune donnée JSON n'est associée au compte.
-- Rejouable.

BEGIN;

ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS account_json json;

COMMIT;
