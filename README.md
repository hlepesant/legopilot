<p align="center">
  <img src="logos/LetsgoPilot.png" alt="Logo Let'sgo Pilot" width="200">
</p>

<h1 align="center">Let'sgo Pilot</h1>

<p align="center">🇬🇧 <a href="README_us.md">English version</a> — une version anglaise de ce document existe.</p>

Application de gestion de certificats ACME (type Let's Encrypt) basée sur
[lego](https://go-acme.github.io/lego/) en **DNS-01** :

- création et administration d'**organisations** et d'**utilisateurs** ;
- configuration, par organisation, d'un **fournisseur DNS** (catalogue lego :
  252 providers) et de ses paramètres d'authentification (secrets chiffrés) ;
- gestion de **comptes ACME** par organisation : enregistrement auprès d'une
  autorité de certification, changement de clé (rollover), désinscription ;
- **demandes de certificats** (domaines + SANs) traitées en arrière-plan par
  un worker qui exécute `lego run`, avec renouvellement et révocation ;
- **clés API d'organisation** permettant à un système externe de télécharger
  un certificat et sa clé par un simple appel cURL authentifié.

L'interface web adapte les accès au rôle de l'utilisateur connecté : un
**administrateur** voit toutes les organisations et la page Administration
(référentiels : serveurs ACME, types de clé, catalogue des providers) ; un
**manager** atterrit sur la page de son organisation (tuiles Accounts, Users,
Providers, Certificates, Tokens) sans accès à l'Administration ; un **member**
n'accède qu'aux certificats de son organisation.

## Architecture

| Composant | Rôle | Accès |
|---|---|---|
| **Frontend** (`frontend/`) | SPA Vue 3 + Vite + Vue Router (style AdminLTE, thèmes clair/sombre mémorisés) : organisations, utilisateurs, comptes ACME, demandes/certificats, tokens. Sert aussi de terminaison `/api` en dev (proxy vers le backend). | http://localhost:5173 |
| **Backend** (`src/`, `config/`) | API Symfony 7.4 + API Platform 5 : CRUD des entités, JWT, validation, publication des messages métier vers RabbitMQ. Ne touche jamais le stockage lego. | http://localhost:8000/api (Swagger : `/api/docs`) |
| **PostgreSQL 17** | Base unique. Le schéma fait foi dans `sql/lego.sql` (Doctrine ne gère pas le schéma : pas de migrations Doctrine, cf. `sql/migrations/` pour les bases existantes). | hôte : `localhost:5433` |
| **RabbitMQ** | Bus entre le backend et le worker : un exchange/queue fanout par type d'opération asynchrone (voir le tableau des queues plus bas). UI de gestion : http://localhost:15672 (`lego`/`lego`). | `localhost:5672` |
| **Celery** (`celery/`) | Worker Python unique (lego **5.10.3** épinglé dans l'image). C'est lui qui exécute réellement lego (register, run/renew/revoke, keyrollover, unregister, recover, import), lit/écrit le volume `lego_data` (`/app/.lego` : comptes, certificats, archives) et met la base à jour. Ses variables d'environnement de provider sont lues en base et déchiffrées au moment de l'exécution. Un service **Celery Beat** séparé (`celery-beat`, instance unique) déclenche le scan hebdomadaire de renouvellement automatique. | logs : `docker compose logs -f celery celery-beat` |

Flux d'une opération asynchrone (création de certificat, par exemple) :

```text
Navigateur ──JWT──► Backend PHP ──publie──► RabbitMQ ──► Celery (lego run)
   ▲                      │                                    │
   │                      └──────── PostgreSQL ◄───────────────┘
   └────────── polling / refresh des statuts ──────────┘
```

Le backend et le worker partagent la même base ; le worker convertit chaque
message brut Symfony en tâche Celery interne (bridge `SymfonyBridgeStep`
dans `celery/tasks.py`), puis le relit en base par identifiant.

## Fonctionnement

### Organisations, utilisateurs, providers DNS

- Organisations **supprimées logiquement** (`status = 'deleted'`, masquées par
  l'API) ; seuls les administrateurs peuvent en créer.
- Utilisateurs actifs ou désactivés (un compte désactivé ne peut pas se
  connecter) ; rôles `admin`, `manager`, `member` (voir les accès ci-dessus) ;
  mots de passe hachés bcrypt, jamais retournés par l'API.
- Catalogue des providers DNS lego : chaque provider a un statut
  `enable`/`disable` (bouton Enable/Disable sur la page Administration des
  providers ; un provider désactivé n'est plus proposé lors de l'association
  à une organisation) ; par organisation, une configuration provider peut
  être associée à des valeurs de paramètres : les valeurs secrètes sont
  **chiffrées au repos** (libsodium secretbox, clé `APP_ENCRYPTION_KEY`
  partagée entre le backend et le worker).

### Comptes ACME

L'enregistrement ne persiste rien côté PHP : le formulaire publie un message
et le worker exécute `lego accounts register`, relit les fichiers du compte
et insère la ligne (`ready`, ou `error` après tentatives épuisées). Le compte
en attente reste visible dans la liste des comptes (marqué « (queue) »).
Pour un serveur avec **EAB** (ex. Actalis, ZeroSSL), l'inscription se fait
**sans adresse email** (`--email` omis, que certains serveurs rejettent) :
l'email par défaut `noemail@example.com` est pré-rempli et en lecture seule
dans les formulaires de création et d'import, et le worker récupère
l'adresse effective depuis l'`account.json` créé avant d'insérer la ligne.
Sur la liste, le survol d'un statut `error` affiche le dernier message
d'échec (champ `error`, exposé en lecture seule par l'API).

- **Rollover de clé** (bouton de la liste) : le compte passe en `pending`,
  le worker exécute `lego accounts keyrollover` (même type de clé), stocke la
  nouvelle clé et repasse le compte en `ready` + `updated_at` renseigné ;
  en cas d'échec, statut `error`.
- **Unregister** (bouton de la liste) : le worker restaure au besoin les
  fichiers `account.json`/`<email>.key` depuis `account_json`/`account_key`,
  puis exécute `lego accounts unregister --path /app/.lego` (désactivation
  chez la CA + archivage des fichiers) ; en cas de succès, la ligne du compte est **supprimée**
  de la base, en cas d'échec elle est conservée avec le statut
  `error`. Un compte utilisé par une demande de certificat est refusé
  (`409`).
- **Import** (bouton de la liste) : l'import d'un compte déjà enregistré
  chez la CA à partir de sa clé privée (collée dans le formulaire) —
  traitement asynchrone façon enregistrement, ligne insérée ensuite en
  `ready` ou `error`.
- **Compte `unregistered`** (lignes héritées d'un ancien comportement
  qui conservait la ligne) : la seule action proposée est **Delete**
  (suppression définitive : fichiers `.lego/accounts` puis ligne en
  base, via le worker). L'endpoint de recover
  (`POST /api/acme_accounts/{id}/recover`, restauration de la clé
  depuis la base + `lego accounts recover`) reste disponible via
  l'API pour les comptes encore actifs chez la CA, mais n'est plus
  exposé dans la liste — une désactivation CA est irréversible chez
  Let's Encrypt.

### Certificats

Une **demande** (`acme_certificate_requests`) décrit l'ordre ACME : domaine,
SANs, type de clé, compte ACME, provider DNS et organisation. À la création,
le worker exécute `lego run` en DNS-01 avec les paramètres du provider
déchiffrés depuis la base, puis stocke **le contenu** des fichiers produits
(`.crt`, `.issuer.crt`, `.key`, `.json`) dans la ligne `acme_certificates`
correspondante et passe la demande à `valid` (ou `error`).

Une demande peut accumuler **plusieurs certificats** (chaque renouvellement
ajoute une ligne ; les anciens contenus sont conservés) :

- **Renew** (page de détail) : émet un nouveau certificat
  (`lego run --renew-force`) sans toucher aux précédents ;
- **Renouvellement automatique** : chaque lundi à 03:00 UTC, un service
  Celery Beat séparé (`celery-beat`) vérifie les demandes `valid` dont le
  dernier certificat expire dans les 30 jours (`CERT_RENEWAL_THRESHOLD_DAYS`)
  et met en file leur renouvellement — même traitement que le bouton Renew,
  sans action dans l'UI ;
- **Revoke** (par ligne) : révocation réelle chez la CA
  (`lego certificates revoke`), puis statut `revoked` ; les boutons de
  visualisation/téléchargement disparaissent pour ces lignes, un bouton
  **Delete** permet alors de supprimer définitivement la ligne ;
- **Suppression de la demande** : si des certificats `valid` existent, ils
  sont d'abord révoqués (tâche asynchrone, demande en `processing`), puis la
  demande et ses certificats sont supprimés ; en cas d'échec de révocation,
  rien n'est supprimé.

La page de détail d'une demande affiche la demande (SANs, provider, compte,
statut, dates) et la liste de ses certificats (statut, émission, expiration),
avec l'affichage du contenu des fichiers en popup, le téléchargement d'une
archive ZIP de tous les fichiers du certificat, la révocation et la
suppression des certificats révoqués.

### Clés API et téléchargement cURL

Une **clé API** appartient à une organisation (statut `enable`/`disable`,
expiration optionnelle) et n'autorise que les **demandes explicitement
liées** (`api_key_certificate_requests`, avec clés étrangères composites
garantissant l'appartenance à la même organisation). Seul le SHA-256 du token
est stocké ; le token en clair n'est montré qu'à la création (depuis la
page organisation, bouton **Token** ; la page Administration sert à la
modération : activer/désactiver, supprimer).

Téléchargement, authentifié par l'en-tête `X-API-Key` (token invalide, absent,
désactivé ou expiré → `401` ; clé non liée à la demande → `403` ; aucun
certificat `valid` → `409`) :

```bash
# Archive ZIP complète du dernier certificat valide de la demande
curl -H "X-API-Key: <token>" http://localhost:8000/api/certificate-downloads/<requestId> -o certificate.zip

# Un fichier seul (?file=crt|issuer-crt|key|json)
curl -H "X-API-Key: <token>" "http://localhost:8000/api/certificate-downloads/<requestId>?file=key" -o certificate.key
```

Chaque téléchargement réussi incrémente le compteur `counter` de la clé et
met à jour `last_used_at` (visibles dans la liste des tokens). Le bouton
**cURL** sur chaque certificat valide de la page de détail affiche la commande
correspondante dans une popup.

## Files RabbitMQ et tâches Celery

| Queue | Tâche | Effet |
|---|---|---|
| `acme_accounts` | `tasks.register_acme_account` | `lego accounts register` puis insertion du compte |
| `acme_accounts_to_rollover` | `tasks.rollover_acme_account_key` | `lego accounts keyrollover`, nouvelle clé stockée en base |
| `acme_accounts_to_unregister` | `tasks.unregister_acme_account` | `lego accounts unregister`, suppression de la ligne en cas de succès |
| `acme_accounts_to_recover` | `tasks.recover_acme_account` | restauration de la clé depuis la base + `lego accounts recover`, statut `ready` |
| `acme_accounts_to_import` | `tasks.import_acme_account` | import d'un compte existant par sa clé privée (`lego accounts recover`), ligne insérée `ready`/`error` |
| `acme_accounts_to_delete` | `tasks.delete_acme_account_files` | suppression définitive : fichiers `.lego/accounts` puis ligne en base |
| `acme_certificate_requests` | `tasks.acme_certificate_requests` | `lego run` (création), insertion du certificat |
| `acme_certificates_to_renew` | `tasks.renew_certificate` | `lego run --renew-force`, nouveau certificat ajouté |
| `acme_certificates_to_revoke` | `tasks.revoke_certificate` | `lego certificates revoke`, statut `revoked` |
| `acme_certificate_requests_to_delete` | `tasks.delete_certificate_request` | révocation des certificats valides puis suppression de la demande |

## Démarrage

Prérequis : Docker avec Compose.

```bash
docker compose up --build -d
```

- Web UI : http://localhost:5173
- API : http://localhost:8000/api — Swagger UI : http://localhost:8000/api/docs
- RabbitMQ management : http://localhost:15672 (`lego`/`lego`)

La base PostgreSQL est initialisée au premier démarrage du volume depuis
`sql/lego.sql` (schéma + données de départ) et `sql/providers_seed.sql`
(catalogue lego). Pour réinitialiser :

```bash
docker compose down -v && docker compose up -d
```

Compte administrateur seedé : `hugues@example.com` / `changeme` (à changer).
Après modification de `celery/` : `docker compose build celery && docker compose up -d celery`.

## Variables d'environnement importantes

| Variable | Où | Rôle |
|---|---|---|
| `APP_ENCRYPTION_KEY` | backend **et** celery (interpolée depuis le `.env` du projet) | Chiffrement/déchiffrement des secrets des providers DNS (secretbox) |
| `APP_JWT_SECRET`, `APP_JWT_TTL` | backend | Signature et durée de vie des JWT de session |
| `DATABASE_URL` | backend, celery | Base PostgreSQL |
| `MESSENGER_TRANSPORT_DSN` / `CELERY_BROKER_URL` | backend, celery | Connexion RabbitMQ |
| `LEGO_DNS_RESOLVERS` | celery | Résolveurs publics pour les contrôles de propagation DNS-01 (`1.1.1.1:53,8.8.8.8:53` par défaut : le résolveur Docker intégré met en cache les `NXDOMAIN` de `_acme-challenge`) |
| `LEGO_BINARY`, `LEGO_MAX_ATTEMPTS`, `LEGO_RETRY_DELAY_SECONDS`, `LEGO_TIMEOUT_SECONDS`, `LEGO_RUN_TIMEOUT_SECONDS` | celery | Exécution lego (tentatives, délais, timeouts) |

## Modèle de données (résumé)

```text
organizations (id, name UNIQUE, status active|deleted, created_at)
users         (organization_id FK, username/email UNIQUE, password hash,
               role admin|manager|member, status active|disabled)
acme_providers (code, name, status enable|disable) + acme_provider_parameters
                                              -- catalogue lego (252 providers)
organization_acme_providers (+ parameters)  -- config DNS par organisation ;
                                              -- secrets chiffrés (value XOR encrypted_value)
acme_servers (shortcode, directory_url/api, status enable|disable,
              eab = EAB requis à l'inscription)
acme_key_types (type EC256/RSA2048…, status enable|disable)
acme_accounts (organization, key_type, server, email, accepttos,
               status pending|ready|error|unregistered, account_json, account_key,
               eab_kid, eab_hmac chiffré, error = dernier message d'échec,
               created_at, updated_at = dernier rollover de clé)
acme_certificate_requests (organization, organization_provider, account,
               domain, sans[], key_type, status pending|processing|valid|error)
acme_certificates (certificate_request_id FK, status valid|expired|revoked,
               storage_path, issued_at, expires_at,
               crt_content, issuer_crt_content, key_content, json_content)
api_keys      (organization, created_by, name, key_hash UNIQUE,
               status enable|disable, expires_at, last_used_at,
               counter = nombre de téléchargements réussis)
api_key_certificate_requests (api_key, certificate_request, organization_id)
```

Détail complet et source de vérité : `sql/lego.sql` ; changements pour bases
existantes dans `sql/migrations/` (à appliquer manuellement, cf. en-têtes).

## Endpoints principaux

| Méthode | URI | Description |
|---|---|---|
| POST | `/api/login` | Email + mot de passe → JWT |
| GET | `/api/me` | Utilisateur courant |
| CRUD | `/api/organizations`, `/api/users` | Organisations / utilisateurs |
| GET/POST/PATCH/DELETE | `/api/providers` | Catalogue lego (avec statut `enable`/`disable`, activable via PATCH) |
| GET/POST | `/api/provider_parameters` | Paramètres des providers du catalogue |
| CRUD | `/api/organization_providers`, `/api/organization_provider_parameters` | Configuration DNS par organisation |
| CRUD | `/api/acme_servers`, `/api/acme_key_types` | Référentiels CA / types de clé (avec statut) |
| GET/POST/DELETE | `/api/acme_accounts` (+ `rollover-key`, `recover`, `import`) | Comptes ACME ; création/rollover/recover/import via queue, désinscription asynchrone puis suppression de la ligne en cas de succès, suppression définitive d'un compte déjà désinscrit via queue |
| GET | `/api/pending_acme_accounts` | Comptes en attente dans les queues (affichage « pending » de la liste) |
| CRUD | `/api/certificate_requests` (+ `POST …/{id}/renew`) | Demandes de certificats ; renouvellement asynchrone |
| CRUD | `/api/certificates` (+ `POST …/{id}/revoke`, `GET …/{id}/download/{file}`, `GET …/{id}/download-archive`) | Certificats émis |
| CRUD | `/api/api_keys`, `/api/api_key_certificate_requests` | Clés API d'organisation et leurs liaisons |
| GET | `/api/certificate-downloads/{requestId}` | Téléchargement authentifié par clé API (`X-API-Key`) |

Toutes les routes (sauf `/api/login`, `/api/docs` et les téléchargements par
clé API) exigent un JWT (`Authorization: Bearer …`). Voir le Swagger UI pour
le détail des champs.

## Tests

```bash
docker compose exec php php bin/phpunit
```

Les tests fonctionnels utilisent la base `lego_test` et un transport Messenger
en mémoire (aucun RabbitMQ requis). Le worker Celery n'a pas de suite automatisée
dans le dépôt ; son comportement est couvert par les revues de code et des
tests manuels documentés dans `celery/README.md`.

## Structure du projet

```text
frontend/                 Application Vue 3 (page par écran, API dans src/api.js)
src/Entity/               Entités Doctrine = ressources API Platform
src/State/                Processors custom (publication RabbitMQ, hachage, suppressions)
src/Message/              DTO publiés vers le worker (JSON)
src/Controller/           Endpoints non-CRUD (téléchargements, renew/revoke/rollover, statut…)
src/Encryption/           Chiffrement des secrets des providers (libsodium)
celery/                   Worker Celery : tasks.py (bridge + tâches), un module par opération
sql/lego.sql              Schéma PostgreSQL de référence + données initiales
sql/migrations/           Migrations pour bases existantes
sql/providers_seed.sql    Catalogue généré des providers DNS lego
tools/                    Génération du catalogue (scraper de la doc lego)
config/packages/          Configuration Symfony/API Platform/Messenger/Sécurité
rabbitmq/                 Définitions RabbitMQ pré-déclarées
tests/Api/                Tests fonctionnels API
```

## Notes d'exploitation

- **Logs lego** : `docker compose logs -f celery` (la commande exécutée et sa
  sortie sont journalisées ; les valeurs secrètes des providers ne le sont jamais).
- **Stockage lego** : le volume `lego_data` contient comptes, certificats et
  archives du worker ; les contenus essentiels sont aussi stockés en base
  (`account_key`, `*_content` des certificats), ce qui permet au worker de
  restaurer les fichiers manquants avant un rollover/une révocation/unregister.
- **Resynchronisation du schéma** : `sql/lego.sql` ne crée que les objets
  manquants ; sur une base existante, appliquer le script correspondant de
  `sql/migrations/` au lieu de recréer le volume.
