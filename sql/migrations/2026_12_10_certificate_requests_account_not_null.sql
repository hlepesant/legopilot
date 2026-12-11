-- Migration : account_id devient obligatoire sur les demandes de certificats.
-- Aucune ligne existante n'a de account_id NULL au moment de l'application.
-- Rejouable.

BEGIN;

ALTER TABLE acme_certificate_requests ALTER COLUMN account_id SET NOT NULL;

COMMIT;
