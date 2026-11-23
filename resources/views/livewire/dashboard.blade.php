<div wire:poll.60s class="dashboard">
    {{-- ================= Compteurs ================= --}}
    <section class="stat-grid">
        @foreach ($statCards as $card)
            <div class="card stat-card stat-{{ $card['tone'] }}">
                <div class="stat-value">{{ number_format($card['value'], 0, ',', ' ') }}</div>
                <div class="stat-label">{{ $card['label'] }}</div>
            </div>
        @endforeach
    </section>

    {{-- ================= Chaînes ================= --}}
    <section class="section">
        <h2 class="section-title">Chaînes</h2>
        <div class="channel-grid">
            @foreach ($channelCards as $card)
                @include('livewire.partials.channel-card', ['card' => $card])
            @endforeach
        </div>
    </section>

    {{-- ================= File des uploads ================= --}}
    <section class="section">
        <div class="section-head">
            <h2 class="section-title">File des uploads</h2>
            <div class="filters">
                <select wire:model.live="channelFilter" class="input input-sm" aria-label="Filtrer par chaîne">
                    <option value="all">Toutes les chaînes</option>
                    <option value="fr">Chaîne FR</option>
                    <option value="ar">Chaîne AR</option>
                </select>
                <select wire:model.live="statusFilter" class="input input-sm" aria-label="Filtrer par statut">
                    <option value="all">Tous les statuts</option>
                    @foreach ($statusLabels as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                <input wire:model.live.debounce.400ms="search" type="search" class="input input-sm"
                       placeholder="Titre, job L3, id vidéo…" aria-label="Recherche">
            </div>
        </div>

        <div class="card table-card">
            <table class="table">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Job L3</th>
                    <th>Chaîne</th>
                    <th>Titre</th>
                    <th>Statut</th>
                    <th>Extras</th>
                    <th>Publication</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @forelse ($uploads as $upload)
                    <tr>
                        <td class="mono muted">{{ $upload->id }}</td>
                        <td class="mono muted">{{ $upload->narration_job_id }}</td>
                        <td>
                            <span class="chip chip-channel-{{ $upload->channel->code }}">{{ strtoupper($upload->channel->code) }}</span>
                        </td>
                        <td class="cell-title">
                            <div class="title" title="{{ $upload->title }}">{{ \Illuminate\Support\Str::limit($upload->title, 58) }}</div>
                            @if ($upload->renderTheme())
                                <div class="sub muted">Thème : {{ $upload->renderTheme() }}</div>
                            @endif
                            @if (in_array($upload->status, [\App\Models\Upload::STATUS_FAILED, \App\Models\Upload::STATUS_SKIPPED]) && $upload->last_error)
                                <div class="sub error-text" title="{{ $upload->last_error }}">
                                    {{ \Illuminate\Support\Str::limit($upload->last_error, 90) }}
                                </div>
                            @endif
                        </td>
                        <td>
                            <span class="badge badge-{{ $upload->status }}">{{ $statusLabels[$upload->status] ?? $upload->status }}</span>
                            @if ($upload->status === \App\Models\Upload::STATUS_FAILED && $upload->attempts > 0)
                                <div class="sub muted">tentative {{ $upload->attempts }}/5</div>
                            @endif
                        </td>
                        <td class="extras">
                            <span class="dot dot-{{ $upload->thumbnail_status }}" title="Miniature : {{ $subStatusLabels[$upload->thumbnail_status] ?? $upload->thumbnail_status }}">M</span>
                            <span class="dot dot-{{ $upload->caption_status }}" title="Sous-titres : {{ $subStatusLabels[$upload->caption_status] ?? $upload->caption_status }}">S</span>
                            <span class="dot dot-{{ $upload->playlist_status }}" title="Playlist : {{ $subStatusLabels[$upload->playlist_status] ?? $upload->playlist_status }}">P</span>
                            <span class="dot dot-{{ $upload->comment_status }}" title="Commentaire : {{ $subStatusLabels[$upload->comment_status] ?? $upload->comment_status }}">C</span>
                            @foreach ($upload->socialPosts as $socialPost)
                                @php
                                    $dotStatus = $socialDotStatuses[$socialPost->status] ?? 'pending';
                                    $letter = $socialLetters[$socialPost->platform] ?? '?';
                                    $socialTitle = $socialPost->platformLabel().' : '.$socialPost->status
                                        .($socialPost->permalink_url ? ' — '.$socialPost->permalink_url : '')
                                        .($socialPost->last_error ? ' — '.\Illuminate\Support\Str::limit($socialPost->last_error, 120) : '');
                                @endphp
                                <span class="dot dot-{{ $dotStatus }}" title="{{ $socialTitle }}">{{ $letter }}</span>
                            @endforeach
                        </td>
                        <td class="cell-date">
                            @if ($upload->status === \App\Models\Upload::STATUS_SCHEDULED && $upload->publish_at)
                                <span title="Publication programmée">⏱ {{ $upload->publish_at->timezone($upload->channel->timezone)->format('d/m/Y H:i') }}</span>
                            @elseif ($upload->published_at)
                                {{ $upload->published_at->timezone($upload->channel->timezone)->format('d/m/Y H:i') }}
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td class="cell-actions">
                            <div class="actions">
                                @if ($upload->youtubeWatchUrl())
                                    <a class="btn btn-sm btn-ghost" href="{{ $upload->youtubeWatchUrl() }}"
                                       target="_blank" rel="noopener" title="Voir sur YouTube">YouTube ↗</a>
                                @endif
                                @if (in_array($upload->status, [\App\Models\Upload::STATUS_FAILED, \App\Models\Upload::STATUS_SKIPPED, \App\Models\Upload::STATUS_PENDING]))
                                    <button wire:click="retry({{ $upload->id }})"
                                            wire:loading.attr="disabled"
                                            class="btn btn-sm btn-outline" title="Remettre en file et retenter">Réessayer</button>
                                @endif
                                @foreach ($upload->socialPosts as $socialPost)
                                    @if ($socialPost->status === \App\Models\SocialPost::STATUS_FAILED)
                                        <button wire:click="retrySocial({{ $socialPost->id }})"
                                                wire:loading.attr="disabled"
                                                class="btn btn-sm btn-outline" title="{{ $socialPost->platformLabel() }} : {{ \Illuminate\Support\Str::limit($socialPost->last_error, 90) }}">
                                            {{ ($socialLetters[$socialPost->platform] ?? '?') }} ↻</button>
                                    @endif
                                @endforeach
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="empty">
                            Aucun upload pour ces filtres.
                            @if ($channelCards->where('token_state', 'missing')->isNotEmpty())
                                Connectez d'abord une chaîne (<code>php artisan l4:auth fr</code> ou <code>ar</code>).
                            @endif
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>

            @if ($uploads->hasPages())
                <div class="pagination-bar">
                    <div class="muted">{{ $uploads->firstItem() }}–{{ $uploads->lastItem() }} sur {{ number_format($uploads->total(), 0, ',', ' ') }}</div>
                    {{ $uploads->links('livewire.partials.pagination') }}
                </div>
            @endif
        </div>
    </section>

    {{-- ================= Analytics + Journal ================= --}}
    <section class="section two-col">
        <div>
            <h2 class="section-title">Analytics (cumul)</h2>
            <div class="card">
                <div class="mini-stats">
                    <div><span class="mini-value">{{ number_format($analytics['views'], 0, ',', ' ') }}</span><span class="mini-label">Vues</span></div>
                    <div><span class="mini-value">{{ number_format($analytics['likes'], 0, ',', ' ') }}</span><span class="mini-label">J'aime</span></div>
                    <div><span class="mini-value">{{ number_format($analytics['comments'], 0, ',', ' ') }}</span><span class="mini-label">Commentaires</span></div>
                    <div><span class="mini-value">{{ number_format($analytics['subs'], 0, ',', ' ') }}</span><span class="mini-label">Abonnés gagnés</span></div>
                </div>
                @if ($analytics['top']->isNotEmpty())
                    <table class="table table-compact">
                        <thead>
                        <tr><th>Vidéo</th><th>Vues</th><th>J'aime</th></tr>
                        </thead>
                        <tbody>
                        @foreach ($analytics['top'] as $top)
                            <tr>
                                <td class="cell-title"><div class="title" title="{{ $top->title }}">{{ \Illuminate\Support\Str::limit($top->title, 44) }}</div></td>
                                <td class="mono">{{ number_format((int) ($top->snapshots_sum_views ?? 0), 0, ',', ' ') }}</td>
                                <td class="mono">{{ number_format((int) ($top->snapshots_sum_likes ?? 0), 0, ',', ' ') }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="muted small">Aucune statistique synchronisée pour l'instant
                        (<code>php artisan l4:analytics:sync</code>).</p>
                @endif
                <p class="muted small">
                    Impressions et CTR : non exposées par l'API YouTube Analytics — à lire dans YouTube Studio.
                </p>
            </div>
        </div>

        <div>
            <h2 class="section-title">Derniers événements</h2>
            <div class="card events-card">
                @forelse ($recentEvents as $event)
                    <div class="event">
                        <span class="badge badge-event-{{ $event->action }}">{{ $event->action }}</span>
                        <span class="event-body">
                            @if ($event->upload)
                                <span class="mono">#{{ $event->upload->id }}</span>
                                {{ \Illuminate\Support\Str::limit($event->upload->title, 40) }}
                            @else
                                <span class="muted">chaîne</span>
                            @endif
                            @if ($event->error_message)
                                <span class="error-text" title="{{ $event->error_message }}">— {{ \Illuminate\Support\Str::limit($event->error_message, 60) }}</span>
                            @endif
                        </span>
                        <span class="event-time muted">{{ $event->created_at?->timezone('Africa/Casablanca')->format('d/m H:i') }}</span>
                    </div>
                @empty
                    <p class="muted small">Aucun événement enregistré.</p>
                @endforelse
            </div>
        </div>
    </section>
</div>
