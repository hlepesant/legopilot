-- Migration : suppression de la contrainte d'unicité
-- (organization_id, provider_id) sur organization_acme_providers.
-- Une organisation peut désormais associer plusieurs fois le même provider.
-- Rejouable.

BEGIN;

ALTER TABLE organization_acme_providers
  DROP CONSTRAINT IF EXISTS organization_acme_providers_organization_id_provider_id_key;

COMMIT;
