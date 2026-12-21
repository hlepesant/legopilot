-- Migration : compteur d'utilisation des clés API.
-- Incrémenté de 1 à chaque téléchargement cURL réussi authentifié
-- par la clé.
-- Rejouable.

BEGIN;

ALTER TABLE api_keys ADD COLUMN IF NOT EXISTS counter integer NOT NULL DEFAULT 0;

COMMIT;
