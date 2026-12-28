@extends('layouts.app')
@section('title', 'Napraw: '.$o->sku)
@section('content')
@php
    $cands = $o->allegro_offer_id ? [] : ($o->candidates ?? []);
    $chosen = old('confirmed_product_id', $o->confirmed_product_id);
    $picked = old('images', $o->images ?? []);
@endphp
<style>
    .fx-photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; }
    .fx-photos label { position: relative; margin: 0; border: 2px solid var(--border); border-radius: 10px; overflow: hidden; background: #fff; cursor: pointer; }
    .fx-photos label:has(input:checked) { border-color: var(--accent); } .fx-photos label:has(input:focus-visible) { outline: 2px solid var(--accent); outline-offset: 2px; }
    .fx-photos img { display: block; width: 100%; aspect-ratio: 1; object-fit: contain; }
    .fx-photos input { position: absolute; top: 8px; left: 8px; width: 22px; height: 22px; accent-color: var(--accent); }
    .fx-card { display: flex; gap: 14px; align-items: flex-start; margin-bottom: 14px; }
    .fx-card img { width: 110px; height: 110px; object-fit: contain; background: #fff; border-radius: 8px; flex: none; }
    .fx-card label { color: var(--text); font-size: 14px; }
    .fx-msg { color: #ffbe4d; white-space: pre-line; }
    textarea { width: 100%; background: var(--panel2); border: 1px solid var(--border); color: var(--text); border-radius: 8px; padding: 10px 12px; font: 14px/1.5 inherit; }
</style>
<p style="margin-top:0"><a href="{{ route('allegro.index') }}#produkty">← Wróć do listy</a></p>
<h1>{{ $o->title }}</h1>
<p class="sub">{{ $o->sku }} · EAN {{ $o->ean ?: 'brak' }} · w sklepie {{ $o->shop_stock }} szt., na Allegro {{ $stock }} szt.</p>
@if($error)<div class="flash err">{{ $error }}</div>@endif
@if($o->message)<div class="panel"><strong>Co zatrzymało produkt</strong><div class="fx-msg">{{ $o->message }}</div></div>@endif

<form method="POST" action="{{ route('allegro.products.fix.save', $o) }}">@csrf
@unless($o->allegro_offer_id)
    @if($cands !== [])
        <h2>Produkt w katalogu Allegro</h2>
        <div class="panel">
            <p class="muted" style="margin-top:0">Allegro ma już kartę z tym kodem EAN i wymaga, żeby z niej skorzystać. Tytuł, opis i cena oferty będą Twoje, ale parametry karty zobaczy też kupujący. Jeśli to ten sam towar, zaznacz go. Gdy karta ma błędne wymiary, markę lub kategorię, najpierw zgłoś błąd, inaczej kupujący może się pomylić i zwrócić towar.</p>
            <div class="fx-card">
                @if($o->image)<img src="{{ $o->image }}" alt="">@endif
                <div><span class="muted">Nasz produkt</span><br><strong>{{ $o->title }}</strong></div>
            </div>
            @foreach($cands as $c)
                <div class="fx-card">
                    @if($c['image'] ?? null)<img src="{{ $c['image'] }}" alt="">@endif
                    <div><span class="muted">Karta na Allegro</span><br><strong>{{ $c['name'] }}</strong><br><span class="muted">{{ $c['category'] }}</span>
                        <label class="toggle" style="margin:8px 0"><input type="radio" name="confirmed_product_id" value="{{ $c['id'] }}" @checked($chosen === $c['id'])> To ten sam produkt, wystaw na tej karcie</label>
                        <a href="https://salescenter.allegro.com/changes-in-product-catalogue/report/{{ $c['id'] }}" target="_blank" rel="noopener">Zgłoś Allegro błąd w karcie</a>
                    </div>
                </div>
            @endforeach
            <label class="toggle" style="margin:0"><input type="radio" name="confirmed_product_id" value="" @checked(! $chosen)> Niech oceni automat</label>
        </div>
    @endif

    <h2>Brakujące dane</h2>
    <div class="panel"><div class="field" style="margin:0"><label for="fx-notes">Dopisz to, czego brakuje, zwykłymi słowami</label>
        <textarea id="fx-notes" name="notes" rows="3" maxlength="2000" placeholder="np. wysokość siedziska 47 cm, głębokość siedziska 42 cm, waga 6,5 kg">{{ old('notes', $o->notes) }}</textarea></div>
    </div>

    @if($images !== [])
        <h2>Zdjęcia</h2>
        <div class="panel">
            <p class="muted" style="margin-top:0">Gdy nic nie zaznaczysz, automat sam pominie zdjęcia z napisami. Zaznacz, jeśli chcesz wybrać je sam. Allegro odrzuca zdjęcia z hasłami i ikonami, dozwolone są logo marki, liczby i wymiary. Pierwsze zaznaczone będzie zdjęciem głównym.</p>
            <div class="fx-photos">
                @foreach($images as $n => $url)
                    <label><img src="{{ $url.(str_contains($url, '?') ? '&' : '?') }}width=300" alt="Zdjęcie {{ $n + 1 }}" loading="lazy"><input type="checkbox" name="images[]" value="{{ $url }}" @checked(in_array($url, $picked, true)) aria-label="Użyj zdjęcia {{ $n + 1 }}"></label>
                @endforeach
            </div>
        </div>
    @endif
@endunless

    <h2>Liczba sztuk</h2>
    <div class="panel"><div class="field" style="margin:0;max-width:420px"><label for="fx-reserve">Zapas bezpieczeństwa tego produktu (puste = ogólny, {{ $s->stock_reserve }} szt.)</label>
        <input id="fx-reserve" type="number" min="0" max="1000" name="stock_reserve" value="{{ old('stock_reserve', $o->stock_reserve) }}"></div>
        <p class="muted" style="margin-bottom:0">Wpisz 0, żeby sprzedawać także ostatnie sztuki. Ryzyko: ktoś kupi na Allegro towar, który dostawca właśnie sprzedał.</p></div>

    <button class="btn">{{ $o->allegro_offer_id ? 'Zapisz' : ($s->auto_enabled ? 'Zapisz i wystaw, gdy wszystko się zgadza' : 'Zapisz i sprawdź ponownie') }}</button>
</form>
@endsection
