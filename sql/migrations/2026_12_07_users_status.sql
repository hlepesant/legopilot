-- Migration : ajout du statut aux utilisateurs.
-- Un utilisateur "disabled" reste en base mais ne peut plus se connecter.
-- Rejouable.

BEGIN;

ALTER TABLE users ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active';

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'users_status_check') THEN
    ALTER TABLE users ADD CONSTRAINT users_status_check
      CHECK (status IN ('active', 'disabled'));
  END IF;
END
$$;

COMMIT;
