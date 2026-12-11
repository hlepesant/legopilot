-- Migration : suppression de la colonne provider_id de
-- organization_acme_provider_parameters (redondante : déductible via
-- organization_acme_providers.provider_id). Les FK composites sont
-- remplacées par des FK simples sur les PK ; la cohérence
-- paramètre/provider est contrôlée par l'application.
-- Rejouable.

BEGIN;

ALTER TABLE organization_acme_provider_parameters
  DROP CONSTRAINT IF EXISTS organization_acme_provider_pa_organization_provider_id_prov_key,
  DROP CONSTRAINT IF EXISTS organization_acme_provider_pa_provider_parameter_id_provid_fkey;

ALTER TABLE organization_acme_provider_parameters
  DROP COLUMN IF EXISTS provider_id;

ALTER TABLE organization_acme_providers
  DROP CONSTRAINT IF EXISTS organization_acme_providers_id_provider_id_key;

ALTER TABLE acme_provider_parameters
  DROP CONSTRAINT IF EXISTS acme_provider_parameters_id_provider_id_is_secret_key;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'organization_op_org_provider_fk') THEN
    ALTER TABLE organization_acme_provider_parameters ADD CONSTRAINT organization_op_org_provider_fk
      FOREIGN KEY (organization_provider_id) REFERENCES organization_acme_providers (id) ON DELETE CASCADE;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'organization_op_provider_param_fk') THEN
    ALTER TABLE organization_acme_provider_parameters ADD CONSTRAINT organization_op_provider_param_fk
      FOREIGN KEY (provider_parameter_id) REFERENCES acme_provider_parameters (id) ON DELETE RESTRICT;
  END IF;
END
$$;

DROP INDEX IF EXISTS organization_acme_provider_parameters_parameter_idx;
CREATE INDEX organization_acme_provider_parameters_parameter_idx
  ON organization_acme_provider_parameters (provider_parameter_id, is_secret);

COMMIT;
