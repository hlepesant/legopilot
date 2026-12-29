-- Migration : ajout du statut aux providers DNS.
-- Valeur par défaut "enable" pour les providers existants et les nouveaux :
-- les providers déjà dans le catalogue restent utilisables, la désactivation
-- (par exemple le provider Manual) se fait depuis la page d'administration
-- des providers.
-- Rejouable.

BEGIN;

ALTER TABLE acme_providers ADD COLUMN IF NOT EXISTS status varchar(10) NOT NULL DEFAULT 'enable';
ALTER TABLE acme_providers ALTER COLUMN status TYPE varchar(10) USING status::varchar(10);
ALTER TABLE acme_providers ALTER COLUMN status SET NOT NULL;
ALTER TABLE acme_providers ALTER COLUMN status SET DEFAULT 'enable';
ALTER TABLE acme_providers DROP CONSTRAINT IF EXISTS acme_providers_status_check;
ALTER TABLE acme_providers ADD CONSTRAINT acme_providers_status_check CHECK (status IN ('enable', 'disable'));

COMMIT;
