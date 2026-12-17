@extends('layouts.app')
@section('title', 'Raporty')
@section('content')
@include('songmics._tabs')
<h1>Historia synchronizacji</h1>
<p class="sub">Wszystkie przebiegi automatu i importów ręcznych</p>

<div class="panel" style="padding:0">
    <table>
        <thead><tr>
            <th>#</th><th>Data</th><th>Źródło</th><th>Tryb</th><th>Status</th>
            <th>CSV</th><th>Nowe</th><th>Istniejące</th><th>Możliwe dubl.</th><th>Zniknięte</th><th>Błędy</th><th></th>
        </tr></thead>
        <tbody>
        @forelse($runs as $r)
            <tr>
                <td>{{ $r->id }}</td>
                <td>{{ $r->created_at->format('Y-m-d H:i') }}</td>
                <td>{{ $r->source_type === 'url' ? 'URL' : 'upload' }}</td>
                <td>@if($r->dry_run)<span class="badge no_stock">dry-run</span>@else<span class="badge invalid">live</span>@endif</td>
                <td>
                    @if($r->status==='completed')<span class="badge existing">ok</span>
                    @elseif($r->status==='failed')<span class="badge invalid">błąd</span>
                    @else<span class="badge new">{{ $r->status }}</span>@endif
                </td>
                <td class="num-mono">{{ $r->csv_total }}</td>
                <td class="num-mono">{{ $r->count_new }}</td>
                <td class="num-mono">{{ $r->count_existing }}</td>
                <td class="num-mono">{{ $r->count_possible_match }}</td>
                <td class="num-mono">{{ $r->count_missing_from_csv }}</td>
                <td class="num-mono">{{ $r->count_errors }}</td>
                <td><a href="{{ route('reports.show', $r) }}">otwórz →</a></td>
            </tr>
        @empty
            <tr><td colspan="12" class="muted" style="padding:24px">Brak synchronizacji.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="pagination">{{ $runs->links() }}</div>
@endsection
