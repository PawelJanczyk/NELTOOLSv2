@extends('layouts.app')
@section('title', 'DropXL')
@section('content')
<h1>DropXL — wybór kategorii</h1>
<p class="sub">Zaznacz kategorie, które chcesz sprzedawać. Ten ekran niczego nie zmienia w Shopify.
    <a href="{{ route('dropxl.prices') }}">Ceny i filtry →</a></p>

@unless($configured)
    <div class="banner-dry">Brak adresu pliku DropXL. Dodaj <code>DROPXL_FEED_URL</code> do pliku .env na serwerze.</div>
@endunless

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Ostatnie pobranie katalogu</h2>
        @if($lastRun)
            <table>
                <tr><td class="muted">Status</td><td>{{ $lastRun->status === 'completed' ? 'zakończone' : ($lastRun->status === 'failed' ? 'błąd' : 'w toku') }}</td></tr>
                <tr><td class="muted">Kiedy</td><td>{{ $lastRun->started_at?->format('d.m.Y H:i') }}</td></tr>
                <tr><td class="muted">Produktów w pliku</td><td class="num-mono">{{ number_format($lastRun->rows_total, 0, ',', ' ') }}</td></tr>
                <tr><td class="muted">Pominięte (bez zdjęć/danych)</td><td class="num-mono">{{ number_format($lastRun->rows_skipped, 0, ',', ' ') }}</td></tr>
                @if($lastRun->error_message)
                    <tr><td class="muted">Błąd</td><td>{{ $lastRun->error_message }}</td></tr>
                @endif
            </table>
        @else
            <p class="muted">Katalog nie był jeszcze pobierany. Pobiera się automatycznie raz na dobę ({{ config('neltools.dropxl.catalog_time') }}) albo ręcznie na serwerze: <code>php artisan dropxl:catalog</code>.</p>
        @endif
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Wybrane</h2>
        <table>
            <tr><td class="muted">Produktów w wybranych kategoriach</td><td class="num-mono">{{ number_format($selectedCount, 0, ',', ' ') }}</td></tr>
            <tr><td class="muted">w tym dostępnych</td><td class="num-mono">{{ number_format($selectedInStock, 0, ',', ' ') }}</td></tr>
            <tr><td class="muted">Zapisanych w bazie (po ostatnim pobraniu)</td><td class="num-mono">{{ number_format($storedCount, 0, ',', ' ') }}</td></tr>
        </table>
    </div>
</div>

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
