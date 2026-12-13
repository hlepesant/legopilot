-- Migration : ajout de la Directory URL aux serveurs ACME.
-- Valeurs relevées dans https://go-acme.github.io/lego/advanced/caservers/
-- Rejouable.

BEGIN;

ALTER TABLE acme_servers ADD COLUMN IF NOT EXISTS directory_url text;

UPDATE acme_servers AS s
SET directory_url = v.directory_url
FROM (VALUES
  ('actalis', 'https://acme-api.actalis.com/acme/directory'),
  ('digicert', 'https://one.digicert.com/mpki/api/v1/acme/v2/directory'),
  ('freessl', 'https://acmepro.freessl.cn/v2/DV'),
  ('globalsign', 'https://emea.acme.atlas.globalsign.com/directory'),
  ('googletrust', 'https://dv.acme-v02.api.pki.goog/directory'),
  ('googletrust-staging', 'https://dv.acme-v02.test-api.pki.goog/directory'),
  ('letsencrypt', 'https://acme-v02.api.letsencrypt.org/directory'),
  ('letsencrypt-staging', 'https://acme-staging-v02.api.letsencrypt.org/directory'),
  ('litessl', 'https://acme.litessl.com/acme/v2/directory'),
  ('peeringhub', 'https://stica.peeringhub.io/acme'),
  ('sslcomecc', 'https://acme.ssl.com/sslcom-dv-ecc'),
  ('sslcomrsa', 'https://acme.ssl.com/sslcom-dv-rsa'),
  ('sectigo', 'https://acme.sectigo.com/v2/DV'),
  ('sectigoev', 'https://acme.sectigo.com/v2/EV'),
  ('sectigoov', 'https://acme.sectigo.com/v2/OV'),
  ('zerossl', 'https://acme.zerossl.com/v2/DV90')
) AS v(shortcode, directory_url)
WHERE s.shortcode = v.shortcode;

COMMIT;
