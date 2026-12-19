-- Migration : ajout du statut aux types de clé ACME.
-- Valeur par défaut "disable" pour les types existants et les nouveaux,
-- comme pour acme_servers : l'activation se fait depuis la page
-- d'administration des types de clé.
-- Rejouable.

BEGIN;

ALTER TABLE acme_key_types ADD COLUMN IF NOT EXISTS status varchar(10) NOT NULL DEFAULT 'disable';

COMMIT;
