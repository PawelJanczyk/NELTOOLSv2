@extends('layouts.app')
@section('title', 'Raport #'.$run->id)
@section('content')
@include('songmics._tabs')

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px">
    <div>
        <h1>Raport #{{ $run->id }} @if($run->dry_run)<span class="badge no_stock" style="font-size:14px;vertical-align:middle">dry-run</span>@else<span class="badge invalid" style="font-size:14px;vertical-align:middle">live</span>@endif</h1>
        <p class="sub">{{ $run->created_at->format('Y-m-d H:i') }} · {{ $run->source_type === 'url' ? 'automat / URL' : 'upload ręczny' }} · {{ $run->source_reference }}</p>
    </div>
    <a href="{{ route('reports.export', $run) }}" class="btn secondary" data-no-busy>⬇ Eksport CSV</a>
</div>

@if($run->status === 'failed')
    <div class="flash err">Synchronizacja zakończona błędem: {{ $run->error_message }}</div>
@endif

<div class="grid cols-4">
    <div class="stat"><div class="num num-mono">{{ $run->csv_total }}</div><div class="lbl">Produktów w CSV</div></div>
    <div class="stat"><div class="num num-mono" style="color:var(--green)">{{ $run->count_stock_updated }}</div><div class="lbl">Stany zaktualizowane</div></div>
    <div class="stat"><div class="num num-mono" style="color:var(--accent)">{{ $run->count_created }}</div><div class="lbl">Do dodania (draft)</div></div>
    <div class="stat"><div class="num num-mono" style="color:{{ $run->count_errors ? 'var(--red)' : 'var(--muted)' }}">{{ $run->count_errors }}</div><div class="lbl">Błędy</div></div>
</div>

<h2>Filtruj po statusie</h2>
<div class="pill-filter">
    <a href="{{ route('reports.show', $run) }}" class="{{ !$status ? 'active' : '' }}">wszystkie</a>
    @foreach($statusCounts as $st => $count)
        <a href="{{ route('reports.show', ['run' => $run, 'status' => $st]) }}" class="{{ $status === $st ? 'active' : '' }}">
            {{ $st }} ({{ $count }})
        </a>
    @endforeach
</div>

<form method="GET" action="{{ route('reports.show', $run) }}" style="margin-bottom:16px">
    @if($status)<input type="hidden" name="status" value="{{ $status }}">@endif
    <div style="display:flex;gap:10px;max-width:420px">
        <input type="text" name="q" value="{{ $search }}" placeholder="Szukaj SKU / EAN / tytuł…">
        <button type="submit" class="btn secondary">Szukaj</button>
    </div>
</form>

<div class="panel" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr>
            <th>SKU</th><th>Tytuł</th><th>EAN</th>
            <th>Cena CSV</th><th>Zakup</th><th>Sklep</th>
            <th>Stock</th><th>Cena Shopify</th>
            <th>Status</th><th>Akcja</th>
        </tr></thead>
        <tbody>
        @forelse($products as $p)
            <tr>
                <td><strong>{{ $p->sku }}</strong>@if($p->match_method)<br><span class="muted" style="font-size:11px">match: {{ $p->match_method }}</span>@endif</td>
                <td style="max-width:220px">{{ Str::limit($p->title, 44) }}</td>
                <td class="num-mono">{{ $p->ean ?: '—' }}</td>
                <td class="num-mono">{{ $p->csv_price ? number_format($p->csv_price, 2) : '—' }}</td>
                <td class="num-mono muted">{{ $p->purchase_price ? number_format($p->purchase_price, 2) : '—' }}</td>
                <td class="num-mono" style="color:var(--green)">{{ $p->shop_price ? number_format($p->shop_price, 2) : '—' }}</td>
                <td class="num-mono">
                    @if($p->shopify_stock_before !== null || $p->shopify_stock_after !== null)
                        {{ $p->shopify_stock_before ?? '?' }}@if($p->shopify_stock_after !== null && $p->shopify_stock_after !== $p->shopify_stock_before) → <strong>{{ $p->shopify_stock_after }}</strong>@endif
                    @else
                        {{ $p->csv_stock ?? '—' }}
                    @endif
                </td>
                <td class="num-mono muted">{{ $p->shopify_price_before ? number_format($p->shopify_price_before, 2) : '—' }}</td>
                <td><span class="badge {{ $p->comparison_status }}">{{ $p->comparison_status }}</span></td>
                <td>
                    <span class="muted" style="font-size:12px">{{ $p->action }}</span>
                    @if($p->error_message)<br><span style="color:var(--red);font-size:11px">{{ Str::limit($p->error_message, 40) }}</span>@endif
                </td>
            </tr>
        @empty
            <tr><td colspan="10" class="muted" style="padding:24px">Brak produktów dla tego filtra.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="pagination">{{ $products->links() }}</div>
@endsection
