@extends('layouts.app')
@section('title', 'DropXL — raport')
@section('content')
@php($s = $report->summary ?? [])
<h1>Raport: {{ \App\Models\DropxlReport::KINDS[$report->kind] ?? $report->kind }}</h1>
@include('dropxl._tabs')
<p class="sub">
    {{ $report->started_at?->timezone('Europe/Warsaw')->format('d.m.Y H:i') }} – {{ $report->finished_at?->timezone('Europe/Warsaw')->format('H:i') }}
    @if($report->state === 'cancelled') · zatrzymany ręcznie @elseif($report->state === 'failed') · <span style="color:#d9534f">przerwany: {{ $s['error'] ?? '' }}</span> @endif
    @if(isset($s['active'])) · nowe produkty jako {{ $s['active'] ? 'aktywne w kanałach' : 'szkice' }} @endif
    · <a href="{{ route('dropxl.reports') }}">← wszystkie raporty</a>
</p>

<div class="panel">
    <div class="row-actions" style="flex-wrap:wrap;gap:8px">
        <a class="btn {{ $filter === '' ? '' : 'secondary' }}" href="{{ route('dropxl.report', $report->id) }}">Wszystkie ({{ array_sum($counts) }})</a>
        @foreach($counts as $res => $n)
            <a class="btn {{ $filter === $res ? '' : 'secondary' }}" href="{{ route('dropxl.report', [$report->id, 'wynik' => $res]) }}">{{ \App\Models\DropxlReport::RESULTS[$res] ?? $res }} ({{ $n }})</a>
        @endforeach
    </div>
    @if($report->kind === 'offer')
        <p class="muted">Sprawdzono {{ $s['total'] ?? 0 }} produktów. Zmienione stany: {{ $s['stock_changed'] ?? 0 }} (lista pokazuje tylko produkty, z którymi stało się coś więcej niż zmiana stanu).</p>
    @endif
</div>

<div class="panel">
    <table>
        <tr><th>Wynik</th><th>Produkt</th><th>Szczegóły</th><th></th></tr>
        @forelse($items as $it)
            <tr>
                <td style="white-space:nowrap" class="r-{{ $it['result'] }}">{{ \App\Models\DropxlReport::RESULTS[$it['result']] ?? $it['result'] }}</td>
                <td>{{ $it['title'] }}<div class="muted" style="font-size:.85em">SKU {{ $it['sku'] }}</div></td>
                <td class="muted" style="font-size:.9em">{{ $it['message'] ?? '' }}</td>
                <td>@if($url = \App\Models\DropxlReport::adminUrl($it['product_id'] ?? null))<a href="{{ $url }}" target="_blank" rel="noopener">Shopify ↗</a>@endif</td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">Brak pozycji.</td></tr>
        @endforelse
    </table>
</div>
<style>
    .r-created, .r-activated { color:#2e9e5b; } .r-failed { color:#d9534f; } .r-warn { color:#d08b00; }
</style>
@endsection
