@extends('layouts.app')
@section('title', 'DropXL — ceny')
@section('content')
<h1>DropXL — ceny i filtry</h1>
@include('dropxl._tabs')
<p class="sub">Ustal, za ile sprzedajemy i które produkty bierzemy. Po zapisaniu nowe ceny trafiają do Shopify — do wszystkich
    zaimportowanych produktów — przy najbliższej aktualizacji stanów i cen (co kilka godzin) albo od razu przyciskiem obok.
    <a href="{{ route('dropxl.index') }}">← wybór kategorii</a></p>
<form method="POST" action="{{ route('dropxl.offer') }}" style="margin:-6px 0 12px">
    @csrf
    <button type="submit" class="btn secondary">Przelicz ceny w Shopify teraz</button>
    <span class="muted">Kolejność: cena ustawiona dla produktu → narzut kategorii → ustawienie ogólne.</span>
</form>

<form method="POST" action="{{ route('dropxl.prices.save') }}" id="dxl-form">
@csrf
<div class="grid cols-2">
    <div class="panel">
        <h2 style="margin-top:0">Cena sprzedaży</h2>
        <div class="field">
            <label>Sposób liczenia</label>
            <select name="price_mode" id="f_mode">
                <option value="markup_b2b" @selected($settings->price_mode === 'markup_b2b')>Narzut na cenę zakupu (B2B netto + VAT)</option>
                <option value="vs_webshop" @selected($settings->price_mode === 'vs_webshop')>Korekta ceny sklepowej DropXL</option>
            </select>
        </div>
        <div class="field mode-markup">
            <label>Narzut domyślny: <strong><span id="v_markup">{{ rtrim(rtrim(number_format($settings->markup_percent, 2, '.', ''), '0'), '.') }}</span>%</strong></label>
            <input type="range" min="0" max="150" step="1" id="r_markup" value="{{ $settings->markup_percent }}">
            <input type="number" step="0.01" name="markup_percent" id="f_markup" value="{{ $settings->markup_percent }}">
        </div>
        <div class="field mode-webshop">
            <label>Korekta względem ceny sklepowej DropXL: <strong><span id="v_corr">{{ $settings->webshop_correction_percent }}</span>%</strong></label>
            <input type="range" min="-50" max="50" step="1" id="r_corr" value="{{ $settings->webshop_correction_percent }}">
            <input type="number" step="0.01" name="webshop_correction_percent" id="f_corr" value="{{ $settings->webshop_correction_percent }}">
        </div>
        <div class="grid cols-2">
            <div class="field"><label>VAT %</label><input type="number" step="0.01" name="vat_percent" id="f_vat" value="{{ $settings->vat_percent }}"></div>
            <div class="field"><label>Zaokrąglenie</label>
                <select name="rounding_mode" id="f_rounding">
                    @foreach($roundingModes as $m)
                        <option value="{{ $m }}" @selected($settings->rounding_mode === $m)>{{ ['none' => 'bez zaokrąglenia', 'ending_099' => 'w górę do x,99', 'ending_499' => 'w górę do 4,99 / 9,99', 'ending_999' => 'w górę do 9,99', 'full_pln' => 'w górę do pełnych zł'][$m] ?? $m }}</option>
                    @endforeach
                </select></div>
        </div>
        <p class="muted" style="margin:0">Narzut liczymy od kosztu, a marżę od ceny sprzedaży. Narzut 40% to marża ok. 29%.</p>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Filtry</h2>
        <div class="grid cols-2">
            <div class="field"><label>Minimalny stan u DropXL</label><input type="number" name="min_stock" value="{{ $settings->min_stock }}"></div>
            <div class="field"><label>Minimalny zarobek netto (zł)</label><input type="number" step="0.01" name="min_profit_pln" value="{{ $settings->min_profit_pln }}"></div>
            <div class="field"><label>Cena sprzedaży od (zł)</label><input type="number" step="0.01" name="min_price" value="{{ $settings->min_price }}"></div>
            <div class="field"><label>Cena sprzedaży do (zł)</label><input type="number" step="0.01" name="max_price" value="{{ $settings->max_price }}"></div>
            <div class="field"><label>Maks. liczba paczek</label><input type="number" name="max_packages" value="{{ $settings->max_packages }}"></div>
            <div class="field"><label>Limit produktów na kategorię</label><input type="number" name="max_per_category" value="{{ $settings->max_per_category }}"></div>
        </div>
        <label><input type="checkbox" name="exclude_pallet" value="1" @checked($settings->exclude_pallet)> Pomijaj produkty wysyłane na palecie</label>
    </div>
</div>

@if($categories->isNotEmpty())
<div class="panel mode-markup">
    <h2 style="margin-top:0">Narzut dla wybranych kategorii</h2>
    <p class="muted">Puste pole = narzut domyślny. Ustawienie dla podkategorii ma pierwszeństwo przed nadrzędną.</p>
    <table>
        @foreach($categories as $c)
            <tr>
                <td>{{ $c->path }}</td>
                <td class="num-mono muted">{{ number_format($c->product_count, 0, ',', ' ') }} prod.</td>
                <td style="width:140px"><input type="number" step="0.01" name="category_markup[{{ $c->id }}]" value="{{ $c->markup_percent }}" placeholder="domyślny" class="cat-markup" data-path="{{ $c->path }}"> </td>
            </tr>
        @endforeach
    </table>
</div>
@endif

<div class="row-actions"><button type="submit" class="btn">Zapisz zasady i przelicz</button></div>
</form>

<div class="grid cols-2" style="margin-top:16px">
    <div class="panel">
        <h2 style="margin-top:0">Wynik (wg zapisanych zasad)</h2>
        <table>
            <tr><td class="muted">Produktów w wybranych kategoriach</td><td class="num-mono">{{ number_format($total, 0, ',', ' ') }}</td></tr>
            <tr><td class="muted"><strong>Przechodzi filtry</strong></td><td class="num-mono"><strong>{{ number_format($count, 0, ',', ' ') }}</strong></td></tr>
            <tr><td class="muted">Średni zarobek netto na sztuce</td><td class="num-mono">{{ number_format($avgProfit, 2, ',', ' ') }} zł</td></tr>
            <tr><td class="muted">Średnia marża</td><td class="num-mono">{{ number_format($avgMargin, 1, ',', ' ') }}%</td></tr>
        </table>
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Odpadło na filtrach</h2>
        <table>
            @foreach(['stock' => 'za mały stan', 'pallet' => 'wysyłka na palecie', 'packages' => 'za dużo paczek', 'no_price' => 'brak ceny B2B', 'price_range' => 'cena poza przedziałem', 'min_profit' => 'za mały zarobek', 'category_limit' => 'limit na kategorię'] as $k => $label)
                <tr><td class="muted">{{ $label }}</td><td class="num-mono">{{ number_format($excluded[$k] ?? 0, 0, ',', ' ') }}</td></tr>
            @endforeach
        </table>
    </div>
</div>

<div class="panel">
    <div class="row-actions" style="justify-content:space-between">
        <h2 style="margin:0">Podgląd produktów</h2>
        <span class="muted">Sortuj:
            @foreach(['margin' => 'najniższa marża', 'profit' => 'najniższy zarobek', 'price' => 'najdroższe', 'stock' => 'największy stan'] as $k => $label)
                <a href="{{ route('dropxl.prices', ['sort' => $k]) }}" @if($sort === $k) style="font-weight:600" @endif>{{ $label }}</a>@if(! $loop->last) · @endif
            @endforeach
        </span>
    </div>
    <p class="muted">Po przesunięciu suwaka ceny w tabeli przeliczają się na żywo. Liczby powyżej zmienią się po zapisaniu.
        Nasza cena na <span style="color:var(--green)">zielono</span> = taniej niż w sklepie DropXL (vidaxl.pl), na <span style="color:var(--red, #e5484d)">czerwono</span> = tak samo lub drożej.</p>
    @if($rows->isEmpty())
        <p class="muted">Brak produktów. Zaznacz kategorie i pobierz katalog (<code>php artisan dropxl:catalog</code>).</p>
    @else
    <table id="dxl-table">
        <thead><tr><th></th><th>Produkt</th><th>Stan</th><th>B2B netto</th><th>Koszt brutto</th><th>Cena DropXL</th><th>Nasza cena</th><th>Zarobek netto</th><th>Marża</th></tr></thead>
        <tbody>
        @foreach($rows as $r)
            <tr data-b2b="{{ $r['b2b_price'] }}" data-webshop="{{ $r['webshop_price'] }}" data-path="{{ $r['category_path'] }}">
                <td>@if($r['image'])<img src="{{ $r['image'] }}" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:6px">@endif</td>
                <td><div>{{ \Illuminate\Support\Str::limit($r['title'], 70) }}</div><div class="muted" style="font-size:.85em">{{ $r['sku'] }} · {{ $r['category_path'] }}</div></td>
                <td class="num-mono">{{ $r['stock'] }}</td>
                <td class="num-mono">{{ number_format($r['b2b_price'], 2, ',', ' ') }}</td>
                <td class="num-mono">{{ number_format($r['cost_gross'], 2, ',', ' ') }}</td>
                <td class="num-mono muted">{{ $r['webshop_price'] !== null ? number_format($r['webshop_price'], 2, ',', ' ') : '—' }}</td>
                <td class="num-mono c-price" style="color:{{ $r['webshop_price'] !== null && $r['price'] < $r['webshop_price'] ? 'var(--green)' : 'var(--red, #e5484d)' }}"><strong>{{ number_format($r['price'], 2, ',', ' ') }}</strong></td>
                <td class="num-mono c-profit">{{ number_format($r['profit_net'], 2, ',', ' ') }}</td>
                <td class="num-mono c-margin">{{ number_format($r['margin_percent'], 1, ',', ' ') }}%</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="pagination" style="margin-top:16px">{{ $rows->links() }}</div>
    @endif
</div>

<script>
(function () {
    const $ = id => document.getElementById(id);
    const fmt = (v, d = 2) => v.toLocaleString('pl-PL', {minimumFractionDigits: d, maximumFractionDigits: d});

    // Ta sama logika co PriceCalculator::applyRounding (PHP).
    function round2(v) { return Math.round(v * 100) / 100; }
    function roundUpToEnding(price, endings) {
        price = round2(price);
        if (endings.length === 1 && endings[0] === 0.99) {
            let c = Math.floor(price) + 0.99;
            if (c + 1e-9 < price) c += 1;
            return round2(c);
        }
        const base = Math.floor(price / 10) * 10;
        let best = null;
        for (let i = 0; i < 3 && best === null; i++) {
            for (const e of endings) {
                const c = base + i * 10 + e;
                if (c + 1e-9 >= price && (best === null || c < best)) best = c;
            }
        }
        return round2(best);
    }
    function applyRounding(p, mode) {
        switch (mode) {
            case 'full_pln': return Math.ceil(round2(p));
            case 'ending_099': return roundUpToEnding(p, [0.99]);
            case 'ending_499': return roundUpToEnding(p, [4.99, 9.99]);
            case 'ending_999': return roundUpToEnding(p, [9.99]);
            default: return round2(p);
        }
    }
    function categoryMarkup(path) {
        let best = null, len = -1;
        document.querySelectorAll('.cat-markup').forEach(inp => {
            const p = inp.dataset.path;
            if (inp.value !== '' && (path === p || path.startsWith(p + ' > ')) && p.length > len) { best = parseFloat(inp.value); len = p.length; }
        });
        return best;
    }
    function recalc() {
        const mode = $('f_mode').value, vat = 1 + parseFloat($('f_vat').value || 0) / 100;
        const markup = parseFloat($('f_markup').value || 0), corr = parseFloat($('f_corr').value || 0), rounding = $('f_rounding').value;
        document.querySelectorAll('.mode-markup').forEach(el => el.style.display = mode === 'markup_b2b' ? '' : 'none');
        document.querySelectorAll('.mode-webshop').forEach(el => el.style.display = mode === 'vs_webshop' ? '' : 'none');
        $('v_markup').textContent = markup; $('v_corr').textContent = corr;
        document.querySelectorAll('#dxl-table tbody tr').forEach(tr => {
            const b2b = parseFloat(tr.dataset.b2b), web = tr.dataset.webshop === '' ? null : parseFloat(tr.dataset.webshop);
            let raw;
            if (mode === 'vs_webshop' && web) raw = web * (1 + corr / 100);
            else { const m = categoryMarkup(tr.dataset.path); raw = b2b * vat * (1 + (m ?? markup) / 100); }
            const price = applyRounding(Math.max(0, raw), rounding);
            const net = price / vat, profit = net - b2b;
            const cell = tr.querySelector('.c-price');
            cell.innerHTML = '<strong>' + fmt(price) + '</strong>';
            cell.style.color = (web !== null && price < web) ? 'var(--green)' : 'var(--red, #e5484d)';
            tr.querySelector('.c-profit').textContent = fmt(profit);
            tr.querySelector('.c-margin').textContent = fmt(net > 0 ? profit / net * 100 : 0, 1) + '%';
        });
    }
    $('r_markup').addEventListener('input', e => { $('f_markup').value = e.target.value; recalc(); });
    $('r_corr').addEventListener('input', e => { $('f_corr').value = e.target.value; recalc(); });
    ['f_markup', 'f_corr', 'f_vat', 'f_rounding', 'f_mode'].forEach(id => $(id).addEventListener('input', () => {
        if (id === 'f_markup') $('r_markup').value = $('f_markup').value;
        if (id === 'f_corr') $('r_corr').value = $('f_corr').value;
        recalc();
    }));
    document.querySelectorAll('.cat-markup').forEach(i => i.addEventListener('input', recalc));
    recalc();
})();
</script>
@endsection
