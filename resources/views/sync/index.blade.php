@extends('layouts.app')
@section('title', 'Synchronizacja')
@section('content')
@include('songmics._tabs')
<h1>Synchronizacja Songmics</h1>
<p class="sub">Pobierz z URL, przetestuj plik lub wgraj CSV ręcznie</p>

@php($shopifyWrites = config('neltools.shopify.enable_writes'))
@if($shopifyWrites)
    <div class="banner-live">⚠ TRYB LIVE — zapisy do Shopify WŁĄCZONE.</div>
@else
    <div class="banner-dry">🛡 TRYB DRY-RUN — synchronizacja tylko zbuduje raport, nic nie zmieni w sklepie.</div>
@endif

@if($running || $pending)
    <div class="panel" style="border-color:var(--accent)">
        <p style="margin:0"><span class="spin" style="width:14px;height:14px;border:2px solid rgba(79,140,255,.35);border-top-color:var(--accent);border-radius:50%;display:inline-block;animation:busy-spin .8s linear infinite;vertical-align:-2px"></span>
        @if($running)
            <strong>Synchronizacja Songmics trwa</strong> (raport #{{ $running->id }}, start {{ $running->created_at->format('H:i') }}).
            @if($running->csv_total) Produktów w pliku: {{ $running->csv_total }}. @endif
        @else
            <strong>Synchronizacja zlecona</strong> {{ \Illuminate\Support\Carbon::createFromTimestamp($pending['at'])->diffForHumans() }}@if($pending['name']) (plik „{{ $pending['name'] }}”)@endif — serwer uruchomi ją w ciągu minuty.
        @endif
        <span class="muted">Strona odświeża się sama; możesz ją też zamknąć.</span></p>
    </div>
    <script>setTimeout(function () { location.reload(); }, 15000);</script>
@elseif($lastRun)
    <div class="panel">
        <p style="margin:0">Ostatnia synchronizacja: <a href="{{ route('reports.show', $lastRun) }}">raport #{{ $lastRun->id }}</a>
            — {{ $lastRun->created_at->format('d.m.Y H:i') }},
            {{ ['completed' => 'zakończona', 'failed' => 'błąd', 'running' => 'w toku'][$lastRun->status] ?? $lastRun->status }}@if($lastRun->status === 'failed' && $lastRun->error_message): <span class="muted">{{ \Illuminate\Support\Str::limit($lastRun->error_message, 160) }}</span>@endif</p>
    </div>
@endif

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Automatyczne pobranie z URL</h2>
        <p class="muted">Pobierze plik z adresu ustawionego w <a href="{{ route('settings.edit') }}">Ustawieniach Songmics</a> i wykona pełną synchronizację.</p>
        <div class="row-actions">
            <form method="POST" action="{{ route('sync.run') }}">
                @csrf
                <button type="submit" class="btn" @disabled($running || $pending)>▶ Uruchom teraz</button>
            </form>
            <form method="POST" action="{{ route('sync.test') }}">
                @csrf
                <button type="submit" class="btn secondary">Test pobrania pliku</button>
            </form>
        </div>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Import ręczny CSV</h2>
        <p class="muted">Wgraj plik songmics-product-2b (format 31 kolumn). Ta sama logika co automat.</p>
        <form method="POST" action="{{ route('sync.upload') }}" enctype="multipart/form-data">
            @csrf
            <div class="field">
                <input type="file" name="csv" accept=".csv,.txt" required
                    style="background:var(--panel2);border:1px solid var(--border);padding:9px;border-radius:8px;width:100%;color:var(--text)">
            </div>
            <button type="submit" class="btn">Wgraj i synchronizuj</button>
        </form>
    </div>
</div>

<div class="panel">
    <h2 style="margin-top:0">Jak działa proces</h2>
    <p class="muted" style="margin:0">
        CSV → parsowanie (walidacja, deduplikacja SKU) → porównanie ze Shopify (SKU → Origin SKU → EAN) →
        wyliczenie cen (rabat + marża + zaokrąglenie) → raport różnic. W trybie dry-run żadne zmiany nie
        trafiają do Shopify — najpierw sprawdzasz raport, dopiero potem włączasz zapisy w pliku .env.
    </p>
</div>
@endsection
