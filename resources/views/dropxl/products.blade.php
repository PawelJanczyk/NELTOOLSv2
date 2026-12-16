@extends('layouts.app')
@section('title', 'DropXL — pobrane produkty')
@section('content')
<h1>DropXL — pobrane produkty</h1>
@include('dropxl._tabs')
<p class="sub">Tak wyglądają dane z DropXL dla wybranych kategorii, zanim cokolwiek trafi do Shopify. Po 10 na stronę.
    <a href="{{ route('dropxl.index') }}">← kategorie</a> · <a href="{{ route('dropxl.prices') }}">ceny i filtry</a></p>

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

<form method="GET" class="row-actions" style="margin-bottom:14px">
    <select name="kategoria" onchange="this.form.submit()">
        <option value="">Wszystkie wybrane kategorie ({{ number_format($products->total(), 0, ',', ' ') }})</option>
        @foreach($categories as $c)
            <option value="{{ $c }}" @selected($category === $c)>{{ $c }}</option>
        @endforeach
    </select>
</form>

@forelse($products as $p)
    @php($q = $p->b2b_price ? app(\App\Services\DropXl\DropXlPricing::class)->quote($p->b2b_price, $p->webshop_price, $settings, app(\App\Services\DropXl\DropXlPricing::class)->markupForPath($p->category_path, $overrides)) : null)
    <div class="panel">
        <div style="display:flex;gap:18px;align-items:flex-start">
            <div style="flex:0 0 260px">
                @if($p->images)
                    <img src="{{ $p->images[0] }}" alt="" style="width:260px;height:260px;object-fit:contain;background:#fff;border-radius:8px">
                    <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:6px">
                        @foreach(array_slice($p->images, 1, 10) as $img)
                            <img src="{{ $img }}" alt="" style="width:48px;height:48px;object-fit:cover;border-radius:4px;background:#fff">
                        @endforeach
                    </div>
                    <div class="muted" style="font-size:.85em">{{ count($p->images) }} zdjęć</div>
                @endif
            </div>
            <div style="flex:1;min-width:0">
                <h2 style="margin:0 0 4px">{{ $p->title }}</h2>
                <div class="muted" style="font-size:.9em">SKU {{ $p->sku }} · EAN {{ $p->ean ?? '—' }} · {{ $p->category_path }} · kategoria Google {{ $p->google_category_id ?? '—' }}</div>
                <table style="margin:10px 0">
                    <tr><td class="muted">Stan u DropXL</td><td class="num-mono">{{ $p->stock }}</td>
                        <td class="muted">Wysyłka</td><td>{{ $p->parcel_or_pallet === 'pallet' ? 'paleta' : 'paczka' }}{{ $p->packages ? ', paczek: '.$p->packages : '' }}{{ $p->weight ? ', '.number_format($p->weight, 1, ',', ' ').' kg' : '' }}</td></tr>
                    <tr><td class="muted">Cena B2B netto</td><td class="num-mono">{{ $p->b2b_price !== null ? number_format($p->b2b_price, 2, ',', ' ').' zł' : '—' }}</td>
                        <td class="muted">Cena na vidaxl.pl</td><td class="num-mono">{{ $p->webshop_price !== null ? number_format($p->webshop_price, 2, ',', ' ').' zł' : '—' }}</td></tr>
                    @if($q)
                    <tr><td class="muted"><strong>Nasza cena</strong></td><td class="num-mono"><strong>{{ number_format($q['price'], 2, ',', ' ') }} zł</strong></td>
                        <td class="muted">Zarobek netto / marża</td><td class="num-mono">{{ number_format($q['profit_net'], 2, ',', ' ') }} zł / {{ number_format($q['margin_percent'], 1, ',', ' ') }}%</td></tr>
                    @endif
                    <tr><td class="muted">Kolor</td><td>{{ $p->color ?? '—' }}</td><td class="muted">Wymiary</td><td>{{ $p->size ?? '—' }}</td></tr>
                    <tr><td class="muted">Dostawa</td><td>{{ $p->delivery_days ? $p->delivery_days.' dni rob.' : '—' }}</td><td class="muted">Link</td><td>@if($p->link)<a href="{{ $p->link }}" target="_blank" rel="noopener">vidaxl.pl</a>@endif</td></tr>
                </table>
                <details>
                    <summary style="cursor:pointer">Opis i parametry od DropXL</summary>
                    {{-- Treść z pliku hurtowni: wyświetlana bez skryptów i stylów --}}
                    <div class="rte" style="margin-top:8px">{!! strip_tags((string) $p->description_html, '<p><br><ul><ol><li><strong><b><em><i><h2><h3><h4><table><tr><td><th>') !!}</div>
                    <div class="rte" style="margin-top:8px">{!! strip_tags((string) $p->properties_html, '<p><br><ul><ol><li><strong><b><em><i>') !!}</div>
                    <div style="border-top:1px dashed var(--border);margin-top:8px">{!! $gpsr->footerHtml($p, $settings) ?: '<p class="muted" style="font-size:12px">Brak danych GPSR dla tego produktu.</p>' !!}</div>
                </details>
            </div>
        </div>
    </div>
@empty
    <div class="panel"><p class="muted" style="margin:0">Brak pobranych produktów. Zaznacz kategorie i kliknij „Synchronizuj DropXL teraz” w zakładce DropXL.</p></div>
@endforelse

<div class="pagination">{{ $products->links() }}</div>
@endsection
