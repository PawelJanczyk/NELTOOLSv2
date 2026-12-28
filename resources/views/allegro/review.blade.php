@extends('layouts.app')
@section('title', 'Zatrzymane produkty')
@section('content')
@php
    $sections = [
        'catalog' => ['Karta Allegro do potwierdzenia', 'Po lewej Twój produkt, po prawej karta Allegro. Jeśli to ten sam towar, zaznacz go. Nie zatwierdzaj kart innego towaru, innej wielkości lub innej liczby sztuk: kupujący zobaczy dane z karty i może zwrócić zakup.'],
        'photos' => ['Zdjęcia do wyboru', 'Automat na każdym zdjęciu widzi napisy. Wybrane jest pierwsze zdjęcie, możesz to zmienić. Allegro odrzuca zdjęcia z hasłami i ikonami.'],
        'data' => ['Brakujące dane', 'Dopisz zwykłymi słowami to, czego brakuje, np. „wysokość siedziska 47 cm”.'],
        'other' => ['Inne błędy', 'Zaznaczone panel spróbuje wystawić jeszcze raz.'],
    ];
    $small = fn ($url, $w) => str_contains($url, 'cdn.shopify.com') ? $url.(str_contains($url, '?') ? '&' : '?').'width='.$w : $url;
    $count = $groups->flatten(1)->count();
@endphp
<style>
    .rv-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 14px; }
    .rv-card { background: var(--panel); border: 2px solid var(--border); border-radius: 12px; padding: 12px; }
    .rv-card:has(.rv-pick:checked) { border-color: var(--accent); }
    .rv-card label { margin: 0; color: var(--text); font-size: 14px; }
    .rv-head { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
    .rv-head input { width: 22px; height: 22px; flex: none; accent-color: var(--accent); }
    .rv-pair { display: flex; gap: 8px; margin: 10px 0; cursor: pointer; }
    .rv-pair figure { flex: 1; margin: 0; min-width: 0; font-size: 12px; } .rv-pair figcaption { margin-top: 4px; overflow-wrap: anywhere; }
    .rv-pair img, .rv-pair .rv-none { display: block; width: 100%; aspect-ratio: 1; object-fit: contain; background: #fff; border-radius: 8px; }
    .rv-photos { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; margin: 10px 0; }
    .rv-photos label { position: relative; border: 2px solid var(--border); border-radius: 8px; overflow: hidden; cursor: pointer; background: #fff; }
    .rv-photos label:has(input:checked) { border-color: var(--accent); }
    .rv-photos img { display: block; width: 100%; aspect-ratio: 1; object-fit: contain; }
    .rv-photos input { position: absolute; top: 4px; left: 4px; width: 18px; height: 18px; accent-color: var(--accent); }
    .rv-msg { color: #ffbe4d; font-size: 12px; margin: 6px 0; }
    .rv-links { font-size: 12px; }
    .rv-bar { position: sticky; bottom: 0; z-index: 5; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; background: var(--panel2); border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; margin-top: 18px; }
    .btn:disabled { opacity: .45; cursor: default; }
    @media (max-width: 800px) { .rv-grid { grid-template-columns: 1fr; } }
</style>
<p style="margin-top:0"><a href="{{ route('allegro.index') }}#produkty">← Wróć do Allegro</a></p>
<h1>Zatrzymane produkty ({{ $count }})</h1>
<p class="sub">Zaznacz dobre i zatwierdź wszystkie jednym kliknięciem.{{ $busy ? " Panel sprawdza teraz jeszcze {$busy}, odśwież stronę za kilka minut." : '' }}</p>
@if($error)<div class="flash err">{{ $error }}</div>@endif
@if($count === 0)<div class="panel">Nie ma zatrzymanych produktów.</div>@endif

<form method="POST" action="{{ route('allegro.review.save') }}" id="rv-form">@csrf
@foreach($sections as $key => [$name, $help])
    @continue(! isset($groups[$key]))
    <h2>{{ $name }} ({{ count($groups[$key]) }})</h2>
    <p class="muted" style="margin-top:0">{{ $help }}</p>
    <p><button type="button" class="btn secondary rv-all" data-group="{{ $key }}">Zaznacz całą grupę</button></p>
    <div class="rv-grid">
        @foreach($groups[$key] as $o)
            <div class="rv-card">
                <label class="rv-head"><input type="checkbox" class="rv-pick" name="ids[]" value="{{ $o->id }}" id="rv-{{ $o->id }}" data-group="{{ $key }}"><span><strong>{{ $o->title }}</strong><br><span class="muted">{{ $o->sku }}</span></span></label>
                @if($key === 'catalog')
                    @php($chosen = collect($o->candidates)->contains('id', $o->product_id) ? $o->product_id : $o->candidates[0]['id'])
                    <label class="rv-pair" for="rv-{{ $o->id }}">
                        <figure>@if($o->image)<img src="{{ $small($o->image, 400) }}" alt="" loading="lazy">@else<div class="rv-none"></div>@endif<figcaption class="muted">Twój produkt</figcaption></figure>
                        @foreach($o->candidates as $c)
                            <figure>@if($c['image'] ?? null)<img src="{{ $c['image'] }}" alt="" loading="lazy">@else<div class="rv-none"></div>@endif
                                <figcaption>@if(count($o->candidates) > 1)<input type="radio" name="product[{{ $o->id }}]" value="{{ $c['id'] }}" @checked($c['id'] === $chosen) aria-label="Wybierz tę kartę"> @endif<span class="muted">Allegro:</span> {{ $c['name'] }}<br><span class="muted">{{ \Illuminate\Support\Str::afterLast($c['category'] ?? '', ' > ') }}</span></figcaption></figure>
                        @endforeach
                    </label>
                    @if(count($o->candidates) === 1)<input type="hidden" name="product[{{ $o->id }}]" value="{{ $chosen }}">@endif
                    <div class="rv-msg">{{ \Illuminate\Support\Str::after($o->message, 'się nie zgadza: ') }}</div>
                @else
                    @if($key === 'photos')
                        <div class="rv-photos">
                            @foreach($photos[$o->shopify_product_id] ?? [] as $n => $url)
                                <label><img src="{{ $small($url, 300) }}" alt="Zdjęcie {{ $n + 1 }}" loading="lazy"><input type="checkbox" name="images[{{ $o->id }}][]" value="{{ $url }}" @checked($n === 0) aria-label="Użyj zdjęcia {{ $n + 1 }}"></label>
                            @endforeach
                        </div>
                    @else
                        <div class="rv-msg">{{ $o->message }}</div>
                        @if($key === 'data')<input type="text" class="rv-notes" name="notes[{{ $o->id }}]" value="{{ $o->notes }}" maxlength="2000" placeholder="dopisz brakujące dane" aria-label="Brakujące dane: {{ $o->sku }}">@endif
                    @endif
                @endif
                <div class="rv-links"><a href="{{ route('allegro.products.fix', $o) }}">więcej opcji</a>@if($key === 'catalog') · <a href="https://salescenter.allegro.com/changes-in-product-catalogue/report/{{ $chosen }}" target="_blank" rel="noopener">zgłoś błąd w karcie</a>@endif</div>
            </div>
        @endforeach
    </div>
@endforeach
@if($count)
    <div class="rv-bar">
        <strong>Zaznaczone: <span id="rv-count">0</span></strong>
        <button class="btn" name="action" value="approve" disabled>{{ $s->auto_enabled ? 'Zatwierdź i wystaw zaznaczone' : 'Zatwierdź zaznaczone' }}</button>
        <button class="btn ghost" name="action" value="remove" disabled>Usuń zaznaczone z listy</button>
        <button type="button" class="btn ghost" id="rv-none">Odznacz wszystko</button>
    </div>
@endif
</form>
<script>
    (function () {
        const boxes = [...document.querySelectorAll('.rv-pick')], buttons = document.querySelectorAll('.rv-bar button[name=action]');
        if (!boxes.length) return;
        function show() {
            const n = boxes.filter(b => b.checked).length;
            document.getElementById('rv-count').textContent = n;
            buttons.forEach(b => b.disabled = !n);
        }
        boxes.forEach(b => b.addEventListener('change', show));
        document.querySelectorAll('.rv-all').forEach(a => a.addEventListener('click', () => {
            const g = boxes.filter(b => b.dataset.group === a.dataset.group), on = !g.every(b => b.checked);
            g.forEach(b => b.checked = on);
            show();
        }));
        document.querySelectorAll('.rv-notes').forEach(i => i.addEventListener('input', () => { i.closest('.rv-card').querySelector('.rv-pick').checked = i.value.trim() !== ''; show(); }));
        document.getElementById('rv-none').addEventListener('click', () => { boxes.forEach(b => b.checked = false); show(); });
        window.addEventListener('pageshow', show);
    })();
</script>
@endsection
