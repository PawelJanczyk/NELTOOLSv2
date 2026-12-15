@extends('layouts.app')
@section('title', 'DropXL')
@section('content')
<h1>DropXL — wybór kategorii</h1>
<p class="sub">Zaznacz kategorie, które chcesz sprzedawać. Ten ekran niczego nie zmienia w Shopify.
    <a href="{{ route('dropxl.products') }}">Pobrane produkty →</a> · <a href="{{ route('dropxl.prices') }}">Ceny i filtry →</a></p>

@php($active = $lastRun && in_array($lastRun->status, ['queued', 'running'], true))
@if($active)
    <script>setTimeout(() => location.reload(), 15000);</script>
@endif

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Synchronizacja katalogu</h2>
        @if($active)
            @if($lastRun->status === 'queued')
                <p><strong>Zlecona.</strong> Rusza w ciągu minuty…</p>
            @else
                @php($pct = min(100, (int) round(($lastRun->rows_total / max(1, $lastDone?->rows_total ?: 430000)) * 100)))
                <p><strong>Trwa</strong> od {{ $lastRun->started_at?->format('H:i') }} — przeczytano {{ number_format($lastRun->rows_total, 0, ',', ' ') }} produktów.
                    @if($lastRun->rows_total === 0 && $lastRun->error_message) ({{ $lastRun->error_message }}) @endif</p>
                <div style="background:var(--panel2);border-radius:6px;height:10px;overflow:hidden"><div style="width:{{ $pct }}%;height:10px;background:var(--accent)"></div></div>
            @endif
            <p class="muted" style="margin-top:10px">Strona odświeża się sama co 15 sekund.</p>
        @else
            <form method="POST" action="{{ route('dropxl.sync') }}">
                @csrf
                <button type="submit" class="btn" @disabled(! $configured)>⟳ Synchronizuj DropXL teraz</button>
            </form>
            <p class="muted" style="margin-bottom:0">Pobiera aktualny plik z DropXL, odświeża kategorie i produkty z wybranych kategorii (kilka minut). Automatycznie także codziennie o {{ config('neltools.dropxl.catalog_time') }}. Nic nie zmienia w Shopify.</p>
        @endif
        @if($lastRun && ! $active)
            <table style="margin-top:12px">
                <tr><td class="muted">Ostatnia synchronizacja</td><td>{{ $lastRun->started_at?->format('d.m.Y H:i') }} — {{ $lastRun->status === 'completed' ? 'zakończona' : 'błąd' }}</td></tr>
                <tr><td class="muted">Produktów w pliku</td><td class="num-mono">{{ number_format($lastRun->rows_total, 0, ',', ' ') }}</td></tr>
                <tr><td class="muted">Zapisano z wybranych kategorii</td><td class="num-mono">{{ number_format($lastRun->products_stored, 0, ',', ' ') }}</td></tr>
                @if($lastRun->status === 'failed' && $lastRun->error_message)
                    <tr><td class="muted">Błąd</td><td>{{ $lastRun->error_message }}</td></tr>
                @endif
            </table>
        @endif
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Wybrane</h2>
        <table>
            <tr><td class="muted">Produktów w wybranych kategoriach</td><td class="num-mono">{{ number_format($selectedCount, 0, ',', ' ') }}</td></tr>
            <tr><td class="muted">w tym dostępnych</td><td class="num-mono">{{ number_format($selectedInStock, 0, ',', ' ') }}</td></tr>
            <tr><td class="muted">Zapisanych w bazie (po ostatniej synchronizacji)</td><td class="num-mono">{{ number_format($storedCount, 0, ',', ' ') }}</td></tr>
        </table>
        <p class="muted">Po zmianie wyboru kategorii kliknij „Synchronizuj”, żeby pobrać ich produkty.</p>
    </div>
</div>

<details class="panel" @unless($configured) open @endunless>
    <summary style="cursor:pointer"><strong>Źródło danych</strong> <span class="muted">— linki z panelu DropXL {{ $configured ? '(ustawione)' : '(brak — wpisz, aby zacząć)' }}</span></summary>
    <form method="POST" action="{{ route('dropxl.sources') }}" style="margin-top:12px">
        @csrf
        <div class="field">
            <label>Główny plik (vidaXL_pl_dropshipping.csv.zip)</label>
            <input type="url" name="feed_url" placeholder="{{ $feedUrlMasked ?? 'https://feed.vidaxl.io/api/v1/feeds/download/…/PL/vidaXL_pl_dropshipping.csv.zip' }}">
            @if($feedUrlMasked)<div class="muted" style="font-size:.85em">Obecnie: {{ $feedUrlMasked }} @if($feedFromEnv)(z pliku .env)@else <label><input type="checkbox" name="clear_feed_url" value="1"> usuń</label>@endif</div>@endif
        </div>
        <div class="field">
            <label>Stany i ceny (vidaXL_pl_dropshipping_offer.csv)</label>
            <input type="url" name="offer_url" placeholder="{{ $offerUrlMasked ?? 'https://feed.vidaxl.io/api/v1/feeds/download/…/PL/vidaXL_pl_dropshipping_offer.csv' }}">
            @if($offerUrlMasked)<div class="muted" style="font-size:.85em">Obecnie: {{ $offerUrlMasked }} <label><input type="checkbox" name="clear_offer_url" value="1"> usuń</label></div>@endif
        </div>
        <p class="muted">Linki zawierają Twój prywatny klucz DropXL — są zapisywane w bazie w formie zaszyfrowanej i nie są nigdzie wyświetlane w całości. Puste pole = bez zmian.</p>
        <button type="submit" class="btn secondary">Zapisz źródło</button>
    </form>
</details>

@if($roots->isNotEmpty())
<form method="POST" action="{{ route('dropxl.selection') }}">
    @csrf
    <div class="panel">
        <div class="row-actions" style="justify-content:space-between">
            <h2 style="margin:0">Kategorie</h2>
            <button type="submit" class="btn">Zapisz wybór</button>
        </div>
        <p class="muted">Zaznaczenie kategorii nadrzędnej obejmuje wszystkie jej podkategorie. Liczby: wszystkie produkty / dostępne (stan &gt; 0) / cena B2B netto.</p>
        @foreach($roots as $l1)
            <details class="dxl" {{ $l1->selected || ($children[$l1->path] ?? collect())->contains(fn ($c) => $c->selected || ($children[$c->path] ?? collect())->contains('selected', true)) ? 'open' : '' }}>
                <summary>@include('dropxl._row', ['c' => $l1])</summary>
                @foreach($children[$l1->path] ?? [] as $l2)
                    <details class="dxl l2" {{ $l2->selected || ($children[$l2->path] ?? collect())->contains('selected', true) ? 'open' : '' }}>
                        <summary>@include('dropxl._row', ['c' => $l2])</summary>
                        @foreach($children[$l2->path] ?? [] as $l3)
                            <div class="dxl l3">@include('dropxl._row', ['c' => $l3])</div>
                        @endforeach
                    </details>
                @endforeach
            </details>
        @endforeach
        <div style="margin-top:14px"><button type="submit" class="btn">Zapisz wybór</button></div>
    </div>
</form>
@endif

<style>
    details.dxl { border-bottom: 1px solid var(--border); padding: 4px 0; }
    details.dxl.l2 { margin-left: 22px; border-bottom: none; }
    div.dxl.l3 { margin-left: 52px; padding: 3px 0; }
    details.dxl summary { cursor: pointer; padding: 3px 0; }
    .dxl-row { display: inline-flex; gap: 10px; align-items: center; }
    .dxl-row .cnt { color: var(--muted); font-size: .9em; }
</style>
@endsection
