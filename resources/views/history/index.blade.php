@extends('layouts.app')
@section('title', 'Historia produktu')
@section('content')
@include('songmics._tabs')
<h1>Historia produktu</h1>
<p class="sub">Wpisz SKU produktu, aby zobaczyć kiedy został dodany oraz jak zmieniały się jego stany i ceny.</p>

<form method="GET" action="{{ route('history.index') }}" class="panel" style="display:flex;gap:12px;align-items:flex-end;margin-bottom:20px">
    <div class="field" style="margin:0;flex:1">
        <label>SKU produktu</label>
        <input type="text" name="sku" value="{{ $sku }}" placeholder="np. RDT241WB01" autofocus>
    </div>
    <button type="submit" class="btn">Sprawdź historię</button>
</form>

@if($sku !== '' && ! $product)
    <div class="panel">
        <p class="muted" style="margin:0">Brak historii dla SKU <strong>{{ $sku }}</strong>. Sprawdź, czy kod jest poprawny — historia obejmuje synchronizacje wykonane przez system.</p>
    </div>
@endif

@if($product)
    <div class="panel" style="margin-bottom:20px">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:20px;flex-wrap:wrap">
            <div>
                <div style="font-size:20px;font-weight:700">{{ $product['title'] ?? $product['sku'] }}</div>
                <div class="muted" style="margin-top:4px">SKU: <strong>{{ $product['sku'] }}</strong>
                    @if($product['brand']) · {{ $product['brand'] }} @endif
                    @if($product['category']) · {{ $product['category'] }} @endif
                </div>
            </div>
            <div style="text-align:right">
                <div class="muted" style="font-size:13px">Obecny stan / cena</div>
                <div style="font-size:18px;font-weight:700">{{ $product['current_stock'] ?? '—' }} szt · {{ $product['current_price'] ? number_format($product['current_price'],2).' zł' : '—' }}</div>
            </div>
        </div>
        <div class="grid cols-4" style="margin-top:16px">
            <div><div class="muted" style="font-size:13px">Pierwszy raz widziany</div><div style="font-weight:600">{{ $product['first_seen'] ? \Carbon\Carbon::parse($product['first_seen'])->format('d.m.Y H:i') : '—' }}</div></div>
            <div><div class="muted" style="font-size:13px">Ostatnia synchronizacja</div><div style="font-weight:600">{{ $product['last_seen'] ? \Carbon\Carbon::parse($product['last_seen'])->format('d.m.Y H:i') : '—' }}</div></div>
            <div><div class="muted" style="font-size:13px">Liczba przebiegów</div><div style="font-weight:600">{{ $product['runs_count'] }}</div></div>
            <div><div class="muted" style="font-size:13px">Status</div><div style="font-weight:600">{{ $product['status'] }}</div></div>
        </div>
        @if($summary && $summary['is_missing'])
            <div style="margin-top:16px;padding:12px;background:rgba(245,158,11,0.1);border-radius:8px;color:var(--amber);font-size:14px">
                ⚠ Produkt zniknął z pliku dostawcy (od {{ $summary['first_missing'] ? \Carbon\Carbon::parse($summary['first_missing'])->format('d.m.Y') : '?' }}){{ $summary['stock_zeroed'] ? ', stan wyzerowany' : '' }}.
            </div>
        @endif
    </div>

    <h2 style="margin-bottom:12px">Oś czasu zmian</h2>
    @if($timeline === [])
        <div class="panel"><p class="muted" style="margin:0">Brak zarejestrowanych zmian stanu ani ceny — produkt nie zmieniał się od dodania.</p></div>
    @else
        <div class="panel" style="padding:0">
            <table>
                <thead><tr><th>Data</th><th>Co się zmieniło</th></tr></thead>
                <tbody>
                @foreach($timeline as $row)
                    <tr>
                        <td class="num-mono" style="white-space:nowrap;vertical-align:top">{{ \Carbon\Carbon::parse($row['when'])->format('d.m.Y H:i') }}</td>
                        <td>
                            @foreach($row['events'] as $ev)
                                @if($ev['typ'] === 'stan')
                                    <div>📦 Stan: <strong>{{ $ev['z'] }}</strong> → <strong>{{ $ev['na'] }}</strong> szt</div>
                                @elseif($ev['typ'] === 'cena')
                                    <div>💰 Cena: <strong>{{ number_format($ev['z'],2) }}</strong> → <strong>{{ number_format($ev['na'],2) }} zł</strong>
                                        @if(!is_null($ev['pct'] ?? null))
                                            <span style="color:{{ $ev['pct'] > 0 ? 'var(--amber)' : 'var(--accent)' }}">({{ $ev['pct'] > 0 ? '+' : '' }}{{ $ev['pct'] }}%)</span>
                                        @endif
                                    </div>
                                @elseif($ev['typ'] === 'akcja')
                                    <div class="muted" style="font-size:13px">⚙ Akcja: {{ $ev['nazwa'] }}{{ ($ev['wykonano'] ?? false) ? ' ✓' : '' }}</div>
                                @endif
                            @endforeach
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif
@endsection
