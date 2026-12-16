@extends('layouts.app')
@section('title', 'DropXL — raporty')
@section('content')
<h1>DropXL — raporty</h1>
@include('dropxl._tabs')
<p class="sub">Po każdym imporcie, aktywacji i aktualizacji stanów i cen powstaje raport: co się stało z każdym produktem i dlaczego.</p>
<div class="panel">
    <table>
        <tr><th>Kiedy</th><th>Co</th><th>Wynik</th><th>Czas</th><th></th></tr>
        @forelse($reports as $r)
            @php($s = $r->summary ?? [])
            <tr>
                <td class="num-mono">{{ $r->finished_at?->timezone('Europe/Warsaw')->format('d.m.Y H:i') }}</td>
                <td>{{ \App\Models\DropxlReport::KINDS[$r->kind] ?? $r->kind }}
                    @if($r->state === 'cancelled')<span class="muted">(zatrzymany)</span>@elseif($r->state === 'failed')<span style="color:#d9534f">(przerwany)</span>@endif</td>
                <td>
                    @if($r->state === 'failed')
                        {{ $s['error'] ?? 'błąd' }}
                    @elseif($r->kind === 'offer')
                        aktywowane {{ $s['activated'] ?? 0 }} · stany {{ $s['stock_changed'] ?? 0 }} · ceny {{ $s['price_changed'] ?? 0 }} · do szkicu {{ $s['to_draft'] ?? 0 }} · błędy {{ $s['errors'] ?? 0 }}
                    @else
                        {{ $r->kind === 'activate' ? 'aktywowano' : 'dodano' }} {{ $s['created'] ?? 0 }} · pominięto {{ $s['skipped'] ?? 0 }} · błędy {{ $s['failed'] ?? 0 }}
                    @endif
                </td>
                <td class="muted">@if($r->started_at && $r->finished_at){{ max(1, (int) ceil($r->started_at->diffInSeconds($r->finished_at) / 60)) }} min @endif</td>
                <td><a href="{{ route('dropxl.report', $r->id) }}">szczegóły →</a></td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Brak raportów — pojawią się po pierwszym imporcie albo aktualizacji stanów.</td></tr>
        @endforelse
    </table>
    <div class="pagination">{{ $reports->links() }}</div>
</div>
@endsection
