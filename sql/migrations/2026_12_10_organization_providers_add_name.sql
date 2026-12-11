-- Migration : ajout du nom aux configurations provider des organisations.
-- Colonne nullable : les associations existantes n'ont pas encore de nom.
-- Rejouable.

BEGIN;

ALTER TABLE organization_acme_providers ADD COLUMN IF NOT EXISTS name varchar(255);

COMMIT;
