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

<div class="panel" id="poczta">
    <h2 style="margin-top:0">Poczta — wysyłka raportów e-mailem</h2>
    @if($mailConfigured)
        <p style="margin:0 0 10px"><span class="badge existing">✓ wysyłka działa</span>
            @if($mailFromEnv)<span class="muted">(z ustawień serwera .env)</span>@endif
            @if($mail->last_test_at && ! $mail->last_test_error)<span class="muted"> · ostatni test OK {{ $mail->last_test_at->setTimezone('Europe/Warsaw')->format('d.m H:i') }}</span>@endif</p>
    @else
        <div class="banner-dry" style="margin:0 0 12px">Wysyłka e-maili jest wyłączona — raporty są tylko w panelu. Wpisz poniżej dane skrzynki, z której panel ma wysyłać.</div>
    @endif
    @if($mail->last_test_error)
        <div class="flash err">Ostatni test ({{ $mail->last_test_at?->setTimezone('Europe/Warsaw')->format('d.m H:i') }}) nie wyszedł: {{ $mail->last_test_error }}</div>
    @endif
    <p class="muted" style="font-size:13px;margin:0 0 12px">Dane serwera poczty (SMTP) znajdziesz u firmy, gdzie masz pocztę nelhome.pl — np. w panelu hostingu w dziale Poczta / „konfiguracja programu pocztowego”. Hasło jest zapisywane zaszyfrowane i nigdy nie jest pokazywane.</p>
    <form method="POST" action="{{ route('settings.mail') }}">
        @csrf
        <div class="grid-2" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px">
            <div class="field"><label>Serwer SMTP</label><input type="text" name="host" value="{{ old('host', $mail->host) }}" placeholder="np. mail.nelhome.pl"></div>
            <div class="field"><label>Szyfrowanie</label>
                <select name="security" onchange="var p=this.form.port; if(!p.value||p.value=='465'||p.value=='587'){p.value=this.value==='ssl'?'465':'587';}">
                    <option value="ssl" @selected(old('security', $mail->security) === 'ssl')>SSL — port 465 (najczęściej)</option>
                    <option value="tls" @selected(old('security', $mail->security) === 'tls')>TLS / STARTTLS — port 587</option>
                </select></div>
            <div class="field"><label>Port</label><input type="number" name="port" value="{{ old('port', $mail->port) }}"></div>
            <div class="field"><label>Login (zwykle cały adres e-mail)</label><input type="text" name="username" value="{{ old('username', $mail->username) }}" placeholder="sklep@nelhome.pl" autocomplete="off"></div>
            <div class="field"><label>Hasło do skrzynki</label><input type="password" name="password" value="" autocomplete="new-password" placeholder="{{ $mail->password ? '•••••• zapisane — zostaw puste, by nie zmieniać' : '' }}"></div>
            <div class="field"><label>Nazwa nadawcy</label><input type="text" name="from_name" value="{{ old('from_name', $mail->from_name) }}"></div>
            <div class="field"><label>Adres nadawcy (puste = login)</label><input type="email" name="from_address" value="{{ old('from_address', $mail->from_address) }}"></div>
            <div class="field"><label>Raporty wysyłaj na adres</label><input type="email" name="notify_email" value="{{ old('notify_email', $mail->notify_email) }}" required></div>
        </div>
        <label style="display:block;margin:6px 0 12px"><input type="checkbox" name="dropxl_import_mail" value="1" @checked($mail->dropxl_import_mail)> Wysyłaj raport po każdym zakończonym imporcie DropXL</label>
        <p class="muted" style="font-size:13px;margin:0 0 12px">Raport trendów idzie na adres ustawiony w Trendy → Ustawienia agenta. Na adres powyżej idą też przypomnienia o postach do zatwierdzenia (Social → Ustawienia agenta).</p>
        <button type="submit" class="btn">Zapisz pocztę</button>
    </form>
    <form method="POST" action="{{ route('settings.mailtest') }}" style="margin-top:10px">@csrf
        <button type="submit" class="btn secondary">Wyślij testowy e-mail</button>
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
