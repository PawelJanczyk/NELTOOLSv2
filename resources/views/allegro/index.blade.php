@extends('layouts.app')
@section('title', 'Allegro')
@section('content')
@php
    $zl = fn ($v) => $v === null ? '—' : number_format($v, 2, ',', ' ').' zł';
    $when = fn ($d) => $d ? $d->copy()->setTimezone('Europe/Warsaw')->format('d.m H:i') : '—';
    $label = function ($o) {
        return match (true) {
            $o->status === 'queued' => ['possible_match', $o->publish_as === 'ENDED' ? 'Kończę…' : 'W kolejce…'],
            $o->status === 'matching' => ['possible_match', 'Szukam w katalogu…'],
            $o->status === 'no_match' => ['missing_from_csv', 'Brakuje danych'],
            $o->status === 'ready' && $o->verified === false => ['invalid', 'Do sprawdzenia'],
            $o->status === 'error' => ['invalid', 'Błąd'],
            $o->status === 'ready' => ['new', 'Gotowy do wystawienia'],
            $o->allegro_status === 'ACTIVE' => ['existing', 'Aktywna'],
            $o->allegro_status === 'ACTIVATING' => ['possible_match', 'Aktywuje się'],
            $o->allegro_status === 'ENDED' && $o->ended_by === 'EMPTY_STOCK' => ['no_stock', 'Wstrzymana (brak towaru)'],
            $o->allegro_status === 'ENDED' => ['no_stock', 'Zakończona'],
            isset($o->product_data['product']['name']) && ! $o->message => ['possible_match', 'Allegro sprawdza nowy produkt'],
            default => ['missing_from_csv', 'Szkic na Allegro'],
        };
    };
@endphp
<style>
    .al-table td { vertical-align: top; } .al-table .num-mono { white-space: nowrap; }
    .al-table img { width: 52px; height: 52px; object-fit: contain; background: #fff; border-radius: 6px; }
    .al-table input[type=number] { width: 92px; padding: 6px 8px; }
    .al-msg { color: #ffbe4d; font-size: 12px; white-space: pre-line; margin-top: 4px; max-width: 420px; }
    textarea { width: 100%; background: var(--panel2); border: 1px solid var(--border); color: var(--text); border-radius: 8px; padding: 10px 12px; font: 14px/1.5 inherit; }
    code { background: var(--panel2); padding: 2px 6px; border-radius: 5px; user-select: all; }
    .al-scroll { overflow-x: auto; }
</style>

<h1>Allegro</h1>
<p class="sub">Wybrane produkty ze sklepu na Allegro, z własną ceną. Stany i ceny idą ze sklepu na Allegro, a zamówienia z Allegro do Shopify.</p>
@if($sandbox)<div class="banner-dry">Tryb testowy: panel łączy się ze środowiskiem próbnym Allegro (Sandbox), a nie z prawdziwym.</div>@endif
@if($s->last_error)<div class="flash err">{{ $s->last_error }}</div>@endif

<h2 id="polaczenie">1. Połączenie</h2>
<div class="panel">
    @if($s->isConnected())
        <div class="row-actions">
            <span class="badge existing">Połączono</span> <strong>{{ $s->account_login }}</strong>
            <form method="POST" action="{{ route('allegro.disconnect') }}">@csrf<button class="btn ghost">Odłącz</button></form>
        </div>
    @else
        <ol style="margin-top:0;padding-left:20px">
            <li>Załóż na Allegro konto firmowe i dokończ jego aktywację.</li>
            <li>Wejdź na <a href="https://apps.developer.allegro.pl/" target="_blank" rel="noopener">apps.developer.allegro.pl</a>, zaloguj się tym kontem i zarejestruj nową aplikację.</li>
            <li>Nazwa: <code>{{ $appName }}</code>. Poziom dostępu: prywatna. Rodzaj: aplikacja z dostępem do przeglądarki.</li>
            <li>Adres przekierowania (redirect URI): <code>{{ $redirectUri }}</code></li>
            <li>Uprawnienia: odczyt danych konta, odczyt i zapis ofert, odczyt ustawień sprzedaży, odczyt zamówień.</li>
            <li>Skopiuj Client ID i Client Secret i wklej tutaj:</li>
        </ol>
        <form method="POST" action="{{ route('allegro.client') }}">@csrf
            <div class="grid cols-2">
                <div class="field"><label>Client ID</label><input type="text" name="client_id" value="{{ old('client_id', $s->client_id) }}" autocomplete="off" required></div>
                <div class="field"><label>Client Secret</label><input type="password" name="client_secret" autocomplete="new-password" placeholder="{{ $s->client_secret ? 'zapisany — wpisz tylko, żeby zmienić' : '' }}"></div>
            </div>
            <button class="btn secondary">Zapisz</button>
        </form>
        @if($s->hasClient())
            <form method="POST" action="{{ route('allegro.connect') }}" style="margin-top:14px">@csrf<button class="btn">Połącz z Allegro</button></form>
        @endif
    @endif
</div>

<h2 id="ustawienia">2. Ustawienia ofert</h2>
@foreach($options['errors'] as $err)<div class="flash err">{{ $err }}</div>@endforeach
<form method="POST" action="{{ route('allegro.settings') }}" class="panel">@csrf
    <div class="grid cols-4">
        <div class="field"><label>Cena na Allegro wyższa o (%)</label><input type="number" step="0.1" name="price_percent" value="{{ old('price_percent', $s->price_percent) }}"></div>
        <div class="field"><label>Zaokrąglenie</label>
            <select name="rounding_mode">
                @foreach(['none' => 'bez zaokrąglenia', 'ending_099' => 'do ,99', 'ending_499' => 'do 4,99 / 9,99', 'ending_999' => 'do 9,99', 'full_pln' => 'do pełnych złotych'] as $k => $v)
                    <option value="{{ $k }}" @selected(old('rounding_mode', $s->rounding_mode) === $k)>{{ $v }}</option>
                @endforeach
            </select></div>
        <div class="field"><label>Zapas bezpieczeństwa (szt.)</label><input type="number" min="0" name="stock_reserve" value="{{ old('stock_reserve', $s->stock_reserve) }}"></div>
        <div class="field"><label>Czas wysyłki</label>
            <select name="handling_time">
                @foreach(\App\Http\Controllers\AllegroController::HANDLING as $k => $v)<option value="{{ $k }}" @selected(old('handling_time', $s->handling_time) === $k)>{{ $v }}</option>@endforeach
            </select></div>
    </div>
    <p class="muted" style="margin-top:0">Zapas: przy 5 szt. w sklepie i zapasie 2 na Allegro pokażą się 3. Chroni przed sprzedażą towaru, którego dostawca już nie ma.</p>
    <div class="grid cols-3">
        @foreach([['shipping_rates_id', 'Cennik dostawy', 'shipping'], ['return_policy_id', 'Warunki zwrotów', 'returns'], ['implied_warranty_id', 'Warunki reklamacji', 'warranties']] as [$field, $name, $key])
            <div class="field"><label>{{ $name }}</label>
                <select name="{{ $field }}">
                    <option value="">domyślny z konta Allegro</option>
                    @foreach($options[$key] as $id => $n)<option value="{{ $id }}" @selected(old($field, $s->$field) === (string) $id)>{{ $n }}</option>@endforeach
                    @if($s->$field && ! isset($options[$key][$s->$field]))<option value="{{ $s->$field }}" selected>zapisany wcześniej</option>@endif
                </select></div>
        @endforeach
    </div>
    <div class="grid cols-2">
        <div class="field"><label>Zdjęcia i opis</label>
            <select name="content_source">
                <option value="shop" @selected(old('content_source', $s->content_source) === 'shop')>z mojego sklepu (bez wzmianek o NELHOME i linków)</option>
                <option value="catalog" @selected(old('content_source', $s->content_source) === 'catalog')>z katalogu Allegro</option>
            </select></div>
        <div class="field"><label>VAT w zamówieniach przenoszonych do Shopify (%)</label><input type="number" step="0.1" name="vat_percent" value="{{ old('vat_percent', $s->vat_percent) }}"></div>
    </div>
    <h3>Bezpieczeństwo produktu (wymagane przez Allegro)</h3>
    <p class="muted">Dane producenta dodajesz raz na swoim koncie Allegro, a tutaj wybierasz je z listy. Osoba odpowiedzialna jest potrzebna, gdy producent ma siedzibę poza UE.</p>
    @foreach(\App\Http\Controllers\AllegroController::SUPPLIERS as $key => $name)
        @php($g = $s->gpsrFor($key))
        <div class="grid cols-2">
            @foreach([['producer', 'Producent', 'producers'], ['person', 'Osoba odpowiedzialna w UE', 'persons']] as [$f, $n, $opt])
                <div class="field"><label>{{ $name }}: {{ $n }}</label>
                    <select name="gpsr[{{ $key }}][{{ $f }}]">
                        <option value="">— nie wybrano —</option>
                        @foreach($options[$opt] as $id => $label2)<option value="{{ $id }}" @selected(old("gpsr.$key.$f", $g[$f]) === (string) $id)>{{ $label2 }}</option>@endforeach
                        @if($g[$f] && ! isset($options[$opt][$g[$f]]))<option value="{{ $g[$f] }}" selected>zapisany wcześniej</option>@endif
                    </select></div>
            @endforeach
        </div>
        <div class="field"><label>{{ $name }}: informacje o bezpieczeństwie{{ $g['safety'] ? '' : ' (propozycja — przeczytaj, popraw i zapisz)' }}</label>
            <textarea name="gpsr[{{ $key }}][safety]" rows="4" maxlength="5000">{{ old("gpsr.$key.safety", $g['safety'] ?? \App\Http\Controllers\AllegroController::SAFETY_HINT) }}</textarea></div>
    @endforeach
    <button class="btn">Zapisz ustawienia</button>
</form>

<h2 id="produkty">3. Produkty</h2>
<div class="panel">
    <div class="row-actions"><a class="btn" href="{{ route('allegro.browse') }}">Wybierz produkty ze sklepu</a><a class="btn secondary" href="{{ route('allegro.foreign') }}">Sprzedaż za granicą</a><span class="muted">Lista ze zdjęciami, z podziałem na kategorie.</span></div>
    <details style="margin-top:14px" @if(old('skus')) open @endif><summary class="muted" style="cursor:pointer">Albo wklej numery SKU</summary>
    <form method="POST" action="{{ route('allegro.products.add') }}" style="margin-top:10px">@csrf
        <label>Numery oddzielone spacją, przecinkiem lub nową linią</label>
        <textarea name="skus" rows="2" placeholder="LBS15BX, HSR429B01" required>{{ old('skus') }}</textarea>
        <button class="btn secondary" style="margin-top:10px">Dodaj</button>
    </form></details>
</div>
@if($offers->isNotEmpty())
<div class="panel">
    <form method="POST" action="{{ route('allegro.products.bulk') }}" id="al-bulk">@csrf</form>
    <div class="row-actions" style="margin-bottom:14px">
        <button class="btn secondary" form="al-bulk" name="action" value="draft">Utwórz szkice na Allegro</button>
        <button class="btn" form="al-bulk" name="action" value="publish">Wystaw na Allegro</button>
        <button class="btn ghost" form="al-bulk" name="action" value="end">Zakończ oferty</button>
        <button class="btn ghost" form="al-bulk" name="action" value="rematch">Szukaj w katalogu ponownie</button>
        <button class="btn ghost" form="al-bulk" name="action" value="remove">Usuń z listy</button>
    </div>
    <p class="muted">{{ $s->auto_enabled ? 'Automat jest włączony: dodane i sprawdzone produkty wystawia sam. ' : '' }}Szkicu nie widzą kupujący: możesz go obejrzeć i poprawić na Allegro. „Wystaw” publikuje ofertę od razu.</p>
    @php($groups = $offers->mapWithKeys(fn ($o) => [$o->id => $o->group($stocks[$o->id])]))
    <div class="pill-filter" id="al-filter">
        @foreach(['' => 'Wszystkie', 'live' => 'Aktywne', 'fix' => 'Wymagają uwagi', 'wait' => 'Czekają na towar', 'busy' => 'W toku i pozostałe'] as $k => $name)
            <a href="#produkty" data-group="{{ $k }}" class="{{ $k === '' ? 'active' : '' }}">{{ $name }} ({{ $k === '' ? $offers->count() : $groups->filter(fn ($g) => $g === $k)->count() }})</a>
        @endforeach
    </div>
    @php($stopped = $offers->filter(fn ($o) => ! $o->allegro_offer_id && $groups[$o->id] === 'fix')->count())
    @if($stopped)<p style="margin-top:0"><a class="btn" href="{{ route('allegro.review') }}">Zatrzymane produkty ({{ $stopped }}): sprawdź wszystkie naraz</a></p>@endif
    <div class="al-scroll">
    <table class="al-table">
        <thead><tr>
            <th><input type="checkbox" onclick="document.querySelectorAll('.al-pick').forEach(c => c.checked = this.checked && ! c.closest('tr').hidden)" aria-label="Zaznacz wszystkie"></th>
            <th></th><th>Produkt</th><th>Sklep</th><th>Allegro</th><th>Własny % albo stała cena</th><th>Status</th>
        </tr></thead>
        <tbody>
        @foreach($offers as $o)
            @php([$cls, $txt] = $label($o))
            <tr data-group="{{ $groups[$o->id] }}" id="oferta-{{ $o->id }}" style="scroll-margin-top:70px">
                <td><input type="checkbox" class="al-pick" form="al-bulk" name="ids[]" value="{{ $o->id }}" aria-label="Zaznacz {{ $o->sku }}"></td>
                <td>@if($o->image)<img src="{{ $o->image }}" alt="" loading="lazy">@endif</td>
                <td>
                    <strong>{{ $o->title }}</strong><br><span class="muted">{{ $o->sku }} · EAN {{ $o->ean ?: 'brak' }}</span>
                    @php($cand = collect($o->candidates ?? [])->firstWhere('id', $o->product_id))
                    @if($cand)<br><span class="muted">W katalogu Allegro: {{ $cand['name'] }}{{ $cand['category'] ? ' ('.$cand['category'].')' : '' }}</span>@endif
                    @if(! $o->product_id && isset($o->product_data['category']))<br><span class="muted">Nowy produkt na Allegro ({{ $o->product_data['category'] }})</span>@endif
                </td>
                <td class="num-mono">{{ $zl($o->shop_price) }}<br><span class="muted">{{ $o->shop_stock }} szt.</span></td>
                <td class="num-mono"><strong>{{ $zl($prices[$o->id]) }}</strong><br><span class="muted">{{ $stocks[$o->id] }} szt.</span><br><a href="{{ \App\Models\AllegroOffer::marketUrl($o->ean ?: $o->sku) }}" target="_blank" rel="noopener noreferrer">ceny innych</a></td>
                <td>
                    <form method="POST" action="{{ route('allegro.products.update', $o) }}">@csrf
                        <div class="row-actions" style="flex-wrap:nowrap">
                            <input type="number" step="0.1" name="price_percent" value="{{ $o->price_percent }}" placeholder="{{ $s->price_percent }} %" aria-label="Procent">
                            <input type="number" step="0.01" name="fixed_price" value="{{ $o->fixed_price }}" placeholder="zł" aria-label="Stała cena">
                            <button class="btn ghost" style="padding:6px 10px">Zapisz</button>
                        </div>
                        @if(count($o->candidates ?? []) > 1 && ! $o->allegro_offer_id)
                            <select name="product_id" style="margin-top:6px" aria-label="Produkt z katalogu Allegro">
                                @foreach($o->candidates as $c)<option value="{{ $c['id'] }}" @selected($c['id'] === $o->product_id)>{{ $c['name'] }}</option>@endforeach
                            </select>
                        @endif
                    </form>
                </td>
                <td>
                    <span class="badge {{ $cls }}">{{ $txt }}</span>
                    @if($o->isLive())<br><a href="{{ $o->offerUrl() }}" target="_blank" rel="noopener">zobacz ofertę</a>@endif
                    @if($o->message)<div class="al-msg">{{ $o->message }}</div>@endif
                    @if($o->status !== 'queued' && in_array($groups[$o->id], ['fix', 'wait'], true))<a class="btn secondary" style="padding:5px 12px;margin-top:6px" href="{{ route('allegro.products.fix', $o) }}">Napraw</a>@endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</div>
<script>
    document.querySelectorAll('#al-filter a').forEach(a => a.addEventListener('click', e => {
        e.preventDefault();
        document.querySelectorAll('#al-filter a').forEach(x => x.classList.toggle('active', x === a));
        document.querySelectorAll('tr[data-group]').forEach(r => {
            r.hidden = a.dataset.group !== '' && r.dataset.group !== a.dataset.group;
            if (r.hidden) r.querySelector('.al-pick').checked = false; // ukryte wiersze nie biorą udziału w akcjach
        });
    }));
</script>
@endif

<h2 id="automat">4. Automat</h2>
<div class="panel">
    <form method="POST" action="{{ route('allegro.automation') }}">@csrf
        <label class="toggle"><input type="checkbox" name="auto_enabled" value="1" @checked($s->auto_enabled)> Sam wystawiaj produkty dodane do listy, od razu publicznie</label>
        <p class="muted" style="margin-top:0">Panel dopasowuje produkt z katalogu Allegro albo zakłada nowy, uzupełnia parametry z opisu w sklepie i pomija zdjęcia z napisami. Produkty bez towaru czekają na dostawę, a gdy czegoś brakuje albo katalog się nie zgadza, powód jest przy produkcie.</p>
        <label class="toggle"><input type="checkbox" name="sync_enabled" value="1" @checked($s->sync_enabled)> Co 15 minut wysyłaj na Allegro zmienione stany i ceny ze sklepu</label>
        <label class="toggle"><input type="checkbox" name="orders_enabled" value="1" @checked($s->orders_enabled)> Co 15 minut przenoś nowe zamówienia z Allegro do Shopify (z tagiem „allegro”)</label>
        <button class="btn">Zapisz</button>
    </form>
    <div class="row-actions" style="margin-top:16px">
        <form method="POST" action="{{ route('allegro.sync') }}">@csrf<button class="btn secondary">Aktualizuj teraz</button></form>
        <span class="muted">{{ $s->requested_at ? 'Czeka na serwer (do minuty).' : 'Ostatnio: '.$when($s->last_run_at) }}</span>
    </div>
    @if($s->last_run_message)<p class="muted" style="white-space:pre-line;margin-bottom:0">{{ $s->last_run_message }}</p>@endif
</div>

<h2 id="zamowienia">5. Zamówienia z Allegro</h2>
<div class="panel">
    @if($orders->isEmpty())
        <p class="muted" style="margin:0">Nie ma jeszcze przeniesionych zamówień. Panel przenosi opłacone i za pobraniem, kupione po włączeniu automatu.</p>
    @else
        <div class="al-scroll"><table class="al-table">
            <thead><tr><th>Kupione</th><th>Produkty</th><th>Kwota</th><th>Shopify</th><th>Status</th></tr></thead>
            <tbody>
            @foreach($orders as $z)
                <tr>
                    <td>{{ $when($z->bought_at) }}</td>
                    <td>@foreach($z->items ?? [] as $i){{ $i['qty'] }} × {{ $i['name'] }}<br>@endforeach</td>
                    <td class="num-mono">{{ $zl($z->total) }}</td>
                    <td>@if($z->adminUrl())<a href="{{ $z->adminUrl() }}" target="_blank" rel="noopener">{{ $z->shopify_order_name ?: 'otwórz' }}</a>@else — @endif</td>
                    <td>
                        @php([$c, $t] = ['created' => ['existing', 'W Shopify'], 'cancelled' => ['invalid', 'Anulowane'], 'error' => ['invalid', 'Błąd — ponowię'], 'creating' => ['possible_match', 'W toku']][$z->status])
                        <span class="badge {{ $c }}">{{ $t }}</span>
                        @if($z->message)<div class="al-msg">{{ $z->message }}</div>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</div>
@endsection
