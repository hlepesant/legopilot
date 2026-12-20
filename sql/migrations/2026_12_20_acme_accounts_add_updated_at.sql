-- Migration : ajout du champ updated_at aux comptes ACME.
-- Renseigné (par le worker) suite à un rollover de clé réussi ;
-- null tant qu'aucun rollover n'a eu lieu.
-- Rejouable.

BEGIN;

ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS updated_at timestamptz;

COMMIT;
