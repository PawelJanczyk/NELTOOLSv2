@extends('layouts.app')
@section('title', 'Trendy zakupowe')
@section('content')
@php
    $dirLabel = ['rosnie' => '↑ rośnie', 'stabilny' => '→ stabilny', 'sezonowy' => '☀ sezonowy'];
    $srcLabel = ['google_trends' => 'Google Trends (Polska)', 'sales' => 'Sprzedaż nelhome.pl', 'merchant' => 'Bestsellery Google Zakupy (Merchant Center)',
        'search_console' => 'Zapytania z Google (Search Console)', 'ai' => 'Analiza AI'];
    $tz = 'Europe/Warsaw';
@endphp
<style>
    .tr-topic h3 { margin: 0 0 6px; font-size: 18px; }
    .tr-badges { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
    .tr-badge { padding: 3px 9px; border-radius: 20px; font-size: 12px; font-weight: 600; background: var(--panel2); border: 1px solid var(--border); }
    .tr-badge.up { color: #4fd68c; border-color: rgba(47,191,113,.4); }
    .tr-badge.season { color: #ffbe4d; border-color: rgba(245,166,35,.4); }
    .tr-badge.ai { color: #b998ff; border-color: rgba(157,107,255,.4); }
    .tr-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 12px; margin-top: 12px; }
    .tr-card { background: var(--panel2); border: 1px solid var(--border); border-radius: 10px; padding: 8px; font-size: 13px; position: relative; }
    .tr-card img { width: 100%; height: 130px; object-fit: contain; background: #fff; border-radius: 6px; }
    .tr-card .t { margin: 6px 0 4px; line-height: 1.3; max-height: 3.9em; overflow: hidden; }
    .tr-card .p { font-weight: 700; }
    .tr-card label.pick { position: absolute; top: 12px; left: 12px; background: rgba(0,0,0,.65); padding: 3px 7px; border-radius: 6px; margin: 0; color: #fff; display: flex; gap: 5px; align-items: center; cursor: pointer; }
    .tr-card.is-picked { outline: 2px solid var(--green); }
    .tr-src li { margin: 2px 0; }
    textarea { background: var(--panel2); border: 1px solid var(--border); color: var(--text); border-radius: 8px; padding: 10px; font: 13px/1.4 monospace; }
</style>

<h1>Trendy zakupowe</h1>
<p class="sub">Agent sprawdza, czego ludzie szukają w Google i co sprzedaje się w nelhome.pl, a potem szuka pasujących produktów w katalogu DropXL.
    Raport powstaje o {{ implode(' i ', $settings->times()) ?: '—' }} (czas polski){{ $settings->email ? ' i trafia na '.$settings->email : '' }}.
    <strong>Nic nie trafia do sklepu samo</strong> — zaznaczone produkty dodajesz do wyboru DropXL, a import uruchamiasz jak zawsze w DropXL → Import do Shopify.</p>

<div class="panel row-actions" style="justify-content:space-between">
    <div class="row-actions">
        <form method="POST" action="{{ route('trends.refresh') }}">@csrf
            <button class="btn" type="submit" @if($pending) disabled style="opacity:.6" @endif>⟳ Odśwież raport teraz</button>
        </form>
        @if($pending)
            <span id="tr-pending" class="muted">⏳ Raport {{ $pending->status === 'running' ? 'w trakcie przygotowania' : 'czeka w kolejce' }}… (1–3 min, strona odświeży się sama)</span>
        @endif
    </div>
    <div class="muted" style="font-size:13px">
        Koszt AI w tym miesiącu: <strong>{{ number_format($monthCost, 2, ',', ' ') }} zł</strong>
        · Wybranych do importu w DropXL: <a href="{{ route('dropxl.products', ['wybrane' => 1]) }}"><strong>{{ $pickedCount }}</strong></a>
    </div>
</div>

@if(! $settings->enabled)
    <div class="banner-dry">Automatyczne raporty są wyłączone (Ustawienia na dole strony). Przycisk „Odśwież raport teraz” działa dalej.</div>
@endif
@if(! $mailConfigured && $settings->email)
    <div class="banner-dry">E-mail: wysyłka poczty nie jest ustawiona, więc raport jest na razie tylko tutaj w panelu. <a href="{{ route('settings.general') }}#poczta">Ustaw pocztę →</a></div>
@endif
@if($lastFailed)
    <div class="flash err">Ostatni raport ({{ $lastFailed->created_at->setTimezone($tz)->format('d.m H:i') }}) nie powstał: {{ $lastFailed->error_message }}</div>
@endif

@if(! $report)
    <div class="panel"><p class="muted" style="margin:0">Nie ma jeszcze żadnego raportu. Kliknij „Odśwież raport teraz” albo poczekaj na najbliższą godzinę raportu.</p></div>
@else
    <div class="panel">
        <div class="row-actions" style="justify-content:space-between">
            <h2 style="margin:0">Raport z {{ $report->created_at->setTimezone($tz)->locale('pl')->isoFormat('D MMMM, HH:mm') }}</h2>
            <span class="muted" style="font-size:13px">{{ $report->trigger === 'manual' ? 'zlecony ręcznie' : 'automatyczny' }}
                · koszt {{ number_format($report->cost_pln, 2, ',', ' ') }} zł
                @if($report->emailed_at) · wysłany e-mailem ✓ @elseif($report->email_error) · e-mail: błąd @endif</span>
        </div>
        @if($report->email_error)
            <div class="flash err" style="margin-top:10px">E-mail z tym raportem nie wyszedł: {{ $report->email_error }}</div>
        @endif
        @if($report->summary)<p style="font-size:16px;margin:12px 0">{{ $report->summary }}</p>@endif
        <ul class="tr-src muted" style="font-size:13px;margin:0;padding-left:18px">
            @foreach(($report->sources ?? []) as $key => $src)
                <li>{{ ($src['ok'] ?? false) ? '✓' : '⚠' }} {{ $srcLabel[$key] ?? $key }}: {{ $src['message'] ?? '' }}</li>
            @endforeach
        </ul>
    </div>

    @foreach($report->topics as $topic)
        <div class="panel tr-topic">
            <h3>{{ $loop->iteration }}. {{ $topic->name }}</h3>
            <div class="tr-badges">
                <span class="tr-badge {{ $topic->direction === 'rosnie' ? 'up' : ($topic->direction === 'sezonowy' ? 'season' : '') }}">{{ $dirLabel[$topic->direction] ?? $topic->direction }}</span>
                @if($topic->basis === 'opinia_ai')
                    <span class="tr-badge ai" title="Nie wynika z danych, tylko z wiedzy AI o sezonie">opinia AI</span>
                @else
                    <span class="tr-badge">z danych</span>
                @endif
            </div>
            @if($topic->why)<p style="margin:0 0 8px">{{ $topic->why }}</p>@endif

            @foreach(($topic->categories ?? []) as $cat)
                <div class="muted" style="font-size:13px">Kategoria: {{ $cat['path'] }} — {{ number_format($cat['product_count'], 0, ',', ' ') }} produktów
                    @if(! $cat['selected'])
                        · <span style="color:#ffbe4d">nie jest zaznaczona w DropXL, więc jej produktów nie ma w bazie —
                        <a href="{{ route('dropxl.index') }}">zaznacz ją w DropXL → Kategorie</a>, a w następnym raporcie pojawią się propozycje.</span>
                    @endif
                </div>
            @endforeach

            @php $products = $topic->products ?? []; @endphp
            @if($products === [])
                <p class="muted" style="margin:10px 0 0">Brak pasujących produktów gotowych do importu (na stanie, z EAN i zdjęciami) w pobranych kategoriach.</p>
            @else
                <form method="POST" action="{{ route('trends.pick') }}">
                    @csrf
                    <div class="tr-grid">
                        @foreach($products as $p)
                            @php $isPicked = isset($picked[$p['sku']]); @endphp
                            <div class="tr-card {{ $isPicked ? 'is-picked' : '' }}">
                                <label class="pick">
                                    @if($isPicked) ✓ w wyborze
                                    @else <input type="checkbox" name="sku[]" value="{{ $p['sku'] }}"> wybierz @endif
                                </label>
                                @if($p['image'])<img src="{{ $p['image'] }}" alt="" loading="lazy">@endif
                                <div class="t">{{ $p['title'] }}</div>
                                <div class="p">{{ number_format($p['price'], 2, ',', ' ') }} zł
                                    <span class="muted" style="font-weight:400">· marża {{ $p['margin_percent'] }}%</span></div>
                                <div class="muted">stan {{ $p['stock'] }} · {{ $p['sku'] }}</div>
                            </div>
                        @endforeach
                    </div>
                    <div class="row-actions" style="margin-top:12px">
                        <button class="btn secondary" type="submit">+ Dodaj zaznaczone do wyboru DropXL</button>
                    </div>
                </form>
            @endif
        </div>
    @endforeach

    @if(! empty($report->sales))
        <div class="panel">
            <h2 style="margin-top:0">Najlepiej sprzedające się w nelhome.pl (ostatnie 14 dni)</h2>
            <table>
                <thead><tr><th>Produkt</th><th>Sztuk (14 dni)</th><th>Wcześniej (14 dni)</th></tr></thead>
                <tbody>
                @foreach($report->sales as $row)
                    <tr><td>{{ $row['title'] }}</td><td class="num-mono">{{ $row['recent'] }}</td><td class="num-mono muted">{{ $row['before'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif

<div class="panel">
    <h2 style="margin-top:0">Poprzednie raporty</h2>
    <div class="pill-filter">
        @forelse($history as $h)
            <a href="{{ route('trends.index', ['raport' => $h->id]) }}" class="{{ $report && $report->id === $h->id ? 'active' : '' }}"
               title="{{ $h->status }}">{{ $h->created_at->setTimezone($tz)->format('d.m H:i') }}{{ $h->status === 'failed' ? ' ⚠' : '' }}{{ in_array($h->status, ['queued', 'running']) ? ' ⏳' : '' }}</a>
        @empty
            <span class="muted">Brak.</span>
        @endforelse
    </div>
</div>


<details class="panel" id="google" @if(! $google->isConnected() || ! $google->merchant_account_id || ! $google->search_console_site || $errors->has('google') || $errors->has('client_id') || $errors->has('client_secret')) open @endif>
    <summary style="cursor:pointer"><strong>Połączenie z Google (Merchant Center + Search Console)</strong>
        <span class="muted">— @if($google->isConnected()) połączono ✓
            {{ $google->merchant_account_id ? '· Merchant Center ✓' : '· wybierz Merchant Center' }}
            {{ $google->search_console_site ? '· Search Console ✓' : '· wybierz Search Console' }}
            @else nie połączono @endif</span></summary>

    <p class="muted" style="margin-top:12px">Dzięki temu agent widzi, co <strong>najczęściej kupują Polacy w Google Zakupy</strong> (meble, dom i ogród) oraz
        czego ludzie szukają w Google, zanim trafią na nelhome.pl. Aplikacja tylko <strong>czyta</strong> te dane — niczego nie zmienia na Twoim koncie Google.
        Jednorazowa konfiguracja zajmie ok. 10 minut.</p>
    @if($google->last_error)
        <div class="flash err">Ostatni błąd Google: {{ $google->last_error }}</div>
    @endif

    @if(! $google->isConnected())
    <ol style="line-height:1.7;padding-left:20px">
        <li>Otwórz <a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">Google Cloud → Nowy projekt</a>
            i zaloguj się <strong>tym kontem Google, które ma dostęp do Merchant Center i Search Console</strong> sklepu.
            Nazwa projektu: <code>NELTOOLS</code> → „Utwórz”. Upewnij się, że u góry strony jest wybrany ten projekt.</li>
        <li>Włącz dwa interfejsy (na każdej stronie kliknij niebieski przycisk „Włącz”):
            <a href="https://console.cloud.google.com/apis/library/merchantapi.googleapis.com" target="_blank" rel="noopener">Merchant API</a> oraz
            <a href="https://console.cloud.google.com/apis/library/searchconsole.googleapis.com" target="_blank" rel="noopener">Google Search Console API</a>.</li>
        <li>Otwórz <a href="https://console.cloud.google.com/auth/overview" target="_blank" rel="noopener">Google Auth Platform</a> → „Rozpocznij”:
            nazwa aplikacji <code>NELTOOLS</code>, Twój e-mail, odbiorcy: <strong>Zewnętrzni</strong>, zaakceptuj i „Utwórz”.
            Następnie w menu po lewej „Odbiorcy” kliknij <strong>„Opublikuj aplikację”</strong> (bez tego Google odłącza dostęp po 7 dniach).</li>
        <li>W menu po lewej „Klienci” → „Utwórz klienta” → Typ aplikacji: <strong>Aplikacja internetowa</strong>, nazwa: <code>NELTOOLS</code>.
            W polu „Autoryzowane identyfikatory URI przekierowania” kliknij „Dodaj URI” i wklej dokładnie:<br>
            <code style="user-select:all;background:var(--panel2);padding:3px 8px;border-radius:6px">{{ app(\App\Services\Google\GoogleAuth::class)->redirectUri() }}</code><br>
            Kliknij „Utwórz”, a potem skopiuj <strong>Identyfikator klienta</strong> i <strong>Tajny klucz klienta</strong> do pól poniżej.</li>
    </ol>
    @endif

    <form method="POST" action="{{ route('google.client') }}" class="grid cols-2" style="align-items:end">
        @csrf
        <div class="field" style="margin:0">
            <label>Identyfikator klienta (Client ID)</label>
            <input type="text" name="client_id" value="{{ old('client_id', $google->client_id) }}" placeholder="....apps.googleusercontent.com" autocomplete="off">
        </div>
        <div class="field" style="margin:0">
            <label>Tajny klucz klienta (Client secret) {{ $google->client_secret ? '— zapisany, zostaw puste, by nie zmieniać' : '' }}</label>
            <input type="password" name="client_secret" value="" autocomplete="new-password">
        </div>
        <div><button class="btn secondary" type="submit">Zapisz dane klienta</button></div>
    </form>

    <div class="row-actions" style="margin-top:16px">
        @if($google->hasClient())
            <form method="POST" action="{{ route('google.connect') }}">@csrf
                <button class="btn" type="submit">{{ $google->isConnected() ? 'Połącz ponownie z Google' : '5. Połącz z Google' }}</button>
            </form>
        @endif
        @if($google->isConnected())
            <form method="POST" action="{{ route('google.disconnect') }}">@csrf
                <button class="btn ghost" type="submit">Odłącz</button>
            </form>
            <span class="muted" style="font-size:13px">połączono {{ $google->connected_at?->setTimezone($tz)->format('d.m.Y H:i') }}</span>
        @endif
    </div>
    @if($google->hasClient() && ! $google->isConnected())
        <p class="muted" style="font-size:13px">Po kliknięciu wybierz konto Google. Jeśli pojawi się „Google nie zweryfikował tej aplikacji”, kliknij
            „Zaawansowane” → „Przejdź do NELTOOLS” — to Twoja własna aplikacja. Zaznacz oba uprawnienia i kliknij „Dalej”.</p>
    @endif

    @if($google->isConnected())
        <form method="POST" action="{{ route('google.targets') }}" style="margin-top:16px">
            @csrf
            @foreach($googleOptions['errors'] as $err)
                <p class="muted" style="font-size:13px;color:#ffbe4d">⚠ {{ $err }}</p>
            @endforeach
            <div class="grid cols-2">
                <div class="field">
                    <label>6. Konto Merchant Center (numer konta — widać go w prawym górnym rogu Merchant Center)</label>
                    @if(count($googleOptions['merchant']) > 0)
                        <select name="merchant_account_id">
                            <option value="">— nie używaj —</option>
                            @foreach($googleOptions['merchant'] as $m)
                                <option value="{{ $m['id'] }}" @selected($google->merchant_account_id === $m['id'])>{{ $m['name'] }} ({{ $m['id'] }})</option>
                            @endforeach
                        </select>
                    @else
                        <input type="text" name="merchant_account_id" value="{{ old('merchant_account_id', $google->merchant_account_id) }}" placeholder="np. 123456789">
                    @endif
                </div>
                <div class="field">
                    <label>7. Strona w Search Console</label>
                    <select name="search_console_site">
                        <option value="">— nie używaj —</option>
                        @foreach($googleOptions['sites'] as $site)
                            <option value="{{ $site }}" @selected($google->search_console_site === $site)>{{ $site }}</option>
                        @endforeach
                    </select>
                    @if(count($googleOptions['sites']) === 0)
                        <p class="muted" style="font-size:13px;margin:6px 0 0">Na tym koncie Google nie ma żadnej strony w Search Console. Dodaj nelhome.pl na
                            <a href="https://search.google.com/search-console" target="_blank" rel="noopener">search.google.com/search-console</a> albo połącz konto, które ją ma.</p>
                    @endif
                </div>
            </div>
            <p class="muted" style="font-size:13px">Przy pierwszym zapisie aplikacja jednorazowo rejestruje się w Merchant Center (wymóg Google dla odczytu raportów; potrzebne uprawnienia administratora konta).</p>
            <button class="btn secondary" type="submit">Zapisz wybór</button>
        </form>
    @endif
</details>

<details class="panel" id="ustawienia">
    <summary style="cursor:pointer"><strong>Ustawienia agenta</strong></summary>
    <form method="POST" action="{{ route('trends.settings') }}" style="margin-top:14px">
        @csrf
        <div class="grid cols-2">
            <div class="field">
                <label>Godziny raportu (czas polski, po przecinku)</label>
                <input type="text" name="report_times" value="{{ old('report_times', $settings->report_times) }}">
            </div>
            <div class="field">
                <label>E-mail na raport (puste = tylko panel)</label>
                <input type="email" name="email" value="{{ old('email', $settings->email) }}">
            </div>
        </div>
        <div class="field">
            <label class="toggle"><input type="checkbox" name="enabled" value="1" @checked($settings->enabled)> Automatyczne raporty włączone</label>
        </div>
        <div class="field">
            <label class="toggle"><input type="checkbox" name="google_trends_enabled" value="1" @checked($settings->google_trends_enabled)>
                Sprawdzaj Google Trends ({{ $settings->trends_per_run }} fraz na raport, po kolei w kółko)</label>
        </div>
        <div class="field">
            <label>Frazy do śledzenia w Google Trends (jedna w linii) — {{ count($settings->keywordList()) }} fraz</label>
            <textarea name="keywords" rows="10" style="width:100%">{{ old('keywords', $settings->keywords) }}</textarea>
        </div>
        <div class="row-actions">
            <button class="btn secondary" type="submit">Zapisz ustawienia</button>
        </div>
    </form>
    <form method="POST" action="{{ route('trends.testmail') }}" style="margin-top:12px" class="row-actions">@csrf
        <button class="btn ghost" type="submit">Wyślij ostatni raport e-mailem teraz (test)</button>
        <span class="muted" style="font-size:13px">Wysyłka poczty na serwerze: {{ $mailer }}{{ $mailFrom ? ', nadawca '.$mailFrom : '' }}</span>
    </form>
</details>

@if($pending)
<script>
    (function poll() {
        setTimeout(function () {
            fetch(@json(route('trends.status')), {headers: {'Accept': 'application/json'}})
                .then(r => r.json())
                .then(d => { if (!d.pending) { location.href = @json(route('trends.index')); } else { poll(); } })
                .catch(poll);
        }, 8000);
    })();
</script>
@endif
@endsection
