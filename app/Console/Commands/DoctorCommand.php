<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Models\L4State;
use App\Services\L4\L3Reader;
use App\Services\L4\L3Storage;
use App\Services\L4\QuotaService;
use App\Services\L4\Support\SecretScrubber;
use Google\Service\YouTube;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * l4:doctor — diagnostic complet de l'installation :
 * base partagée, tables L3 lisibles, chemins L3, tokens, quota, disque,
 * file de queue, réseau Google, mode OAuth « Testing ».
 */
class DoctorCommand extends Command
{
    protected $signature = 'l4:doctor {--mark-oauth-production : Confirmer que l\'écran de consentement OAuth est passé en PRODUCTION}';

    protected $description = 'Diagnostic L4 : base partagée, L3, chemins, tokens, quota, disque, queue';

    /** @var array<int, array{0: string, 1: string, 2: string}> [niveau, message, détail] */
    private array $results = [];

    private const OK = 'OK';

    private const WARN = 'ATTENTION';

    private const FAIL = 'ERREUR';

    public function handle(): int
    {
        if ($this->option('mark-oauth-production')) {
            L4State::set('oauth_production_confirmed', '1');
            $this->info('Merci — le rappel « écran de consentement en Production » ne sera plus affiché en alerte.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('<fg=cyan;options=bold>L4 — Uploadeur YouTube · Dream Job</>', now()->format('d/m/Y H:i'));
        $this->newLine();

        $this->checkRuntime();
        $this->checkDatabase();
        $this->checkCursor();
        $this->checkChannels();
        $this->checkSelection();
        $this->checkStorage();
        $this->checkQuota();
        $this->checkQueue();
        $this->checkNetwork();
        $this->checkEnrichment();
        $this->checkSocial();

        $this->newLine();

        $failures = count(array_filter($this->results, fn ($r) => $r[0] === self::FAIL));
        $warnings = count(array_filter($this->results, fn ($r) => $r[0] === self::WARN));

        foreach ($this->results as [$level, $message, $detail]) {
            $tag = match ($level) {
                self::OK => '<fg=black;bg=green>[  OK   ]</>',
                self::WARN => '<fg=black;bg=yellow>[ATTENTION]</>',
                default => '<fg=white;bg=red>[ ERREUR ]</>',
            };

            $this->line(" {$tag} {$message}".($detail !== '' ? " — <fg=gray>{$detail}</>" : ''));
        }

        $this->newLine();

        if ($failures > 0) {
            $this->components->error("{$failures} erreur(s) bloquante(s), {$warnings} avertissement(s). Corrigez les erreurs avant d'activer l'automatisation.");

            return self::FAILURE;
        }

        if ($warnings > 0) {
            $this->components->warn("Aucune erreur bloquante, {$warnings} avertissement(s) à vérifier.");
        } else {
            $this->components->info('Diagnostic complet : tout est opérationnel.');
        }

        return self::SUCCESS;
    }

    private function add(string $level, string $message, string $detail = ''): void
    {
        $this->results[] = [$level, $message, $detail];
    }

    /**
     * Enrichissement de description : don, QR, réseaux sociaux, lien croisé
     * FR <-> AR (CrossLinkService, déclenché par l4:sync).
     */
    private function checkEnrichment(): void
    {
        $donation = trim((string) config('youtube.donation.url'));
        $qr = trim((string) config('youtube.donation.qr_path'));

        $this->add(
            $donation !== '' ? self::OK : self::FAIL,
            'Lien de don configuré',
            $donation !== '' ? $donation : 'L4_DONATION_URL vide — le CTA don manquera dans les commentaires'
        );

        $this->add(
            $qr !== '' && is_file($qr) ? self::OK : self::WARN,
            'QR de don (vidéo et fin de vidéo L3)',
            $qr !== '' ? $qr : 'L4_DONATION_QR_PATH vide ou introuvable'
        );

        $social = array_filter(
            (array) config('youtube.social', []),
            static fn ($url): bool => is_string($url) && trim($url) !== ''
        );

        $this->add(
            $social !== [] ? self::OK : self::WARN,
            'Réseaux sociaux (section « Suivez Dream Job »)',
            $social !== []
                ? count($social).' réseau(x) : '.implode(', ', array_keys($social))
                : 'aucun L4_SOCIAL_* configuré — la section réseaux sociaux est simplement absente des descriptions'
        );
    }

    /**
     * Publication multi-réseaux : chaque plateforme × chaque langue.
     * Une plateforme non configurée est absente de la diffusion (aucune
     * erreur bloquante) — le diagnostic liste précisément ce qui manque.
     */
    private function checkSocial(): void
    {
        $this->newLine();
        $this->line(' <fg=cyan;options=bold>Réseaux sociaux (chaque plateforme : version FR et version AR)</>');

        if (! (bool) config('social.enabled', true)) {
            $this->add(self::WARN, 'Publication sociale désactivée', 'L4_SOCIAL_ENABLED=false — YouTube seul est actif');

            return;
        }

        if ((string) config('social.gateway') === 'fake') {
            $this->add(self::WARN, 'Passerelle sociale : fake (SIMULATION)', 'aucune vidéo ne sera réellement envoyée — repassez SOCIAL_GATEWAY=real');

            return;
        }

        $factory = app(\App\Services\L4\Social\SocialGatewayFactory::class);
        $anyReady = false;

        foreach ($factory->all() as $platform => $gateway) {
            foreach (['fr', 'ar'] as $locale) {
                $ready = $gateway->isConfigured($locale);
                $anyReady = $anyReady || $ready;

                $tiktok = $platform === 'tiktok'
                    ? (\App\Models\SocialAccount::findAccount('tiktok', $locale) !== null)
                    : false;

                $this->add(
                    $ready ? self::OK : self::WARN,
                    sprintf('%s %s — %s', $gateway->label(), strtoupper($locale), $ready ? 'prêt' : 'non configuré'),
                    $ready
                        ? ($tiktok ? 'compte OAuth connecté (tokens chiffrés en base)' : $gateway->requiredEnv($locale))
                        : $gateway->requiredEnv($locale)
                );
            }
        }

        $this->add(
            $anyReady ? self::OK : self::WARN,
            'Diffusion sociale',
            $anyReady
                ? 'les vidéos réellement publiées seront republiées sur les réseaux configurés (rattrapage à chaque l4:sync)'
                : 'aucun réseau configuré — les vidéos partent uniquement sur YouTube (renseignez les variables L4_SOCIAL_*/TIKTOK_*/FACEBOOK_*/INSTAGRAM_*/LINKEDIN_*)'
        );

        if ((string) config('social.tiktok.fr.privacy_level', 'SELF_ONLY') === 'SELF_ONLY'
            || (string) config('social.tiktok.ar.privacy_level', 'SELF_ONLY') === 'SELF_ONLY') {
            $this->add(
                self::WARN,
                'TikTok privacy_level SELF_ONLY',
                'tant que l\'application TikTok n\'a pas passé l\'audit « Direct Post », les vidéos TikTok restent PRIVÉES — passez TIKTOK_PRIVACY_FR/_AR=PUBLIC_TO_EVERYONE après approbation'
            );
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('l4_social_posts')) {
            $published = (int) \Illuminate\Support\Facades\DB::table('l4_social_posts')->where('status', 'published')->count();
            $failed = (int) \Illuminate\Support\Facades\DB::table('l4_social_posts')->where('status', 'failed')->count();

            $this->add(
                $failed > 0 ? self::WARN : self::OK,
                'Publications sociales',
                "{$published} publiée(s), {$failed} en échec (l4:social:status --failed)"
            );
        } else {
            $this->add(self::WARN, 'Table l4_social_posts absente', 'lancez : php artisan migrate');
        }
    }

    // ------------------------------------------------------------------

    private function checkRuntime(): void
    {
        $this->add(self::OK, 'PHP '.PHP_VERSION);

        $missing = array_values(array_diff(
            ['curl', 'openssl', 'mbstring', 'fileinfo', 'pdo_mysql', 'json'],
            get_loaded_extensions()
        ));

        if ($missing !== []) {
            $this->add(self::FAIL, 'Extensions PHP manquantes : '.implode(', ', $missing), 'Activez-les dans php.ini de XAMPP');
        } else {
            $this->add(self::OK, 'Extensions PHP requises présentes (curl, openssl, mbstring, fileinfo, pdo_mysql)');
        }

        $this->add(
            class_exists(YouTube::class) ? self::OK : self::FAIL,
            'Librairie google/apiclient',
            class_exists(YouTube::class) ? 'installée' : 'absente — lancez : composer install'
        );

        $gateway = (string) config('youtube.gateway');
        $this->add(
            $gateway === 'google' ? self::OK : self::WARN,
            'Passerelle YouTube : '.$gateway,
            $gateway === 'fake' ? 'MODE SIMULATION — aucune vidéo réelle ne sera envoyée. Repassez YOUTUBE_GATEWAY=google' : ''
        );
    }

    private function checkDatabase(): void
    {
        try {
            DB::selectOne('SELECT 1');
            $this->add(self::OK, sprintf(
                'Base `%s` accessible (%s@%s:%s)',
                config('database.connections.mysql.database'),
                config('database.connections.mysql.username'),
                config('database.connections.mysql.host'),
                config('database.connections.mysql.port')
            ));
        } catch (\Throwable $e) {
            $this->add(self::FAIL, 'Base partagée `joboffers` INACCESSIBLE', SecretScrubber::clean($e->getMessage()));

            return;
        }

        try {
            $count = app(L3Reader::class)->count();
            $this->add(self::OK, 'Table L3 `narration_jobs` lisible', "{$count} job(s) au total");
        } catch (\Throwable $e) {
            $this->add(self::FAIL, 'Table L3 `narration_jobs` illisible', 'Vérifiez que L3 a bien migré la base `joboffers`');
        }

        $expected = [
            'l4_channels', 'l4_uploads', 'l4_upload_events', 'l4_quota_usage',
            'l4_playlists', 'l4_upload_slots', 'l4_state', 'l4_analytics_snapshots',
            'l4_jobs', 'l4_failed_jobs', 'l4_migrations', 'l4_daily_selections',
        ];

        $missingTables = [];

        foreach ($expected as $table) {
            if (! Schema::hasTable($table)) {
                $missingTables[] = $table;
            }
        }

        if ($missingTables !== []) {
            $this->add(self::FAIL, 'Tables L4 manquantes : '.implode(', ', $missingTables), 'Lancez : php artisan migrate');
        } else {
            $this->add(self::OK, 'Les 12 tables l4_* sont présentes (y compris l4_migrations, la file l4_jobs, l4_failed_jobs et la sélection quotidienne)');
        }

        $migrationTable = (string) config('database.migrations.table');
        $this->add(
            $migrationTable === 'l4_migrations' ? self::OK : self::FAIL,
            "Table de migrations L4 : `{$migrationTable}`",
            $migrationTable === 'l4_migrations' ? 'la table `migrations` de L2/L3 n\'est jamais touchée' : 'doit valoir l4_migrations'
        );
    }

    private function checkCursor(): void
    {
        try {
            $cursor = L4State::getInteger('last_seen_job_id');
            $max = app(L3Reader::class)->maxId();

            if ($cursor === null) {
                $this->add(self::WARN, 'Curseur non initialisé', "premier l4:sync l'initialisera à MAX(id) = {$max} (pas d'upload de l'historique)");
            } else {
                $behind = max(0, $max - $cursor);
                $this->add(
                    $behind > 0 ? self::WARN : self::OK,
                    "Curseur de sync : {$cursor} (MAX(id) L3 = {$max})",
                    $behind > 0 ? "{$behind} job(s) L3 restent à examiner par le prochain l4:sync" : 'à jour'
                );
            }
        } catch (\Throwable $e) {
            $this->add(self::WARN, 'Curseur / MAX(id) L3 non vérifiables', 'table narration_jobs absente ?');
        }
    }

    private function checkChannels(): void
    {
        $channels = Channel::query()->orderBy('code')->get();

        if ($channels->isEmpty()) {
            $this->add(self::FAIL, 'Aucune chaîne configurée dans l4_channels', 'relancez la migration L4');

            return;
        }

        $confirmed = L4State::get('oauth_production_confirmed') === '1';

        foreach ($channels as $channel) {
            $envPrefix = strtoupper('YOUTUBE_'.$channel->code);
            $hasCredentials = filled(config("youtube.channels.{$channel->code}.client_id"))
                && filled(config("youtube.channels.{$channel->code}.client_secret"));

            $this->add(
                $hasCredentials ? self::OK : self::FAIL,
                "Chaîne {$channel->code} — identifiants OAuth ({$envPrefix}_CLIENT_ID/SECRET ou YOUTUBE_CLIENT_ID/SECRET)",
                $hasCredentials ? $channel->google_project.' · attendu '.$channel->handle : 'absents dans .env'
            );

            if ($channel->refresh_token && $channel->youtube_channel_id) {
                $this->add(
                    self::OK,
                    "Chaîne {$channel->code} — identité vérifiée",
                    $channel->handle.' · id '.$channel->youtube_channel_id
                );
            } elseif ($channel->refresh_token) {
                $this->add(self::WARN, "Chaîne {$channel->code} — identité non vérifiée", 'reconnectez avec l4:auth '.$channel->code);
            }

            if (! $channel->refresh_token) {
                $this->add(self::WARN, "Chaîne {$channel->code} — non connectée à YouTube", "lancez : php artisan l4:auth {$channel->code}");
            } else {
                $expiresIn = $channel->token_expires_at
                    ? $channel->token_expires_at->locale('fr')->diffForHumans()
                    : 'date inconnue';

                $this->add(
                    $channel->tokenState() === 'expired' ? self::WARN : self::OK,
                    "Chaîne {$channel->code} — token OAuth ({$channel->tokenState()})",
                    'expiration : '.$expiresIn
                );
            }

            if (! $confirmed) {
                $this->add(self::WARN, "Chaîne {$channel->code} — écran de consentement OAuth", 's\'il est en mode « Testing », le refresh token EXPIRE EN 7 JOURS. Passez-le en PRODUCTION puis confirmez : php artisan l4:doctor --mark-oauth-production');
            }
        }

        $redirect = (string) config('youtube.redirect_uri');
        $parts = parse_url($redirect);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = '/'.trim((string) ($parts['path'] ?? ''), '/');
        $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        $compliant = $scheme === 'https' || ($scheme === 'http' && $loopback);

        // Cause exacte du « Erreur 400 : redirect_uri_mismatch » : pour un
        // client OAuth « Application Web », Google compare l'URI OCTET PAR
        // OCTET (hôte, PORT, chemin, slash final) avec les « URI de
        // redirection autorisées » de la console — la règle « port de
        // bouclage ignoré » n'existe que pour les clients Desktop, et un
        // client Web nouvellement créé n'a AUCUNE URI pré-enregistrée. Il
        // faut donc déclarer soi-même, dans CHAQUE projet Google Cloud :
        //   http://127.0.0.1:8000/   ET   http://localhost:8000/
        $this->add(
            $compliant && $path === '/' ? self::OK : ($compliant ? self::WARN : self::FAIL),
            'URI de redirection OAuth (politique + chemin)',
            $compliant && $path === '/'
                ? $redirect.' — valide : vérifiez qu’elle est déclarée À L’IDENTIQUE (slash final compris) dans la console Google Cloud de CHAQUE projet, avec aussi http://localhost:8000/'
                : ($compliant
                    ? $redirect.' — chemin « '.$path.' » : il doit être déclaré À L’IDENTIQUE dans la console Google Cloud, sinon « Erreur 400 : redirect_uri_mismatch ». Par défaut, remettez YOUTUBE_REDIRECT_URI=http://127.0.0.1:8000/'
                    : $redirect.' — REFUSÉE par Google en http:// sur un hostname personnalisé. Utilisez http://127.0.0.1:8000/ (par défaut) ou https://…')
        );
    }

    /** Sélection quotidienne : offres éligibles et choix du jour. */
    private function checkSelection(): void
    {
        try {
            $date = now((string) config('selection.timezone', 'Africa/Casablanca'))->startOfDay();
            $eligible = app(\App\Services\L4\Selection\OfferSelector::class)->eligibleOffersCount($date);

            $this->add(
                $eligible > 0 ? self::OK : self::WARN,
                'Sélection — offres validées éligibles',
                $eligible.' offre(s) active(s), validée(s), non expirée(s)'
            );

            $today = \App\Models\DailySelection::query()->forDate($date)->active()->get();

            if ($today->isEmpty()) {
                $this->add(self::WARN, 'Sélection — aucune offre choisie aujourd\'hui', 'lancez : php artisan l4:select');
            } else {
                $this->add(self::OK, 'Sélection du jour', $today->map(
                    fn ($selection) => strtoupper($selection->channel_code).' → offre #'.$selection->offer_id
                        .' (score '.number_format((float) $selection->score, 1, ',', ' ').')'
                )->implode(' · '));
            }
        } catch (\Throwable $e) {
            $this->add(self::WARN, 'Sélection quotidienne non vérifiable', 'lancez : php artisan migrate');
        }
    }

    private function checkStorage(): void
    {
        $storage = app(L3Storage::class);

        if (! $storage->isConfigured()) {
            $this->add(self::FAIL, 'L3_STORAGE_PATH non configuré dans .env');

            return;
        }

        if (! $storage->exists()) {
            $this->add(self::FAIL, 'Répertoire L3 introuvable', $storage->base());

            return;
        }

        $this->add(self::OK, 'Répertoire L3 accessible (lecture seule)', $storage->base());

        try {
            $latest = app(L3Reader::class)->latestWithVideo();

            if ($latest !== null && $latest->video_path) {
                // Le doctor doit refléter la frontière réelle de L4 : un
                // MP4 présent mais tronqué n'est pas un artefact valide.
                $check = $storage->checkVideo($latest->video_path);

                $this->add(
                    $check['ok'] ? self::OK : self::FAIL,
                    'Intégrité MP4 du dernier job L3 (#'.$latest->id.')',
                    $check['ok']
                        ? $check['path'].' ('.number_format($check['size'] / 1048576, 2).' Mo, '.($check['probe']['video_codec'] ?? 'codec inconnu').')'
                        : ($check['code'] ?? 'invalid_video_artifact').' — '.$check['error']
                );
            }
        } catch (\Throwable $e) {
            $this->add(self::WARN, 'Impossible de tester la résolution de chemin L3', 'table narration_jobs absente ?');
        }

        $free = @disk_free_space($storage->base());
        $this->add(
            $free !== false && $free > 1024 * 1024 ? self::OK : self::WARN,
            'Espace disque (racine L3)',
            $free !== false ? number_format($free / 1073741824, 1).' Go libres' : 'non mesurable'
        );
    }

    private function checkQuota(): void
    {
        try {
            foreach (Channel::query()->orderBy('code')->get() as $channel) {
                $summary = app(QuotaService::class)->summary($channel->google_project);

                $level = $summary['videos_possible'] >= 1 ? self::OK : self::WARN;
                $this->add(
                    $level,
                    sprintf(
                        'Quota %s : %s unités / %s, %d/%d uploads',
                        $channel->code,
                        number_format($summary['units_used'], 0, ',', ' '),
                        number_format($summary['daily_units'], 0, ',', ' '),
                        $summary['uploads_count'],
                        $summary['max_uploads']
                    ),
                    sprintf("%d vidéo(s) encore possible(s) aujourd'hui — reset à minuit PT", $summary['videos_possible'])
                );
            }

            // Le quota est attaché au projet Google : deux chaînes actives
            // sur le même projet (ou le même client OAuth) partagent le
            // même compteur, ce qui est exactement le bug du 22/11.
            $active = Channel::query()->where('is_active', 1)->get();
            $projects = $active->pluck('google_project')->filter();

            if ($projects->count() !== $projects->unique()->count()) {
                $this->add(
                    self::WARN,
                    'Quota mutualisé entre chaînes',
                    'Deux chaînes actives utilisent le même projet Google. Définissez YOUTUBE_FR_GOOGLE_PROJECT et YOUTUBE_AR_GOOGLE_PROJECT avec deux projets distincts.'
                );
            }

            $clients = collect(['fr', 'ar'])
                ->map(fn (string $code): string => trim((string) config("youtube.channels.$code.client_id")))
                ->filter();

            if ($clients->count() !== $clients->unique()->count()) {
                $this->add(
                    self::WARN,
                    'Client OAuth partagé',
                    'Les deux chaînes utilisent le même client OAuth : même projet Google réel, donc même quota quoi que dise google_project. Créez un second projet et renseignez YOUTUBE_AR_CLIENT_ID / SECRET.'
                );
            }
        } catch (\Throwable $e) {
            $this->add(self::WARN, 'Quota du jour non vérifiable', SecretScrubber::clean($e->getMessage()));
        }
    }

    private function checkQueue(): void
    {
        try {
            $pending = (int) DB::table('l4_jobs')->whereNull('reserved_at')->count();
            $reserved = (int) DB::table('l4_jobs')->whereNotNull('reserved_at')->count();
            $failed = 0;

            if (Schema::hasTable('l4_failed_jobs')) {
                $failed = (int) DB::table('l4_failed_jobs')->count();
            }

            $this->add(
                $failed > 0 ? self::WARN : self::OK,
                "File L4 (l4_jobs) : {$pending} en attente, {$reserved} en cours, {$failed} échec(s) définitif(s)",
                $failed > 0 ? 'inspectez : php artisan queue:failed' : 'worker : php artisan queue:work l4-database'
            );

            $this->add(
                config('queue.connections.l4-database.table') === 'l4_jobs' ? self::OK : self::FAIL,
                'Isolation de file : connexion l4-database -> table l4_jobs',
                'les workers L2/L3 (table jobs) ne consommeront aucun job L4'
            );
        } catch (\Throwable $e) {
            $this->add(self::WARN, 'File L4 non vérifiable', 'migrations exécutées ?');
        }

        $this->add(
            config('session.driver') === 'file' && config('cache.default') === 'file' ? self::OK : self::WARN,
            'Sessions/cache en driver file',
            'aucune utilisation des tables sessions/cache partagées'
        );
    }

    private function checkNetwork(): void
    {
        try {
            $response = Http::timeout(10)->head('https://oauth2.googleapis.com/');

            $this->add(self::OK, 'Réseau vers Google (oauth2.googleapis.com)', 'HTTP '.$response->status());
        } catch (\Throwable $e) {
            $this->add(self::WARN, 'Réseau vers Google injoignable', 'l\'upload/refresh échoueront si le réseau est coupé');
        }

        $this->add(
            config('youtube.redirect_uri') !== '' ? self::OK : self::WARN,
            'URI de redirection OAuth',
            (string) config('youtube.redirect_uri').' — à déclarer à l\'identique dans chaque projet Google Cloud'
        );
    }
}
