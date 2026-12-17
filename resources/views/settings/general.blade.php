@extends('layouts.app')
@section('title', 'Ustawienia')
@section('content')
<h1>Ustawienia wspólne</h1>
<p class="sub">To, co dotyczy całego panelu i wszystkich dostawców. Ustawienia konkretnego dostawcy są w jego dziale:
    <a href="{{ route('settings.edit') }}">Songmics / Vasagle → Ustawienia Songmics</a>,
    <a href="{{ route('dropxl.prices') }}">DropXL → Ceny i filtry</a>.</p>

<div class="panel">
    <h2 style="margin-top:0">Kanały sprzedaży dla nowych produktów</h2>
    <form method="POST" action="{{ route('settings.channels') }}">
        @csrf
        <div class="field">
            <label>Nazwy kanałów po przecinku</label>
            <input type="text" name="sales_channels" value="{{ old('sales_channels', $settings->sales_channels) }}" placeholder="Sklep online,Shop,Google & YouTube,Facebook & Instagram">
            <p class="muted" style="font-size:13px;margin:6px 0 0">Na tych kanałach publikowane są nowe i włączane do sprzedaży produkty — zarówno Songmics, jak i DropXL. Nazwy muszą dokładnie odpowiadać kanałom w Shopify. Puste = wszystkie dostępne.</p>
        </div>
        <button type="submit" class="btn">Zapisz kanały</button>
    </form>
</div>

<div class="panel">
    <h2 style="margin-top:0">Sztuczna inteligencja (OpenAI)</h2>
    <p class="muted" style="margin:0">Model: <strong>{{ config('neltools.openai.model') }}</strong> · klucz:
        @if(config('neltools.openai.api_key'))<span class="badge existing">✓ ustawiony</span>@else<span class="badge invalid">✗ brak OPENAI_API_KEY</span>@endif
        — używany przez opisy Songmics, Trendy i Social.</p>
</div>

<div class="panel">
    <h2 style="margin-top:0">Status Shopify</h2>
    <table>
        <tr><td class="muted">Domena sklepu</td><td>{{ config('neltools.shopify.shop_domain') ?: '— nie ustawiono —' }}</td></tr>
        <tr><td class="muted">Token Admin API</td><td>{{ config('neltools.shopify.admin_access_token') ? '✓ ustawiony' : '✗ brak' }}</td></tr>
        <tr><td class="muted">Location ID</td><td>{{ config('neltools.shopify.location_id') ?: '— brak —' }}</td></tr>
        <tr><td class="muted">Wersja API</td><td>{{ config('neltools.shopify.api_version') }}</td></tr>
        <tr><td class="muted">Zapisy do Shopify</td><td>
            @if($writesEnabled)<span class="badge invalid">WŁĄCZONE (live)</span>@else<span class="badge existing">wyłączone (dry-run)</span>@endif
        </td></tr>
    </table>
    <p class="muted" style="font-size:13px;margin-bottom:0">Token i przełącznik zapisów ustawiasz w pliku <code>.env</code> na serwerze — nie w panelu (bezpieczeństwo).</p>
</div>
@endsection
