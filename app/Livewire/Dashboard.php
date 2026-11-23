<?php

namespace App\Livewire;

use App\Models\AnalyticsSnapshot;
use App\Models\Channel;
use App\Models\SocialPost;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\QuotaService;
use App\Services\L4\Social\SocialPublishingService;
use App\Services\L4\Support\SecretScrubber;
use App\Services\L4\UploadService;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Dashboard L4 (UI française, style sobre cohérent avec L2) :
 *  - compteurs publiés / programmés / en échec / ignorés ;
 *  - état par chaîne : token, jauge de quota du jour, file d'attente ;
 *  - file des uploads avec filtres, erreurs, bouton « Réessayer » et
 *    lien « Voir sur YouTube » ;
 *  - journal des derniers événements + synthèse Analytics.
 */
class Dashboard extends Component
{
    use WithPagination;

    public string $channelFilter = 'all';

    public string $statusFilter = 'all';

    public string $search = '';

    protected $paginationTheme = 'tailwind';

    public function updatingChannelFilter(): void
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    /** Bouton « Réessayer » (échecs, ignorés — ex. quota du jour épuisé). */
    public function retry(int $id): void
    {
        try {
            app(UploadService::class)->retry($id);
            session()->flash('status', "Upload #{$id} relancé (file l4-database).");
        } catch (\Throwable $e) {
            session()->flash('error', SecretScrubber::clean($e->getMessage(), 300));
        }
    }

    /** Bouton « Réessayer » d'un post social (réseau en échec). */
    public function retrySocial(int $id): void
    {
        try {
            app(SocialPublishingService::class)->retry($id);
            session()->flash('status', "Post social #{$id} relancé (file l4-database).");
        } catch (\Throwable $e) {
            session()->flash('error', SecretScrubber::clean($e->getMessage(), 300));
        }
    }

    public function statCards(): array
    {
        $base = Upload::query();

        return [
            ['label' => 'Publiés', 'value' => (clone $base)->where('status', Upload::STATUS_PUBLISHED)->count(), 'tone' => 'ok'],
            ['label' => 'Programmés', 'value' => (clone $base)->where('status', Upload::STATUS_SCHEDULED)->count(), 'tone' => 'info'],
            ['label' => 'En échec', 'value' => (clone $base)->where('status', Upload::STATUS_FAILED)->count(), 'tone' => 'err'],
            ['label' => 'Ignorés', 'value' => (clone $base)->where('status', Upload::STATUS_SKIPPED)->count(), 'tone' => 'muted'],
            ['label' => 'Réseaux sociaux', 'value' => SocialPost::query()->where('status', SocialPost::STATUS_PUBLISHED)->count(), 'tone' => 'info'],
        ];
    }

    public function channelCards(): Collection
    {
        $quota = app(QuotaService::class);

        return Channel::query()->orderBy('code')->get()->map(function (Channel $channel) use ($quota) {
            $pending = (int) Upload::query()->where('channel_id', $channel->id)
                ->whereIn('status', [Upload::STATUS_PENDING, Upload::STATUS_UPLOADING, Upload::STATUS_PROCESSING])->count();

            return (object) [
                'channel' => $channel,
                'token_state' => $channel->tokenState(),
                'token_expires_in' => $channel->tokenExpiresIn(),
                'quota' => $quota->summary($channel->google_project),
                'pending' => $pending,
                'published' => (int) Upload::query()->where('channel_id', $channel->id)->where('status', Upload::STATUS_PUBLISHED)->count(),
                'scheduled' => (int) Upload::query()->where('channel_id', $channel->id)->where('status', Upload::STATUS_SCHEDULED)->count(),
                'failed' => (int) Upload::query()->where('channel_id', $channel->id)->where('status', Upload::STATUS_FAILED)->count(),
                'has_credentials' => filled(config("youtube.channels.{$channel->code}.client_id"))
                    && filled(config("youtube.channels.{$channel->code}.client_secret")),
                'social' => $this->socialSummary($channel),
            ];
        });
    }

    /** Posts sociaux de la chaîne : publiés / en attente / échecs + détail. */
    private function socialSummary(Channel $channel): array
    {
        $posts = $channel->socialPosts()->select([
            'l4_social_posts.platform',
            'l4_social_posts.status',
        ])->get();

        $labels = ['facebook' => 'FB', 'tiktok' => 'TT', 'instagram' => 'IG', 'linkedin' => 'IN'];

        $detail = [];

        foreach ($posts->groupBy('platform') as $platform => $group) {
            $published = $group->where('status', SocialPost::STATUS_PUBLISHED)->count();
            $failed = $group->where('status', SocialPost::STATUS_FAILED)->count();

            $detail[] = ($labels[$platform] ?? strtoupper(substr((string) $platform, 0, 2))).':'.$published
                .($failed > 0 ? '(!'.$failed.')' : '');
        }

        return [
            'published' => (int) $posts->where('status', SocialPost::STATUS_PUBLISHED)->count(),
            'pending' => (int) $posts->whereIn('status', [SocialPost::STATUS_PENDING, SocialPost::STATUS_PUBLISHING])->count(),
            'failed' => (int) $posts->where('status', SocialPost::STATUS_FAILED)->count(),
            'detail' => implode(' · ', $detail),
        ];
    }

    public function uploads(): LengthAwarePaginator
    {
        $channelId = $this->channelFilter !== 'all'
            ? Channel::query()->where('code', $this->channelFilter)->value('id')
            : null;

        return Upload::query()
            ->with('channel')
            ->with('socialPosts')
            ->when($channelId !== null, fn ($query) => $query->where('channel_id', $channelId))
            ->when($this->statusFilter !== 'all', fn ($query) => $query->where('status', $this->statusFilter))
            ->when($this->search !== '', function ($query) {
                $needle = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->search).'%';
                $query->where(function ($inner) use ($needle) {
                    $inner->where('title', 'like', $needle)
                        ->orWhere('narration_job_id', 'like', $needle)
                        ->orWhere('youtube_video_id', 'like', $needle);
                });
            })
            ->orderByDesc('id')
            ->paginate(12);
    }

    public function recentEvents(): Collection
    {
        return UploadEvent::query()->with('upload.channel')->latest('id')->take(10)->get();
    }

    public function analyticsSummary(): array
    {
        $totals = AnalyticsSnapshot::query()
            ->selectRaw('SUM(views) AS views, SUM(likes) AS likes, SUM(comments) AS comments, SUM(subs_gained) AS subs')
            ->first();

        $top = Upload::query()
            ->whereNotNull('youtube_video_id')
            ->withSum('snapshots', 'views')
            ->withSum('snapshots', 'likes')
            ->orderByDesc('snapshots_sum_views')
            ->take(5)
            ->get();

        return [
            'views' => (int) ($totals->views ?? 0),
            'likes' => (int) ($totals->likes ?? 0),
            'comments' => (int) ($totals->comments ?? 0),
            'subs' => (int) ($totals->subs ?? 0),
            'top' => $top,
        ];
    }

    public function statusLabels(): array
    {
        return [
            'pending' => 'En attente',
            'uploading' => 'Upload en cours',
            'processing' => 'Traitement',
            'scheduled' => 'Programmé',
            'published' => 'Publié',
            'failed' => 'Échec',
            'skipped' => 'Ignoré',
        ];
    }

    public function subStatusLabels(): array
    {
        return [
            'pending' => '…',
            'done' => 'OK',
            'failed' => 'KO',
            'skipped' => '—',
        ];
    }

    /** Statuts sociaux -> classe visuelle des pastilles (dot-*). */
    public function socialDotStatuses(): array
    {
        return [
            'pending' => 'pending',
            'publishing' => 'pending',
            'published' => 'done',
            'failed' => 'failed',
            'skipped' => 'skipped',
        ];
    }

    /** Initiales des réseaux dans les pastilles (extras). */
    public function socialLetters(): array
    {
        return [
            'facebook' => 'F',
            'tiktok' => 'T',
            'instagram' => 'I',
            'linkedin' => 'L',
        ];
    }

    public function render(): View
    {
        return view('livewire.dashboard', [
            'statCards' => $this->statCards(),
            'channelCards' => $this->channelCards(),
            'uploads' => $this->uploads(),
            'recentEvents' => $this->recentEvents(),
            'analytics' => $this->analyticsSummary(),
            'statusLabels' => $this->statusLabels(),
            'subStatusLabels' => $this->subStatusLabels(),
            'socialDotStatuses' => $this->socialDotStatuses(),
            'socialLetters' => $this->socialLetters(),
        ])
            ->title('L4 — Uploadeur YouTube · Dream Job');
    }
}
