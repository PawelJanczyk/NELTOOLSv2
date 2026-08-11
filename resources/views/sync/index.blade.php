@extends('layouts.app')
@section('title', 'Synchronizacja')
@section('content')
<h1>Synchronizacja Songmics</h1>
<p class="sub">Pobierz z URL, przetestuj plik lub wgraj CSV ręcznie</p>

@php($shopifyWrites = config('neltools.shopify.enable_writes'))
@if($shopifyWrites)
    <div class="banner-live">⚠ TRYB LIVE — zapisy do Shopify WŁĄCZONE.</div>
@else
    <div class="banner-dry">🛡 TRYB DRY-RUN — synchronizacja tylko zbuduje raport, nic nie zmieni w sklepie.</div>
@endif

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Automatyczne pobranie z URL</h2>
        <p class="muted">Pobierze plik z adresu ustawionego w <a href="{{ route('settings.edit') }}">Ustawieniach</a> i wykona pełną synchronizację.</p>
        <div class="row-actions">
            <form method="POST" action="{{ route('sync.run') }}">
                @csrf
                <button type="submit" class="btn">▶ Uruchom teraz</button>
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
