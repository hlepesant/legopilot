-- Migration : ajout de l'hôte API extrait de la Directory URL.
-- api_hostname = partie hôte de directory_url (ex. acme-v02.api.letsencrypt.org).
-- Rejouable.

BEGIN;

ALTER TABLE acme_servers ADD COLUMN IF NOT EXISTS api_hostname text;

UPDATE acme_servers
SET api_hostname = substring(directory_url from '^[^/]+://([^/]+)')
WHERE directory_url IS NOT NULL;

COMMIT;
