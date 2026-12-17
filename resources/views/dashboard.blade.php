@extends('layouts.app')
@section('title', 'Songmics / Vasagle')
@section('content')

@if($writesEnabled ?? false)
@endif

@include('songmics._tabs')
<h1>Songmics / Vasagle — przegląd</h1>
<p class="sub">Przegląd synchronizacji Songmics → Shopify</p>

@php($shopifyWrites = config('neltools.shopify.enable_writes'))
@if($shopifyWrites)
    <div class="banner-live">⚠ TRYB LIVE — zapisy do Shopify są WŁĄCZONE. Zmiany będą realnie wysyłane do sklepu.</div>
@else
    <div class="banner-dry">🛡 TRYB DRY-RUN — zapisy do Shopify wyłączone. Synchronizacja tylko raportuje, nic nie zmienia w sklepie.</div>
@endif

<div class="grid cols-4">
    <div class="stat">
        <div class="num num-mono">{{ $lastRun?->csv_total ?? '—' }}</div>
        <div class="lbl">Produktów w ostatnim CSV</div>
    </div>
    <div class="stat">
        <div class="num num-mono" style="color:var(--accent)">{{ $lastRun?->count_new ?? '—' }}</div>
        <div class="lbl">Nowe produkty</div>
    </div>
    <div class="stat">
        <div class="num num-mono" style="color:var(--green)">{{ $lastRun?->count_stock_updated ?? '—' }}</div>
        <div class="lbl">Zaktualizowane stany</div>
    </div>
    <div class="stat">
        <div class="num num-mono" style="color:var(--amber)">{{ $lastRun?->count_missing_from_csv ?? '—' }}</div>
        <div class="lbl">Zniknięte z CSV</div>
    </div>
</div>

<div class="grid cols-2" style="margin-top:18px">
    <div class="panel">
        <h2 style="margin-top:0">Szybkie akcje</h2>
        <div class="row-actions">
            <form method="POST" action="{{ route('sync.run') }}">
                @csrf
                <button type="submit" class="btn">▶ Uruchom teraz</button>
            </form>
            <a href="{{ route('sync.index') }}" class="btn secondary">Import ręczny CSV</a>
        </div>
        <p class="muted" style="margin-top:16px;margin-bottom:0">
            @if($settings->schedule_enabled)
                Automat włączony. Następne uruchomienie: <strong>{{ $nextRun ?? '—' }}</strong>
                (godziny: {{ $settings->schedule_time_1 }}{{ $settings->schedule_time_2 ? ', '.$settings->schedule_time_2 : '' }})
            @else
                Automat wyłączony. Włączysz go w <a href="{{ route('settings.edit') }}">Ustawieniach Songmics</a>.
            @endif
        </p>
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Ostatnie pobranie</h2>
        @if($lastRun)
            <table>
                <tr><td class="muted">Data</td><td>{{ $lastRun->created_at->format('Y-m-d H:i') }}</td></tr>
                <tr><td class="muted">Źródło</td><td>{{ $lastRun->source_type === 'url' ? 'automat / URL' : 'upload ręczny' }}</td></tr>
                <tr><td class="muted">Tryb</td><td>{{ $lastRun->dry_run ? 'dry-run' : 'live' }}</td></tr>
                <tr><td class="muted">Status</td><td>{{ $lastRun->status }}</td></tr>
                <tr><td class="muted">Błędy</td><td>{{ $lastRun->count_errors }}</td></tr>
            </table>
            <div style="margin-top:14px"><a href="{{ route('reports.show', $lastRun) }}" class="btn ghost">Zobacz raport →</a></div>
        @else
            <p class="muted">Brak synchronizacji. Uruchom pierwszą, aby zobaczyć dane.</p>
        @endif
    </div>
</div>

<h2>Historia (ostatnie 5)</h2>
<div class="panel" style="padding:0">
    <table>
        <thead><tr><th>#</th><th>Data</th><th>Źródło</th><th>Tryb</th><th>CSV</th><th>Nowe</th><th>Stany</th><th>Zniknięte</th><th>Błędy</th><th></th></tr></thead>
        <tbody>
        @forelse($recentRuns as $r)
            <tr>
                <td>{{ $r->id }}</td>
                <td>{{ $r->created_at->format('m-d H:i') }}</td>
                <td>{{ $r->source_type === 'url' ? 'URL' : 'upload' }}</td>
                <td>@if($r->dry_run)<span class="badge no_stock">dry-run</span>@else<span class="badge invalid">live</span>@endif</td>
                <td class="num-mono">{{ $r->csv_total }}</td>
                <td class="num-mono">{{ $r->count_new }}</td>
                <td class="num-mono">{{ $r->count_stock_updated }}</td>
                <td class="num-mono">{{ $r->count_missing_from_csv }}</td>
                <td class="num-mono">{{ $r->count_errors }}</td>
                <td><a href="{{ route('reports.show', $r) }}">raport</a></td>
            </tr>
        @empty
            <tr><td colspan="10" class="muted" style="padding:20px">Brak danych.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
