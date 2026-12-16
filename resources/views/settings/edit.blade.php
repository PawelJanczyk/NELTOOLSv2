@extends('layouts.app')
@section('title', 'Ustawienia')
@section('content')
<h1>Ustawienia</h1>
<p class="sub">Źródło CSV, ceny, marża, automat i konfiguracja Shopify</p>

<form method="POST" action="{{ route('settings.update') }}">
    @csrf
    @method('PUT')

    <div class="panel" style="border-color:var(--accent)">
        <h2 style="margin-top:0">Jak działają dwa tryby</h2>
        <p class="muted" style="margin:0;font-size:14px">
            <strong style="color:var(--text)">Produkty nowe</strong> (nie ma ich w sklepie) — tworzone z tytułem i opisem od AI,
            kolekcją, kategorią, SEO. To „import masowy". Włącz „Dodawaj nowe produkty" + AI poniżej.<br>
            <strong style="color:var(--text)">Produkty istniejące</strong> (już w sklepie) — AI ich NIE dotyka.
            Aktualizuje się tylko stan magazynowy (automatycznie) i ewentualnie cena (z progiem akceptacji).
            To „import codzienny". Przy codziennym automacie nowych produktów zwykle nie ma, więc koszt AI = 0.
        </p>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Źródło CSV</h2>
        <div class="field">
            <label>URL pliku CSV Songmics</label>
            <input type="url" name="csv_url" value="{{ old('csv_url', $settings->csv_url) }}" required>
        </div>
        <div class="field">
            <label>Pomijani dostawcy (Vendor w Shopify) — oddziel przecinkami</label>
            <input type="text" name="excluded_vendors" value="{{ old('excluded_vendors', $settings->excluded_vendors) }}" placeholder="vidaXL">
            <p class="muted" style="font-size:13px;margin:6px 0 0">
                Produkty tych dostawców są całkowicie pomijane — nie są aktualizowane ani zerowane.
                Dopasowanie ignoruje wielkość liter. vidaXL ma osobną automatyzację, więc trzymamy go tutaj.
            </p>
        </div>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Ceny i marża</h2>
        <div class="grid cols-3">
            <div class="field">
                <label>Rabat dostawcy (%)</label>
                <input type="number" step="0.01" name="supplier_discount_percent" id="f_discount"
                    value="{{ old('supplier_discount_percent', $settings->supplier_discount_percent) }}" required>
            </div>
            <div class="field">
                <label>Dodatkowa marża (%)</label>
                <input type="number" step="0.01" name="margin_percent" id="f_margin"
                    value="{{ old('margin_percent', $settings->margin_percent) }}" required>
            </div>
            <div class="field">
                <label>Zaokrąglanie</label>
                <select name="rounding_mode" id="f_rounding">
                    @foreach($roundingModes as $mode)
                        <option value="{{ $mode }}" @selected(old('rounding_mode', $settings->rounding_mode) === $mode)>
                            @switch($mode)
                                @case('none') bez zaokrąglenia @break
                                @case('ending_099') do końcówki .99 @break
                                @case('ending_499') do 4.99 / 9.99 @break
                                @case('ending_999') do 9.99 @break
                                @case('full_pln') do pełnych złotych @break
                            @endswitch
                        </option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="stat" style="margin-top:6px">
            <div class="muted" style="font-size:13px;margin-bottom:8px">Podgląd na żywo (cena bazowa CSV = 100 zł):</div>
            <div style="display:flex;gap:28px">
                <div>Cena zakupu po rabacie: <strong id="prev_purchase" class="num-mono">—</strong> zł</div>
                <div>Cena sklepu po marży: <strong id="prev_shop" class="num-mono" style="color:var(--green)">—</strong> zł</div>
            </div>
        </div>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Produkty istniejące i nowe</h2>
        <div class="grid cols-2">
            <div>
                <div class="field">
                    <label class="toggle"><input type="checkbox" name="update_stock_existing" value="1" @checked(old('update_stock_existing', $settings->update_stock_existing))> Aktualizuj stany istniejących produktów</label>
                </div>
                <div class="field">
                    <label>Ceny istniejących produktów</label>
                    <select name="price_mode_existing">
                        <option value="report_only" @selected($settings->price_mode_existing==='report_only')>tylko raport (nie zmieniaj)</option>
                        <option value="update" @selected($settings->price_mode_existing==='update')>aktualizuj ceny</option>
                    </select>
                </div>
                <div class="field">
                    <label>Próg promocji — spadek ceny (%)</label>
                    <input type="number" step="0.1" name="promo_drop_threshold" value="{{ old('promo_drop_threshold', $settings->promo_drop_threshold ?? 20) }}">
                    <p class="muted" style="font-size:13px;margin:6px 0 0">Gdy cena spadnie o więcej niż tyle %, produkt dostaje promocję: przekreśloną starą cenę (compare-at) i tag „promocja". Wzrost ceny zdejmuje promocję.</p>
                </div>
                <div class="field">
                    <label>Próg raportu dużych zmian (%)</label>
                    <input type="number" step="0.1" name="price_report_threshold" value="{{ old('price_report_threshold', $settings->price_report_threshold ?? 25) }}">
                    <p class="muted" style="font-size:13px;margin:6px 0 0">Zmiana ceny (w górę lub w dół) większa niż tyle % trafia do raportu w zakładce „Ceny" — tylko do wglądu, cena i tak wchodzi automatycznie.</p>
                </div>
            </div>
            <div>
                <div class="field">
                    <label class="toggle"><input type="checkbox" name="add_new_products" value="1" @checked(old('add_new_products', $settings->add_new_products))> Dodawaj nowe produkty</label>
                </div>
                <div class="field">
                    <label>Status nowych produktów</label>
                    <select name="new_product_status">
                        <option value="draft" @selected($settings->new_product_status==='draft')>draft (zawsze — bezpieczny start)</option>
                        <option value="active_if_stock" @selected($settings->new_product_status==='active_if_stock')>active jeśli gotowy (zdjęcie+cena+kategoria+stock>0)</option>
                    </select>
                </div>
                <div class="field">
                    <label>Limit nowych produktów na przebieg (0 = bez limitu)</label>
                    <input type="number" name="max_new_products_per_run" value="{{ old('max_new_products_per_run', $settings->max_new_products_per_run) }}">
                    <p class="muted" style="font-size:13px;margin:6px 0 0">Ustaw np. 5, żeby bezpiecznie przetestować pierwszą partię. Reszta poczeka na kolejny przebieg.</p>
                </div>
                <div class="field">
                    <label class="toggle"><input type="checkbox" name="allow_active_publish" value="1" @checked(old('allow_active_publish', $settings->allow_active_publish))> <strong>Zezwól na publikację (active)</strong></label>
                    <p class="muted" style="font-size:13px;margin:6px 0 0">Bezpiecznik. Dopóki wyłączone, WSZYSTKIE nowe produkty są draftami — niezależnie od ustawienia powyżej. Włącz dopiero, gdy sprawdzisz jakość i chcesz publikować.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Produkty zniknięte z CSV</h2>
        <div class="grid cols-3">
            <div class="field">
                <label class="toggle"><input type="checkbox" name="set_stock_zero_for_missing" value="1" @checked(old('set_stock_zero_for_missing', $settings->set_stock_zero_for_missing))> Ustaw stock 0 dla brakujących</label>
            </div>
            <div class="field">
                <label>Archiwizuj po ilu dniach braku</label>
                <input type="number" name="archive_missing_after_days" value="{{ old('archive_missing_after_days', $settings->archive_missing_after_days) }}">
            </div>
            <div class="field">
                <label class="toggle"><input type="checkbox" name="archive_missing_auto" value="1" @checked(old('archive_missing_auto', $settings->archive_missing_auto))> Archiwizuj automatycznie</label>
            </div>
        </div>
        <p class="muted" style="margin:0;font-size:13px">Bezpieczna logika: brak w CSV → stock 0, po X dniach → archiwizacja. Chroni Google Merchant Center przed nagłym znikaniem produktów.</p>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Automat (harmonogram)</h2>
        <div class="grid cols-3">
            <div class="field">
                <label class="toggle"><input type="checkbox" name="schedule_enabled" value="1" @checked(old('schedule_enabled', $settings->schedule_enabled))> Automat włączony</label>
            </div>
            <div class="field">
                <label>Godzina 1</label>
                <input type="time" name="schedule_time_1" value="{{ old('schedule_time_1', $settings->schedule_time_1) }}">
            </div>
            <div class="field">
                <label>Godzina 2 (opcjonalnie)</label>
                <input type="time" name="schedule_time_2" value="{{ old('schedule_time_2', $settings->schedule_time_2) }}">
            </div>
        </div>
        <p class="muted" style="margin:0;font-size:13px">Wymaga crona na serwerze: <code>* * * * * cd /home/joniu/apps/... && php artisan schedule:run</code></p>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">Kategorie, kolekcje i SEO</h2>
        <div class="grid cols-3">
            <div class="field">
                <label class="toggle"><input type="checkbox" name="create_collections" value="1" @checked(old('create_collections', $settings->create_collections))> Twórz kolekcje z kategorii</label>
            </div>
            <div class="field">
                <label class="toggle"><input type="checkbox" name="auto_taxonomy" value="1" @checked(old('auto_taxonomy', $settings->auto_taxonomy))> Auto-kategoria taksonomii Shopify</label>
            </div>
            <div class="field">
                <label class="toggle"><input type="checkbox" name="save_seo_meta" value="1" @checked(old('save_seo_meta', $settings->save_seo_meta))> Zapisuj meta SEO (z AI)</label>
            </div>
        </div>
        <div class="field">
            <label>Notka o terminie dostawy (doklejana do opisu, drobnym tekstem)</label>
            <input type="text" name="delivery_note" value="{{ old('delivery_note', $settings->delivery_note) }}" placeholder="Przybliżony termin dostawy: 5 dni roboczych.">
            <p class="muted" style="font-size:13px;margin:6px 0 0">Zostaw puste, jeśli nie chcesz doklejać. Kolekcje tworzą się automatycznie z kategorii pliku; taksonomia to kategoria Google/Shopify (ważna dla Merchant Center).</p>
        </div>
        <div class="field">
            <label>Kanały sprzedaży dla nowych produktów (nazwy po przecinku)</label>
            <input type="text" name="sales_channels" value="{{ old('sales_channels', $settings->sales_channels) }}" placeholder="Sklep online,Shop,Google & YouTube,Facebook & Instagram">
            <p class="muted" style="font-size:13px;margin:6px 0 0">Na tych kanałach publikowane są nowe produkty ACTIVE. Nazwy muszą dokładnie odpowiadać kanałom w Shopify. Puste = wszystkie dostępne.</p>
        </div>
        <div class="field">
            <label class="toggle"><input type="checkbox" name="draft_missing_products" value="1" @checked(old('draft_missing_products', $settings->draft_missing_products ?? true))> Sieroty (znikłe z pliku) ustawiaj jako wersja robocza (draft)</label>
            <p class="muted" style="font-size:13px;margin:6px 0 0">Gdy włączone, produkty których nie ma już w pliku dostają stan 0 i są chowane ze sklepu (draft). Wykluczeni dostawcy (vidaXL, www.NELHOME.pl) są pomijani.</p>
        </div>
        <div class="field">
            <label class="toggle"><input type="checkbox" name="auto_activate_drafts" value="1" @checked(old('auto_activate_drafts', $settings->auto_activate_drafts ?? true))> Szkice z towarem włączaj automatycznie do sprzedaży</label>
            <label style="margin-top:8px">…gdy stan w pliku jest większy niż (szt.)</label>
            <input type="number" name="auto_activate_above" min="0" value="{{ old('auto_activate_above', $settings->auto_activate_above ?? 3) }}" style="max-width:120px">
            <p class="muted" style="font-size:13px;margin:6px 0 0">Przy każdej synchronizacji szkic Songmics, który ma w pliku więcej sztuk niż ten próg, staje się aktywny i trafia na kanały sprzedaży z pola wyżej. Pomijane są produkty bez zdjęć oraz możliwe duplikaty (ten sam kod EAN co inny produkt). Produkty zarchiwizowane nie są ruszane.</p>
        </div>
    </div>

    <div class="panel">
        <h2 style="margin-top:0">AI — tytuły i opisy</h2>
        <p class="muted" style="margin-top:0;font-size:13px">
            AI czyta produkt i pisze sensowny polski tytuł oraz sformatowany opis (akapit + wypunktowane dane techniczne),
            naprawiając zepsute tłumaczenia z pliku. Marka NELHOME.pl doklejana zawsze. Model:
            <strong>{{ config('neltools.openai.model') }}</strong>. Status klucza:
            @if(config('neltools.openai.api_key'))<span class="badge existing">✓ ustawiony</span>@else<span class="badge invalid">✗ brak OPENAI_API_KEY</span>@endif
        </p>
        <div class="grid cols-2">
            <div class="field">
                <label class="toggle"><input type="checkbox" name="ai_titles_enabled" value="1" @checked(old('ai_titles_enabled', $settings->ai_titles_enabled))> AI generuje tytuły</label>
            </div>
            <div class="field">
                <label class="toggle"><input type="checkbox" name="ai_descriptions_enabled" value="1" @checked(old('ai_descriptions_enabled', $settings->ai_descriptions_enabled))> AI generuje opisy (+ meta SEO)</label>
            </div>
        </div>
        <p class="muted" style="font-size:13px;margin:0">
            Szacowany koszt pełnego przebiegu (~{{ number_format(4074) }} nowych produktów):
            <strong>~{{ number_format(app(\App\Services\AiContentService::class)->estimateCostPln(4074), 2) }} zł</strong>.
            Przy aktualizacjach (kilka nowych dziennie) to grosze. Testuj najpierw na małym limicie powyżej.
        </p>
    </div>

    <div class="row-actions">
        <button type="submit" class="btn">Zapisz ustawienia</button>
    </div>
</form>

<div class="panel" style="margin-top:18px">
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

<script>
const P = 100;
function fmt(n){ return Number(n).toFixed(2); }
async function preview(){
    const body = new URLSearchParams({
        price: P,
        discount: document.getElementById('f_discount').value || 0,
        margin: document.getElementById('f_margin').value || 0,
        rounding: document.getElementById('f_rounding').value,
    });
    try {
        const res = await fetch('{{ route('settings.preview') }}', {
            method: 'POST',
            headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Content-Type': 'application/x-www-form-urlencoded'},
            body
        });
        const d = await res.json();
        document.getElementById('prev_purchase').textContent = fmt(d.purchase);
        document.getElementById('prev_shop').textContent = fmt(d.shop);
    } catch(e){}
}
['f_discount','f_margin','f_rounding'].forEach(id =>
    document.getElementById(id).addEventListener('input', preview));
preview();
</script>
@endsection
