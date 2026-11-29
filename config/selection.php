<?php

/*
|--------------------------------------------------------------------------
| Sélection quotidienne des offres — maximisation des vues
|--------------------------------------------------------------------------
|
| L4 choisit chaque jour LA meilleure offre pour chaque chaîne (une seule
| vidéo par chaîne et par jour), à partir des offres validées de L1.
| Le score combine la fraîcheur, l'urgence, le salaire, le contrat, la
| ville, l'employeur, l'attractivité du poste, la qualité de l'annonce,
| la source et — progressivement — les vues réelles des vidéos passées.
|
| Tous les poids sont ici : modifiables sans toucher au code.
|
*/

return [

    'enabled' => env('L4_SELECTION_ENABLED', true),

    'timezone' => env('L4_SELECTION_TIMEZONE', 'Africa/Casablanca'),

    // Heure de sélection (le planificateur relance aussi la commande
    // plusieurs fois par jour ; elle ne fait rien si le jour est déjà servi).
    'time' => env('L4_SELECTION_TIME', '04:00'),

    // Les deux chaînes partagent la même offre du jour (une seule offre
    // à produire, en français et en arabe). false = choix indépendant.
    'shared_across_channels' => (bool) env('L4_SELECTION_SHARED', true),

    // Une offre déjà choisie n'est pas reprise avant N jours.
    'reuse_after_days' => (int) env('L4_SELECTION_REUSE_DAYS', 60),

    // Les annonces plus anciennes sont ignorées (fraîcheur).
    'lookback_days' => (int) env('L4_SELECTION_LOOKBACK_DAYS', 45),

    'candidate_limit' => 800,

    // Table L1 lue pour le scoring (jamais modifiée par L4).
    'source_table' => env('L4_SELECTION_SOURCE_TABLE', 'job_offers'),

    // Table contractuelle utilisée par L2 (vue des offres validées).
    'offer_table' => env('L4_SELECTION_OFFER_TABLE', 'job_offers_published'),

    // Annonces multi-postes (« recrute 10 profils ») : écartées en priorité,
    // elles ne décrivent pas assez UNE offre pour une vidéo crédible.
    // Multiplicateur appliqué au score final (0.55 = -45 %).
    'multi_offer_penalty' => (float) env('L4_SELECTION_MULTI_OFFER_PENALTY', 0.55),

    // Somme = 1.0.
    'weights' => [
        'freshness' => 0.14,
        'urgency' => 0.08,
        'salary' => 0.15,
        'contract' => 0.09,
        'location' => 0.12,
        'company' => 0.07,
        'appeal' => 0.14,
        'quality' => 0.10,
        'source' => 0.04,
        'learning' => 0.07,
    ],

    // Poids des villes (une offre située dans une grande ville touche
    // beaucoup plus de candidats).
    'cities' => [
        'casablanca' => 1.00,
        'rabat' => 0.95,
        'marrakech' => 0.90,
        'tanger' => 0.88,
        'agadir' => 0.85,
        'fes' => 0.80,
        'meknes' => 0.78,
        'oujda' => 0.75,
        'kenitra' => 0.75,
        'tetouan' => 0.72,
        'sale' => 0.80,
        'mohammedia' => 0.78,
        'el jadida' => 0.72,
        'safi' => 0.68,
        'beni mellal' => 0.68,
        'nador' => 0.66,
        'khouribga' => 0.64,
        'settat' => 0.66,
        'temara' => 0.74,
        'essaouira' => 0.62,
    ],

    // Employeurs connus : leur nom dans le titre ou la société attire
    // davantage de clics.
    'brands' => [
        'attijariwafa', 'banque populaire', 'bank of africa', 'bmce', 'cih',
        'credit du maroc', 'societe generale', 'axa', 'saham', 'wafa assurance',
        'allianz', 'ocp', 'managem', 'sonasid', 'cosumar', 'lesieur', 'dari',
        'aiguebelle', 'sothema', 'cooper pharma', 'oncf', 'royal air maroc',
        'renault', 'stellantis', 'capgemini', 'concentrix', 'teleperformance',
        'intelcia', 'sitel', 'inwi', 'orange', 'maroc telecom', 'marjane',
        'carrefour', "label'vie", 'bim', 'decathlon', 'dhl', 'amana',
        'lydec', 'amendis', 'veolia', 'nestle', 'unilever', 'danone',
        'coca-cola', 'pepsi', 'sidi ali', 'oulmes', 'poste maroc',
    ],

    // Termes qui, dans le TITRE, augmentent l'attractivité (vues).
    'appeal_keywords' => [
        'sans experience' => 0.28,
        'debutant' => 0.24,
        'urgent' => 0.20,
        'recrutement' => 0.16,
        'recrute' => 0.14,
        'plusieurs postes' => 0.22,
        'postes' => 0.10,
        'salaire' => 0.20,
        'cdi' => 0.18,
        'teletravail' => 0.22,
        'temps plein' => 0.10,
        'temps partiel' => 0.08,
        'formation' => 0.14,
        'logement' => 0.14,
        'transport' => 0.12,
        'prime' => 0.12,
        '13eme mois' => 0.16,
        'immediatement' => 0.16,
        'grande campagne' => 0.24,
        'stage' => 0.12,
        'alternance' => 0.12,
    ],

    // Familles de métiers à forte demande (bonus sur le titre).
    'job_families' => [
        'commercial' => 0.10, 'vente' => 0.10, 'conseiller client' => 0.14,
        'service client' => 0.14, 'call center' => 0.12, 'developpeur' => 0.14,
        'data' => 0.10, 'comptable' => 0.10, 'infirmier' => 0.14,
        'aide-soignant' => 0.12, 'chauffeur' => 0.12, 'livreur' => 0.10,
        'agent de securite' => 0.10, 'caissier' => 0.10, 'serveur' => 0.10,
        'cuisinier' => 0.10, 'operateur' => 0.10, 'technicien' => 0.10,
        'electricien' => 0.08, 'mecanicien' => 0.08, 'assistant' => 0.08,
        'secretaire' => 0.08, 'receptionniste' => 0.08,
    ],

    'sources' => [
        'anapec' => 1.00,
        'emploi-public' => 0.95,
        'rekrute' => 0.90,
        'dreamjob' => 0.85,
    ],

    // Apprentissage borné à partir des vues réelles (l4_analytics_snapshots).
    // Consultatif uniquement, DESACTIVE par defaut: aucune decision
    // automatique ne doit modifier videos, cadence, titres ou miniatures.
    'learning' => [
        'enabled' => env('L4_SELECTION_LEARNING_ENABLED', false),
        'min_samples' => 3,
        // Écart maximal appliqué au score (jamais plus de ±15 %).
        'max_effect' => 0.15,
    ],
];
