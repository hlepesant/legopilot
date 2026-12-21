-- Proposition : clés API d'organisation pour le téléchargement de
-- certificats (et de leur clé) via cURL, authentifié par clé API.
--
-- Modèle :
--   organizations 1──N api_keys N──N acme_certificate_requests
--   (via api_key_certificate_requests)
--
-- Une clé appartient à une organisation et n'autorise que les demandes
-- de certificats explicitement liées dans api_key_certificate_requests.
-- Les clés étrangères composites (id, organization_id) garantissent en
-- base que la clé et la demande liées appartiennent à la même
-- organisation : une liaison inter-organisations est impossible.
--
-- La validité du certificat ne peut pas être une FK : elle est vérifiée
-- au moment du téléchargement (certificat le plus récent de la demande
-- avec status = 'valid'), ainsi que le statut 'enable' de la clé et
-- son expiration éventuelle.
--
-- Seul le hash SHA-256 (hex) du token est stocké (key_hash) ; le token
-- en clair n'est présenté qu'à la création.
-- Rejouable.
--
-- La junction porte un id identité (plus simple à mapper côté Doctrine)
-- avec unicité du couple (api_key_id, certificate_request_id).

BEGIN;

-- Cible des FK composites : (id, organization_id) unique sur les demandes.
DO $$
BEGIN
    ALTER TABLE acme_certificate_requests
        ADD CONSTRAINT acme_certificate_requests_id_organization_id_key
        UNIQUE (id, organization_id);
EXCEPTION WHEN duplicate_object THEN NULL;
END $$;

CREATE TABLE IF NOT EXISTS api_keys (
  id              integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id integer     NOT NULL REFERENCES organizations (id) ON DELETE CASCADE,
  created_by_id   integer     REFERENCES users (id) ON DELETE SET NULL,
  name            text        NOT NULL,
  key_hash        text        NOT NULL UNIQUE,
  status          varchar(10) NOT NULL DEFAULT 'disable'
                    CHECK (status IN ('enable', 'disable')),
  expires_at      timestamptz,          -- null = pas d'expiration
  last_used_at    timestamptz,          -- mis à jour à chaque appel authentifié réussi
  counter         integer     NOT NULL DEFAULT 0,  -- nombre de téléchargements réussis
  created_at      timestamptz NOT NULL DEFAULT now(),
  updated_at      timestamptz,
  UNIQUE (id, organization_id)          -- cible des FK composites ci-dessous
);
CREATE INDEX IF NOT EXISTS api_keys_organization_id_idx ON api_keys (organization_id);

CREATE TABLE IF NOT EXISTS api_key_certificate_requests (
  id                      integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  api_key_id              integer NOT NULL,
  certificate_request_id  integer NOT NULL,
  organization_id         integer NOT NULL,
  created_at              timestamptz NOT NULL DEFAULT now(),
  UNIQUE (api_key_id, certificate_request_id),
  FOREIGN KEY (api_key_id, organization_id)
    REFERENCES api_keys (id, organization_id) ON DELETE CASCADE,
  FOREIGN KEY (certificate_request_id, organization_id)
    REFERENCES acme_certificate_requests (id, organization_id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS api_key_certificate_requests_request_idx
  ON api_key_certificate_requests (certificate_request_id);

COMMIT;
