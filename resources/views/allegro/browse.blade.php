@extends('layouts.app')
@section('title', 'Wybierz produkty na Allegro')
@section('content')
@php
    $zl = fn ($v) => $v === null ? '—' : number_format($v, 2, ',', ' ').' zł';
    $keep = array_filter(['category' => $f['category'] ?? null, 'q' => $f['q'] ?? null, 'sort' => $f['sort'] ?? null]) + ['in_stock' => (int) $f['in_stock']];
@endphp
<style>
    .pk-filters { display: grid; grid-template-columns: 2fr 2fr 1fr auto; gap: 12px; align-items: end; }
    .pk-filters .field { margin: 0; }
    .pk-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 14px; }
    .pk-card { position: relative; display: block; margin: 0; background: var(--panel); border: 2px solid var(--border); border-radius: 12px; overflow: hidden; color: var(--text); font-weight: 400; }
    .pk-card:not(.off):hover { border-color: var(--muted); }
    .pk-card:has(.pk-pick:checked) { border-color: var(--accent); } .pk-card:has(.pk-pick:focus-visible) { outline: 2px solid var(--accent); outline-offset: 2px; }
    .pk-card.off .pk-img { opacity: .45; }
    .pk-top { display: block; margin: 0; color: var(--text); font-weight: 400; } .pk-card:not(.off) .pk-top { cursor: pointer; }
    .pk-price { padding: 0 12px 12px; font-size: 13px; } .pk-price label { font-size: 13px; margin-bottom: 4px; } .pk-price .pk-own { padding: 7px 9px; font-weight: 700; } .pk-market { margin-top: 6px; }
    .pk-card .pk-pick { position: absolute; top: 10px; left: 10px; width: 22px; height: 22px; accent-color: var(--accent); }
    .pk-img { display: block; width: 100%; aspect-ratio: 1; object-fit: contain; background: #fff; }
    .pk-body { display: block; padding: 12px 12px 6px; } .pk-name { display: block; font-weight: 600; line-height: 1.35; margin-bottom: 6px; }
    .btn:disabled { opacity: .45; cursor: default; }
    .pk-bar { position: sticky; bottom: 0; z-index: 5; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; background: var(--panel2); border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; margin-top: 18px; }
    @media (max-width: 800px) { .pk-filters { grid-template-columns: 1fr; } .pk-grid { grid-template-columns: 1fr 1fr; } }
</style>

<p style="margin-top:0"><a href="{{ route('allegro.index') }}#produkty">← Wróć do Allegro</a></p>
<h1>Wybierz produkty na Allegro</h1>
<p class="sub">Zaznacz produkty i kliknij „Dodaj”. Cenę na Allegro możesz zmienić przy każdym. Zaznaczenie i ceny zostają, gdy zmieniasz kategorię lub stronę.</p>
@if($error)<div class="flash err">{{ $error }}</div>@endif

<form method="GET" action="{{ route('allegro.browse') }}" class="panel pk-filters">
    <div class="field"><label for="pk-cat">Kategoria</label>
        <select id="pk-cat" name="category" onchange="this.form.submit()">
            <option value="">wszystkie</option>
            @foreach(collect($categories)->groupBy(fn ($c) => $c['count'] >= 10 ? 'Główne kategorie' : 'Małe kategorie (poniżej 10 produktów)', true)->sortKeys() as $group => $list)
                <optgroup label="{{ $group }}">
                    @foreach($list as $id => $c)<option value="{{ $id }}" @selected(($f['category'] ?? '') === (string) $id)>{{ $c['name'] }} ({{ $c['count'] }})</option>@endforeach
                </optgroup>
            @endforeach
        </select></div>
    <div class="field"><label for="pk-q">Szukaj (nazwa lub SKU)</label><input id="pk-q" type="text" name="q" value="{{ $f['q'] ?? '' }}" placeholder="np. wieszak"></div>
    <div class="field"><label for="pk-sort">Kolejność</label>
        <select id="pk-sort" name="sort" onchange="this.form.submit()">
            @foreach(\App\Services\Allegro\AllegroShopBrowser::SORT as $k => $v)<option value="{{ $k }}" @selected(($f['sort'] ?? 'title') === $k)>{{ $v }}</option>@endforeach
        </select></div>
    <button class="btn secondary">Szukaj</button>
    <div><input type="hidden" name="in_stock" value="0">
        <label class="toggle" style="margin:0"><input type="checkbox" name="in_stock" value="1" @checked($f['in_stock']) onchange="this.form.submit()"> Tylko dostępne (więcej niż {{ $s->stock_reserve }} szt.)</label></div>
</form>

@if($items === [] && ! $error)
    <div class="panel">Nie ma takich produktów. Zmień kategorię lub szukane słowo.</div>
@endif
<div class="pk-grid">
    @foreach($items as $i)
        @php($off = $i['sku'] === '' || $i['offer'] !== null)
        <div class="pk-card {{ $off ? 'off' : '' }}" data-sku="{{ $i['sku'] }}"><label class="pk-top">
            @if($i['image'])<img class="pk-img" src="{{ $i['image'].(str_contains($i['image'], '?') ? '&' : '?') }}width=400" alt="" loading="lazy">@else<span class="pk-img"></span>@endif
            @unless($off)<input type="checkbox" class="pk-pick" value="{{ $i['sku'] }}">@endunless
            <span class="pk-body">
                <span class="pk-name">{{ $i['title'] }}</span>
                <span class="muted">{{ $i['sku'] ?: 'brak SKU' }} · {{ $i['stock'] }} szt.</span><br>
                Moja cena w sklepie: {{ $zl($i['price']) }}
            </span></label>
            <div class="pk-price">
                @if($off)
                    Moja cena na Allegro: <strong>{{ $zl($i['allegro_price']) }}</strong><br>
                    <span class="badge {{ $i['sku'] === '' ? 'no_stock' : 'existing' }}" style="margin-top:6px">{{ $i['sku'] === '' ? 'Bez SKU nie da się dodać' : 'Już na liście' }}</span>
                    @if($i['offer'])<a href="{{ route('allegro.index') }}#oferta-{{ $i['offer']->id }}">zmień cenę</a>@endif
                @else
                    <label for="pk-p{{ $loop->index }}">Moja cena na Allegro (zł)</label>
                    <input type="number" id="pk-p{{ $loop->index }}" class="pk-own" min="1" max="100000" step="0.01" data-sku="{{ $i['sku'] }}" data-default="{{ $i['allegro_price'] === null ? '' : number_format($i['allegro_price'], 2, '.', '') }}" value="{{ $i['allegro_price'] === null ? '' : number_format($i['allegro_price'], 2, '.', '') }}">
                    <span class="muted pk-note"></span>
                @endif
                @php($phrase = $i['ean'] ?: $i['sku'])
                @if($phrase !== '')<div class="pk-market">Inni na Allegro: <a href="{{ \App\Models\AllegroOffer::marketUrl($phrase) }}" target="_blank" rel="noopener noreferrer">najtaniej</a> · <a href="{{ \App\Models\AllegroOffer::marketUrl($phrase, true) }}" target="_blank" rel="noopener noreferrer">najdrożej</a></div>@endif
            </div>
        </div>
    @endforeach
</div>

@if($prev !== null || $next !== null)
<div class="row-actions" style="margin-top:18px">
    @if($prev !== null)<a class="btn secondary" href="{{ route('allegro.browse', $keep + ['before' => $prev]) }}">← Poprzednia strona</a>@endif
    @if($next !== null)<a class="btn secondary" href="{{ route('allegro.browse', $keep + ['after' => $next]) }}">Następna strona →</a>@endif
</div>
@endif

<form method="POST" action="{{ route('allegro.products.add') }}" class="pk-bar" id="pk-form">@csrf
    <input type="hidden" name="skus">
    <strong>Zaznaczone: <span id="pk-count">0</span></strong>
    <button class="btn" id="pk-add" disabled>Dodaj na Allegro</button>
    <button type="button" class="btn ghost" id="pk-page">Zaznacz całą stronę</button>
    <button type="button" class="btn ghost" id="pk-clear">Wyczyść</button>
    <span class="muted">{{ $s->auto_enabled ? 'Automat jest włączony: dodane produkty sprawdzi i wystawi od razu publicznie.' : 'Dodane produkty trafią na listę, a wystawisz je przyciskiem.' }}</span>
</form>
<script>
    (function () {
        const KEY = 'allegro-wybrane', PRICES = 'allegro-ceny', MAX = 200, own = [...document.querySelectorAll('.pk-own')], boxes = [...document.querySelectorAll('.pk-pick')], form = document.getElementById('pk-form');
        let picked, prices;
        try { prices = JSON.parse(sessionStorage.getItem(PRICES) || '{}'); } catch (e) { prices = {}; }
        try { picked = new Set(JSON.parse(sessionStorage.getItem(KEY) || '[]')); } catch (e) { picked = new Set(); }
        document.querySelectorAll('.pk-card.off').forEach(c => picked.delete(c.dataset.sku));
        function show() {
            sessionStorage.setItem(KEY, JSON.stringify([...picked]));
            sessionStorage.setItem(PRICES, JSON.stringify(prices));
            own.forEach(i => i.closest('.pk-price').querySelector('.pk-note').textContent = prices[i.dataset.sku] ? 'Stała cena, według wzoru byłoby ' + i.dataset.default.replace('.', ',') + ' zł' : '');
            boxes.forEach(b => b.checked = picked.has(b.value));
            document.getElementById('pk-count').textContent = picked.size + (picked.size > MAX ? ' (najwięcej ' + MAX + ' naraz)' : '');
            document.getElementById('pk-add').disabled = !picked.size || picked.size > MAX;
        }
        boxes.forEach(b => b.addEventListener('change', () => { b.checked ? picked.add(b.value) : picked.delete(b.value); show(); }));
        own.forEach(i => {
            if (prices[i.dataset.sku]) i.value = prices[i.dataset.sku];
            i.addEventListener('change', () => {
                // pusta albo wyliczona cena = bez stałej ceny, dalej idzie za ceną w sklepie
                if (i.value === '' || Number(i.value) === Number(i.dataset.default)) { delete prices[i.dataset.sku]; i.value = i.dataset.default; }
                else if (i.checkValidity()) { prices[i.dataset.sku] = i.value; picked.add(i.dataset.sku); }
                else { i.reportValidity(); i.value = prices[i.dataset.sku] || i.dataset.default; }
                show();
            });
        });
        document.getElementById('pk-page').addEventListener('click', () => { boxes.forEach(b => picked.add(b.value)); show(); });
        document.getElementById('pk-clear').addEventListener('click', () => { picked.clear(); prices = {}; own.forEach(i => i.value = i.dataset.default); show(); });
        form.addEventListener('submit', () => { 
            form.skus.value = [...picked].join('\n');
            [...picked].filter(s => prices[s]).forEach(s => { const h = document.createElement('input'); h.type = 'hidden'; h.name = 'prices[' + s + ']'; h.value = prices[s]; form.append(h); });
            sessionStorage.removeItem(KEY); sessionStorage.removeItem(PRICES);
        });
        window.addEventListener('pageshow', show);
        show();
    })();
</script>
@endsection
