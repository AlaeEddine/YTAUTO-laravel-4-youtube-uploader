<?php

/*
|--------------------------------------------------------------------------
| Configuration Réseaux sociaux / L4 — Dream Job
|--------------------------------------------------------------------------
|
| Comme pour YouTube : CHAQUE plateforme a une version FR et une version AR.
| Une vidéo FR publiée sur YouTube est republiée sur les comptes FR de
| chaque réseau ; une vidéo AR sur les comptes AR.
|
| La publication sociale démarre UNIQUEMENT quand la vidéo YouTube est
| réellement publiée (statut `published`, jamais `scheduled` : on ne
| diffuse pas le lien d'une vidéo encore privée).
|
| Une plateforme non configurée (identifiants vides) est simplement
| ignorée : aucun post n'est créé, aucune erreur n'est bloquante — le
| `l4:doctor` liste précisément ce qui est prêt et ce qui manque.
|
| Secrets dans .env uniquement ; les tokens OAuth obtenus (TikTok) sont
| chiffrés en base (table l4_social_accounts, casts `encrypted`).
|
*/

return [

    /*
    |----------------------------------------------------------------------
    | Passerelle sociale : 'real' (API réelles) ou 'fake' (simulation locale)
    |----------------------------------------------------------------------
    | SOCIAL_GATEWAY=fake publie « à blanc » : les quatre réseaux sont
    | simulés (ids et permalinks fictifs) pour valider toute la mécanique
    | (création des posts, file, retries, dashboard) sans compte réel.
    | Ne JAMAIS laisser `fake` en production.
    |----------------------------------------------------------------------
    */
    'gateway' => env('SOCIAL_GATEWAY', 'real'),

    /*
    |----------------------------------------------------------------------
    | Commutateur général : L4_SOCIAL_ENABLED=false désactive TOUTE la
    | publication sociale (aucun post créé, même pour les plateformes
    | configurées). YouTube reste fonctionnel.
    |----------------------------------------------------------------------
    */
    'enabled' => (bool) env('L4_SOCIAL_ENABLED', true),

    /*
    |----------------------------------------------------------------------
    | Facebook — Pages. Une PAGE par langue, token d'accès à la page.
    |
    | Comment obtenir un token de page (une fois par page) :
    |  1. https://developers.facebook.com → votre application → « Outils
    |     Graph » (Graph API Explorer) ;
    |  2. connectez-vous en propriétaire de la page, générez un token
    |     utilisateur avec les permissions : pages_show_list,
    |     pages_read_engagement, pages_manage_posts, pages_manage_video ;
    |  3. « Jeton d'accès étendu » (extend) pour obtenir un token
    |     longue durée (~60 jours) ;
    |  4. GET /me/accounts?fields=name,access_token → copiez le token DE LA
    |     PAGE (il n'expire pas tant que la page/le mot de passe existe) ;
    |  5. collez-le dans FACEBOOK_PAGE_TOKEN_FR / _AR.
    |----------------------------------------------------------------------
    */
    'facebook' => [
        'api_version' => env('FACEBOOK_API_VERSION', 'v21.0'),
        'fr' => [
            'page_id' => env('FACEBOOK_PAGE_ID_FR'),
            'access_token' => env('FACEBOOK_PAGE_TOKEN_FR'),
        ],
        'ar' => [
            'page_id' => env('FACEBOOK_PAGE_ID_AR'),
            'access_token' => env('FACEBOOK_PAGE_TOKEN_AR'),
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | TikTok — Content Posting API. Un COMPTE par langue.
    |
    |  - identifiants OAuth : TIKTOK_CLIENT_KEY / TIKTOK_CLIENT_SECRET
    |    (application TikTok for Developers, produit « Content Posting ») ;
    |  - connexion : php artisan l4:social:auth tiktok fr  (ou /ar) puis
    |    ouvrez l'URL affichée avec le compte TikTok de la langue —
    |    les tokens sont chiffrés en base et rafraîchis automatiquement ;
    |  - variante manuelle : TIKTOK_ACCESS_TOKEN_FR / _AR (expire en 24 h,
    |    peu recommandé) ;
    |  - privacy_level : SELF_ONLY par défaut (seule valeur autorisée avant
    |    validation de l'application par TikTok) — passez à
    |    PUBLIC_TO_EVERYONE (variable TIKTOK_PRIVACY_FR/_AR) une fois
    |    l'audit TikTok « Direct Post » approuvé.
    |----------------------------------------------------------------------
    */
    'tiktok' => [
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        // Port de bouclage accepté par TikTok pour le retour OAuth.
        'redirect_uri' => env('TIKTOK_REDIRECT_URI', 'http://localhost:8000/l4/social/callback/tiktok'),
        'fr' => [
            'access_token' => env('TIKTOK_ACCESS_TOKEN_FR'),
            'open_id' => env('TIKTOK_OPEN_ID_FR'),
            'privacy_level' => env('TIKTOK_PRIVACY_FR', 'SELF_ONLY'),
        ],
        'ar' => [
            'access_token' => env('TIKTOK_ACCESS_TOKEN_AR'),
            'open_id' => env('TIKTOK_OPEN_ID_AR'),
            'privacy_level' => env('TIKTOK_PRIVACY_AR', 'SELF_ONLY'),
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | Instagram — Graph API (compte Business/Creator relié à une Page
    | Facebook). Un COMPTE par langue.
    |
    |  - le compte Instagram doit être Business/Créateur, lié à une page
    |    Facebook (paramètres Instagram → « Page liée ») ;
    |  - token : même déroulé que Facebook (Graph API Explorer) avec les
    |    permissions instagram_basic + instagram_content_publish, puis
    |    GET /me/accounts?fields=instagram_business_account pour l'ID IG ;
    |  - INSTAGRAM_*_FR/_AR : identifiant du compte business + token.
    |  - CONTRAINTE : l'API Instagram télécharge la vidéo depuis une URL
    |    PUBLIQUE. Renseignez L3_PUBLIC_APP_URL (ex. tunnel Cloudflare /
    |    ngrok vers le site L3 : https://xxxx.trycloudflare.com) pour que
    |    {L3_PUBLIC_APP_URL}/storage/{video_path} soit joignable.
    |    Sans cette URL publique, les posts Instagram passent en `skipped`.
    |----------------------------------------------------------------------
    */
    'instagram' => [
        'api_version' => env('FACEBOOK_API_VERSION', 'v21.0'),
        'public_base_url' => env('L3_PUBLIC_APP_URL'),
        'fr' => [
            'business_id' => env('INSTAGRAM_BUSINESS_ID_FR'),
            'access_token' => env('INSTAGRAM_ACCESS_TOKEN_FR'),
        ],
        'ar' => [
            'business_id' => env('INSTAGRAM_BUSINESS_ID_AR'),
            'access_token' => env('INSTAGRAM_ACCESS_TOKEN_AR'),
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | LinkedIn — API « Assets » + posts d'un MEMBRE. Un compte par langue.
    |
    |  1. https://www.linkedin.com/developers → créer une application
    |     (produit « Share on LinkedIn », permission w_member_social) ;
    |  2. dans « Auth » → jeton d'accès OAuth 2.0 (Authentification de
    |     l'utilisateur) pour votre compte membre, scopes w_member_social
    |     + r_basicprofile — copiez le token (valide ~60 jours : notez la
    |     date dans votre agenda, l4:doctor vous le rappellera) ;
    |  3. LINKEDIN_PERSON_URN_FR/_AR : « urn:li:person:XXXXXX » (visible
    |     dans la réponse /v2/userinfo, claim `sub`) ;
    |  4. LINKEDIN_ACCESS_TOKEN_FR/_AR : le token.
    |----------------------------------------------------------------------
    */
    'linkedin' => [
        'fr' => [
            'person_urn' => env('LINKEDIN_PERSON_URN_FR'),
            'access_token' => env('LINKEDIN_ACCESS_TOKEN_FR'),
        ],
        'ar' => [
            'person_urn' => env('LINKEDIN_PERSON_URN_AR'),
            'access_token' => env('LINKEDIN_ACCESS_TOKEN_AR'),
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | Limites défensives par plateforme (titres/captions/hashtags).
    | Les valeurs réelles des plateformes sont plus basses que ces plafonds ;
    | on s'arrête avant pour ne JAMAIS couper un CTA ou le lien du don.
    |----------------------------------------------------------------------
    */
    'limits' => [
        // TikTok compte en unités UTF-16, 150 max, 4 hashtags max.
        'tiktok_title' => 145,
        'tiktok_hashtags' => 4,
        // Instagram : caption 2200 max, 30 hashtags max.
        'instagram_caption' => 2100,
        'instagram_hashtags' => 10,
        // Facebook : 63 206 caractères — on reste raisonnable.
        'facebook_description' => 5000,
        // LinkedIn : commentaire 3000 max, titre média 200 max.
        'linkedin_commentary' => 2900,
        'linkedin_media_title' => 190,
    ],

    /*
    |----------------------------------------------------------------------
    | HTTP (tous les réseaux) — mêmes valeurs que YouTube.
    |----------------------------------------------------------------------
    */
    'http' => [
        'timeout' => 600,
        'connect_timeout' => 30,
    ],
];
