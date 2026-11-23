<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title ?? 'L4 — Uploadeur YouTube · Dream Job' }}</title>
    <link rel="stylesheet" href="{{ asset('css/l4.css') }}">
    @livewireStyles
</head>
<body>
<div class="topbar">
    <div class="container topbar-inner">
        <div class="topbar-brand">
            <span class="brand">L4</span>
            <span class="brand-sub">Uploadeur YouTube · <strong>Dream Job</strong></span>
        </div>
        <div class="topbar-meta">
            @if (config('youtube.gateway') === 'fake')
                <span class="chip chip-warn">MODE SIMULATION</span>
            @endif
            <span>Base <code>joboffers</code> partagée</span>
            <span class="sep">·</span>
            <span>Lecture seule sur L3</span>
            <span class="sep">·</span>
            <span>File <code>l4-database</code></span>
        </div>
    </div>
</div>

<main class="container">
    @if (session('status'))
        <div class="flash flash-ok">{{ session('status') }}</div>
    @endif
    @if (session('warning'))
        <div class="flash flash-warn">{{ session('warning') }}</div>
    @endif
    @if (session('error'))
        <div class="flash flash-err">{{ session('error') }}</div>
    @endif

    {{ $slot }}
</main>

<footer class="footer">
    <div class="container footer-inner">
        <div>
            Soutenez Dream Job :
            <a href="{{ config('youtube.donation.url') }}" target="_blank" rel="noopener">{{ config('youtube.donation.url') }}</a>
        </div>
        <div class="footer-meta">
            Diagnostic : <code>php artisan l4:doctor</code>
            <span class="sep">·</span>
            Worker : <code>php artisan queue:work l4-database</code>
            <span class="sep">·</span>
            Documentation : <code>README.md</code>
        </div>
    </div>
</footer>

@livewireScripts
</body>
</html>
