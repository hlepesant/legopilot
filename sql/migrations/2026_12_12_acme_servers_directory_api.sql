-- Migration : renommage de api_hostname en directory_api.
-- La colonne directory_api contient la partie hôte de la Directory URL.
-- Rejouable (ne fait rien si le renommage a déjà eu lieu).

BEGIN;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_name = 'acme_servers' AND column_name = 'api_hostname'
    ) AND NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_name = 'acme_servers' AND column_name = 'directory_api'
    ) THEN
        ALTER TABLE acme_servers RENAME COLUMN api_hostname TO directory_api;
    END IF;
END $$;

COMMIT;
