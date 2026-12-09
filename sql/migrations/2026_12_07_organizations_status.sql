-- Migration : ajout du statut aux organisations.
-- Une organisation "deleted" n'est plus affichée par l'API (suppression douce).
-- Rejouable.

BEGIN;

ALTER TABLE organizations ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active';

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'organizations_status_check') THEN
    ALTER TABLE organizations ADD CONSTRAINT organizations_status_check
      CHECK (status IN ('active', 'deleted'));
  END IF;
END
$$;

COMMIT;
