@extends('layouts.app')
@section('title', 'Raport zmian cen')
@section('content')
@include('songmics._tabs')
<h1>Raport zmian cen</h1>
<p class="sub">Największe zmiany cen z ostatnich synchronizacji — informacyjnie. Ceny wchodzą do sklepu automatycznie.</p>

<div class="grid cols-4" style="margin-bottom:20px">
    <div class="panel"><div class="muted" style="font-size:13px">Wszystkich zmian</div><div style="font-size:24px;font-weight:700">{{ $stats['total'] }}</div></div>
    <div class="panel"><div class="muted" style="font-size:13px">Wzrosty cen</div><div style="font-size:24px;font-weight:700;color:var(--amber)">{{ $stats['up'] }}</div></div>
    <div class="panel"><div class="muted" style="font-size:13px">Spadki (promocje)</div><div style="font-size:24px;font-weight:700;color:var(--accent)">{{ $stats['down'] }}</div></div>
    <div class="panel"><div class="muted" style="font-size:13px">Największy spadek / wzrost</div><div style="font-size:18px;font-weight:700">{{ number_format($stats['biggest_drop'] ?? 0,1) }}% / +{{ number_format($stats['biggest_rise'] ?? 0,1) }}%</div></div>
</div>

<form method="GET" action="{{ route('prices.index') }}" class="panel" style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap;margin-bottom:16px">
    <div class="field" style="margin:0">
        <label>Kierunek</label>
        <select name="direction">
            <option value="all" @selected($direction==='all')>Wszystkie</option>
            <option value="down" @selected($direction==='down')>Tylko spadki (promocje)</option>
            <option value="up" @selected($direction==='up')>Tylko wzrosty</option>
        </select>
    </div>
    <div class="field" style="margin:0">
        <label>Min. zmiana (%)</label>
        <input type="number" step="1" name="min" value="{{ $minChange ?: '' }}" placeholder="np. 30" style="width:120px">
    </div>
    <div class="field" style="margin:0">
        <label>Sortuj</label>
        <select name="sort">
            <option value="change_desc" @selected($sort==='change_desc')>Największa zmiana %</option>
            <option value="change_asc" @selected($sort==='change_asc')>Najmniejsza zmiana %</option>
            <option value="price_desc" @selected($sort==='price_desc')>Cena malejąco</option>
            <option value="price_asc" @selected($sort==='price_asc')>Cena rosnąco</option>
        </select>
    </div>
    <button type="submit" class="btn">Filtruj</button>
    <a href="{{ route('prices.index') }}" class="btn ghost">Wyczyść filtry</a>
</form>

<div class="panel" style="padding:0">
    <table>
        <thead><tr>
            <th>SKU</th><th>Tytuł</th><th>Stara cena</th><th>Nowa cena</th><th>Zmiana</th><th>Kiedy</th>
        </tr></thead>
        <tbody>
        @forelse($changes as $p)
            <tr>
                <td><strong>{{ $p->sku }}</strong></td>
                <td style="max-width:260px">{{ Str::limit($p->title, 45) }}</td>
                <td class="num-mono">{{ number_format($p->old_price, 2) }} zł</td>
                <td class="num-mono">{{ number_format($p->new_price, 2) }} zł</td>
                <td class="num-mono" style="font-weight:700;color:{{ $p->change_percent > 0 ? 'var(--amber)' : 'var(--accent)' }}">
                    {{ $p->change_percent > 0 ? '+' : '' }}{{ number_format($p->change_percent, 1) }}%
                </td>
                <td class="muted" style="font-size:13px">{{ $p->updated_at->format('d.m H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted" style="padding:24px">Brak zmian pasujących do filtrów.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="pagination" style="margin-top:16px">{{ $changes->links() }}</div>

@if($stats['total'] > 0)
<form method="POST" action="{{ route('prices.clear') }}" onsubmit="return confirm('Wyczyścić cały raport zmian cen?')" style="margin-top:16px">
    @csrf
    <button type="submit" class="btn ghost">Wyczyść cały raport</button>
</form>
@endif
@endsection
