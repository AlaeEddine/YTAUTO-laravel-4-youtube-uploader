<?php

/*
|--------------------------------------------------------------------------
| Configuration YouTube / L4 — Uploadeur automatique Dream Job
|--------------------------------------------------------------------------
|
| Deux chaînes distinctes = deux projets Google Cloud distincts (quotas
| API séparés), un couple client_id/client_secret et un refresh token par
| chaîne. Les secrets restent dans .env ; les tokens OAuth obtenus sont
| chiffrés en base (casts `encrypted` sur l4_channels).
|
*/

return [

    /*
    |----------------------------------------------------------------------
    | Passerelle YouTube : 'google' (réelle) ou 'fake' (simulation locale)
    |----------------------------------------------------------------------
    |
    | YOUTUBE_GATEWAY=fake permet d'exécuter TOUT le pipeline à blanc
    | (upload, miniature, sous-titres, playlist, commentaire, quota,
    | analytics) sans appeler l'API Google. Utile pour valider
    | l'installation et la mécanique interne. Ne JAMAIS laisser `fake`
    | en production.
    |
    */
    'gateway' => env('YOUTUBE_GATEWAY', 'google'),

    /*
    |----------------------------------------------------------------------
    | OAuth — URI de redirection.
    |
    | RÈGLE RÉELLE DE GOOGLE (vérifiée — cause exacte du « Erreur 400 :
    | redirect_uri_mismatch » sur un client OAuth « Application Web ») :
    | l'URI envoyée doit correspondre OCTET PAR OCTET à l'une des
    | « URI de redirection autorisées » déclarées dans la console Google
    | Cloud (API & Services > Identifiants > client OAuth) :
    |   - schéma : http est toléré UNIQUEMENT sur localhost / 127.0.0.1,
    |     sinon https obligatoire ;
    |   - HÔTE : « localhost » et « 127.0.0.1 » sont DEUX URI DIFFÉRENTES ;
    |   - PORT : il compte (la règle « port de bouclage ignoré » n'existe
    |     QUE pour les clients « Application de bureau » — Desktop) ;
    |   - CHEMIN + SLASH FINAL : « http://127.0.0.1:8000 » et
    |     « http://127.0.0.1:8000/ » ne sont PAS interchangeables.
    |
    | UN CLIENT WEB NOUVELLEMENT CRÉÉ N'A AUCUNE URI PRÉ-ENREGISTRÉE :
    | il faut ajouter soi-même, dans CHAQUE projet Google Cloud (FR et AR),
    | les deux entrées suivantes (à l'identique, avec le slash final) :
    |   http://127.0.0.1:8000/
    |   http://localhost:8000/
    |
    | L4 envoie l'origine EXACTE du navigateur qui lance la connexion
    | (auto-détection dans OAuthController : http://127.0.0.1:8000/ ou
    | http://localhost:8000/ selon l'hôte utilisé — ClientFactory
    | normalise le slash final), donc le retour OAuth atterrit toujours
    | sur le serveur artisan de start-oauth-local.bat.
    |----------------------------------------------------------------------
    */
    'redirect_uri' => env('YOUTUBE_REDIRECT_URI', 'http://127.0.0.1:8000/'),

    /*
    |----------------------------------------------------------------------
    | Départ du flux OAuth (bouton « Connecter » du dashboard) : sur le
    | serveur loopback http://127.0.0.1:8000 (start-oauth-local.bat), où le
    | retour OAuth est garanti — même hôte, même port que la redirection.
    |----------------------------------------------------------------------
    */
    'oauth_start_uri' => env('YOUTUBE_OAUTH_START_URI', 'http://127.0.0.1:8000/l4/oauth/'),

    /*
    |----------------------------------------------------------------------
    | Scopes OAuth demandés.
    |  - youtube.upload    : envoi des vidéos / miniatures / sous-titres
    |  - youtube.force-ssl : playlists, commentaires, gestion
    |  - youtube.readonly  : lecture (état des vidéos)
    |  - yt-analytics.readonly : rapports Analytics (l4:analytics:sync)
    |----------------------------------------------------------------------
    */
    'scopes' => [
        'https://www.googleapis.com/auth/youtube.upload',
        'https://www.googleapis.com/auth/youtube.force-ssl',
        'https://www.googleapis.com/auth/youtube.readonly',
        'https://www.googleapis.com/auth/yt-analytics.readonly',
    ],

    /*
    |----------------------------------------------------------------------
    | Identifiants OAuth par chaîne (un projet Google Cloud par chaîne).
    |----------------------------------------------------------------------
    */
    // Un projet Google Cloud PAR CHAÎNE : le quota YouTube est attribué au
    // projet, jamais à la chaîne. Si les deux chaînes pointent sur le même
    // projet, elles partagent le même compteur et la première épuise le
    // quota de la seconde. Ne jamais laisser les deux valeurs identiques.
    'channels' => [
        'fr' => [
            'google_project' => env('YOUTUBE_FR_GOOGLE_PROJECT', 'dreamjob-youtube-fr'),
            'client_id' => env('YOUTUBE_FR_CLIENT_ID') ?: env('YOUTUBE_CLIENT_ID'),
            'client_secret' => env('YOUTUBE_FR_CLIENT_SECRET') ?: env('YOUTUBE_CLIENT_SECRET'),
        ],
        'ar' => [
            'google_project' => env('YOUTUBE_AR_GOOGLE_PROJECT', 'dreamjob-youtube-ar'),
            'client_id' => env('YOUTUBE_AR_CLIENT_ID') ?: env('YOUTUBE_CLIENT_ID'),
            'client_secret' => env('YOUTUBE_AR_CLIENT_SECRET') ?: env('YOUTUBE_CLIENT_SECRET'),
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | Identité attendue des chaînes (vérifiée au retour OAuth).
    | Empêche d'envoyer les vidéos FR sur la chaîne AR et inversement.
    |----------------------------------------------------------------------
    */
    'expected_handles' => [
        'fr' => '@Dream-Job-Morocco-2',
        'ar' => '@Dream-Job-Morocco',
    ],

    /*
    |----------------------------------------------------------------------
    | Chemin racine du disque public de L3 (LECTURE SEULE).
    | Chemin absolu d'un média L3 = {l3_storage_path}/{video_path}.
    |----------------------------------------------------------------------
    */
    'l3_storage_path' => env('L3_STORAGE_PATH'),

    /*
    |----------------------------------------------------------------------
    | Contrôle d'exploitabilité des artefacts MP4 reçus de L3
    |----------------------------------------------------------------------
    | L4 ne génère pas de vidéo : il refuse un MP4 inexploitable avant tout
    | appel YouTube. L'analyse structurelle est toujours exécutée ; FFprobe,
    | lorsqu'il est disponible, ajoute une validation de décodabilité.
    | Un FFprobe exigé mais absent = REFUS explicite (jamais un PASS tacite).
    */
    'artifacts' => [
        'ffprobe_enabled' => env('L4_ARTIFACT_FFPROBE_ENABLED', true),
        'ffprobe_binary' => env('L4_FFPROBE_BINARY'),
        'ffprobe_timeout' => (int) env('L4_FFPROBE_TIMEOUT', 15),
        // Bornes FFprobe : éviter un scan interminable sur un gros fichier.
        'ffprobe_probesize' => (string) env('L4_FFPROBE_PROBESIZE', '100M'),
        'ffprobe_analyzeduration' => (string) env('L4_FFPROBE_ANALYZEDURATION', '100000000'),
        'ffprobe_max_output_bytes' => (int) env('L4_FFPROBE_MAX_OUTPUT', 262144),
        // Le contrat L3 -> L4 n'impose pas la piste audio : ne pas en faire
        // une règle arbitraire. Activer seulement si le contrat l'exige.
        'require_audio' => env('L4_ARTIFACT_REQUIRE_AUDIO', false),
        // Tolérance entre la durée du conteneur et celle de la piste vidéo.
        'duration_drift_seconds' => (float) env('L4_ARTIFACT_DURATION_DRIFT', 2.0),
        'max_file_bytes' => (int) env('L4_ARTIFACT_MAX_BYTES', 8 * 1024 * 1024 * 1024),
    ],

    /*
    |----------------------------------------------------------------------
    | Uploads
    |----------------------------------------------------------------------
    */
    'uploads' => [
        // Taille des chunks de l'upload resumable (8 Mo — bon compromis
        // fiabilité/débit sur une ligne domestique).
        'chunk_size' => 8 * 1024 * 1024,
        // Timeout Guzzle par requête HTTP (init + chaque chunk PUT).
        'http_timeout' => 600,
        'connect_timeout' => 30,
    ],

    /*
    |----------------------------------------------------------------------
    | SEO intégré (sans réécrire le contenu L3)
    |----------------------------------------------------------------------
    */
    'seo' => [
        // Ajouter 3 hashtags en tête de description s'ils n'y sont pas
        // déjà (sans dupliquer ceux déjà présents en fin de description).
        'prepend_hashtags' => env('L4_SEO_HASHTAGS', true),
        'max_hashtags' => 3,
    ],

    /*
    |----------------------------------------------------------------------
    | Synchronisation L3 -> L4 (l4:sync)
    |----------------------------------------------------------------------
    */
    'sync' => [
        // Fenêtre de rattrapage sous le curseur : un job L3 dont le pack
        // YouTube a été généré après le passage du curseur est re-scanné
        // ici (idempotent). 0 = id du dernier job découvert.
        'catchup_window' => max(50, (int) env('L4_SYNC_CATCHUP_WINDOW', 500)),
    ],

    /*
    |----------------------------------------------------------------------
    | Programmation (privacy=private + publishAt sur les créneaux
    | l4_upload_slots, fuseau de la chaîne, défaut Africa/Casablanca).
    | Si aucune créneau actif n'est défini : publication immédiate avec la
    | confidentialité par défaut de la chaîne.
    |----------------------------------------------------------------------
    */
    /*
    |----------------------------------------------------------------------
    | Arrêt d'urgence — aucun appel YouTube n'est effectué tant que ce
    | drapeau est à true. Positionner YT_PIPELINE_PAUSED=0 pour reprendre.
    |----------------------------------------------------------------------
    */
    'paused' => (bool) env('YT_PIPELINE_PAUSED', false),

    'scheduling' => [
        'enabled' => env('L4_SCHEDULING_ENABLED', true),
        'max_days_ahead' => 30,
        // Fuseau de référence de la cadence (les radios ont leur propre fuseau).
        'timezone' => env('L4_SCHEDULING_TIMEZONE', 'Africa/Casablanca'),
        // Créneaux officiels : 10:00 et 22:00 Africa/Casablanca, 7j/7.
        // C'est la SEULE source de vérité : UploadSlotSynchronizer recrée ces
        // lignes dans l4_upload_slots (auto-guérison si la table est vidée),
        // PublishingScheduler et OfferSelector lisent ce tableau.
        'slots' => ['10:00', '22:00'],
        // Deux vidéos publiées par chaîne et par jour (10:00 et 22:00
        // Casablanca), soit 4 vidéos/jour au total (2 FR + 2 AR). Le rendu
        // L3 est monothread : au-delà, le retard s'accumule indéfiniment.
        // Le quota Google/YouTube reste par projet (bucket API séparé).
        'max_per_channel_per_day' => max(1, (int) env('L4_MAX_PER_CHANNEL_PER_DAY', 2)),
        // Garde-fou global : jamais plus de 4 vidéos/jour au total (toutes chaînes).
        'max_per_day_total' => max(1, (int) env('L4_MAX_PER_DAY_TOTAL', 4)),
    ],

    /*
    |----------------------------------------------------------------------
    | Dons Dream Job (commentaire auteur sous chaque vidéo).
    |----------------------------------------------------------------------
    */
    'donation' => [
        'url' => env('L4_DONATION_URL', 'https://whydonate.com/fundraising/dream-job'),
        'qr_path' => env('L4_DONATION_QR_PATH'),
    ],

    /*
    |----------------------------------------------------------------------
    | Réseaux sociaux Dream Job — ajoutés à la description publiée.
    |
    | Une section « Suivez Dream Job » est insérée (UNE fois par vidéo) juste
    | avant le bloc don par CrossLinkService. Chaîne vide = plateforme
    | absente de la description : ne remplir que les comptes réellement
    | créés, dans .env (L4_SOCIAL_*).
    |----------------------------------------------------------------------
    */
    'social' => [
        'facebook' => env('L4_SOCIAL_FACEBOOK', ''),
        'instagram' => env('L4_SOCIAL_INSTAGRAM', ''),
        'tiktok' => env('L4_SOCIAL_TIKTOK', ''),
        'x' => env('L4_SOCIAL_X', ''),
        'whatsapp' => env('L4_SOCIAL_WHATSAPP', ''),
        'telegram' => env('L4_SOCIAL_TELEGRAM', ''),
    ],

    /*
    |----------------------------------------------------------------------
    | Analytics (l4:analytics:sync)
    |----------------------------------------------------------------------
    */
    'analytics' => [
        // L'API YouTube Analytics ne remonte pas encore les impressions/CTR
        // (demande Google refusée — Won't Fix) : colonnes laissées à NULL,
        // le reste (vues, likes, commentaires, abonnés gagnés, durée moyenne
        // de visionnage, rétention moyenne) est synchronisé chaque jour.
        'metrics' => 'views,likes,comments,subscribersGained,averageViewDuration,averageViewPercentage',
        // Limite de l'API : fenêtre max 90 jours par requête (granularité jour).
        'window_days' => 89,
    ],
];
