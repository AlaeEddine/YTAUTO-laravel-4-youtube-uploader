<?php

namespace App\Console\Commands;

use App\Models\SocialPost;
use Illuminate\Console\Command;

/**
 * l4:social:status — état des publications sociales (table l4_social_posts).
 *
 * Filtres : --platform=facebook|tiktok|instagram|linkedin, --locale=fr|ar,
 * --failed (échecs seulement), --limit=N (défaut 30).
 */
class SocialStatusCommand extends Command
{
    protected $signature = 'l4:social:status
        {--platform= : facebook|tiktok|instagram|linkedin}
        {--locale= : fr|ar}
        {--failed : Uniquement les échecs}
        {--limit=30 : Nombre de lignes}';

    protected $description = 'État des publications sociales (Facebook, TikTok, Instagram, LinkedIn — FR et AR)';

    public function handle(): int
    {
        $query = SocialPost::query()->with('upload.channel')->orderByDesc('id');

        $platform = strtolower(trim((string) $this->option('platform')));

        if ($platform !== '') {
            $query->where('platform', $platform);
        }

        $locale = strtolower(trim((string) $this->option('locale')));

        if ($locale !== '') {
            $query->where('locale', $locale);
        }

        if ($this->option('failed')) {
            $query->where('status', SocialPost::STATUS_FAILED);
        }

        $posts = $query->take(max(1, min(200, (int) $this->option('limit'))))->get();

        if ($posts->isEmpty()) {
            $this->components->info('Aucune publication sociale enregistrée (aucune plateforme configurée, ou aucune vidéo YouTube encore publiée).');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($posts as $post) {
            $rows[] = [
                $post->id,
                $post->platformLabel(),
                strtoupper((string) $post->locale),
                $post->status,
                $post->upload?->id ?? '—',
                mb_substr((string) $post->upload?->title, 0, 45),
                $post->permalink_url ? mb_substr($post->permalink_url, 0, 45) : '—',
                $post->last_error ? mb_substr($post->last_error, 0, 60) : '',
            ];
        }

        $this->table(
            ['ID', 'Réseau', 'Langue', 'Statut', 'Upload', 'Titre', 'Lien', 'Dernière erreur'],
            $rows
        );

        return self::SUCCESS;
    }
}
