@extends('layouts.app')
@section('title', 'DropXL — import do Shopify')
@section('content')
<h1>DropXL — import do Shopify</h1>
@include('dropxl._tabs')
<p class="sub">Produkty trafiają do Shopify partiami, po filtrach z zakładki „Ceny i filtry”, po kolei z każdej kategorii.</p>

<div class="panel" style="border-left:4px solid var(--accent)">
    <form method="POST" action="{{ route('dropxl.import.newstatus') }}" style="margin:0">
        @csrf
        <strong>Nowe produkty w Shopify:</strong><br>
        <label><input type="radio" name="new_status" value="active" @checked($newStatus === 'active') onchange="this.form.submit()">
            od razu <strong>aktywne</strong> i opublikowane w tych samych kanałach co Songmics
            ({{ $channels ? implode(', ', $channels) : 'wszystkie kanały' }})</label><br>
        <label><input type="radio" name="new_status" value="draft" @checked($newStatus === 'draft') onchange="this.form.submit()">
            jako <strong>szkice</strong>, bez publikacji (aktywujesz później sam)</label>
    </form>
    <p class="muted" style="margin:8px 0 0">Duplikaty (to samo SKU lub EAN już w sklepie) są pomijane, a produkty bez EAN, bez zdjęć albo z nazwą hurtowni w treści — odrzucane.
        @if($newStatus === 'active' && (! $channels || collect($channels)->contains(fn ($c) => str_contains(mb_strtolower($c), 'google'))))
            Uwaga: wśród kanałów jest Google — produkty trafią też do Google Merchant.
        @endif
    </p>
</div>

@if($lastReport && ! $running)
    @php($ls = $lastReport->summary ?? [])
    <div class="panel" style="border-left:4px solid #2e9e5b">
        <strong>Ostatnio: {{ \App\Models\DropxlReport::KINDS[$lastReport->kind] ?? $lastReport->kind }}</strong>
        ({{ $lastReport->finished_at?->timezone('Europe/Warsaw')->format('d.m H:i') }}{{ $lastReport->state === 'cancelled' ? ', zatrzymany' : '' }}{{ $lastReport->state === 'failed' ? ', przerwany' : '' }}) —
        @if($lastReport->kind === 'offer')
            aktywowane {{ $ls['activated'] ?? 0 }}, zmiany stanów {{ $ls['stock_changed'] ?? 0 }}, cen {{ $ls['price_changed'] ?? 0 }}, błędy {{ $ls['errors'] ?? 0 }}
        @else
            {{ $lastReport->kind === 'activate' ? 'aktywowano' : 'dodano' }} {{ $ls['created'] ?? 0 }}, pominięto {{ $ls['skipped'] ?? 0 }}, błędy {{ $ls['failed'] ?? 0 }}
        @endif
        · <a href="{{ route('dropxl.report', $lastReport->id) }}"><strong>Zobacz raport →</strong></a>
    </div>
@endif

@if($blocker)
    <div class="panel dxl-warn" style="background:rgba(255,80,80,.12);border:1px solid rgba(255,80,80,.5)"><strong>Import zablokowany:</strong> {{ $blocker }}</div>
@endif
@if($gpsrMissing)
    <div class="panel dxl-warn" style="background:rgba(255,170,0,.12);border:1px solid rgba(255,170,0,.45)">Nie wpisano danych producenta do sekcji GPSR
        (zakładka <a href="{{ route('dropxl.products') }}">Pobrane produkty</a>). Import zadziała, ale bez nich stopka GPSR będzie niepełna.</div>
@endif

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Wyślij do Shopify</h2>
        <div id="imp-progress" @unless($running) hidden @endunless>
            <p id="imp-text" style="margin:0 0 6px"><strong>Uruchamianie…</strong></p>
            <div class="dxl-bar"><div id="imp-fill" style="width:0%"></div><span id="imp-pct">0%</span></div>
            <div class="dxl-stats">
                <span>Zrobione <b id="imp-done">0</b> / <b id="imp-limit">0</b></span>
                <span>Zostało <b id="imp-left">0</b></span>
                <span class="ok">✓ dodane <b id="imp-created">0</b></span>
                <span>pominięte <b id="imp-skipped">0</b></span>
                <span class="bad">✗ błędy <b id="imp-failed">0</b></span>
                <span class="muted" id="imp-eta"></span>
            </div>
            <p class="muted" id="imp-current" style="margin:8px 0"></p>
            <table id="imp-recent" class="dxl-recent"></table>
            <p class="muted" style="margin:8px 0 0">Import działa na serwerze — możesz zamknąć tę stronę albo komputer, nie przerwie się. Gdyby proces padł, wznowi się sam w ciągu minuty.</p>
            <form method="POST" action="{{ route('dropxl.import.cancel') }}" style="margin-top:8px"
                  onsubmit="return confirm('Na pewno ZATRZYMAĆ import? Niezaimportowane produkty zostaną zaznaczone, możesz wznowić później.')">
                @csrf
                <button type="submit" class="btn secondary">Zatrzymaj import</button>
            </form>
        </div>
        <div @if($running) hidden @endif>
            <form method="POST" action="{{ route('dropxl.import.mode') }}" style="margin-bottom:10px">
                @csrf
                <label><input type="radio" name="import_mode" value="picked" @checked($mode !== 'all') onchange="this.form.submit()">
                    tylko produkty zaznaczone w „Pobranych produktach” — czeka na import: <strong>{{ number_format($pickedWaiting, 0, ',', ' ') }}</strong></label><br>
                <label><input type="radio" name="import_mode" value="all" @checked($mode === 'all') onchange="this.form.submit()">
                    wszystkie produkty z wybranych kategorii</label>
            </form>
            <form method="POST" action="{{ route('dropxl.import.run') }}" class="row-actions">
                @csrf
                <select name="limit">
                    @if($mode !== 'all')<option value="wszystkie" selected>wszystkie zaznaczone ({{ number_format($pickedWaiting, 0, ',', ' ') }})</option>@endif
                    @foreach([10, 50, 100, 250] as $l)<option value="{{ $l }}">{{ $l }} produktów</option>@endforeach
                </select>
                <button type="submit" class="btn" @disabled($blocker || count($next) === 0)>{{ $newStatus === 'active' ? 'Wyślij do Shopify (aktywne)' : 'Wyślij do Shopify (jako szkice)' }}</button>
            </form>
            @if(in_array($status['state'] ?? '', ['completed', 'cancelled'], true))
                <p class="muted" style="margin-bottom:0">Ostatnio{{ ($status['state'] ?? '') === 'cancelled' ? ' (zatrzymany)' : '' }}:
                    {{ ($status['kind'] ?? 'import') === 'activate' ? 'aktywowano' : 'dodano' }} {{ $status['created'] }}, pominięto {{ $status['skipped'] }}, błędy {{ $status['failed'] }}.</p>
            @elseif(($status['state'] ?? '') === 'failed')
                <p style="margin-bottom:0">Ostatni import przerwany: {{ $status['error'] ?? '' }}</p>
            @endif
            <p class="muted">W Shopify znajdziesz je po tagu <code>{{ \App\Services\DropXl\DropXlImportService::TAG }}</code>.</p>
        </div>
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Stany i ceny</h2>
        <form method="POST" action="{{ route('dropxl.offer.interval') }}" style="margin-bottom:8px">
            @csrf
            Aktualizuj co
            <select name="offer_every_hours" onchange="this.form.submit()">
                @foreach([1, 2, 3, 4, 6, 12] as $h)<option value="{{ $h }}" @selected($offerEvery === $h)>{{ $h }} h{{ $h === 3 ? ' (zalecane)' : '' }}</option>@endforeach
            </select>
        </form>
        <p class="muted" style="margin-top:0">Pobieramy plik stanów i cen DropXL (ok. 18 MB) i wysyłamy do Shopify tylko to, co się zmieniło.
            Stan 0 = produkt zostaje jako wyprzedany. Zniknął z oferty = stan 0 i szkic. Stan powyżej 3 = produkt aktywny i w kanałach sprzedaży (także gdy wróci). Nic nie kasujemy.</p>
        @php($os = $offer['state'] ?? 'idle')
        @php($offerBusy = app(\App\Services\DropXl\DropXlOfferSync::class)->isBusy())
        <div id="offer-live" @unless($offerBusy) hidden @endunless>
            <p style="margin:0 0 6px"><span class="spin" style="border-color:rgba(127,127,127,.3);border-top-color:var(--accent)"></span>
                <strong id="offer-text">{{ $os === 'queued' ? 'Zlecone — rusza na serwerze (do 1 min)…' : 'Trwa…' }}</strong></p>
            <div class="dxl-bar"><div id="offer-fill" style="width:0%"></div><span id="offer-pct"></span></div>
            <p class="muted" style="margin:6px 0 8px">Działa na serwerze — możesz zamknąć stronę.</p>
        </div>
        @if($offerBusy)
        @elseif($os === 'completed')
            <p style="margin:0 0 8px">Ostatnio {{ $offer['finished_at'] ?? '' }}: zmienione stany {{ $offer['stock_changed'] }}, ceny {{ $offer['price_changed'] }}, do szkicu {{ $offer['to_draft'] }}, wróciło {{ $offer['back'] }}, aktywowane {{ $offer['activated'] ?? 0 }}, błędy {{ $offer['errors'] }}.
                @if(! empty($offer['report_id']))<a href="{{ route('dropxl.report', $offer['report_id']) }}">raport →</a>@endif</p>
        @elseif($os === 'failed')
            <p style="margin:0 0 8px">Ostatnia aktualizacja przerwana {{ $offer['finished_at'] ?? '' }}: {{ $offer['error'] ?? '' }}</p>
        @elseif(in_array($os, ['queued', 'running'], true))
            <p style="margin:0 0 8px">Poprzednia aktualizacja nie dokończyła się (przerwana) — kliknij jeszcze raz.</p>
        @else
            <p class="muted" style="margin:0 0 8px">Jeszcze nie uruchomiono.</p>
        @endif
        <form method="POST" action="{{ route('dropxl.offer') }}">
            @csrf
            <button type="submit" class="btn secondary" @disabled($blocker || ! $offerConfigured || $offerBusy)>Aktualizuj stany i ceny teraz</button>
            @unless($offerConfigured)<span class="muted">— brak linku do pliku stanów (zakładka 1)</span>@endunless
        </form>
    </div>
</div>

<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Podsumowanie</h2>
        <table>
            <tr><td class="muted">Utworzone w Shopify</td><td class="num-mono">{{ $counts['created'] ?? 0 }}</td></tr>
            <tr><td class="muted">Pominięte (duplikat / brak danych)</td><td class="num-mono">{{ $counts['skipped'] ?? 0 }}</td></tr>
            <tr><td class="muted">Błędy</td><td class="num-mono">{{ $counts['failed'] ?? 0 }}</td></tr>
        </table>
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Dlaczego nie wszystkie weszły</h2>
        @if($skipReasons)
            <table>
                @foreach($skipReasons as $reason => $n)
                    <tr><td>{{ $reason }}</td><td class="num-mono">{{ $n }}</td></tr>
                @endforeach
            </table>
            <p class="muted" style="margin-bottom:0">Zaimportowane i trwale pominięte same znikają z zaznaczonych. Szczegóły każdego produktu — w historii na dole.</p>
        @else
            <p class="muted" style="margin:0">Na razie nic nie pominięto.</p>
        @endif
    </div>
</div>

<form method="POST" action="{{ route('dropxl.import.collections') }}" class="panel">
    @csrf
    <div class="row-actions" style="justify-content:space-between">
        <h2 style="margin:0">Gdzie trafią produkty</h2>
        <button type="submit" class="btn secondary">Zapisz</button>
    </div>
    <p class="muted">Kategoria Shopify przypisuje się sama (z kategorii Google podanej przez DropXL) — dzięki niej produkty trafiają do Twoich
        kolekcji automatycznych (np. „Stoliki kawowe”, „Szafy i garderoby”). Dodatkowo możesz wskazać kolekcję ręczną (jeśli nie istnieje, zostanie utworzona — ukryta, dopóki jej nie opublikujesz)
        i tagi. Ustawienie kategorii nadrzędnej obejmuje podkategorie; bardziej szczegółowe wygrywa.</p>
    <table>
        <tr><th>Kategoria DropXL</th><th>Produktów</th><th>Kategoria Shopify</th><th>Kolekcja ręczna</th><th>Tagi (po przecinku)</th></tr>
        @forelse($categoryRows as $r)
            <tr>
                <td style="padding-left:{{ ($r['category']->level - 1) * 18 }}px">{{ $r['category']->name }}</td>
                <td class="num-mono">{{ $r['count'] }}</td>
                <td class="muted" style="font-size:.88em">{{ implode(' · ', $r['shopify']) }}@if($r['more']) · +{{ $r['more'] }} innych @endif</td>
                <td><input type="text" name="collection[{{ $r['category']->id }}]" value="{{ $r['category']->collection_title }}" placeholder="—" style="width:100%"></td>
                <td><input type="text" name="tags[{{ $r['category']->id }}]" value="{{ $r['category']->extra_tags }}" placeholder="—" style="width:100%"></td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Brak pobranych produktów w wybranych kategoriach.</td></tr>
        @endforelse
    </table>
</form>

@if(($counts['created'] ?? 0) > 0)
<div class="panel">
    <form method="POST" action="{{ route('dropxl.import.repair') }}" class="row-actions" style="justify-content:space-between;align-items:center">
        @csrf
        <span>Uzupełnij już utworzone szkice ({{ $counts['created'] }}) o kategorię Shopify, wagę, typ i kolekcję według powyższych ustawień.</span>
        <button type="submit" class="btn secondary" @disabled($blocker)>Uzupełnij szkice</button>
    </form>
    <form method="POST" action="{{ route('dropxl.import.activate') }}" class="row-actions" style="justify-content:space-between;align-items:center;margin-top:10px">
        @csrf
        <span>Aktywuj wszystkie dotąd utworzone produkty DropXL i opublikuj je w kanałach jak Songmics (pomija te, które zniknęły z oferty).</span>
        <button type="submit" class="btn secondary" @disabled($blocker || $running)>Aktywuj utworzone</button>
    </form>
</div>
@endif

<div class="panel">
    <h2 style="margin-top:0">Następne w kolejce ({{ count($next) }})</h2>
    @if(count($next) === 0)
        <p class="muted">Brak produktów do importu — zaznacz kategorie i zsynchronizuj katalog, albo poluzuj filtry.</p>
    @else
        <table>
            <tr><th></th><th>Produkt</th><th>Kategoria</th><th>Stan</th><th>Cena</th><th>Zarobek netto</th></tr>
            @foreach($next as $n)
                <tr>
                    <td>@if($n['image'])<img src="{{ $n['image'] }}" alt="" style="width:44px;height:44px;object-fit:contain;background:#fff;border-radius:4px">@endif</td>
                    <td>{{ $n['title'] }}<div class="muted" style="font-size:.85em">SKU {{ $n['sku'] }}</div></td>
                    <td class="muted" style="font-size:.9em">{{ $n['category_path'] }}</td>
                    <td class="num-mono">{{ $n['stock'] }}</td>
                    <td class="num-mono">{{ number_format($n['price'], 2, ',', ' ') }} zł</td>
                    <td class="num-mono">{{ number_format($n['profit_net'], 2, ',', ' ') }} zł</td>
                </tr>
            @endforeach
        </table>
    @endif
</div>

@if($imports->total() > 0)
<div class="panel">
    <h2 style="margin-top:0">Historia importu</h2>
    <table>
        <tr><th>Partia</th><th>Produkt</th><th>Wynik</th><th>Cena</th><th></th></tr>
        @foreach($imports as $i)
            <tr>
                <td class="num-mono">#{{ $i->batch }}</td>
                <td>{{ $i->title }}<div class="muted" style="font-size:.85em">SKU {{ $i->sku }} · EAN {{ $i->ean ?? '—' }}</div></td>
                <td>{{ ['created' => '✓ w Shopify', 'skipped' => 'pominięty', 'failed' => '✗ błąd'][$i->status] ?? $i->status }}
                    @if($i->message)<div class="muted" style="font-size:.85em">{{ $i->message }}</div>@endif</td>
                <td class="num-mono">{{ $i->price ? number_format($i->price, 2, ',', ' ').' zł' : '—' }}</td>
                <td>@if($i->adminUrl())<a href="{{ $i->adminUrl() }}" target="_blank" rel="noopener">otwórz w Shopify ↗</a>@endif</td>
            </tr>
        @endforeach
    </table>
    <div class="pagination">{{ $imports->links() }}</div>
</div>
@endif

@if($running)
<script>
(function () {
    const token = document.querySelector('meta[name=csrf-token]').content;
    let stepping = false;
    const $ = (id) => document.getElementById(id);
    const esc = (t) => String(t ?? '').replace(/[&<>"]/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
    const label = {created: '✓ dodany', warn: '⚠ dodany', skipped: 'pominięty', failed: '✗ błąd'};
    async function tick() {
        let d;
        try { d = await (await fetch(@json(route('dropxl.import.status')), {headers: {'Accept': 'application/json'}})).json(); }
        catch (e) { return setTimeout(tick, 4000); }
        if (!d.running) { location.reload(); return; }
        // zapas: gdy proces w tle nie daje znaku życia, strona sama popycha import małymi krokami
        if (d.left > 0 && !d.alive && !stepping && (Date.now() / 1000 - (d.updated || 0)) > 60) {
            stepping = true;
            fetch(@json(route('dropxl.import.step')), {method: 'POST', headers: {'X-CSRF-TOKEN': token, 'Accept': 'application/json'}})
                .finally(() => { stepping = false; });
        }
        const limit = d.limit || 0, done = d.done || 0;
        const pct = limit ? Math.round(100 * done / limit) : 0;
        $('imp-fill').style.width = pct + '%';
        $('imp-pct').textContent = pct + '%';
        const verb = d.kind === 'activate' ? 'Aktywuję' : 'Importuję';
        $('imp-text').innerHTML = '<strong>' + (d.state === 'queued' ? 'Uruchamianie…' : verb + ' produkty: ' + done + ' z ' + limit) + '</strong>';
        $('imp-done').textContent = done; $('imp-limit').textContent = limit; $('imp-left').textContent = Math.max(0, limit - done);
        $('imp-created').textContent = d.created || 0; $('imp-skipped').textContent = d.skipped || 0; $('imp-failed').textContent = d.failed || 0;
        if (d.started && done > 0 && limit > done) {
            const per = (Date.now() / 1000 - d.started) / done, left = Math.round(per * (limit - done));
            $('imp-eta').textContent = 'ok. ' + (left >= 60 ? Math.ceil(left / 60) + ' min' : left + ' s') + ' do końca';
        } else { $('imp-eta').textContent = ''; }
        $('imp-current').textContent = d.current ? 'Teraz: ' + d.current : '';
        $('imp-recent').innerHTML = (d.recent || []).map((r) => '<tr class="' + r.result + '"><td>' + (label[r.result] || r.result) + '</td><td>' + esc(r.title)
            + '<div class="muted" style="font-size:.85em">SKU ' + esc(r.sku) + (r.message ? ' · ' + esc(r.message) : '') + '</div></td></tr>').join('');
        setTimeout(tick, 2000);
    }
    tick();
})();
</script>
@endif
@if($offerBusy)
<script>
(function () {
    async function t() {
        let d;
        try { d = await (await fetch(@json(route('dropxl.offer.status')), {headers: {'Accept': 'application/json'}})).json(); }
        catch (e) { return setTimeout(t, 4000); }
        if (!d.busy) { location.reload(); return; }
        const pct = d.total ? Math.round(100 * (d.done || 0) / d.total) : 0;
        document.getElementById('offer-fill').style.width = pct + '%';
        document.getElementById('offer-pct').textContent = d.total ? pct + '%' : '';
        document.getElementById('offer-text').textContent = d.state === 'queued' ? 'Zlecone — rusza na serwerze (do 1 min)…'
            : (d.stage === 'pobieranie' ? 'Pobieram plik stanów i cen…' : 'Aktualizuję: ' + (d.done || 0) + ' z ' + (d.total || '?') + ' produktów');
        setTimeout(t, 3000);
    }
    t();
})();
</script>
@endif
<style>
    .dxl-bar { position:relative; background:var(--panel2); border-radius:6px; height:22px; overflow:hidden; }
    .dxl-bar > div { height:22px; background:var(--accent); transition: width .6s; }
    .dxl-bar > span { position:absolute; inset:0; text-align:center; line-height:22px; font-size:12px; font-weight:600; }
    .dxl-warn { border-radius:8px; padding:10px 12px; }
    .dxl-stats { display:flex; flex-wrap:wrap; gap:6px 16px; margin-top:8px; font-size:.92em; }
    .dxl-stats .ok b { color:#2e9e5b; } .dxl-stats .bad b { color:#d9534f; }
    .dxl-recent { font-size:.88em; } .dxl-recent td { padding:4px 6px; vertical-align:top; }
    .dxl-recent tr.failed td:first-child { color:#d9534f; white-space:nowrap; } .dxl-recent tr.created td:first-child { color:#2e9e5b; white-space:nowrap; }
    .dxl-recent tr.warn td:first-child { color:#d08b00; white-space:nowrap; } .dxl-recent tr.skipped td:first-child { white-space:nowrap; }
</style>
@endsection
