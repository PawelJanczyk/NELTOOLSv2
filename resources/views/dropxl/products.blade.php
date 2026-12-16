@extends('layouts.app')
@section('title', 'DropXL — pobrane produkty')
@section('content')
<h1>DropXL — pobrane produkty</h1>
@include('dropxl._tabs')
<p class="sub">Produkty z kategorii zaznaczonych w zakładce 1. <strong>Zaznacz checkboxem te, które chcesz mieć w sklepie</strong> — import (zakładka 4) weźmie tylko zaznaczone. Nic tu nie zmienia się w Shopify.</p>

@if($products->total() > 0)
    @if($brandLeaks === 0)
        <p class="muted" style="margin:0 0 12px">✓ Kontrola: żaden pobrany produkt nie zawiera nazwy hurtowni (tytuły, opisy, parametry, marka). Usuwamy ją automatycznie przy pobieraniu.</p>
    @else
        <p class="dxl-warn" style="margin:0 0 12px;background:rgba(255,80,80,.12);border:1px solid rgba(255,80,80,.5);border-radius:8px;padding:10px 12px">
            Uwaga: {{ $brandLeaks }} produktów nadal zawiera nazwę hurtowni — kliknij „Synchronizuj”, aby pobrać je ponownie z czyszczeniem. Takie produkty nie zostaną wysłane do Shopify.</p>
    @endif
@endif

<details class="panel" @if(! $settings->gpsr_manufacturer) open @endif>
    <summary style="cursor:pointer"><strong>Informacje o bezpieczeństwie (GPSR)</strong>
        <span class="muted">— {{ $settings->gpsr_manufacturer ? 'dane producenta ustawione' : 'wpisz dane producenta' }}</span></summary>
    <p class="muted" style="margin-top:10px">Prawo UE (GPSR) wymaga przy produkcie nazwy i adresu producenta oraz informacji o bezpieczeństwie.
        Dodajemy je skromnie, małą szarą czcionką na samym dole opisu w Shopify (podgląd przy każdym produkcie poniżej).
        Dane producenta znajdziesz w karcie bezpieczeństwa (link „Karta bezpieczeństwa” przy produkcie).</p>
    <form method="POST" action="{{ route('dropxl.gpsr') }}">
        @csrf
        <div class="field">
            <label>Producent: nazwa, adres, e-mail</label>
            <textarea name="gpsr_manufacturer" rows="3" style="width:100%">{{ $settings->gpsr_manufacturer }}</textarea>
        </div>
        <button type="submit" class="btn secondary">Zapisz</button>
    </form>
</details>

@php($qs = array_filter($filters, fn ($v) => $v !== null && $v !== ''))
<form method="GET" class="panel dxl-filters">
    <select name="kategoria">
        <option value="">Wszystkie kategorie</option>
        @foreach($categories as $path => $n)
            @php($depth = substr_count($path, ' > '))
            <option value="{{ $path }}" @selected(($filters['kategoria'] ?? '') === $path)>{{ str_repeat('  ', $depth) }}{{ $depth ? '└ ' : '' }}{{ \Illuminate\Support\Str::afterLast($path, ' > ') }} ({{ $n }})</option>
        @endforeach
    </select>
    <input type="search" name="szukaj" value="{{ $filters['szukaj'] ?? '' }}" placeholder="Szukaj: nazwa, SKU, EAN">
    <input type="number" name="cena_od" value="{{ $filters['cena_od'] ?? '' }}" placeholder="cena od" min="0" style="width:100px">
    <input type="number" name="cena_do" value="{{ $filters['cena_do'] ?? '' }}" placeholder="cena do" min="0" style="width:100px">
    <label><input type="checkbox" name="dostepne" value="1" @checked(! empty($filters['dostepne']))> tylko dostępne</label>
    <select name="wybrane">
        <option value="">wszystkie</option>
        <option value="tak" @selected(($filters['wybrane'] ?? '') === 'tak')>tylko zaznaczone</option>
        <option value="nie" @selected(($filters['wybrane'] ?? '') === 'nie')>niezaznaczone</option>
    </select>
    <select name="na_stronie" onchange="this.form.submit()" title="Ile produktów na stronie">
        @foreach(\App\Http\Controllers\DropXlController::PER_PAGE_OPTIONS as $n)
            <option value="{{ $n }}" @selected($products->perPage() === $n)>{{ $n }} na stronie</option>
        @endforeach
    </select>
    <button class="btn secondary" type="submit">Filtruj</button>
    <span class="muted">Cena filtra = cena na vidaxl.pl. Znaleziono {{ number_format($products->total(), 0, ',', ' ') }} · zaznaczonych do importu łącznie: <strong>{{ number_format($pickedTotal, 0, ',', ' ') }}</strong></span>
</form>

@if($products->total() > 0)
<form method="POST" action="{{ route('dropxl.picks.filtered', $qs) }}" class="row-actions" style="margin:-4px 0 12px">
    @csrf
    <button class="btn secondary" name="akcja" value="zaznacz" type="submit">Zaznacz wszystkie pasujące ({{ number_format(min(5000, $products->total()), 0, ',', ' ') }})</button>
    <button class="btn secondary" name="akcja" value="odznacz" type="submit">Odznacz wszystkie pasujące</button>
</form>
@endif

<form method="POST" action="{{ route('dropxl.picks') }}">
    @csrf
    <div class="dxl-grid">
    @forelse($products as $p)
        @php($q = $p->b2b_price ? app(\App\Services\DropXl\DropXlPricing::class)->quoteFor($p->sku, $p->category_path, $p->b2b_price, $p->webshop_price, $settings, $overrides) : null)
        @php($rule = $rules[$p->sku] ?? null)
        @php($imp = $importedOnPage[$p->sku] ?? null)
        <label class="dxl-card {{ isset($pickedOnPage[$p->sku]) ? 'on' : '' }}">
            <input type="hidden" name="visible[]" value="{{ $p->sku }}">
            <div class="pick"><input type="checkbox" name="picked[]" value="{{ $p->sku }}" @checked(isset($pickedOnPage[$p->sku])) onchange="dxlPick(this)">
                @if($imp === 'created')<span class="badge">w sklepie</span>@elseif($imp === 'skipped')<span class="badge" title="pominięty — powód w zakładce Import">pominięty</span>@elseif($imp === 'failed')<span class="badge">błąd</span>@endif</div>
            @if($p->images)<img src="{{ $p->images[0] }}" alt="" loading="lazy">@endif
            <div class="t">{{ $p->title }}</div>
            <div class="m">
                @if($q)<strong class="pr-{{ $p->sku }}" style="color:{{ $p->webshop_price !== null && $q['price'] < $p->webshop_price ? 'var(--green)' : 'var(--red, #e5484d)' }}">{{ number_format($q['price'], 2, ',', ' ') }} zł</strong>
                    <span class="muted">· zarobek <span class="pf-{{ $p->sku }}">{{ number_format($q['profit_net'], 0, ',', ' ') }}</span> zł</span>
                    @if($q['rule'])<span class="badge" title="cena ustawiona dla tego produktu">własna</span>@endif
                @endif
            </div>
            <div class="muted s">stan {{ $p->stock }} · {{ $p->parcel_or_pallet === 'pallet' ? 'paleta' : 'paczka' }}{{ $p->weight ? ' · '.number_format($p->weight, 1, ',', ' ').' kg' : '' }}</div>
            <details onclick="event.stopPropagation()">
                <summary class="muted s">szczegóły</summary>
                <div class="dxl-own s" onclick="event.preventDefault()">
                    <strong>Cena tego produktu</strong> (puste = jak kategoria / ogólne)<br>
                    narzut % <input type="number" step="0.1" class="own-m" value="{{ $rule['markup'] ?? '' }}" style="width:70px">
                    albo stała cena zł <input type="number" step="0.01" class="own-f" value="{{ $rule['fixed'] ?? '' }}" style="width:90px">
                    <button type="button" class="btn secondary" onclick="dxlOwnPrice(this, @json($p->sku))">Zapisz cenę</button>
                    <span class="own-msg muted"></span>
                </div>
                <div class="muted s">SKU {{ $p->sku }} · EAN {{ $p->ean ?? '—' }}<br>{{ $p->category_path }}<br>vidaxl.pl: {{ $p->webshop_price !== null ? number_format($p->webshop_price, 2, ',', ' ').' zł' : '—' }} · B2B netto {{ number_format((float) $p->b2b_price, 2, ',', ' ') }} zł</div>
                <div class="rte s" style="margin-top:6px">{!! strip_tags((string) $p->description_html, '<p><br><ul><ol><li><strong><b><em><i>') !!}</div>
                <div class="rte s">{!! strip_tags((string) $p->properties_html, '<p><br><ul><ol><li><strong><b><em><i>') !!}</div>
                <div class="s">{!! $gpsr->footerHtml($p, $settings) !!}</div>
            </details>
        </label>
    @empty
        <div class="panel"><p class="muted" style="margin:0">Brak produktów. Zaznacz kategorie w zakładce 1 i kliknij „Synchronizuj DropXL teraz”, albo zmień filtry.</p></div>
    @endforelse
    </div>
    @if($products->count())
        <div class="dxl-save"><span class="muted">Zaznaczenia zapisują się od razu po kliknięciu.</span></div>
    @endif
</form>

<div class="pagination">{{ $products->links() }}</div>
<div id="dxl-saved" class="dxl-saved" hidden></div>
<script>
// Każde kliknięcie w checkbox zapisuje się od razu — nic nie ginie przy przejściu na inną stronę.
function dxlOwnPrice(btn, sku) {
    const box = btn.closest('.dxl-own');
    const msg = box.querySelector('.own-msg');
    msg.textContent = 'zapisuję…';
    fetch(@json(route('dropxl.price.rule')), {
        method: 'POST',
        headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json', 'Content-Type': 'application/json'},
        body: JSON.stringify({sku: sku, markup_percent: box.querySelector('.own-m').value, fixed_price: box.querySelector('.own-f').value}),
    }).then((r) => r.ok ? r.json() : Promise.reject()).then((d) => {
        document.querySelectorAll('.pr-' + CSS.escape(sku)).forEach((e) => { e.textContent = d.price_text; e.style.color = d.cheaper ? 'var(--green)' : 'var(--red, #e5484d)'; });
        document.querySelectorAll('.pf-' + CSS.escape(sku)).forEach((e) => { e.textContent = d.profit_text; });
        msg.textContent = '✓ zapisano' + (d.imported ? ' — w Shopify zmieni się przy najbliższym przeliczeniu' : '');
    }).catch(() => { msg.textContent = '⚠ nie zapisano (sprawdź liczby)'; });
}
function dxlPick(cb) {
    const card = cb.closest('.dxl-card');
    card.classList.toggle('on', cb.checked);
    const box = document.getElementById('dxl-saved');
    fetch(@json(route('dropxl.picks.toggle')), {
        method: 'POST',
        headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json', 'Content-Type': 'application/json'},
        body: JSON.stringify({sku: cb.value, on: cb.checked}),
    }).then((r) => r.json()).then((d) => {
        box.textContent = '✓ zapisano · zaznaczonych do importu: ' + d.total;
        box.hidden = false;
    }).catch(() => {
        box.textContent = '⚠ nie zapisano — sprawdź połączenie i kliknij jeszcze raz';
        box.hidden = false;
        cb.checked = !cb.checked; card.classList.toggle('on', cb.checked);
    });
}
</script>

<style>
    .dxl-own { margin:6px 0; padding:6px; border:1px dashed var(--border); border-radius:6px; cursor:default; }
    .dxl-saved { position:fixed; bottom:16px; right:16px; background:#2e9e5b; color:#fff; padding:10px 14px; border-radius:8px; font-weight:600; z-index:50; }
    .dxl-filters { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
    .dxl-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(190px, 1fr)); gap:12px; }
    .dxl-card { display:block; background:var(--panel); border:2px solid var(--border); border-radius:10px; padding:8px; cursor:pointer; position:relative; }
    .dxl-card.on { border-color: var(--accent); }
    .dxl-card img { width:100%; aspect-ratio:1; object-fit:contain; background:#fff; border-radius:6px; }
    .dxl-card .pick { position:absolute; top:12px; left:12px; display:flex; gap:6px; align-items:center; }
    .dxl-card .pick input { width:20px; height:20px; }
    .dxl-card .badge { background:#2e7d32; color:#fff; font-size:11px; padding:2px 6px; border-radius:4px; }
    .dxl-card .t { font-size:13px; line-height:1.3; margin:6px 0 4px; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
    .dxl-card .s { font-size:12px; }
    .dxl-save { position:sticky; bottom:0; padding:10px 0; background:linear-gradient(transparent, var(--bg, #0000) 30%); text-align:right; }
</style>
@endsection
