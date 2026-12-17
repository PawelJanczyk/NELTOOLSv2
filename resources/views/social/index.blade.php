@extends('layouts.app')
@section('title', 'Posty Facebook i Instagram')
@section('content')
@php
    $badge = ['pending' => 'missing_from_csv', 'approved' => 'existing', 'published' => 'existing', 'skipped' => 'no_stock',
        'expired' => 'no_stock', 'failed' => 'invalid', 'replaced' => 'no_stock'];
@endphp
<style>
    .so-post { display: grid; grid-template-columns: 340px 1fr; gap: 22px; }
    @media (max-width: 900px) { .so-post { grid-template-columns: 1fr; } }
    .so-post img { width: 100%; border-radius: 10px; border: 1px solid var(--border); display: block; }
    .so-post textarea { width: 100%; min-height: 190px; background: var(--panel2); border: 1px solid var(--border); color: var(--text);
        border-radius: 8px; padding: 10px 12px; font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    .so-meta { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 10px; }
    .so-time { font-size: 22px; font-weight: 700; }
    .so-preview { background: var(--panel2); border: 1px solid var(--border); border-radius: 8px; padding: 10px 12px; white-space: pre-wrap; font-size: 13px; }
    details summary { cursor: pointer; color: var(--muted); font-size: 13px; margin-top: 10px; }
    .so-hist img { width: 56px; height: 70px; object-fit: cover; border-radius: 4px; }
</style>

<h1>Posty na Facebooka i Instagram</h1>
<p class="sub">Agent codziennie o {{ $settings->prepare_time }} wybiera produkty i przygotowuje posty na {{ implode(', ', $settings->times()) }} (czas polski):
    grafikę ze zdjęciem produktu, opis i zachętę do zakupu.
    @if($settings->require_approval) Każdy post czeka na Twoje „Zatwierdź”. @else Posty są zatwierdzane automatycznie. @endif</p>

<div class="banner-dry">Etap 1: posty są tylko przygotowywane i zatwierdzane — nic jeszcze nie trafia na Facebooka ani Instagram.
    Publikacja ruszy po podłączeniu konta Meta (etap 2).</div>

@if(! $gd)<div class="flash err">Serwer nie ma biblioteki GD z czcionkami — agent nie zrobi grafik. Napisz do Claude.</div>@endif
@if(! $ai)<div class="flash err">Brak klucza OpenAI (OPENAI_API_KEY) — agent nie napisze treści postów.</div>@endif
@if(! $schedulerOk)<div class="flash err">Harmonogram na serwerze nie odpowiada od ponad 10 minut — automatyczne przygotowanie postów nie ruszy.</div>@endif
@if($settings->last_error)<div class="flash err">Ostatnie przygotowanie postów: {!! nl2br(e($settings->last_error)) !!}</div>@endif

<div class="panel">
    <div class="row-actions">
        @if($settings->prepare_requested_at)
            <span class="btn secondary" id="so-pending"><span class="spin"></span> Przygotowuję posty… (ok. 1–2 min)</span>
        @else
            <form method="POST" action="{{ route('social.prepare') }}">@csrf
                <button class="btn" type="submit">Przygotuj posty teraz</button>
            </form>
        @endif
        <span class="muted">Brakujące posty na dziś (jeśli godziny minęły — i tak zrobi podgląd). Koszt AI w tym miesiącu: {{ number_format($monthCost, 2, ',', ' ') }} zł.</span>
    </div>
</div>

<h2>Dzisiaj i następne</h2>
@forelse($today as $post)
    <div class="panel" id="post-{{ $post->id }}">
        <div class="so-post">
            <div>
                @if($post->imageUrl())<a href="{{ $post->imageUrl() }}" target="_blank"><img src="{{ $post->imageUrl() }}" alt=""></a>@endif
            </div>
            <div>
                <div class="so-meta">
                    <span class="so-time">{{ $post->scheduled_for?->setTimezone($tz)->format('d.m H:i') }}</span>
                    <span class="badge {{ $badge[$post->status] ?? 'new' }}">{{ $post->label() }}</span>
                    <span class="badge new">{{ number_format($post->price, 2, ',', ' ') }} zł</span>
                    <span class="badge new">stan {{ $post->stock }}</span>
                    @if($post->markup_percent !== null)<span class="badge new">narzut {{ $post->markup_percent }}%</span>@endif
                </div>
                <div style="margin-bottom:6px"><a href="{{ $post->productUrl('panel', $settings) }}" target="_blank">{{ $post->title }}</a></div>
                <div class="muted" style="font-size:13px;margin-bottom:12px">Dlaczego ten produkt: {{ $post->reason }}</div>
                @if($post->error_message)<div class="flash err">{{ $post->error_message }}</div>@endif

                @if(in_array($post->status, ['pending', 'approved', 'failed'], true))
                    <form method="POST" action="{{ route('social.update', $post) }}">@csrf
                        <label>Treść posta (cena i dostawa wstawione automatycznie — możesz poprawić)</label>
                        <textarea name="caption">{{ $post->caption }}</textarea>
                        <div class="field" style="margin-top:8px"><label>Hasztagi</label>
                            <input type="text" name="hashtags" value="{{ $post->hashtags }}"></div>
                        <div class="row-actions">
                            <button class="btn secondary" type="submit">Zapisz zmiany w treści</button>
                        </div>
                    </form>
                    <div class="row-actions" style="margin-top:12px">
                        @if($post->status !== 'approved')
                            <form method="POST" action="{{ route('social.approve', $post) }}">@csrf<button class="btn" type="submit">Zatwierdź</button></form>
                        @endif
                        <form method="POST" action="{{ route('social.rewrite', $post) }}">@csrf<button class="btn secondary" type="submit">Napisz treść od nowa</button></form>
                        <form method="POST" action="{{ route('social.replace', $post) }}">@csrf<button class="btn secondary" type="submit">Inny produkt</button></form>
                        <form method="POST" action="{{ route('social.skip', $post) }}">@csrf<button class="btn ghost" type="submit">Pomiń</button></form>
                    </div>
                @else
                    <div class="so-preview">{{ $post->caption }}</div>
                @endif

                <details>
                    <summary>Jak będzie wyglądał post (Facebook / Instagram)</summary>
                    <p class="muted" style="margin:8px 0 4px">Facebook (z klikalnym linkiem):</p>
                    <div class="so-preview">{{ $post->facebookText($settings) }}</div>
                    <p class="muted" style="margin:8px 0 4px">Instagram (linki w opisie nie działają):</p>
                    <div class="so-preview">{{ $post->instagramText($settings) }}</div>
                </details>
            </div>
        </div>
    </div>
@empty
    <div class="panel muted">Brak przygotowanych postów na dziś. Kliknij „Przygotuj posty teraz” albo poczekaj do {{ $settings->prepare_time }}.</div>
@endforelse

@if($history->isNotEmpty())
    <h2>Poprzednie dni</h2>
    <div class="panel so-hist">
        <table>
            <thead><tr><th></th><th>Kiedy</th><th>Produkt</th><th>Cena</th><th>Status</th></tr></thead>
            <tbody>
            @foreach($history as $post)
                <tr>
                    <td>@if($post->imageUrl())<img src="{{ $post->imageUrl() }}" alt="">@endif</td>
                    <td class="num-mono">{{ $post->scheduled_for?->setTimezone($tz)->format('d.m H:i') }}</td>
                    <td>{{ $post->title }}</td>
                    <td class="num-mono">{{ number_format($post->price, 2, ',', ' ') }} zł</td>
                    <td><span class="badge {{ $badge[$post->status] ?? 'new' }}">{{ $post->label() }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

<h2 id="ustawienia">Ustawienia agenta</h2>
<div class="panel">
    <form method="POST" action="{{ route('social.settings') }}">@csrf
        <div class="grid cols-2">
            <div>
                <label class="toggle field"><input type="checkbox" name="enabled" value="1" @checked($settings->enabled)> Agent włączony (codziennie przygotowuje posty)</label>
                <label class="toggle field"><input type="checkbox" name="require_approval" value="1" @checked($settings->require_approval)>
                    Posty czekają na moje „Zatwierdź” (wyłącz po ok. 2 tygodniach, gdy styl postów Ci odpowiada)</label>
                <div class="field"><label>Godziny publikacji (czas polski, po przecinku)</label>
                    <input type="text" name="post_times" value="{{ old('post_times', $settings->post_times) }}"></div>
                <div class="field"><label>Godzina przygotowania postów na dany dzień</label>
                    <input type="time" name="prepare_time" value="{{ old('prepare_time', $settings->prepare_time) }}"></div>
            </div>
            <div>
                <div class="grid cols-2">
                    <div class="field"><label>Minimalny stan produktu</label>
                        <input type="number" name="min_stock" min="1" value="{{ old('min_stock', $settings->min_stock) }}"></div>
                    <div class="field"><label>Ten sam produkt nie częściej niż co (dni)</label>
                        <input type="number" name="repeat_days" min="1" value="{{ old('repeat_days', $settings->repeat_days) }}"></div>
                </div>
                <div class="field"><label>Darmowa dostawa od (zł, 0 = nie wspominaj)</label>
                    <input type="number" name="free_shipping_from" min="0" value="{{ old('free_shipping_from', $settings->free_shipping_from) }}"></div>
                <div class="field"><label>Adres sklepu (do linków w postach)</label>
                    <input type="url" name="store_url" value="{{ old('store_url', $settings->store_url) }}"></div>
                <div class="field"><label>Hasztagi dodawane do każdego posta</label>
                    <input type="text" name="hashtags" value="{{ old('hashtags', $settings->hashtags) }}"></div>
            </div>
        </div>
        <p class="muted" style="font-size:13px">Jak agent wybiera produkty: tylko aktywne w sklepie, ze zdjęciem i stanem od podanej liczby sztuk.
            Pierwszeństwo mają produkty z wyższym narzutem, w promocji i pasujące do rosnących tematów z zakładki Trendy. W jednym dniu różne rodzaje produktów.</p>
        <button class="btn" type="submit">Zapisz ustawienia</button>
    </form>
</div>

@if($settings->prepare_requested_at)
<script>
    (function poll() {
        setTimeout(function () {
            fetch(@json(route('social.status')), {headers: {'Accept': 'application/json'}})
                .then(r => r.json())
                .then(d => { if (!d.pending) { location.href = @json(route('social.index')); } else { poll(); } })
                .catch(poll);
        }, 8000);
    })();
</script>
@endif
@endsection
