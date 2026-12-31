# Worker Celery / RabbitMQ

<p align="center">🇬🇧 <a href="README_us.md">English version</a> — une version anglaise de ce document existe.</p>

Ce répertoire contient le code Python du **worker Celery unique**
(service `celery` de `compose.yaml`, un seul conteneur) :

- `tasks.py` : application Celery, les tâches (une par type de traitement)
  et le consumer-step qui convertit les messages bruts Symfony en tâches ;
- `account_registration.py` : logique d'enregistrement d'un compte ACME
  (lookup catalogue, commande lego, lecture JSON/clé, insertion) ;
- `account_deletion.py` : suppression définitive d'un compte désinscrit
  (fichiers `.lego/accounts` puis ligne en base) ;
- `account_import.py` : import d'un compte existant depuis une clé
  privée fournie (restauration du fichier clé + `lego accounts recover`) ;
- `account_recovery.py` : restauration de la clé privée depuis la base +
  `lego accounts recover` ;
- `account_unregistration.py` : désinscription d'un compte ACME lego
  (`lego accounts unregister`, suppression de la ligne en cas de succès) ;
- `account_key_rollover.py` : changement de clé privée d'un compte
  (`lego accounts keyrollover`, nouvelle clé stockée en base) ;
- `certificate_creation.py` : création d'un certificat lego pour une
  demande persistée (résolution compte/provider, déchiffrement des
  paramètres DNS, commande `lego run`, insertion du certificat) ;
- `certificate_revocation.py` : révocation d'un certificat lego
  (commande `lego certificates revoke`, statut `revoked` en base) ;
- `certificate_renewal_scan.py` : scan hebdomadaire de renouvellement
  automatique (sélection et revendication atomique des demandes dont le
  dernier certificat expire dans le seuil configuré) ;
- `certificate_request_deletion.py` : révocation des certificats
  valides d'une demande puis suppression de la demande et de ses
  certificats ;
- `requirements.txt` : dépendances Python (`celery`, `psycopg[binary]`,
  `PyNaCl` pour déchiffrer les secrets, `cryptography` pour parser les
  certificats) ;
- `Dockerfile` : image `python:alpine` du service `celery` (binaire lego
  officiel épinglé 5.10.3 inclus), volume `lego_data` pour `/app/.lego`.

## Queues et tâches

Symfony publie des messages bruts (JSON du DTO, pas le protocole Celery).
Le consumer-step `SymfonyBridgeStep` (dans `tasks.py`) s'abonne aux queues
métier, valide chaque payload, le convertit en tâche Celery publiée sur la
queue interne `celery`, puis acquitte le message brut :

| Queue RabbitMQ            | Tâche Celery                        | Traitement |
|---------------------------|-------------------------------------|------------|
| `acme_accounts`           | `tasks.register_acme_account`       | Enregistrement lego + insertion en base |
| `acme_accounts_to_unregister` | `tasks.unregister_acme_account` | Désinscription lego du compte, suppression de la ligne en cas de succès |
| `acme_accounts_to_recover` | `tasks.recover_acme_account` | restauration de la clé + `lego accounts recover`, statut `ready` |
| `acme_accounts_to_import` | `tasks.import_acme_account` | import d'un compte existant par sa clé privée (`lego accounts recover`), ligne insérée `ready`/`error` |
| `acme_accounts_to_delete` | `tasks.delete_acme_account_files` | suppression définitive (fichiers puis ligne en base) |
| `acme_accounts_to_rollover` | `tasks.rollover_acme_account_key` | Changement de clé privée du compte + stockage en base |
| `acme_certificate_requests` | `tasks.acme_certificate_requests` | Création lego d'un certificat + insertion en base |
| `acme_certificates_to_revoke` | `tasks.revoke_certificate`   | Révocation lego d'un certificat + statut `revoked` |
| `acme_certificates_to_renew` | `tasks.renew_certificate`    | Renouvellement lego (`--renew-force`), nouvelle ligne certificat |
| *(Celery Beat, lundi 03:00 UTC)* | `tasks.schedule_certificate_renewals` | Scan hebdomadaire : met en file les renouvellements des certificats expirant dans le seuil (voir « Renouvellement des certificats ») |
| `acme_certificate_requests_to_delete` | `tasks.delete_certificate_request` | Révocation des certificats valides puis suppression de la demande |

Un message brut invalide (JSON illisible, champs invalides) est rejeté sans
réinjection ; si la publication de la tâche échoue, le message brut est
réinjecté.

## Traitement des demandes de création de comptes

Le formulaire de création d'un compte ACME **n'écrit rien en base de
données**. À la validation, Symfony publie un message
`App\Message\AcmeAccountRegistrationRequested` (voir
`../src/Message/AcmeAccountRegistrationRequested.php`) sur l'exchange fanout
`acme_accounts`, routé vers la queue durable du même nom (transport
Messenger `acme_accounts`, voir `../config/packages/messenger.yaml`).
Le `POST /api/acme_accounts` répond `201` avec un DTO dont `id` est `null`
(voir `../src/Dto/AcmeAccountRegistrationResponse.php`) : l'id n'existe
qu'après insertion par la tâche.

Le corps du message contient les données du formulaire, par identifiants
numériques :

```json
{"organizationId": 1, "keyTypeId": 2, "serverId": 3, "email": "nom@example.com", "acceptTos": true}
```

Tant que le compte n'est pas inséré en base, la demande en attente est
visible dans la liste des comptes du frontend : l'endpoint
`GET /api/pending_acme_accounts` inspecte **sans consommer** (API
Management RabbitMQ, `ack_requeue_true`) la queue `acme_accounts` (pas
encore convertie par le bridge) **et** la queue de visibilité
`acme_accounts_pending` — le bridge y publie une copie corrélée de chaque
demande dès la conversion en tâche, et la tâche supprime sa copie quand
elle se termine ; cette copie reste lisible pendant toute l'exécution,
quand le message brut (déjà acquitté) et le message de tâche (non
acquitté) sont invisibles aux peeks. Les réponses portent le statut
`pending` ; le frontend les fusionne avec les comptes issus de la table
`acme_accounts` (marquées « (queue) », non supprimables).

La tâche `tasks.register_acme_account` (`account_registration.py`) :

1. **Résolution du catalogue** : les identifiants numériques sont résolus
   en libellés (`key_type`, `server_shortcode`, `directory_api`) et
   l'existence de l'organisation est vérifiée, avant tout enregistrement.
2. **Enregistrement ACME** : la commande suivante est exécutée (sans shell),
   avec les valeurs résolues, et sa sortie est affichée dans les logs :

   ```text
   lego accounts register --accept-tos --email <email> --key-type <key_type> --server <server_shortcode>
   ```

   `--accept-tos` n'est passé que si le formulaire a accepté les TOS ;
   sinon, l'enregistrement est impossible, la commande n'est pas exécutée
   et rien n'est inséré. Si des credentials EAB (`eabKid`/`eabHmac`) sont
   présents dans le message, `--eab --eab.kid … --eab.hmac …` est ajouté
   (HMAC court-circuité dans les logs) et le HMAC est stocké **chiffré**
   dans `acme_accounts.eab_hmac`. Le binaire (`LEGO_BINARY`, défaut `lego`) est
   limité par `LEGO_TIMEOUT_SECONDS` (défaut 120 s par tentative). En cas
   d'échec (code de retour non nul, délai dépassé, binaire absent), la
   commande est retentée jusqu'à `LEGO_MAX_ATTEMPTS` exécutions au total
   (défaut : 3), espacées de `LEGO_RETRY_DELAY_SECONDS` (défaut : 20 s).
3. **Lecture des fichiers du compte** : après la commande, le JSON du
   compte (`load_account_json`) et sa clé privée (`load_account_key`) sont
   lus sous `<LEGO_PATH>/accounts/` (défaut `/app/.lego/accounts/`) :
   JSON cherché d'abord sous `<server_shortcode>/<email>/account.json`,
   puis sous le dossier réel de lego nommé d'après l'hôte du serveur CA
   (par ex. `acme-staging-v02.api.letsencrypt.org/<email>/account.json`) ;
   clé lue à l'emplacement exact
   `<directory_api>/<email>/<email>.key` (repli sur la recherche par hôte
   si `directory_api` est absent).
4. **Insertion en base** (`insert_account`) : la ligne est insérée dans
   `acme_accounts` avec le statut `ready` si lego a réussi, ou `error` si
   toutes les tentatives ont échoué, avec le JSON lu dans `account_json`
   et la clé dans `account_key` (s'ils existent), en une seule instruction
   `INSERT ... RETURNING` dont les libellés viennent des trois `INNER
   JOIN` des tables catalogue. Aucun `acme_accounts.id` n'est référencé.
5. **Issue de la tâche** : succès ou épuisement des tentatives lego (ligne
   `error` insérée) → la tâche réussit et le message est acquitté. Échecs
   permanents (TOS refusées, catalogue introuvable, rejet FK à
   l'insertion) → la tâche retourne un statut `rejected` sans rien
   insérer. Fichiers du compte introuvables/illisibles après un lego
   réussi ou erreur BDD transitoire → la tâche est retentée après
   `LEGO_RETRY_DELAY_SECONDS` (sans nombre maximal de retentées).

Attention : si le worker meurt entre l'enregistrement lego (ou
l'insertion) et l'acquittement de la tâche, elle sera retentée —
l'enregistrement et l'insertion peuvent alors créer une seconde ligne
identique (aucune contrainte d'unicité ne l'empêche).

## Désinscription des comptes ACME

Le conteneur PHP ne peut pas exécuter lego : la suppression d'un
compte depuis la page des comptes (`DELETE /api/acme_accounts/{id}`)
publie donc un message `{"accountId": ...}` dans la queue
`acme_accounts_to_unregister` **sans supprimer la ligne** (409 si le
compte est utilisé par une demande de certificat). La tâche
`tasks.unregister_acme_account` (`account_unregistration.py`, binaire
lego >= 5.10) charge le compte en base puis exécute :

```text
lego accounts unregister --account-id <email> --email <email>
    --server <directory_url ou shortcode>
    --key-type <type de clé du compte> --path <LEGO_PATH>
```

en répondant `y` au prompt interactif de confirmation sur stdin.
Lego désactive le compte chez la CA et archive ses fichiers dans
`<LEGO_PATH>/archives/accounts/`. La commande est retentée jusqu'à
`LEGO_MAX_ATTEMPTS` fois (défaut 3, espacées de
`LEGO_RETRY_DELAY_SECONDS`) :

- **succès** (ou compte déjà désactivé signalé par la CA) : la ligne
  `acme_accounts` est **supprimée** ;
- **échec** : la ligne est conservée avec le statut `error`, et la
  désinscription peut être relancée depuis la page des comptes.

Un compte déjà absent de la base est un succès immédiat (idempotent).

## Récupération et suppression définitive d'un compte désinscrit

Sur un compte `unregistered` (ligne héritée, conservée par un ancien
comportement), la seule action proposée dans la liste est **Delete** ;
le recover reste disponible via l'API :

- **Recover** (`POST /api/acme_accounts/{id}/recover`, queue
  `acme_accounts_to_recover`, tâche `tasks.recover_acme_account`,
  module `account_recovery.py`) : la clé privée stockée en base est
  restaurée dans
  `<LEGO_PATH>/accounts/<directory_api>/<email>/<email>.key` (mode
  `0600`), puis le worker exécute `lego accounts recover` en répondant
  `y` au prompt :

  ```text
  lego accounts recover --account-id <email> --email <email>
      --server <directory_url ou shortcode>
      --key-type <type de clé du compte>
      --private-key <chemin de la clé restaurée> --path <LEGO_PATH>
  ```

  En cas de succès, les données du compte relues sur le disque sont
  stockées en base et le statut repasse à `ready` (PENDING pendant
  l'opération côté API). En cas d'échec après toutes les tentatives,
  le statut est restauré à `unregistered`. Attention : un compte
  désactivé chez la CA (via `unregister`) ne peut pas être « réactivé »
  par recover chez Let's Encrypt (`403 … is deactivated`) — recover
  sert aux comptes encore actifs dont les fichiers ont été perdus.

- **Delete** (`DELETE /api/acme_accounts/{id}` sur un compte
  `unregistered`, queue `acme_accounts_to_delete`, tâche
  `tasks.delete_acme_account_files`, module `account_deletion.py`) :
  suppression définitive — les fichiers du compte sous
  `<LEGO_PATH>/accounts/<directory_api>/<email>/` sont supprimés
  (tolérance aux fichiers absents, suppression idempotente), puis la
  ligne `acme_accounts` est supprimée. Le refus `409` pour un compte
  utilisé par une demande s'applique aux deux actions.

## Import d'un compte ACME

Le bouton **Import account** de la page des comptes d'une organisation
ouvre un formulaire (email, serveur activé, type de clé activé, clé privée
PEM collée). La soumission publie
`{"organizationId": ..., "keyTypeId": ..., "serverId": ..., "email": ...,
"privateKey": ...}` sur la queue `acme_accounts_to_import` sans rien
persister (modèle de l'enregistrement). La tâche
`tasks.import_acme_account` (`account_import.py`) écrit la clé dans
`<LEGO_PATH>/accounts/<directory_api>/<email>/<email>.key` (mode `0600`),
exécute `lego accounts recover` avec ce fichier (prompt confirmé sur
stdin, mêmes tentatives que l'enregistrement), relit les fichiers du compte
sauvegardés par lego et insère la ligne (`ready`, ou `error` si toutes les
tentatives échouent). La clé privée n'est jamais journalisée.

`recover` **résout** un compte existant par sa clé (only-return-existing) :
une clé inconnue de la CA échoue (`accountDoesNotExist`) et donne une ligne
en `error` — l'import vise les comptes déjà enregistrés auprès du serveur
choisi.

## Création des certificats

À la différence des comptes, la demande de certificat est **persistée en
base** par Symfony (`acme_certificate_requests`, statut `pending`) avant
la publication du message `CertificateRequestCreated` sur l'exchange
fanout `acme_certificate_requests`. Le message n'est donc qu'une
notification (`requestId`, domaine, SANs, type de clé…) : la tâche
`tasks.acme_certificate_requests` (`certificate_creation.py`) relit la
demande en base par `requestId`, avec jointures sur le compte ACME
associé, son serveur et le provider DNS configuré pour l'organisation.

La tâche :

1. **Idempotence / états terminaux** : si un certificat existe déjà pour
   la demande, la tâche réussit sans relancer lego (rejeu après perte
   d'acquittement) et repasse la demande à `valid` si besoin ; une
   demande déjà en `error` est terminale et n'est pas retraitée.
2. **Gardes permanentes** : compte ACME non `ready`, TOS non acceptées,
   type de clé ou domaine invalide, email/serveur/provider manquant →
   la demande passe à `error`, aucun certificat n'est créé.
3. **Paramètres DNS** : tous les paramètres du catalogue du provider sont
   joints aux valeurs configurées pour l'organisation (ce qui détecte
   aussi les paramètres requis jamais configurés). Les valeurs en clair sont
   prises telles quelles ; les secrets sont déchiffrés depuis
   `encrypted_value` (format libsodium secretbox du côté PHP : nonce de
   24 octets + ciphertext, clé = SHA-256 de `APP_ENCRYPTION_KEY` —
   déchiffrement PyNaCl). Un paramètre requis vide/absent est un échec
   permanent (`error`) ; les optionnels vides sont ignorés. Les valeurs
   ne sont transmises qu'en variables d'environnement du sous-processus
   lego, jamais en ligne de commande ni dans les logs.
4. **Création** : la demande passe à `processing`, puis la commande
   suivante est exécutée (avec les valeurs résolues, sans shell) :

   ```text
   lego run --accept-tos --email <email du compte> --server <shortcode>
       --dns <code du provider> --key-type <EC256|…> --path <LEGO_PATH>
       --force-cert-domains --dns.resolvers <résolveurs>
       -d <domaine> -d <san1> …
   ```

   `--dns.resolvers` vaut par défaut `1.1.1.1:53,8.8.8.8:53`
   (`LEGO_DNS_RESOLVERS`) : dans Docker, le résolveur intégré
   (`127.0.0.11`) met en cache négatif le `NXDOMAIN` de
   `_acme-challenge` observé pendant la localisation de la zone, et les
   contrôles de propagation DNS-01 contre ce résolveur échouent toujours
   par timeout. `--force-cert-domains` garantit que si un certificat existe déjà sur
   le disque pour le même nom avec d'autres domaines, le nouveau
   certificat couvre exactement les domaines demandés (au lieu d'une
   union), et qu'un rejeu de la tâche avec les mêmes domaines est un
   succès sans réémission. Comme pour l'enregistrement de compte, la
   commande est retentée jusqu'à `LEGO_MAX_ATTEMPTS` exécutions
   (défaut 3), espacées de `LEGO_RETRY_DELAY_SECONDS` (défaut 20 s),
   chaque tentative étant limitée par `LEGO_RUN_TIMEOUT_SECONDS`
   (défaut 600 s, séparé du timeout des comptes car la propagation
   DNS-01 prend souvent plusieurs minutes).
5. **Lecture et insertion** : après un run réussi, le certificat est
   cherché sous `<LEGO_PATH>/certificates/` (d'abord
   `<premier domaine sanitisé>.crt` — `*` devient `_` pour les
   wildcards — puis les autres `.crt`, correspondance exacte sur les
   SANs), ses dates d'émission/expiration sont extraites du PEM
   (bibliothèque `cryptography`), et la ligne `acme_certificates`
   (`storage_path` = chemin du `.crt`) ainsi que le passage de la
   demande à `valid` sont écrits en une seule transaction
   (`ON CONFLICT DO NOTHING` sur le rejeu). Si le run réussit mais que
   le fichier est introuvable/illisible, la tâche est retentée après
   `LEGO_RETRY_DELAY_SECONDS` (sans nombre maximal) et la demande reste
   `processing`.
6. **Échec définitif** : si toutes les tentatives lego échouent, la
   demande passe à `error` et aucun certificat n'est inséré ; la tâche
   réussit (message acquitté).

## Révocation des certificats

Le bouton **Revoke** de la page de détail d'une demande appelle
`POST /api/certificates/{id}/revoke`, qui publie
`{"certificateId": ...}` sur la queue `acme_certificates_to_revoke`
(202 Accepted ; 409 si le certificat n'est pas `valid`). La tâche
`tasks.revoke_certificate` (`certificate_revocation.py`) :

1. charge le certificat joint à sa demande, son compte ACME (email,
   type de clé du compte) et son serveur — un certificat déjà
   `revoked` est un succès immédiat (idempotent), un statut autre que
   `valid` est rejeté ;
2. restaure les fichiers `<nom>.crt`/`<nom>.key` depuis les colonnes
   `crt_content`/`key_content` si lego les a archivés/absents
   (clé écrite en `0600`) ;
3. exécute, avec les mêmes tentatives que la création
   (`LEGO_MAX_ATTEMPTS`, `LEGO_RETRY_DELAY_SECONDS`,
   `LEGO_TIMEOUT_SECONDS`) :

   ```text
   lego certificates revoke --email <email du compte>
       --server <shortcode> --key-type <type de clé du compte>
       --path <LEGO_PATH> --cert.name <nom du certificat>
   ```

   Une réponse « already revoked » de la CA compte comme un succès ;
4. seulement après le succès de lego, passe la ligne à `revoked`
   (les contenus stockés sont conservés pour l'historique et les
   téléchargements). Si toutes les tentatives échouent, le statut
   reste `valid` et la tâche retourne un résultat `error`.

## Renouvellement des certificats

Le bouton **Renew** de la page de détail d'une demande appelle
`POST /api/certificate_requests/{id}/renew` : 409 si un traitement est
déjà en cours (`processing`, statut posé par l'endpoint) ou si la
demande n'a encore aucun certificat, sinon publication de
`{"requestId": ..., "requestedAt": ...}` sur la queue
`acme_certificates_to_renew` (202 Accepted). La tâche
`tasks.renew_certificate` réutilise le traitement de création en mode
renouvellement :

- `lego run … --renew-force --no-random-sleep` émet un nouveau
  certificat même si l'existant n'est pas encore dû ;
- le nouveau certificat est **ajouté** comme nouvelle ligne (l'ancien
  et ses contenus stockés sont conservés) et la demande repasse à
  `valid` ;
- un rejeu du même message (certificat créé après `requestedAt`)
  ne réémet pas ;
- en cas d'échec, l'ancien certificat est conservé tel quel et la
  demande est restaurée à `valid` (jamais `error` pour un
  renouvellement).

**Renouvellement automatique** : le service `celery-beat` (instance
unique, schedule persisté sur le volume `celery_beat_data`) déclenche
chaque lundi à 03:00 UTC la tâche
`tasks.schedule_certificate_renewals`
(`certificate_renewal_scan.py`). Elle sélectionne les demandes
`valid` dont le dernier certificat (non révoqué) expire dans
`CERT_RENEWAL_THRESHOLD_DAYS` jours (défaut 30 ; les certificats déjà
expirés sont inclus, un lundi manqué est rattrapé au suivant), avec un
compte `ready` ayant accepté les TOS, les revendique atomiquement
(`valid` → `processing`, comme l'endpoint manuel) puis publie la même
tâche `tasks.renew_certificate` que le bouton **Renew**
(lot borné par `CERT_RENEWAL_BATCH_SIZE`, défaut 50, échéance la plus
proche d'abord). En échec de publication, la revendication est
relâchée et le scan est retenté.

## Suppression des demandes de certificats

Supprimer une demande qui possède encore des certificats `valid`
(DELETE `/api/certificate_requests/{id}`) ne supprime rien
immédiatement : PHP marque la demande `processing` et publie
`{"requestId": ...}` sur la queue
`acme_certificate_requests_to_delete`. La tâche
`tasks.delete_certificate_request`
(`certificate_request_deletion.py`) révoque d'abord chaque certificat
encore valide chez la CA (même traitement que le bouton Revoke,
fichiers restaurés depuis les contenus stockés), puis supprime en une
transaction les lignes `acme_certificates` et la demande. Si une
révocation échoue, la suppression est abandonnée (rien n'est supprimé,
le statut d'origine est restauré) et peut être relancée. Une demande
sans certificat valide est supprimée directement par PHP, comme
avant.

## Changement de clé d'un compte (rollover)

Le bouton **Rollover key** de la page des comptes (confirmation
préalable) appelle `POST /api/acme_accounts/{id}/rollover-key`
(409 si le compte n'est pas `ready`) : PHP publie
`{"accountId": ...}` sur la queue `acme_accounts_to_rollover` et passe
le compte à `pending`. La tâche `tasks.rollover_acme_account_key`
(`account_key_rollover.py`) restaure au besoin les fichiers du compte
depuis les contenus stockés en base, répond `y` au prompt de lego et
exécute, avec les mêmes tentatives que l'enregistrement :

```text
lego accounts keyrollover --account-id <email> --email <email>
    --server <directory_url ou shortcode>
    --key-type <type de clé actuel du compte> --path <LEGO_PATH>
```

Le nouveau type de clé est donc **celui du compte** (pas de choix dans
l'UI). En cas de succès, la nouvelle clé lue sur le disque est stockée
dans `account_key`/`account_json`, `updated_at` est renseigné à
l'horodatage du rollover et le statut repasse à `ready` ; en
cas d'échec après toutes les tentatives, le statut passe à `error`
(comme la désinscription) et l'ancienne clé stockée est conservée.

## Variables d'environnement

| Variable               | Défaut / valeur Docker                     | Rôle |
|------------------------|--------------------------------------------|------|
| `CELERY_BROKER_URL`    | `amqp://lego:lego@rabbitmq:5672//`          | Broker du worker et du bridge |
| `DATABASE_URL`         | `postgresql://lego:lego@database:5432/lego`| Base de la tâche d'enregistrement et des certificats |
| `APP_ENCRYPTION_KEY`   | (interpolé depuis le `.env` du projet)     | Déchiffrement des secrets DNS des certificats (même valeur que PHP) |
| `LEGO_BINARY`          | `lego`                                     | Binaire lego (installé dans l'image) |
| `LEGO_TIMEOUT_SECONDS` | `120`                                      | Délai maximal par tentative lego (comptes uniquement) |
| `LEGO_RUN_TIMEOUT_SECONDS` | `600`                                  | Délai maximal par tentative `lego run` (certificats) |
| `LEGO_DNS_RESOLVERS`   | `1.1.1.1:53,8.8.8.8:53`                    | Résolveurs publics pour les contrôles de propagation DNS-01 (vide = résolveurs système) |
| `LEGO_MAX_ATTEMPTS`    | `3`                                        | Nombre maximal d'exécutions lego |
| `LEGO_RETRY_DELAY_SECONDS` | `20`                                   | Espacement des tentatives lego et des retentées de tâches |
| `LEGO_PATH`            | `/app/.lego` (volume `lego_data`)          | Données lego (comptes, certificats, clés) |
| `CERT_RENEWAL_THRESHOLD_DAYS` | `30`                              | Renouvellement automatique si le dernier certificat expire dans ce délai (jours) |
| `CERT_RENEWAL_BATCH_SIZE` | `50`                                | Nombre maximal de renouvellements mis en file par scan hebdomadaire |

## Lancement

Un seul conteneur, depuis la racine du projet :

```bash
docker compose up -d database rabbitmq
docker compose build celery celery-beat
docker compose up -d celery celery-beat
```

Le worker s'abonne à la queue interne `celery` (tâches converties) et,
via le consumer-step, aux queues métier (`acme_accounts`,
`acme_accounts_to_unregister`, `acme_certificate_requests`, …). Les logs du conteneur
(`docker compose logs -f celery`) montrent la conversion des messages
bruts en tâches et l'exécution de celles-ci.

Depuis l'hôte (services Docker démarrés, binaire `lego` dans le `PATH`) :

```bash
pip install -r celery/requirements.txt
cd celery
CELERY_BROKER_URL=amqp://lego:lego@localhost:5672// \
DATABASE_URL=postgresql://lego:lego@localhost:5433/lego \
celery -A tasks worker --loglevel=INFO
```

Exemple de sortie pour une création réussie :

```
acme_accounts message converted to task tasks.register_acme_account and acknowledged
Executing (attempt 1/3): lego accounts register --accept-tos --email nom@example.com --key-type EC384 --server letsencrypt-staging
<lego command output>
Read lego account file: /app/.lego/accounts/acme-staging-v02.api.letsencrypt.org/nom@example.com/account.json
Read lego account key file: /app/.lego/accounts/acme-staging-v02.api.letsencrypt.org/nom@example.com/nom@example.com.key
Account created for nom@example.com:
    email: nom@example.com
    accepttos: True
    account_status: ready
    account_created_at: 2026-12-11 10:45:17+00:00
    organization_id: 1
    organization_name: Exemple
    key_type: EC384
    server_shortcode: letsencrypt-staging
    server_status: enable
```
