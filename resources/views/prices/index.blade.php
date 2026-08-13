@extends('layouts.app')
@section('title', 'Ceny do zatwierdzenia')
@section('content')
<h1>Ceny do zatwierdzenia</h1>
<p class="sub">Zmiany ceny większe niż ustawiony próg czekają tu na Twoją decyzję</p>

@if($pending->total() > 0)
    <div class="row-actions" style="margin-bottom:16px">
        <form method="POST" action="{{ route('prices.approveAll') }}" onsubmit="return confirm('Zatwierdzić wszystkie {{ $pending->total() }} zmian cen?')">
            @csrf
            <button type="submit" class="btn">Zatwierdź wszystkie ({{ $pending->total() }})</button>
        </form>
    </div>
@endif

<div class="panel" style="padding:0">
    <table>
        <thead><tr>
            <th>SKU</th><th>Tytuł</th><th>Stara cena</th><th>Nowa cena</th><th>Zmiana</th><th>Akcje</th>
        </tr></thead>
        <tbody>
        @forelse($pending as $p)
            <tr>
                <td><strong>{{ $p->sku }}</strong></td>
                <td style="max-width:280px">{{ Str::limit($p->title, 50) }}</td>
                <td class="num-mono">{{ number_format($p->old_price, 2) }} zł</td>
                <td class="num-mono" style="color:var(--green)">{{ number_format($p->new_price, 2) }} zł</td>
                <td class="num-mono" style="color:{{ $p->new_price > $p->old_price ? 'var(--amber)' : 'var(--accent)' }}">
                    {{ $p->new_price > $p->old_price ? '+' : '' }}{{ number_format($p->change_percent, 1) }}%
                </td>
                <td>
                    <div style="display:flex;gap:6px">
                        <form method="POST" action="{{ route('prices.approve', $p) }}">
                            @csrf
                            <button type="submit" class="btn" style="padding:5px 12px">Zatwierdź</button>
                        </form>
                        <form method="POST" action="{{ route('prices.reject', $p) }}">
                            @csrf
                            <button type="submit" class="btn ghost" style="padding:5px 12px">Odrzuć</button>
                        </form>
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted" style="padding:24px">Brak cen do zatwierdzenia. 🎉</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="pagination">{{ $pending->links() }}</div>
@endsection
