@extends('layouts.app')
@section('title', 'DropXL')
@section('content')
<h1>DropXL — wybór kategorii</h1>
@include('dropxl._tabs')
<p class="sub">Zaznacz kategorie, które chcesz <strong>przeglądać</strong>, i kliknij „Synchronizuj”. Konkretne produkty do importu wybierasz potem w zakładce „Pobrane produkty” (miniatury, filtry, checkboxy). Ten ekran niczego nie zmienia w Shopify.</p>

@php($active = $lastRun && in_array($lastRun->status, ['queued', 'running'], true))

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Synchronizacja katalogu</h2>

        @unless($schedulerOk)
            <div class="dxl-warn">
                <strong>Harmonogram serwera nie działa</strong>
                ({{ $schedulerLastSeen ? 'ostatnio '.$schedulerLastSeen->format('d.m H:i') : 'nie uruchomił się ani razu' }}).
                Przycisk poniżej i tak uruchamia synchronizację od razu, ale do codziennego odświeżania
                trzeba w panelu cyber_Folks (Zadania cron) dodać zadanie co minutę:
                <code style="display:block;margin-top:6px;user-select:all">* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</code>
            </div>
        @endunless

        <div id="dxl-progress" @unless($active) hidden @endunless>
            <p id="dxl-stage" style="margin:0 0 6px"><strong>{{ ($progress['status'] ?? null) === 'queued' ? 'Czeka na uruchomienie…' : ($progress['stage_label'] ?? 'W toku') }}</strong></p>
            <div class="dxl-bar"><div id="dxl-bar-fill" style="width:{{ $progress['percent'] ?? 0 }}%"></div><span id="dxl-pct">{{ $progress['percent'] ?? 0 }}%</span></div>
            <table style="margin-top:10px">
                <tr><td class="muted">Pobrano plik</td><td class="num-mono" id="dxl-mb">—</td></tr>
                <tr><td class="muted">Przeczytano produktów</td><td class="num-mono" id="dxl-rows">—</td></tr>
                <tr><td class="muted">Zapisano z wybranych kategorii</td><td class="num-mono" id="dxl-stored">—</td></tr>
                <tr><td class="muted">Czas</td><td class="num-mono" id="dxl-time">—</td></tr>
            </table>
            <p id="dxl-stuck" class="dxl-warn" hidden></p>
            <div class="row-actions" style="margin-top:10px">
                <form method="POST" action="{{ route('dropxl.sync') }}" id="dxl-retry" hidden>@csrf<button type="submit" class="btn">Uruchom teraz</button></form>
                <form method="POST" action="{{ route('dropxl.cancel') }}">@csrf<button type="submit" class="btn secondary">Anuluj</button></form>
            </div>
        </div>

        <div id="dxl-idle" @if($active) hidden @endif>
            <form method="POST" action="{{ route('dropxl.sync') }}">
                @csrf
                <button type="submit" class="btn" @disabled(! $configured)>⟳ Synchronizuj DropXL teraz</button>
            </form>
            <p class="muted" style="margin-bottom:0">Pobiera aktualny plik z DropXL (ok. 90 MB, 430 tys. produktów), odświeża kategorie i zapisuje produkty z wybranych kategorii — trwa kilkanaście minut. Automatycznie także codziennie o {{ config('neltools.dropxl.catalog_time') }}. Nic nie zmienia w Shopify.</p>
            @if($lastRun)
                <table style="margin-top:12px">
                    <tr><td class="muted">Ostatnia synchronizacja</td><td>{{ $lastRun->started_at?->format('d.m.Y H:i') ?? $lastRun->created_at->format('d.m.Y H:i') }} — {{ ['completed' => 'zakończona', 'cancelled' => 'anulowana'][$lastRun->status] ?? 'błąd' }}</td></tr>
                    <tr><td class="muted">Produktów w pliku</td><td class="num-mono">{{ number_format($lastRun->rows_total, 0, ',', ' ') }}</td></tr>
                    <tr><td class="muted">Zapisano z wybranych kategorii</td><td class="num-mono">{{ number_format($lastRun->products_stored, 0, ',', ' ') }} @if($lastRun->status === 'completed' && $lastRun->products_stored)· <a href="{{ route('dropxl.products') }}">zobacz →</a>@endif</td></tr>
                    @if(in_array($lastRun->status, ['failed', 'cancelled'], true) && $lastRun->error_message)
                        <tr><td class="muted">Powód</td><td>{{ $lastRun->error_message }}</td></tr>
                    @endif
                </table>
            @endif
        </div>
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
                            @if(($children[$l3->path] ?? collect())->isNotEmpty())
                                <details class="dxl l3d" {{ ($children[$l3->path] ?? collect())->contains('selected', true) ? 'open' : '' }}>
                                    <summary>@include('dropxl._row', ['c' => $l3])</summary>
                                    @foreach($children[$l3->path] as $l4)
                                        <div class="dxl l4">@include('dropxl._row', ['c' => $l4])</div>
                                    @endforeach
                                </details>
                            @else
                                <div class="dxl l3">@include('dropxl._row', ['c' => $l3])</div>
                            @endif
                        @endforeach
                    </details>
                @endforeach
            </details>
        @endforeach
        <div style="margin-top:14px"><button type="submit" class="btn">Zapisz wybór</button></div>
    </div>
</form>
@endif

<script>
(function () {
    const box = document.getElementById('dxl-progress');
    if (box.hidden) return;
    const fmt = n => Number(n).toLocaleString('pl-PL');
    const mmss = s => Math.floor(s / 60) + ' min ' + String(s % 60).padStart(2, '0') + ' s';
    async function tick() {
        let d;
        try { d = await (await fetch(@json(route('dropxl.status')), {headers: {'Accept': 'application/json'}})).json(); }
        catch (e) { return setTimeout(tick, 5000); }
        if (!['queued', 'running'].includes(d.status)) { location.reload(); return; }
        const stage = d.status === 'queued' ? 'Czeka na uruchomienie…' : (d.stage_label || 'W toku');
        document.getElementById('dxl-stage').innerHTML = '<strong>' + stage + '</strong>';
        document.getElementById('dxl-bar-fill').style.width = d.percent + '%';
        document.getElementById('dxl-pct').textContent = d.percent + '%';
        document.getElementById('dxl-mb').textContent = d.bytes_total_mb ? fmt(d.bytes_done_mb) + ' / ' + fmt(d.bytes_total_mb) + ' MB' : (d.bytes_done_mb ? fmt(d.bytes_done_mb) + ' MB' : '—');
        document.getElementById('dxl-rows').textContent = fmt(d.rows) + ' z ok. ' + fmt(d.rows_expected);
        document.getElementById('dxl-stored').textContent = fmt(d.stored);
        document.getElementById('dxl-time').textContent = d.status === 'queued' ? 'czeka ' + mmss(d.queued_seconds) : mmss(d.elapsed_seconds) + ' (od ' + d.started_at + ')';
        const stuck = document.getElementById('dxl-stuck');
        const retry = document.getElementById('dxl-retry');
        if (d.status === 'queued' && d.queued_seconds > 90) {
            stuck.hidden = false; retry.hidden = false;
            stuck.textContent = 'Zlecenie czeka już ' + mmss(d.queued_seconds) + ' — harmonogram serwera go nie podjął. Kliknij „Uruchom teraz”.';
        } else if (d.status === 'running' && d.updated_seconds_ago > 300) {
            stuck.hidden = false; retry.hidden = true;
            stuck.textContent = 'Brak postępu od ' + mmss(d.updated_seconds_ago) + '. Jeśli nic się nie zmieni, po 20 minutach przebieg zostanie oznaczony jako przerwany.';
        } else { stuck.hidden = true; retry.hidden = true; }
        setTimeout(tick, 3000);
    }
    tick();
})();
</script>

<style>
    .dxl-bar { position:relative; background:var(--panel2); border-radius:6px; height:22px; overflow:hidden; }
    .dxl-bar > div { height:22px; background:var(--accent); transition: width .6s; }
    .dxl-bar > span { position:absolute; inset:0; text-align:center; line-height:22px; font-size:12px; font-weight:600; }
    .dxl-warn { background: rgba(255,170,0,.12); border:1px solid rgba(255,170,0,.45); border-radius:8px; padding:10px 12px; margin: 0 0 12px; }
    .dxl-warn code { font-size: 12px; word-break: break-all; }
    details.dxl { border-bottom: 1px solid var(--border); padding: 4px 0; }
    details.dxl.l2 { margin-left: 22px; border-bottom: none; }
    div.dxl.l3 { margin-left: 52px; padding: 3px 0; }
    details.dxl.l3d { margin-left: 44px; border-bottom: none; }
    div.dxl.l4 { margin-left: 74px; padding: 3px 0; }
    details.dxl summary { cursor: pointer; padding: 3px 0; }
    .dxl-row { display: inline-flex; gap: 10px; align-items: center; }
    .dxl-row .cnt { color: var(--muted); font-size: .9em; }
</style>
@endsection
