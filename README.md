# L4 — Uploadeur YouTube automatique · Dream Job

Quatrième application Laravel du projet **Dream Job** : elle surveille les jobs
terminés de **L3** (narration/vidéo), les publie automatiquement sur **deux
chaînes YouTube distinctes (FR et AR)** avec miniature, sous-titres SRT,
playlist et commentaire auteur, dans le respect strict du quota API — puis
**rediffuse chaque vidéo sur les réseaux sociaux** (Facebook, TikTok,
Instagram, LinkedIn — chacun avec sa version FR et sa version AR).

- **Stack** : Laravel 12 (PHP 8.2→8.5), Livewire 3, google/apiclient 2.x,
  MySQL (base partagée `joboffers`), sans authentification, sans Docker,
  sans Node.js (CSS statique fourni).
- **UI** : dashboard français sobre (`http://l4.ytauto.local`), cohérent avec L2.
- **Dons** : chaque commentaire auteur contient
  `https://whydonate.com/fundraising/dream-job`.

---

## 1. Règles d'or (respectées par la conception)

| Règle | Mise en œuvre |
|---|---|
| L3 est la source de vérité, **en lecture seule** | SQL brut (SELECT uniquement) dans `App\Services\L4\L3Reader` + modèle `App\Models\NarrationJob` qui **lève une exception sur toute écriture** (save/create/update/delete/truncate/updateOrCreate…) |
| Écriture **uniquement** dans les tables `l4_*` | 24 migrations créant uniquement des tables préfixées `l4_` (+ `l4_jobs`, `l4_failed_jobs`, `l4_migrations`) |
| Jamais de `migrate:fresh` / `db:wipe` / truncate / drop | **Bloqués physiquement** : `AppServiceProvider` intercepte la commande et lève une exception (voir `blockDestructiveCommands`). `migrate` et `migrate:rollback` restent autorisés et ne touchent que les tables L4 (registre `l4_migrations`) |
| APP_KEY de L4 **neuf et privé** | Généré à l'installation (chiffrement des tokens OAuth). Ne jamais copier celui de L1/L2/L3 |
| Isolation des composants partagés | File de queue dédiée **`l4-database` → table `l4_jobs`** (+ `l4_failed_jobs`), sessions et cache en driver `file`, migrations dans `l4_migrations` : **les workers L2/L3 (table `jobs`) ne peuvent jamais consommer un job L4** |
| Secrets jamais en clair ni dans les logs | Tokens chiffrés en base (casts `encrypted`), `SecretScrubber` masque jetons/clés/URLs signées dans `last_error` et `l4_upload_events` |

> **Rollback :** plusieurs `down()` suppriment et réinsèrent des créneaux ou
> sont des no-op (données non restaurables à l'identique). Avant tout
> `migrate:rollback --step=`, faire une sauvegarde de la base `joboffers`.
> Les fonctions qui écrasent des données ne sont pas réversibles.

## 2. Prérequis

- XAMPP (Apache + MySQL) avec **PHP ≥ 8.2** (validé jusqu'à 8.5) et les
  extensions `pdo_mysql`, `curl`, `openssl`, `mbstring`, `fileinfo` (fournies
  par XAMPP).
- **FFprobe obligatoire** (fourni par FFmpeg) accessible dans le `PATH`, ou
  chemin explicite dans `L4_FFPROBE_BINARY`. L4 l'utilise en lecture seule
  pour refuser tout MP4 L3 non décodable ; son absence est un refus explicite,
  pas une validation silencieuse. FFmpeg n'est nécessaire que pour régénérer
  les fixtures de test.
- MySQL démarré, base partagée `joboffers` existante (déjà créée par L1/L2/L3).
- L3 doit avoir déjà migré sa table `narration_jobs`.
- Composer 2.x pour installer les dépendances (`composer install --no-dev` en
  production, `composer install` pour rejouer les tests).

> Le ZIP de release est une archive **source** : `vendor/` n'est pas embarqué
> (dépendances régénérables). Node.js n'est pas requis : le CSS est statique.
> Ne pas utiliser `composer setup` (il régénérerait `APP_KEY` et lancerait npm).

## 3. Installation (Windows / XAMPP)

1. **Décompresser** l'archive dans
   `C:\Users\Admin\Downloads\YTautomation\laravel-4-youtube-uploader`.

2. **Créer le `.env` depuis `.env.example`** (aucun secret n'est fourni dans le ZIP) puis générer `php artisan key:generate` :

   ```dotenv
   APP_URL=http://l4.ytauto.local
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=joboffers
   DB_USERNAME=root
   DB_PASSWORD=            # ← le mot de passe MySQL de votre XAMPP (celui des .env L2/L3)

   L3_STORAGE_PATH="C:/Users/Admin/Downloads/YTautomation/laravel-3-livliv-narration-manager/storage/app/public"
   YOUTUBE_REDIRECT_URI=http://127.0.0.1:8000/
   ```

   > ⚠️ **Correctif du « Erreur 400 : redirect_uri_mismatch » (règle EXACTE,
   > vérifiée)** : pour un client OAuth « **Application Web** », Google
   > compare l'URI **octet par octet** — l'hôte (**`localhost` et `127.0.0.1`
   > sont DEUX URI différentes**), le **port**, le **chemin** et le **slash
   > final** doivent être identiques à une entrée « URI de redirection
   > autorisée » déclarée dans la console Google Cloud. La règle « le port
   > de bouclage est ignoré » n'existe **que pour les clients « Application
   > de bureau » (Desktop)** — elle ne s'applique PAS aux clients Web, et un
   > client Web nouvellement créé n'a **aucune URI pré-enregistrée** :
   > il faut ajouter soi-même les deux entrées ci-dessous (voir §4).

   Un `APP_KEY` neuf doit être généré pour L4. Ne copiez jamais les
   `APP_KEY` de L1/L2/L3 (les tokens OAuth chiffrés deviendraient illisibles).

3. **Hosts** — ajouter dans `C:\Windows\System32\drivers\etc\hosts` :

   ```
   127.0.0.1    l4.ytauto.local
   ```

4. **vhost Apache** — `C:\xampp\apache\conf\extra\httpd-vhosts.conf` :

   ```apache
   <VirtualHost *:80>
       DocumentRoot "C:/Users/Admin/Downloads/YTautomation/laravel-4-youtube-uploader/public"
       ServerName l4.ytauto.local
       <Directory "C:/Users/Admin/Downloads/YTautomation/laravel-4-youtube-uploader/public">
           Options -Indexes +FollowSymLinks
           AllowOverride All
           Require local
       </Directory>
   </VirtualHost>
   ```

   Redémarrer Apache.

5. **Migrations** (uniquement les tables `l4_*`) :

   ```bat
   cd C:\Users\Admin\Downloads\YTautomation\laravel-4-youtube-uploader
   php artisan migrate
   ```

6. **Diagnostic complet** :

   ```bat
   php artisan l4:doctor
   ```

   Tant que les identifiants Google ne sont pas renseignés, le doctor affiche
   des erreurs `YOUTUBE_FR_CLIENT_ID/SECRET absents` : c'est normal, voir §4.

> Astuce : `doctor-l4.bat` et `start-l4.bat` (fournis à la racine) ouvrent le
> diagnostic et l'ensemble planificateur+worker+dashboard en un double-clic.

## 4. Configuration Google Cloud (un projet PAR chaîne)

Répéter ces étapes **pour la chaîne FR puis pour la chaîne AR**, chacune dans
**son propre projet Google Cloud** (quota API de 10 000 unités/jour séparé
pour chaque projet) :

1. Créer le projet (ex. `dreamjob-youtube-fr` / `dreamjob-youtube-ar`).
2. **API & Services > Bibliothèque** : activer **YouTube Data API v3** et
   **YouTube Analytics API**.
3. **Écran de consentement OAuth** :
   - Type *Externe*, renseigner le nom de l'app ;
   - Ajouter les scopes `youtube.upload`, `youtube.force-ssl`,
     `youtube.readonly`, `yt-analytics.readonly` ;
   - Ajouter votre compte Google en *Utilisateur test* le temps des essais ;
   - **PUBLIER l'application** (bouton *Publish app*). ⚠️ En mode
     « Testing », le refresh token **expire au bout de 7 jours** : en
     production, il n'expire pas.
4. **Identifiants > Créer des identifiants > ID client OAuth** :
   - Type *Application Web* ;
   - **URI de redirection autorisée** — ajoutez les DEUX entrées suivantes,
     **à l'identique, slash final compris** (règle Google : correspondance
     octet par octet — hôte, port, chemin, slash final — pour les clients
     Web ; « localhost » et « 127.0.0.1 » sont deux URI **différentes**, et
     la règle « port de bouclage ignoré » n'existe que pour les clients
     Desktop) :

     ```
     http://127.0.0.1:8000/
     http://localhost:8000/
     ```

     L4 envoie l'origine EXACTE du navigateur qui lance la connexion
     (auto-détection) : tant que la connexion est lancée depuis
     `http://127.0.0.1:8000` (start-oauth-local.bat), l'URI envoyée est
     `http://127.0.0.1:8000/` — couverte par la première entrée ;
   - Copier **Client ID** et **Secret** dans le `.env` :

   ```dotenv
   YOUTUBE_FR_CLIENT_ID=xxxx.apps.googleusercontent.com
   YOUTUBE_FR_CLIENT_SECRET=xxxx
   YOUTUBE_AR_CLIENT_ID=yyyy.apps.googleusercontent.com
   YOUTUBE_AR_CLIENT_SECRET=yyyy
   ```

5. **Connecter les chaînes** (une seule fois) :

   ```bat
   php artisan l4:auth fr
   php artisan l4:auth ar
   ```

   Lancer d'abord **`start-oauth-local.bat`** (serveur loopback dédié
   `http://127.0.0.1:8000`, gardez la fenêtre ouverte), ouvrir l'URL
   affichée dans le navigateur avec le compte propriétaire de la chaîne,
   valider : le retour OAuth (`http://127.0.0.1:8000/?code=…`) est
   **intercepté automatiquement à la racine** (middleware
   `HandleOAuthRootCallback`), les tokens sont enregistrés **chiffrés** en
   base et les uploads en attente sont relancés. (Le bouton « Connecter » du
   dashboard, cliqué depuis `http://l4.ytauto.local`, renvoie
   automatiquement le navigateur vers ce serveur loopback.)

6. Confirmer à L4 que l'écran de consentement est en production :

   ```bat
   php artisan l4:doctor --mark-oauth-production
   ```

## 5. Exploitation quotidienne

| Process | Commande |
|---|---|
| Worker d'uploads + posts sociaux (file `l4-database`) | `php artisan queue:work l4-database` |
| Planificateur (sync toutes les 3 min, refresh token horaire, analytics 9 h) | `php artisan schedule:work` |
| Tout-en-un (2 fenêtres + navigateur) | `start-l4.bat` |
| Diagnostic | `php artisan l4:doctor` |
| État du quota | `php artisan l4:quota` |
| Sync manuelle | `php artisan l4:sync` (`--dry-run` pour simuler) |
| Relancer un upload (échec/ignoré) | `php artisan l4:retry {id}` ou bouton « Réessayer » du dashboard |
| Dispatcher un upload | `php artisan l4:upload {id}` |
| Import d'une plage L3 | `php artisan l4:backfill --from=10 --to=50` |
| Statistiques | `php artisan l4:analytics:sync` |
| Rattrapage social manuel | `php artisan l4:social:publish` (`--upload={id}`, `--retry={id}`) |
| État des publications sociales | `php artisan l4:social:status` (`--platform=`, `--locale=`, `--failed`) |

> Sur XAMPP, laisser tourner **un seul** worker `queue:work l4-database`
> (L4 garantit de toute façon un seul upload à la fois **par chaîne** via un
> verrou `flock` — `WithoutChannelOverlap` — libéré automatiquement si le
> worker est tué).

### Chaînes des créneaux de publication

Par défaut, une vidéo dont la chaîne possède des créneaux actifs est envoyée
en `private` + `publishAt` (calculé sur `l4_upload_slots`, fuseau
`Africa/Casablanca`). Sans créneau actif : publication immédiate selon la
confidentialité par défaut de la chaîne (`public`).

Créer des créneaux (exemple : lundi et jeudi à 18 h 30, chaîne FR) :

```sql
INSERT INTO l4_upload_slots (channel_id, weekday, time_of_day, timezone, is_active, created_at, updated_at)
VALUES (1, 1, '18:30:00', 'Africa/Casablanca', 1, NOW(), NOW()),
       (1, 4, '18:30:00', 'Africa/Casablanca', 1, NOW(), NOW());
```

(`weekday` : 0 = dimanche … 6 = samedi ; `channel_id` : 1 = FR, 2 = AR.)

### Playlists métier

```sql
INSERT INTO l4_playlists (channel_id, youtube_playlist_id, name, slug, language, is_default, is_active, created_at, updated_at)
VALUES (1, 'PLxxxxxxxx', 'Offres Dream Job — FR', 'offres-dream-job-fr', 'fr', 1, 1, NOW(), NOW());
```

Toute nouvelle vidéo est ensuite ajoutée à la playlist par défaut de sa
chaîne (sinon `playlist_status = skipped`).

## 7. Fonctionnement interne

### Pipeline de traitement (job `ProcessUploadJob`, file `l4-database`)

1. **`l4:sync`** (toutes les 3 min) : SELECT à curseur sur `narration_jobs`
   (`status='completed' AND video_status='completed'` + pack YouTube généré +
   `video_path` renseigné) → création **idempotente** de `l4_uploads`
   (`UNIQUE(channel_id, narration_job_id)`), avancée du curseur
   `l4_state.last_seen_job_id`. Au premier lancement le curseur est posé sur
   `MAX(id)` : **l'historique n'est pas uploadé**.
2. **Contrôles préalables** : OAuth configuré, **hard-stop quota** (statut
   `skipped` + message explicite, aucune perte), fichiers L3 existants et
   non vides (statut `failed` avec raison).
3. **Upload resumable** (chunks de 8 Mo) : `snippet` = titre/description/tags
   L3 + 3 hashtags SEO en tête de description (sans doupliquer) ;
   `status` = confidentialité, `publishAt` éventuel (RFC 3339 UTC),
   `selfDeclaredMadeForKids=false`, `license='youtube'`, catégorie **27**
   (Education), `defaultLanguage`/`defaultAudioLanguage` = `fr`|`ar`.
4. `youtube_video_id` **enregistré dès réception** : un job rejoué ne
   **re-uploade jamais** la même vidéo (reprise de l'enrichissement).
5. **Enrichissement non bloquant** : miniature (`thumbnails.set`, JPG < 2 Mo),
   sous-titres (`captions.insert`, langue `fr`/`ar`, nom
   `Français`/`العربية`), playlist par défaut (`playlistItems.insert`),
   commentaire auteur (`commentThreads.insert` avec `meta.offer_url` + lien
   de don).
6. **Statuts** : `pending → uploading → processing → scheduled|published`
   (`failed`/`skipped` en sortie d'erreur). `l4:sync` fait passer
   `scheduled → published` quand `publish_at` est atteint.
7. **Retries** : `tries=5`, backoff `60/300/900/3600 s`, un seul upload
   concurrent par chaîne (verrou libéré si le worker meurt),
   `retry_after=3900 s` (> timeout 3600 s) : un worker tué en plein upload
   redevient disponible **sans doublon**. Un upload bloqué sans ID YouTube
   n'est jamais redispatché automatiquement (intervention humaine requise) ;
   seules les reprises sûres, avec ID ou après réservation confirmée, sont
   automatisées après 70 min sans job en file.

### Quota YouTube (codé en dur dans `QuotaService`)

- 10 000 unités/jour/projet, reset à **minuit Pacific Time** (la date de
  comptage est calculée dans le fuseau `America/Los_Angeles`) ;
- coût d'une vidéo : `1600 + 50 + 400 + 50 + 50 = 2150` unités ;
- donc **4 uploads/jour/projet maximum** (marge de sécurité), et **2 par
  chaîne / 4 au total** dans `config/youtube.php` (`L4_MAX_PER_CHANNEL_PER_DAY`,
  `L4_MAX_PER_DAY_TOTAL`) ;
- avant chaque upload : lecture de `l4_quota_usage`, refus propre si
  insuffisant (statut `skipped`, message explicite, relance possible le
  lendemain via « Réessayer »).

> Conseil cahier des charges : démarrer à 1–2 vidéos/jour sur une nouvelle
> chaîne (limites de confiance YouTube indépendantes du quota API), puis
> monter progressivement.

### Analytics (phase 2 — implémenté)

`l4:analytics:sync` (quotidien, 9 h) enregistre un snapshot par vidéo et par
jour dans `l4_analytics_snapshots` : vues, j'aime, commentaires, abonnés
gagnés, durée moyenne de visionnage, rétention moyenne. Les colonnes
`impressions`/`ctr` sont prévues mais restent NULL : l'API YouTube Analytics
ne les expose pas (demande refusée par Google — statut « Won't Fix ») ; à
lire dans YouTube Studio.

### Simulation locale (YOUTUBE_GATEWAY=fake)

`YOUTUBE_GATEWAY=fake` dans le `.env` exécute **tout le pipeline à blanc**
sans appeler Google (ids simulés `FAKE…`, analytics synthétiques). Idéal
pour valider une installation ou un scénario avant de brancher les vraies
chaînes. **Ne jamais laisser `fake` en production.**

## 8. Commandes artisan

| Commande | Rôle |
|---|---|
| `l4:doctor` | Diagnostic complet (base, L3, chemins, tokens, quota, disque, file, réseau). `--mark-oauth-production` pour confirmer l'écran de consentement en production |
| `l4:sync` | Détection des nouveaux jobs L3 + création/dispatch idempotents + auto-guérison |
| `l4:upload {id}` | Dispatch d'un upload précis |
| `l4:retry {id}` | Relance (reset des tentatives) d'un upload en échec/ignoré |
| `l4:auth {fr\|ar}` | Connexion OAuth d'une chaîne |
| `l4:token:refresh` | Refresh forcé des tokens (détecte les refresh tokens morts) |
| `l4:quota` | Quota du jour par projet + historique |
| `l4:backfill --from= --to=` | Import d'une plage de jobs L3 (sans toucher au curseur) |
| `l4:analytics:sync` | Snapshots YouTube Analytics |

## 9. Tests d'acceptation — comment les rejouer

La suite automatisée couvre les critères (175 tests réussis, 928 assertions, 1 skip structurel couvert par la suite MySQL dédiée) :

```bat
php artisan test
```

| # | Critère | Où c'est prouvé |
|---|---|---|
| 1 | Upload de test private avec miniature/SRT/playlist/commentaire | Faire un premier upload réel en mettant `default_privacy=private` dans `l4_channels` (ou créneau actif), vérifier sur YouTube Studio ; le pipeline `UploadPipelineTest` vérifie chaque appel |
| 2 | `l4:sync` relancé = aucun doublon | `SyncCommandTest::test_rejouer_le_sync_ne_cree_aucun_doublon` (contrainte unique + curseur) |
| 3 | Aucune écriture dans `narration_jobs` | `ReadOnlyNarrationJobTest` + `SyncCommandTest::test_aucune_ecriture_dans_narration_jobs` ; en exploitation : `CHECKSUM TABLE narration_jobs;` avant/après (vérifié en E2E : checksum identique) |
| 4 | Quota épuisé = blocage propre | `UploadPipelineTest::test_quota_epuise_bloc_proprement_sans_perte` (statut `skipped`, message, aucune perte) |
| 5 | Worker tué en plein upload = reprise sans doublon | `retry_after` + `youtube_video_id` enregistré dès réception + verrou libéré : `UploadPipelineTest::test_video_deja_presente_ne_re_uploade_jamais` + re-dispatch auto (`SyncService`) |
| 6 | Aucune collision de queue | `QueueIsolationTest` : jobs uniquement dans `l4_jobs`, tables `jobs`/`failed_jobs`/`job_batches` jamais créées |
| 7 | `.env.example` complet, README, aucun secret commité | `.env.example` fourni ; `.gitignore` exclut `.env` ; tokens chiffrés en base ; `SecretScrubberTest` |

## 10. Dépannage

| Symptôme | Cause / solution |
|---|---|
| « **Erreur 400 : redirect_uri_mismatch** » | Pour un client OAuth **Web**, Google compare l'URI **octet par octet** (hôte, port, chemin, slash final) avec les entrées « URI de redirection autorisées » du projet de CETTE chaîne. Ajoutez-y exactement `http://127.0.0.1:8000/` ET `http://localhost:8000/` (console Google Cloud > API & Services > Identifiants > client OAuth), lancez la connexion depuis `start-oauth-local.bat`. Vérifiez aussi que vous connectez LA chaîne du BON projet (FR et AR = deux projets distincts) |
| « refresh token refusé (invalid_grant) » | Écran de consentement en mode *Testing* (expiration 7 jours) → passer en PRODUCTION puis `php artisan l4:auth {fr\|ar}` ; sinon révoquer l'accès sur myaccount.google.com/permissions et relancer |
| Uploads restent `pending` avec « OAuth non configuré » | `l4:auth fr` / `l4:ar` puis bouton « Réessayer » |
| « Fichier vidéo L3 introuvable » | Vérifier `L3_STORAGE_PATH` et la présence du fichier côté L3 (`l4:doctor` teste la résolution du dernier job) |
| Connexion refusée après le consentement Google | `start-oauth-local.bat` n'est pas actif — le retour OAuth atterrit sur `http://127.0.0.1:8000/` (relancez-le puis reprenez `l4:auth {fr\|ar}`) |
| `duplicate entry` sur `l4_uploads` | Ne peut pas arriver : la clé `UNIQUE(channel_id, narration_job_id)` protège l'idempotence ; relancer `l4:retry` |
| Quota `skipped` alors que tout est prêt | Reset à minuit PT ; relancer le lendemain avec « Réessayer » ou `l4:retry {id}` |
| Dashboard inaccessible | vhost/hosts (§3), puis `php artisan l4:doctor` |
| Posts sociaux `failed` | `l4:social:status --failed` : le message d'erreur (sans secret) dit exactement ce qui manque ; corrigez le `.env` puis « ↻ » sur le dashboard ou `l4:social:publish --retry={id}` |

## 11. Schéma des tables L4 (base `joboffers`)

- **`l4_channels`** — chaînes FR/AR (code, projet Google, tokens chiffrés,
  confidentialité/catégorie/fuseau par défaut).
- **`l4_uploads`** — file et suivi (`UNIQUE(channel_id, narration_job_id)`,
  statuts, sous-statuts miniature/sous-titres/playlist/commentaire,
  `youtube_video_id`, `publish_at`, `attempts`, `meta` : render_theme,
  variant, offer_url).
- **`l4_upload_events`** — journal horodaté de chaque action (jamais de
  secret : messages passés au détarteur `SecretScrubber`).
- **`l4_quota_usage`** — `UNIQUE(google_project, usage_date)` (date au
  fuseau Pacific).
- **`l4_playlists`**, **`l4_upload_slots`** — playlists métier et créneaux
  de publication.
- **`l4_state`** — curseur `last_seen_job_id` et flags.
- **`l4_analytics_snapshots`** — `UNIQUE(upload_id, captured_on)`.
- **`l4_jobs` / `l4_failed_jobs`** — file de queue dédiée (jamais `jobs`).

## 12. Sécurité

- Aucune écriture hors tables `l4_*` ; commandes destructrices bloquées.
- Tokens OAuth chiffrés avec l'APP_KEY de L4 ; jamais loggués ni exposés
  (`SecretScrubber` sur toute erreur persistée).
- Lecture seule stricte des fichiers L3 (aucune suppression/déplacement ;
  noms horodatés donc immuables, aucune copie nécessaire).
- Application locale « sans auth » : le vhost est en `Require local` —
  n'exposez pas L4 sur Internet.

---

Projet Dream Job — dons : <https://whydonate.com/fundraising/dream-job>
(QR : `C:\Users\Admin\Downloads\YTautomation\qr-dream-job.png`, chemin
configurable via `L4_DONATION_QR_PATH`).
