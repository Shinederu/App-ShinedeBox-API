# ShinedeBox API

## Role

Backend PHP de ShinedeBox. Il est proprietaire des metadonnees fichiers, du
stockage physique hors webroot, des liens publics, des compteurs de
telechargement et du controle d'acces metier.

Le code projet stable est `box`. Il est utilise dans les permissions, les logs,
et la documentation.

## Statut produit

ShinedeBox API est maintenue a la demande avec le frontend. Elle evolue
uniquement pour un besoin concret du service de fichiers, sans roadmap backend
autonome. Choisir le plus petit contrat et le plus petit stockage suffisants.

## Repo et deploiement

- Repo source: `P:\DEV\GitHub\App-ShinedeBox-API`
- Repo GitHub: `https://github.com/Shinederu/App-ShinedeBox-API.git`
- Branche normale: `main`
- Runtime API: `P:\PROD\API\box`
- Endpoint public: `https://api.shinederu.ch/box/`
- Frontend proprietaire: `P:\DEV\GitHub\App-ShinedeBox`
- Runtime frontend: `P:\PROD\ShinedeBox`
- Stockage persistant: `P:\PROD\ShinedeBoxStorage\files`
- Schema DB: `ShinedeCore`
- Prefixe tables: `box_*`

`P:\PROD\API\box` doit contenir uniquement le runtime necessaire a l'API. Les
fichiers `.env`, `logs/` et `_ratelimit/` sont des elements runtime preserves.
Ils ne doivent pas etre remplaces par une copie naive depuis DEV.

## Structure

- `auth.php`: statut de session Box et logout local des cookies.
- `list.php`: liste des fichiers actifs et statistiques.
- `upload.php`: upload multi-fichiers autorise.
- `rename.php`: renommage d'un fichier actif.
- `delete.php`: soft delete d'un fichier actif.
- `share.php`: lecture publique des partages, liste admin, creation et
  revocation.
- `download.php`: streaming telechargement autorise ou public via token.
- `config.php`: chargement env, DB, auth, permissions, reponses JSON,
  validation fichiers et rate limit local.
- `services/BoxFileService.php`: logique metier fichiers, partages et
  telechargements.
- `tools/prune-incoming.php` et `tools/verify-storage.php` sont réservés à la maintenance en ligne de commande.
- `sql/001_box_files.sql` conserve la migration initiale MySQL pour les archives et essais isolés.
- `.env.example`: modele de configuration sans secret.
- `AGENTS.md`: consignes de reprise locales.

## Endpoints

Base publique:

```text
https://api.shinederu.ch/box/
```

Toutes les reponses JSON de succes exposent l'enveloppe commune:

```json
{
  "success": true,
  "data": {}
}
```

Pour compatibilite avec le client historique, les champs utiles restent
aussi exposes au premier niveau (`files`, `stats`, `share`, etc.).

Les erreurs suivent:

```json
{
  "success": false,
  "error": "Message lisible"
}
```

### Auth

`GET /box/auth.php?action=status`

- Public.
- Lit le cookie `sid` si present.
- Retourne l'etat authentifie, l'utilisateur et le droit effectif Box.
- Refuse silencieusement une session absente, expiree ou bannie.

`GET /box/auth.php?action=logout`

- Public.
- Expire les cookies `sid` et `session_id` sur `.shinederu.ch`.
- Renvoie l'URL logout Auth centrale.

### Fichiers

`GET /box/list.php`

- Permission: `box.files.manage`.
- Retourne `files` et `stats`.

`POST /box/upload.php`

- Permission: `box.files.manage`.
- Body: `multipart/form-data`, champ `files[]`.
- Retourne `results`, un resultat par fichier.
- Un upload partiellement echoue peut renvoyer `success: true` avec des entrees
  `success: false` dans `results`.

`POST /box/rename.php`

- Permission: `box.files.manage`.
- Body JSON ou form:

```json
{
  "id": 123,
  "name": "nouveau-nom.ext"
}
```

- Alias historique accepte: `new_name`.
- Retourne `file`.

`POST /box/delete.php`

- Permission: `box.files.manage`.
- Body JSON ou form, en POST seulement.

```json
{
  "id": 123
}
```

- Effectue un soft delete (`deleted_at`), sans supprimer immediatement le
  fichier physique.

### Partages

`GET /box/share.php?id=<file_id>`

- Permission: `box.files.manage`.
- Retourne les liens connus du fichier, actifs et inactifs.

`GET /box/share.php?token=<token>`

- Public.
- Retourne les infos du partage si le token est actif, non expire et sous la
  limite de telechargements.

`POST /box/share.php`

- Permission: `box.files.manage`.
- Creation par defaut:

```json
{
  "file_id": 123,
  "expires_days": 30,
  "max_downloads": 10
}
```

- `expires_days` est optionnel et borne entre 1 et 3650.
- `max_downloads` est optionnel et borne entre 1 et 1000000.
- Revocation:

```json
{
  "action": "revoke",
  "token": "012345..."
}
```

### Telechargements

`GET /box/download.php?id=<file_id>`

- Permission: `box.files.manage`.
- Stream le fichier physique.
- Incremente `box_files.download_count`.
- Ajoute une entree `box_download_events`.

`GET /box/download.php?token=<token>`

- Public si le token est utilisable.
- Stream le fichier physique.
- Incremente le compteur fichier et le compteur partage.
- Ajoute une entree `box_download_events`.

## Authentification et permissions

Source auth:

- API: `https://api.shinederu.ch/auth/`
- Cookie: `sid`
- Tables: `auth_sessions`, `users`

Controle metier:

- Service: `Module-ShinedeCore-PHP/services/ProjectAccessService.php`
- Appel attendu: `hasPermission($userId, 'box', 'files.manage')`
- Permission stable: `box.files.manage`
- Bypass global: `core.super_admin`

Regles:

- Un utilisateur non authentifie recoit `401`.
- Un utilisateur authentifie sans permission recoit `403`.
- ShinedeSession refuse les sessions expirées et les comptes bannis en lecture seule. Auth gère les révocations.
- Les anciens roles (`users.role`) ne servent pas de contrat metier.

Modele d'acces actuel:

- Bibliotheque commune pour tous les utilisateurs autorises.
- Tout utilisateur avec `box.files.manage` peut lister, uploader, telecharger,
  renommer, soft-delete et partager tous les fichiers actifs.
- `owner_user_id` est une donnee d'audit, pas un filtre d'acces.
- Les liens publics par token n'ouvrent que le fichier cible.

## Base de donnees

La production utilise exclusivement PostgreSQL 18 et la base `ShinedeCore`. Le profil `box` accède aux schémas `box` et `socle`. Le schéma d’installation figure dans `P:\DEV\Docker\Stacks\postgresql\shinede-20261227\structure.sql`. MySQL reste réservé aux archives et aux essais de compatibilité sur des copies isolées.

Tables proprietaires:

- `box_files`
  - metadonnees fichier;
  - `public_id` unique;
  - proprietaire d'audit `owner_user_id`;
  - noms original, affichage et stockage;
  - extension, MIME, taille, checksum;
  - compteur de telechargements;
  - soft delete via `deleted_at`.
- `box_shares`
  - token public unique;
  - activation/revocation;
  - expiration optionnelle;
  - limite optionnelle de telechargements;
  - createur d'audit.
- `box_download_events`
  - journal minimal des telechargements;
  - relation fichier, partage et utilisateur optionnel;
  - hash IP et hash user-agent.

Contraintes:

- `box_files.owner_user_id` reference `users.id` avec `ON DELETE SET NULL`.
- `box_shares.file_id` reference `box_files.id` avec `ON DELETE CASCADE`.
- `box_download_events.file_id` reference `box_files.id` avec `ON DELETE CASCADE`.
- Les suppressions UI ne suppriment pas immediatement le fichier physique.

Les changements DB doivent rester non destructifs sauf demande explicite. Toute
evolution significative doit etre ajoutee dans `sql/` sous forme idempotente et
documentee ici.

## Dossiers runtime et fichiers partages

- API runtime: `P:\PROD\API\box`
- Stockage fichiers: `P:\PROD\ShinedeBoxStorage\files`
- Logs API: `P:\PROD\API\box\logs\box.log`
- Rate limit local: `P:\PROD\API\box\_ratelimit`
- Frontend public: `P:\PROD\ShinedeBox`

Le stockage appartient a ShinedeBox. Aucun autre projet ne doit ecrire
directement dans `P:\PROD\ShinedeBoxStorage`. Toute integration future doit
passer par API HTTP documentee.

Les fichiers runtime persistants ne doivent pas etre remplaces pendant un
deploiement:

- `.env`
- `logs/`
- `_ratelimit/`
- stockage `P:\PROD\ShinedeBoxStorage`

## Temps reel et evenements

Aucun flux Mercure n'est publie ou consomme actuellement.

Sources de resynchronisation HTTP:

- `GET https://api.shinederu.ch/box/list.php`
- `GET https://api.shinederu.ch/box/share.php?id=<file_id>`
- `GET https://api.shinederu.ch/box/share.php?token=<token>`

HTTP reste la source de verite et suffit au besoin actuel. Ne pas ajouter de
temps reel sans besoin explicite et observe. Si ce besoin apparait, definir les
topics et evenements au moment de la decision; les commandes critiques restent
dans tous les cas en HTTP.

## Dependances inter-projets

- `Module-Auth-API`: sessions et utilisateurs.
- `Module-ShinedeCore-PHP`: permissions centralisees.
- `App-ShinedeBox`: frontend Vue.

Regle de perimetre: une tache API ShinedeBox ne modifie pas ces projets voisins.
Si un probleme semble venir d'Auth, Core ou d'un autre projet, documenter le
constat et attendre une demande explicite.

## Configuration

Sous PHP-FPM, le connecteur commun `ShinedeDatabase` impose le profil PostgreSQL `box`. Le fichier privé `/run/secrets/shinede/box.json` est monté en lecture seule. Il associe `ShinedeCore` au rôle `prod_api_box`. Si le montage manque, si le fichier est invalide ou si le profil ne correspond pas, la connexion échoue. Aucun repli vers MySQL n’est possible.

Les réglages applicatifs restent dans le fichier `.env` privé de Box. Le modèle `.env.example` ne contient pas de secret et ne doit pas être publié.

Variables principales:

- `BASE_URL`: base publique frontend, par defaut `https://box.shinederu.ch`.
- `BOX_API_BASE`: base publique API, par defaut `https://api.shinederu.ch/box`.
- `AUTH_PORTAL_URL`: portail auth, par defaut `https://shinederu.ch/`.
- `AUTH_API_BASE`: API Auth, par defaut `https://api.shinederu.ch/auth/`.
- `UPLOAD_DIR` pointe vers `/var/www/ShinedeBoxStorage/files` en production.
- `MAX_FILE_MB`: taille maximale en Mio. Le profil de production et le modèle fixent 102 400 Mio, soit 100 Gio (107 374 182 400 octets). Sans réglage, le code conserve son ancien plafond de repli de 20 Gio.
- `ALLOWED_EXT`: extensions autorisees, `*` pour tout autoriser hors blocage.
- `BLOCKED_EXT`: extensions interdites, y compris en double extension.
- `ALLOWED_MIME`: MIME autorises, `*` pour tout MIME detecte non vide.

En ligne de commande, sans montage des identifiants privés, les tests PostgreSQL isolés peuvent renseigner explicitement `BOX_DB_TYPE=pgsql`, `BOX_DB_HOST`, `BOX_DB_PORT`, `BOX_DB_NAME`, `BOX_DB_USER` et `BOX_DB_PASS`. Ne pas utiliser de données ou de comptes de production pour ces essais.

## Securite et validation

- Les endpoints admin exigent `box.files.manage`.
- Les endpoints publics par token ne donnent acces qu'au partage cible.
- Les noms de fichiers sont normalises et refuses s'ils sont vides, trop longs
  ou contiennent des separateurs/controles.
- Les extensions bloquees sont refusees meme en double extension.
- Le MIME est detecte avec `finfo`.
- Les fichiers sont stockes sous un nom genere, pas sous le nom utilisateur.
- Les fichiers stockes sont chmod `0640` quand possible.
- Les reponses JSON envoient `X-Content-Type-Options: nosniff`.
- Les telechargements nettoient le nom de fichier dans `Content-Disposition`.
- Les IP et user-agents des telechargements sont hashes avant journalisation DB.
- Ne jamais logger de secret, mot de passe, cookie `sid`, token prive, JWT ou
  valeur `.env`.

Rate limit local par IP:

- `auth`: 60 requetes / 60 s
- `list`: 120 requetes / 60 s
- `upload`: 30 requetes / 60 s
- `rename`: 30 requetes / 60 s
- `delete`: 60 requetes / 60 s
- `share`: 120 requetes / 60 s
- `download`: 240 requetes / 60 s

Le rate limit ecrit dans `_ratelimit/`, dossier runtime preserve en production.

## Logs et observabilite

Erreurs applicatives:

```text
P:\PROD\API\box\logs\box.log
```

Chaque entree ajoute la date ISO, le type d'exception, le message et la position
source. Les evenements de telechargement sont traces en DB dans
`box_download_events`.

Aucune integration inter-projets n'est planifiee. Si un besoin explicite ouvre
un contrat, ajouter un `trace_id` ou `request_id` aux logs concernes.

## Verifications

Lint PHP source:

```powershell
cd P:\DEV\GitHub\App-ShinedeBox-API
Get-ChildItem . -Recurse -Filter *.php | % { php -l $_.FullName }
```

Pour vérifier le nettoyage sur des fichiers fictifs, lancer `php -n tests/prune-incoming.php` dans un environnement isolé avec un répertoire temporaire accessible en écriture. Le test crée son propre espace privé. Il ne charge aucun fichier de configuration et n’ouvre aucune connexion SQL. Sous Linux, il vérifie aussi le refus des liens symboliques.

Smoke HTTP public sans cookie:

```powershell
Invoke-WebRequest -Uri 'https://api.shinederu.ch/box/auth.php?action=status' -UseBasicParsing
```

Smoke manuel recommande avec compte autorise:

- `GET list.php`;
- upload d'un petit fichier;
- renommage;
- creation d'un lien public;
- ouverture du lien public sans session;
- telechargement public;
- revocation du lien;
- suppression logique du fichier.

## Deploiement

Copier uniquement le runtime utile vers `P:\PROD\API\box`:

```powershell
cd P:\DEV\GitHub\App-ShinedeBox-API
Copy-Item -LiteralPath *.php -Destination P:\PROD\API\box -Force
Copy-Item -LiteralPath services -Destination P:\PROD\API\box -Recurse -Force
```

Preserver en production:

- `.env`
- `logs/`
- `_ratelimit/`
- `P:\PROD\ShinedeBoxStorage`

Ne pas deployer en routine:

- `.git`
- `.github`
- `README.md`
- `AGENTS.md`
- `.env.example`
- `sql/`
- `tools/`
- caches
- tests
- brouillons
- logs locaux
- fichiers uploades
- secrets

Le dossier `sql/` reste source. Le copier ou appliquer uniquement sur demande
explicite de migration/reprise.

Apres copie:

```powershell
Get-ChildItem -LiteralPath P:\PROD\API\box -Force
Get-ChildItem -LiteralPath P:\PROD\API\box -Recurse -Filter *.php | % { php -l $_.FullName }
```

## Notes de reprise

- L'API est volontairement sans Composer obligatoire.
- `ProjectAccessService.php` est resolu depuis `P:\PROD\API\core` en production
  et depuis `P:\DEV\GitHub\Module-ShinedeCore-PHP` en developpement local.
- Les liens publics utilisent le format lisible:

```text
https://box.shinederu.ch/s/<token>/<nom-du-fichier>
```

- L'ancien format `https://box.shinederu.ch/?share=<token>` reste gere cote
  frontend.
- Le client Vue lit `data`. Les champs historiques sont conservés pour les clients antérieurs.
- Aucun changement destructif de donnees ne doit etre fait sans demande
  explicite.
- Aucune integration Corelink, Wake, Arcadia ou UniFi n'existe actuellement.

## Limites connues

- Bibliotheque commune seulement, pas d'espace prive par utilisateur.
- Pas de dossiers, tags ou descriptions editables via API publique.
- La maintenance des blocs temporaires ne vide jamais la corbeille et ne supprime aucun fichier publié.
- Pas de quotas par utilisateur.
- Pas de scan antivirus integre.
- Pas de temps reel Mercure.

## Liste et compteurs

La liste complète des fichiers actifs calcule le nombre de fichiers, la taille totale, les téléchargements et les liens actifs à partir des mêmes lignes. Une pagination future exigerait un calcul séparé. Dans la corbeille, les compteurs décrivent toujours les fichiers actifs. Les tests PostgreSQL de `tests/database.php` sont inclus dans la suite `tests/postgres.ps1 -PostgresDDL CHEMIN_STRUCTURE_SQL` du dépôt Module-Auth-API.

## Transition et reprise

Déployer d’abord les services communs ShinedeDatabase et ShinedeSession. L’API requiert le profil PostgreSQL fixe `box` et son montage privé. Les sessions sont lues dans `socle`.

Le paramètre `view=trash` de `list.php` liste les fichiers supprimés. `POST delete.php` avec `{id, action: "restore"}` contrôle la taille et le SHA-256, puis invalide les liens sous verrou dans la même transaction que la restauration. La mise en corbeille révoque déjà les liens. Le compte des téléchargements et l’autorisation du lien sont validés ensemble au moment de servir le fichier.

`upload.php` conserve `files[]` et accepte en multipart `upload` (32 chiffres hexadécimaux), `name`, `total`, `offset`, `sha256` et `chunk` (1 Mio, dernier bloc éventuellement plus court). La réponse donne `offset` et, une fois terminé, `file`. Prévoir une limite HTTP et PHP supérieure à 1 Mio et un délai suffisant pour la vérification du fichier final. `UPLOAD_DIR` et le dossier frère `.incoming` doivent être hors webroot, sur le même volume et accessibles en écriture à PHP. La reprise d’un transfert après fermeture de l’onglet est possible pendant sept jours dans le même navigateur et sous le même compte, en sélectionnant à nouveau le fichier.

Après restauration hors ligne de PostgreSQL, exécuter `sql/restore-postgresql.sql` avant de rouvrir les routes. Le script `sql/restore-mysql.sql` concerne uniquement une ancienne copie MySQL. Tous les liens sont désactivés car les révocations ultérieures à la sauvegarde sont inconnues. Lors d’une simple copie de migration, comparer les liens à la source sans exécuter ce script. Pour contrôler tous les fichiers, y compris la corbeille, envoyer le tableau JSON des colonnes `storage_path,size_bytes,checksum_sha256` de `box_files` à l’entrée standard de `php tools/verify-storage.php CHEMIN_FILES`. Exiger un code zéro et un nombre de fichiers contrôlés identique au décompte source. Les tests multi-moteurs sont lancés par `App-ShinedeWake-API/tests/database-suite.ps1`.

## Nettoyage des fragments abandonnés

L’outil `tools/prune-incoming.php` fonctionne uniquement en CLI, sous le compte `www-data` qui exécute les envois. Le laisser hors de l’API publique. Passer le chemin absolu canonique du dossier `files`, sans barre finale. Le premier appel affiche un aperçu. Seul le second applique les suppressions.

```sh
php tools/prune-incoming.php /var/www/ShinedeBoxStorage/files
php tools/prune-incoming.php /var/www/ShinedeBoxStorage/files --apply
```

Le script parcourt uniquement le premier niveau de `.incoming` à côté de `files`. Il ne consulte aucune table. Il accepte les fichiers ordinaires sans autre lien, nommés par 64 caractères hexadécimaux minuscules suivis de `.part`, dont la dernière écriture remonte à plus de 14 jours. La lecture par une sauvegarde ne prolonge pas ce délai. Le verrou existant `xx.lock` correspond aux deux premiers caractères du nom, comme dans `ChunkUploadService`. Le script demande un verrou exclusif sans attendre, vérifie de nouveau les identités et les dates avant suppression et conserve toujours les verrous. Un lien symbolique, un lien physique supplémentaire ou un verrou manquant empêche la suppression.

Le bilan JSON agrège les compteurs sans nom de fichier. Examiner `eligible` et `eligible_bytes` avant toute activation. Les compteurs `removed` et `removed_bytes` mesurent les suppressions effectives. Les transferts `busy` et `changed` sont laissés en place jusqu’au passage suivant. L’absence de `.incoming` est normale avant le premier transfert. Le code 1 signale un élément suspect (`unsafe`) ou une erreur (`errors`). Le code 64 indique des arguments incorrects. En cas d’anomalie, suspendre la planification et vérifier les droits, les chemins et les verrous. La suppression d’un fragment est définitive et nécessite de recommencer son transfert.


Le NAS exécute ce contrôle à 05 h 52, heure de Zurich, dans un conteneur isolé sous l’utilisateur PHP. Le site et la corbeille restent hors du périmètre d’écriture. Le navigateur permet de retrouver un envoi pendant sept jours en sélectionnant à nouveau le même fichier. Pour suspendre le nettoyage, retirer uniquement l’argument `--apply` de la tâche Box. Aucun script de maintenance ne doit être placé sous la racine web.

## Taille des envois et liens

Le site affiche 100 Go par fichier avec des unités binaires. Le client refuse le dépassement avant de lire les blocs. Le serveur vérifie la taille déclarée puis la taille finale. Un envoi de 100 Gio représente 102 400 blocs de 1 Mio. Le plafond par requête PHP n’a donc pas besoin d’atteindre la taille du fichier. Un envoi multipart en une requête reste soumis aux limites HTTP et PHP. La vérification finale et la restauration relisent le fichier pour SHA-256. Le vhost de l’API réserve aux routes Box d’envoi, de restauration et de téléchargement un délai de lecture FastCGI et une limite de temps PHP de 3 600 secondes. Le navigateur conserve son propre délai et ses reprises. Le débit, l’espace disponible et les intermédiaires peuvent limiter les transferts.

Chaque création de partage tire 20 octets aléatoires et les encode en 40 caractères hexadécimaux. Le serveur vérifie l’unicité du jeton. Dans le lien public, le nom visible encodé est indicatif. Un renommage ne change pas le jeton, et la consultation de la page ne consomme pas de téléchargement. Le serveur décompte le téléchargement au début de la transmission. Les liens d’un même fichier ont chacun leur expiration, leur quota et leur révocation.

## Purge de la corbeille après 30 jours

Le NAS lance `box-trash.sh --apply` tous les jours à 05 h 57, heure de Zurich. Le calcul part de la date de mise à la corbeille. Un fichier redevient actif dès sa restauration. Une nouvelle suppression relance les 30 jours. Les transferts temporaires ont leur propre règle de 14 jours.

- Le lanceur de [services-web](../../Docker/Stacks/services-web/README.md) utilise le rôle applicatif Box. Conserver `tools/prune-trash.php` en dehors de la racine web. Sans `--apply`, seuls les compteurs et l’inventaire des opérations en attente sont lus. Examiner `eligible`, `eligible_bytes`, `pending` et `errors`.
- Sous verrou de ligne, l’outil revérifie la date, le nom de stockage, la taille, le type du fichier et l’absence d’autre référence. Un verrou occupé diffère la purge. La suppression du parent efface en cascade ses liens et son historique de téléchargement. Les octets sont supprimés après validation de la transaction. Les sauvegardes antérieures gardent leur propre rétention.
- Un reçu privé permet de finir une suppression interrompue. Un fichier encore référencé reste en place. Une identité ou une taille incohérente provoque une erreur. Vérifier le bilan `removed`, `removed_bytes`, `skipped`, `recovered` et `errors`. Aucune suppression générale de fichiers orphelins.
- Suspendre la tâche avant une reprise, isoler les anciens reçus et contrôler le catalogue restauré avant réactivation. Le retour du code ne récupère pas les fichiers purgés. Suivre le [guide de reprise](../../Docs/ShinedeDocs/site/Reprise.md) pour un instantané antérieur cohérent.
- Le test `tests/prune-trash.php` utilise les mêmes arguments que `tests/database.php`, sur PostgreSQL local vierge uniquement. Il couvre le seuil de taille déclaré, la concurrence avec la restauration, les cascades et la récupération après interruption.
