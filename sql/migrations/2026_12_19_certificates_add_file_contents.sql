-- Migration : contenu des fichiers produits par lego run pour les certificats.
-- crt_content : fichier .crt (chaîne complète), issuer_crt_content : .issuer.crt,
-- key_content : .key (clé privée, sensible), json_content : .json (ressource lego).
-- Null tant que le certificat n'a pas été créé par le worker.
-- Rejouable.

BEGIN;

ALTER TABLE acme_certificates ADD COLUMN IF NOT EXISTS crt_content text;
ALTER TABLE acme_certificates ADD COLUMN IF NOT EXISTS issuer_crt_content text;
ALTER TABLE acme_certificates ADD COLUMN IF NOT EXISTS key_content text;
ALTER TABLE acme_certificates ADD COLUMN IF NOT EXISTS json_content json;

COMMIT;
