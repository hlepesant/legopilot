-- Migration : External Account Binding (EAB) pour les comptes ACME.
-- acme_servers.eab    : le serveur exige l'EAB à l'enregistrement
--                       (meta.externalAccountRequired de son directory).
-- acme_accounts.eab_kid / eab_hmac : credentials EAB du compte ;
--                       eab_hmac stocke le HMAC chiffré (secretbox,
--                       même format que les secrets des providers).
-- Rejouable.

BEGIN;

ALTER TABLE acme_servers ADD COLUMN IF NOT EXISTS eab boolean NOT NULL DEFAULT false;
UPDATE acme_servers SET eab = true
  WHERE shortcode IN ('actalis', 'digicert', 'freessl', 'globalsign',
                      'googletrust', 'googletrust-staging', 'litessl',
                      'sectigo', 'sectigoev', 'sectigoov', 'zerossl');

ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS eab_kid text;
ALTER TABLE acme_accounts ADD COLUMN IF NOT EXISTS eab_hmac bytea;

COMMIT;
