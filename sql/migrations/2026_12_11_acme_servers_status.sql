-- Migration : ajout du statut aux serveurs ACME.
-- Valeur par défaut "disable" pour les serveurs existants et les nouveaux.
-- Rejouable.

BEGIN;

ALTER TABLE acme_servers ADD COLUMN IF NOT EXISTS status varchar(10) NOT NULL DEFAULT 'disable';

COMMIT;
