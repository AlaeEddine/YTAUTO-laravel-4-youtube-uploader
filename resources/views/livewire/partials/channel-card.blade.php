@php
    $channel = $card->channel;
    $quota = $card->quota;
@endphp
<div class="card channel-card">
    <div class="channel-head">
        <div>
            <span class="chip chip-channel-{{ $channel->code }}">CHAÎNE {{ strtoupper($channel->code) }}</span>
            <span class="channel-label">{{ $channel->label }}</span>
        </div>
        @if (! $channel->is_active)
            <span class="badge badge-skipped">Inactive</span>
        @endif
    </div>

    <div class="channel-body">
        <div class="channel-row">
            <span class="muted">Compte YouTube</span>
            <span>
                @if ($card->token_state === 'ok')
                    <span class="badge badge-published">Token actif</span>
                    <span class="muted small">expire dans {{ $channel->token_expires_at->locale('fr')->diffForHumans() }}</span>
                @elseif ($card->token_state === 'expired')
                    <span class="badge badge-failed">Token expiré</span>
                    <span class="muted small">refresh automatique au prochain passage</span>
                @else
                    <span class="badge badge-failed">Non connectée</span>
                    @if ($card->has_credentials)
                        <a class="btn btn-sm btn-primary" href="{{ rtrim(config('youtube.oauth_start_uri', 'http://127.0.0.1:8000/l4/oauth/'), '/').'/'.$channel->code }}">Connecter</a>
                        <span class="muted small">lancez d'abord start-oauth-local.bat</span>
                    @else
                        <span class="muted small">renseignez YOUTUBE_{{ strtoupper($channel->code) }}_CLIENT_ID/SECRET dans .env</span>
                    @endif
                @endif
            </span>
        </div>

        <div class="channel-row">
            <span class="muted">Projet Google (quota)</span>
            <span class="mono small">{{ $channel->google_project }}</span>
        </div>

        <div class="quota-block">
            <div class="quota-head">
                <span class="muted">Quota du jour</span>
                <span class="mono">{{ number_format($quota['units_used'], 0, ',', ' ') }} / {{ number_format($quota['daily_units'], 0, ',', ' ') }} unités</span>
            </div>
            <div class="gauge {{ $quota['units_percent'] >= 90 ? 'gauge-danger' : ($quota['units_percent'] >= 65 ? 'gauge-warn' : '') }}">
                <div class="gauge-fill" style="width: {{ min(100, $quota['units_percent']) }}%"></div>
            </div>
            <div class="quota-foot muted small">
                {{ $quota['uploads_count'] }}/{{ $quota['max_uploads'] }} uploads ·
                {{ $quota['videos_possible'] }} vidéo(s) encore possible(s) aujourd'hui · reset à minuit PT
            </div>
        </div>

        <div class="channel-counters">
            <div><span class="mini-value">{{ $card->pending }}</span><span class="mini-label">En file</span></div>
            <div><span class="mini-value">{{ $card->scheduled }}</span><span class="mini-label">Programmés</span></div>
            <div><span class="mini-value">{{ $card->published }}</span><span class="mini-label">Publiés</span></div>
            <div><span class="mini-value">{{ $card->failed }}</span><span class="mini-label">Échecs</span></div>
        </div>

        <div class="channel-row">
            <span class="muted">Réseaux sociaux ({{ strtoupper($channel->code) }})</span>
            <span>
                @if ($card->social['published'] + $card->social['pending'] + $card->social['failed'] > 0)
                    <span class="badge badge-published">{{ $card->social['published'] }} publiés</span>
                    @if ($card->social['pending'] > 0)
                        <span class="badge badge-pending">{{ $card->social['pending'] }} en attente</span>
                    @endif
                    @if ($card->social['failed'] > 0)
                        <span class="badge badge-failed">{{ $card->social['failed'] }} échecs</span>
                    @endif
                    @if ($card->social['detail'] !== '')
                        <span class="muted small">{{ $card->social['detail'] }}</span>
                    @endif
                @else
                    <span class="muted small">aucune publication — configurez les réseaux (l4:doctor liste ce qui manque)</span>
                @endif
            </span>
        </div>

        @if ($channel->timezone)
            <div class="muted small">Créneaux : fuseau {{ $channel->timezone }}
                — {{ $channel->slots()->where('is_active', true)->count() }} actif(s)</div>
        @endif
    </div>
</div>
