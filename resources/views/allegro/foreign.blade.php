@extends('layouts.app')
@section('title', 'Allegro za granicą')
@section('content')
@php
    $markets = \App\Models\AllegroOffer::MARKETS;
    $countries = fn ($id) => implode(', ', array_map(fn ($m) => $markets[$m][0], $options['markets'][$id] ?? []));
    $zl = fn ($v) => $v === null ? '—' : number_format($v, 2, ',', ' ').' zł';
@endphp
<style>
    .fr-table td { vertical-align: middle; } .fr-table img { width: 72px; height: 72px; object-fit: contain; background: #fff; border-radius: 6px; }
    .fr-table input[type=number] { width: 104px; padding: 6px 8px; margin-top: 6px; }
    .fr-table input[type=checkbox] { width: 20px; height: 20px; accent-color: var(--accent); }
    .fr-warn { color: #ffbe4d; font-size: 12px; }
    .fr-scroll { overflow-x: auto; }
    .fr-bar { position: sticky; bottom: 0; z-index: 5; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; background: var(--panel2); border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; margin-top: 14px; }
    .fr-bar select { width: auto; max-width: 100%; }
    .btn:disabled { opacity: .45; cursor: default; }
</style>
<p style="margin-top:0"><a href="{{ route('allegro.index') }}#produkty">← Wróć do Allegro</a></p>
<h1>Sprzedaż za granicą</h1>
<p class="sub">Zaznacz produkty, wybierz cennik dostawy z krajami i włącz. Opisy tłumaczy Allegro. Oferta w Polsce zostaje bez zmian.</p>
@foreach($options['errors'] as $err)<div class="flash err">{{ $err }}</div>@endforeach
@if($rates === [])
    <div class="panel">Na koncie Allegro nie ma jeszcze cennika z dostawą za granicę. <a href="https://salescenter.allegro.com/delivery-settings" target="_blank" rel="noopener">Dodaj go w ustawieniach dostawy</a>, a potem <a href="{{ route('allegro.foreign', ['odswiez' => 1]) }}">odśwież listę</a>.</div>
@endif
@if($offers->isEmpty())<div class="panel">Najpierw dodaj produkty do listy Allegro.</div>@else
<form method="POST" action="{{ route('allegro.foreign.save') }}">@csrf
    <div class="row-actions" style="margin-bottom:12px"><input type="text" id="fr-q" placeholder="szukaj po nazwie lub SKU" aria-label="Szukaj" style="max-width:320px"><label style="margin:0"><input type="checkbox" id="fr-on"> tylko sprzedawane za granicą</label></div>
    <p class="muted">Ceny za granicą: puste pole znaczy, że Allegro samo przelicza polską cenę po kursie. Wpisana cena jest stała i wyłącza przelicznik dla tego kraju.</p>
    <div class="fr-scroll"><table class="fr-table">
        <thead><tr><th><input type="checkbox" id="fr-all" aria-label="Zaznacz widoczne"></th><th></th><th>Produkt</th><th>Polska</th>@foreach($markets as [$name, $cur])<th>{{ $name }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach($offers as $o)
            <tr data-q="{{ mb_strtolower($o->title.' '.$o->sku) }}" data-on="{{ $o->shipping_rates_id ? 1 : 0 }}">
                <td><input type="checkbox" class="fr-pick" name="ids[]" value="{{ $o->id }}" aria-label="Zaznacz {{ $o->sku }}"></td>
                <td>@if($o->image)<img src="{{ $o->image }}" alt="" loading="lazy">@endif</td>
                <td><strong>{{ $o->title }}</strong><br><span class="muted">{{ $o->sku }}@if($o->shipping_rates_id) · {{ $options['shipping'][$o->shipping_rates_id] ?? 'cennik usunięty z konta' }}@endif</span>
                    @if($o->looksElectric())<div class="fr-warn">Sprzęt elektryczny wymaga za granicą osobnej rejestracji.</div>@endif</td>
                <td class="num-mono" style="white-space:nowrap">{{ $zl($prices[$o->id]) }}<br><span class="muted">{{ $o->shop_stock }} szt.</span></td>
                @foreach($markets as $m => [$name, $cur])
                    <td>
                        @if($o->shipping_rates_id && in_array($m, $options['markets'][$o->shipping_rates_id] ?? [], true))
                            @php([$cls, $txt] = isset($o->markets[$m]) ? $o->marketState($m) : ['possible_match', 'Czeka na wysłanie'])
                            <span class="badge {{ $cls }}">{{ $txt }}</span>
                            @if(isset($o->markets[$m]['price']['amount']))<div class="muted" style="font-size:12px">{{ $o->markets[$m]['price']['amount'] }} {{ $o->markets[$m]['price']['currency'] ?? $cur }}</div>@endif
                            <input type="number" step="0.01" min="0" name="prices[{{ $o->id }}][{{ $m }}]" value="{{ $o->market_prices[$m] ?? '' }}" placeholder="{{ $cur }}" aria-label="Cena {{ $name }} {{ $o->sku }}">
                        @else<span class="muted">—</span>@endif
                    </td>
                @endforeach
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <div class="fr-bar">
        <strong>Zaznaczone: <span id="fr-count">0</span></strong>
        @if($rates !== [])
            <select name="shipping_rates_id" aria-label="Cennik dostawy">
                @foreach($rates as $id => $name)<option value="{{ $id }}">{{ $name }} ({{ $countries($id) ?: 'bez Czech, Słowacji i Węgier' }})</option>@endforeach
            </select>
            <button class="btn fr-act" name="action" value="on" disabled>Sprzedawaj za granicą</button>
        @endif
        <button class="btn ghost fr-act" name="action" value="off" disabled>Tylko Polska</button>
        <button class="btn secondary" name="action" value="prices">Zapisz ceny</button>
    </div>
</form>
<script>
    (function () {
        const rows = [...document.querySelectorAll('tr[data-q]')], q = document.getElementById('fr-q'), on = document.getElementById('fr-on'), all = document.getElementById('fr-all');
        const pick = r => r.querySelector('.fr-pick');
        function count() {
            const n = rows.filter(r => pick(r).checked).length;
            document.getElementById('fr-count').textContent = n;
            document.querySelectorAll('.fr-act').forEach(b => b.disabled = !n);
        }
        function filter() {
            const w = q.value.toLowerCase().split(/\s+/).filter(Boolean);
            rows.forEach(r => { r.hidden = !w.every(x => r.dataset.q.includes(x)) || (on.checked && r.dataset.on !== '1'); });
        }
        q.addEventListener('input', filter);
        q.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
        on.addEventListener('change', filter);
        all.addEventListener('change', () => { rows.filter(r => !r.hidden).forEach(r => pick(r).checked = all.checked); count(); });
        rows.forEach(r => pick(r).addEventListener('change', count));
        window.addEventListener('pageshow', count);
    })();
</script>
@endif
@endsection
