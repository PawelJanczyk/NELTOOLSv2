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
    .pk-card:not(.off) { cursor: pointer; } .pk-card:not(.off):hover { border-color: var(--muted); }
    .pk-card:has(input:checked) { border-color: var(--accent); } .pk-card:has(input:focus-visible) { outline: 2px solid var(--accent); outline-offset: 2px; }
    .pk-card.off .pk-img { opacity: .45; }
    .pk-card input { position: absolute; top: 10px; left: 10px; width: 22px; height: 22px; accent-color: var(--accent); }
    .pk-img { display: block; width: 100%; aspect-ratio: 1; object-fit: contain; background: #fff; }
    .pk-body { display: block; padding: 12px; } .pk-name { display: block; font-weight: 600; line-height: 1.35; margin-bottom: 6px; }
    .btn:disabled { opacity: .45; cursor: default; }
    .pk-bar { position: sticky; bottom: 0; z-index: 5; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; background: var(--panel2); border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; margin-top: 18px; }
    @media (max-width: 800px) { .pk-filters { grid-template-columns: 1fr; } .pk-grid { grid-template-columns: 1fr 1fr; } }
</style>

<p style="margin-top:0"><a href="{{ route('allegro.index') }}#produkty">← Wróć do Allegro</a></p>
<h1>Wybierz produkty na Allegro</h1>
<p class="sub">Zaznacz produkty i kliknij „Dodaj”. Zaznaczenie zostaje, gdy zmieniasz kategorię lub stronę.</p>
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
        @php($off = $i['sku'] === '' || isset($onList[mb_strtolower($i['sku'])]))
        <label class="pk-card {{ $off ? 'off' : '' }}" data-sku="{{ $i['sku'] }}">
            @if($i['image'])<img class="pk-img" src="{{ $i['image'].(str_contains($i['image'], '?') ? '&' : '?') }}width=400" alt="" loading="lazy">@else<span class="pk-img"></span>@endif
            @unless($off)<input type="checkbox" class="pk-pick" value="{{ $i['sku'] }}">@endunless
            <span class="pk-body">
                <span class="pk-name">{{ $i['title'] }}</span>
                <span class="muted">{{ $i['sku'] ?: 'brak SKU' }} · {{ $i['stock'] }} szt.</span><br>
                Sklep {{ $zl($i['price']) }}<br>Allegro <strong>{{ $zl($i['allegro_price']) }}</strong>
                @if($off)<br><span class="badge {{ $i['sku'] === '' ? 'no_stock' : 'existing' }}" style="margin-top:6px">{{ $i['sku'] === '' ? 'Bez SKU nie da się dodać' : 'Już na liście' }}</span>@endif
            </span>
        </label>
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
        const KEY = 'allegro-wybrane', MAX = 200, boxes = [...document.querySelectorAll('.pk-pick')], form = document.getElementById('pk-form');
        let picked;
        try { picked = new Set(JSON.parse(sessionStorage.getItem(KEY) || '[]')); } catch (e) { picked = new Set(); }
        document.querySelectorAll('.pk-card.off').forEach(c => picked.delete(c.dataset.sku));
        function show() {
            sessionStorage.setItem(KEY, JSON.stringify([...picked]));
            boxes.forEach(b => b.checked = picked.has(b.value));
            document.getElementById('pk-count').textContent = picked.size + (picked.size > MAX ? ' (najwięcej ' + MAX + ' naraz)' : '');
            document.getElementById('pk-add').disabled = !picked.size || picked.size > MAX;
        }
        boxes.forEach(b => b.addEventListener('change', () => { b.checked ? picked.add(b.value) : picked.delete(b.value); show(); }));
        document.getElementById('pk-page').addEventListener('click', () => { boxes.forEach(b => picked.add(b.value)); show(); });
        document.getElementById('pk-clear').addEventListener('click', () => { picked.clear(); show(); });
        form.addEventListener('submit', () => { form.skus.value = [...picked].join('\n'); sessionStorage.removeItem(KEY); });
        window.addEventListener('pageshow', show);
        show();
    })();
</script>
@endsection
