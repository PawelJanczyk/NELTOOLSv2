@extends('layouts.app')
@section('title', 'DropXL — import do Shopify')
@section('content')
<h1>DropXL — import do Shopify</h1>
@include('dropxl._tabs')
<p class="sub">Próbny import: 10 produktów z wybranych kategorii (po filtrach z zakładki „Ceny i filtry”), po kolei z każdej kategorii.</p>

<div class="panel" style="border-left:4px solid var(--accent)">
    <strong>Bezpiecznie dla Google Merchant:</strong> produkty trafiają do Shopify jako <strong>szkice</strong>
    i <strong>nie są publikowane w żadnym kanale</strong> (sklep, Google &amp; YouTube, Facebook). Google ich nie widzi,
    dopóki sam ich nie aktywujesz i nie dodasz do kanału Google. Duplikaty (to samo SKU lub EAN już w sklepie) są pomijane,
    a produkty bez EAN, bez zdjęć albo z nazwą hurtowni w treści — odrzucane.
</div>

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
            <p id="imp-text" style="margin:0 0 6px"><strong>Trwa import…</strong></p>
            <div class="dxl-bar"><div id="imp-fill" style="width:0%"></div><span id="imp-pct">0%</span></div>
            <p class="muted" id="imp-current" style="margin-top:8px"></p>
        </div>
        <div @if($running) hidden @endif>
            <form method="POST" action="{{ route('dropxl.import.run') }}">
                @csrf
                <input type="hidden" name="limit" value="10">
                <button type="submit" class="btn" @disabled($blocker || count($next) === 0)>Wyślij 10 produktów testowo (jako szkice)</button>
            </form>
            @if(($status['state'] ?? '') === 'completed')
                <p class="muted" style="margin-bottom:0">Ostatnio: utworzono {{ $status['created'] }}, pominięto {{ $status['skipped'] }}, błędy {{ $status['failed'] }}.</p>
            @elseif(($status['state'] ?? '') === 'failed')
                <p style="margin-bottom:0">Ostatni import przerwany: {{ $status['error'] ?? '' }}</p>
            @endif
            <p class="muted">W Shopify znajdziesz je w Produkty → filtr „Wersja robocza” albo po tagu <code>{{ \App\Services\DropXl\DropXlImportService::TAG }}</code>.</p>
        </div>
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Podsumowanie</h2>
        <table>
            <tr><td class="muted">Utworzone w Shopify (szkice)</td><td class="num-mono">{{ $counts['created'] ?? 0 }}</td></tr>
            <tr><td class="muted">Pominięte (duplikat / brak danych)</td><td class="num-mono">{{ $counts['skipped'] ?? 0 }}</td></tr>
            <tr><td class="muted">Błędy</td><td class="num-mono">{{ $counts['failed'] ?? 0 }}</td></tr>
        </table>
    </div>
</div>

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
                <td>{{ ['created' => '✓ szkic w Shopify', 'skipped' => 'pominięty', 'failed' => '✗ błąd'][$i->status] ?? $i->status }}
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
    async function tick() {
        let d;
        try { d = await (await fetch(@json(route('dropxl.import.status')), {headers: {'Accept': 'application/json'}})).json(); }
        catch (e) { return setTimeout(tick, 4000); }
        if (!d.running) { location.reload(); return; }
        const pct = d.limit ? Math.round(100 * d.done / d.limit) : 0;
        document.getElementById('imp-fill').style.width = pct + '%';
        document.getElementById('imp-pct').textContent = pct + '%';
        document.getElementById('imp-text').innerHTML = '<strong>' + (d.state === 'queued' ? 'Uruchamianie…' : 'Wysłano ' + d.done + ' z ' + d.limit) + '</strong>';
        document.getElementById('imp-current').textContent = d.current ? 'Teraz: ' + d.current : '';
        setTimeout(tick, 2500);
    }
    tick();
})();
</script>
@endif
<style>
    .dxl-bar { position:relative; background:var(--panel2); border-radius:6px; height:22px; overflow:hidden; }
    .dxl-bar > div { height:22px; background:var(--accent); transition: width .6s; }
    .dxl-bar > span { position:absolute; inset:0; text-align:center; line-height:22px; font-size:12px; font-weight:600; }
    .dxl-warn { border-radius:8px; padding:10px 12px; }
</style>
@endsection
