-- Migration : ajout du statut aux comptes ACME.
-- Valeur par défaut "pending" pour les comptes existants et les nouveaux.
-- Rejouable.

BEGIN;

ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS status varchar(20) NOT NULL DEFAULT 'pending';

COMMIT;
