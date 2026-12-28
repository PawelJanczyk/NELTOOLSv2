<?php

namespace App\Http\Controllers;

use App\Models\AllegroOffer;
use App\Models\AllegroOrder;
use App\Models\AllegroSetting;
use App\Services\Allegro\AllegroClient;
use App\Services\Allegro\AllegroOfferService;
use App\Services\Allegro\AllegroProductBuilder;
use App\Services\Allegro\AllegroShopBrowser;
use App\Services\PriceCalculator;
use App\Services\ShopifyClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class AllegroController extends Controller
{
    private const OPTIONS_CACHE = 'neltools:allegro_options_v3';

    public const HANDLING = ['PT24H' => '24 godziny', 'P2D' => '2 dni', 'P3D' => '3 dni', 'P4D' => '4 dni', 'P5D' => '5 dni', 'P7D' => '7 dni', 'P10D' => '10 dni', 'P14D' => '14 dni'];

    public const SUPPLIERS = ['songmics' => 'Songmics / Vasagle', 'dropxl' => 'DropXL'];

    public const SAFETY_HINT = 'Przed montażem i użyciem przeczytaj instrukcję i zachowaj ją na przyszłość. Montaż powinna wykonać osoba dorosła. Małe elementy i folie trzymaj z dala od dzieci (ryzyko zadławienia i uduszenia). Meble i wieszaki przymocuj do ściany, jeśli przewiduje to instrukcja (ryzyko przewrócenia). Nie przekraczaj dopuszczalnego obciążenia. Regularnie sprawdzaj dokręcenie śrub.';

    public function index(AllegroClient $client, AllegroOfferService $service): View
    {
        $s = AllegroSetting::current();
        $offers = AllegroOffer::orderBy('title')->get();

        return view('allegro.index', [
            's' => $s,
            'offers' => $offers,
            'prices' => $offers->mapWithKeys(fn ($o) => [$o->id => $service->price($o, $s)]),
            'stocks' => $offers->mapWithKeys(fn ($o) => [$o->id => $service->stock($o, $s)]),
            'orders' => AllegroOrder::latest('bought_at')->limit(50)->get(),
            'options' => $this->options($client, $s),
            'redirectUri' => $client->redirectUri(),
            'appName' => config('neltools.allegro.app_name'),
            'sandbox' => config('neltools.allegro.sandbox'),
        ]);
    }

    public function saveClient(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:191'],
            'client_secret' => ['nullable', 'string', 'max:255'],
        ], [], ['client_id' => 'Client ID', 'client_secret' => 'Client Secret']);
        $s = AllegroSetting::current();
        $id = trim($data['client_id']);
        $secret = trim((string) ($data['client_secret'] ?? ''));
        if ($secret === '' && (! $s->client_secret || $id !== $s->client_id)) {
            return $this->back('polaczenie')->withErrors(['client_secret' => 'Wklej też Client Secret.']);
        }
        $changed = $id !== (string) $s->client_id;
        $s->update(['client_id' => $id] + ($secret !== '' ? ['client_secret' => $secret] : [])
            + ($changed ? ['refresh_token' => null, 'access_token' => null, 'connected_at' => null, 'account_login' => null] : []));

        return $this->back('polaczenie')->with('status', 'Zapisano dane aplikacji. Teraz kliknij „Połącz z Allegro”.');
    }

    public function connect(Request $request, AllegroClient $client): RedirectResponse
    {
        $s = AllegroSetting::current();
        if (! $s->hasClient()) {
            return $this->back('polaczenie')->withErrors(['allegro' => 'Najpierw wklej Client ID i Client Secret.']);
        }
        $state = Str::random(40);
        $request->session()->put('allegro_oauth_state', $state);

        return redirect()->away($client->authUrl($s, $state));
    }

    public function callback(Request $request, AllegroClient $client): RedirectResponse
    {
        $expected = (string) $request->session()->pull('allegro_oauth_state', '');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('state'))) {
            return $this->back('polaczenie')->withErrors(['allegro' => 'Logowanie do Allegro wygasło lub zostało przerwane — kliknij „Połącz z Allegro” jeszcze raz.']);
        }
        if ($request->filled('error')) {
            return $this->back('polaczenie')->withErrors(['allegro' => 'Allegro: nie udzielono dostępu ('.$request->query('error').').']);
        }
        try {
            $client->exchangeCode(AllegroSetting::current(), (string) $request->query('code'));
        } catch (Throwable $e) {
            return $this->back('polaczenie')->withErrors(['allegro' => $e->getMessage()]);
        }
        Cache::forget(self::OPTIONS_CACHE);

        return $this->back('ustawienia')->with('status', 'Połączono z Allegro. Sprawdź teraz ustawienia ofert.');
    }

    public function disconnect(AllegroClient $client): RedirectResponse
    {
        $client->disconnect(AllegroSetting::current());
        Cache::forget(self::OPTIONS_CACHE);

        return $this->back('polaczenie')->with('status', 'Odłączono konto Allegro. Wystawione oferty zostały na Allegro bez zmian.');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'price_percent' => ['required', 'numeric', 'between:-50,300'],
            'rounding_mode' => ['required', Rule::in(PriceCalculator::ROUNDING_MODES)],
            'stock_reserve' => ['required', 'integer', 'between:0,1000'],
            'vat_percent' => ['required', 'numeric', 'between:0,30'],
            'content_source' => ['required', Rule::in(['shop', 'catalog'])],
            'handling_time' => ['required', Rule::in(array_keys(self::HANDLING))],
            'shipping_rates_id' => ['nullable', 'string', 'max:64'],
            'return_policy_id' => ['nullable', 'string', 'max:64'],
            'implied_warranty_id' => ['nullable', 'string', 'max:64'],
            'gpsr' => ['array:'.implode(',', array_keys(self::SUPPLIERS))],
            'gpsr.*.producer' => ['nullable', 'string', 'max:64'],
            'gpsr.*.person' => ['nullable', 'string', 'max:64'],
            'gpsr.*.safety' => ['nullable', 'string', 'max:5000'],
        ], [], ['price_percent' => 'procent', 'stock_reserve' => 'zapas', 'vat_percent' => 'VAT']);
        AllegroSetting::current()->update($data);

        return $this->back('ustawienia')->with('status', 'Zapisano ustawienia. Nowe ceny trafią na Allegro przy najbliższej aktualizacji.');
    }

    public function saveAutomation(Request $request, ShopifyClient $shopify, AllegroProductBuilder $builder): RedirectResponse
    {
        $s = AllegroSetting::current();
        $sync = $request->boolean('sync_enabled');
        $orders = $request->boolean('orders_enabled');
        $auto = $request->boolean('auto_enabled');
        if (($sync || $orders || $auto) && ! $s->isConnected()) {
            return $this->back('automat')->withErrors(['allegro' => 'Najpierw połącz konto Allegro.']);
        }
        if ($auto && ! $builder->isConfigured()) {
            return $this->back('automat')->withErrors(['allegro' => 'Automatyczne wystawianie potrzebuje klucza OpenAI na serwerze (OPENAI_API_KEY).']);
        }
        if ($orders && ! $s->orders_enabled) {
            try {
                if (! $shopify->hasScope('write_orders') || ! $shopify->hasScope('read_orders')) {
                    return $this->back('automat')->withErrors(['allegro' => 'Aplikacja w Shopify nie ma jeszcze uprawnień do zamówień. Dodaj jej write_orders i read_orders, zainstaluj ponownie i spróbuj jeszcze raz.']);
                }
            } catch (Throwable $e) {
                return $this->back('automat')->withErrors(['allegro' => 'Nie udało się sprawdzić uprawnień w Shopify: '.$e->getMessage()]);
            }
        }
        // Po włączeniu przenosimy tylko zamówienia kupione od tej chwili.
        if ($auto && ! $s->auto_enabled) {
            // niewystawione jeszcze produkty przechodzą sprawdzenie od nowa, zanim automat je wystawi
            AllegroOffer::whereNull('allegro_offer_id')->whereIn('status', ['ready', 'no_match', 'error'])->update(['status' => 'matching', 'message' => null]);
        }
        $s->update(['sync_enabled' => $sync, 'orders_enabled' => $orders, 'auto_enabled' => $auto]
            + ($orders && ! $s->orders_enabled ? ['orders_since' => now(), 'orders_checked_at' => null] : []));

        return $this->back('automat')->with('status', 'Zapisano.');
    }

    public function requestSync(): RedirectResponse
    {
        $s = AllegroSetting::current();
        if (! $s->isConnected()) {
            return $this->back('polaczenie')->withErrors(['allegro' => 'Najpierw połącz konto Allegro.']);
        }
        $s->update(['requested_at' => now()]);

        return $this->back('automat')->with('status', 'Zlecono. Serwer zacznie w ciągu minuty.');
    }

    public function addProducts(Request $request, AllegroOfferService $service): RedirectResponse
    {
        $data = $request->validate([
            'skus' => ['required', 'string', 'max:10000'],
            // własne ceny z wyboru produktów: SKU => cena; bez wpisu obowiązuje cena ze sklepu + procent
            'prices' => ['nullable', 'array', 'max:200'],
            'prices.*' => ['numeric', 'between:1,100000'],
        ], ['prices.*' => 'Cena na Allegro musi być liczbą od 1 do 100 000 zł.'], ['skus' => 'lista SKU']);
        $skus = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $data['skus'])))));
        if ($skus === [] || count($skus) > 200) {
            return $this->back('produkty')->withInput()->withErrors(['skus' => 'Wklej od 1 do 200 kodów SKU naraz.']);
        }
        try {
            $r = $service->addSkus($skus, $data['prices'] ?? []);
        } catch (Throwable $e) {
            return $this->back('produkty')->withInput()->withErrors(['skus' => 'Nie udało się pobrać produktów ze sklepu: '.$e->getMessage()]);
        }
        $back = $this->back('produkty')->with('status', 'Dodano lub odświeżono: '.count($r['added']).'. Panel szuka ich teraz w katalogu Allegro (do minuty).');

        return $r['missing'] === [] ? $back : $back->withErrors(['skus' => 'Nie ma w sklepie: '.implode(', ', $r['missing'])]);
    }

    /** Wybór produktów ze sklepu: kategorie, szukanie, zdjęcia. */
    public function browse(Request $request, AllegroShopBrowser $browser, AllegroOfferService $service): View
    {
        $f = $request->validate([
            'category' => ['nullable', 'regex:/^\d+$/'],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(array_keys(AllegroShopBrowser::SORT))],
            'after' => ['nullable', 'string', 'max:1000'],
            'before' => ['nullable', 'string', 'max:1000'],
        ]);
        $s = AllegroSetting::current();
        // domyślnie tylko dostępne; odznaczone pole wysyła 0
        $f['in_stock'] = $request->boolean('in_stock', true);
        $categories = $page = [];
        $error = null;
        try {
            $categories = $browser->categories();
            $page = $browser->products($f, $s->stock_reserve);
        } catch (Throwable $e) {
            $error = 'Nie udało się pobrać produktów ze sklepu: '.$e->getMessage();
        }
        $items = $page['items'] ?? [];
        $onList = AllegroOffer::whereIn('sku', array_column($items, 'sku'))->get()->keyBy(fn ($o) => mb_strtolower($o->sku));
        foreach ($items as &$i) {
            $i['offer'] = $onList[mb_strtolower($i['sku'])] ?? null;
            $i['allegro_price'] = $service->price($i['offer'] ?? new AllegroOffer(['shop_price' => $i['price']]), $s);
        }
        unset($i);

        return view('allegro.browse', [
            's' => $s, 'f' => $f, 'categories' => $categories, 'items' => $items, 'error' => $error,
            'prev' => $page['prev'] ?? null, 'next' => $page['next'] ?? null,
        ]);
    }

    /** Sprzedaż za granicą: o krajach decyduje cennik dostawy przypisany do oferty. */
    public function foreign(Request $request, AllegroClient $client, AllegroOfferService $service): View
    {
        if ($request->boolean('odswiez')) {
            Cache::forget(self::OPTIONS_CACHE);
        }
        $s = AllegroSetting::current();
        $options = $this->options($client, $s);
        $offers = AllegroOffer::orderBy('title')->get()->sortBy(fn ($o) => $o->shipping_rates_id === null)->values();

        return view('allegro.foreign', [
            's' => $s, 'offers' => $offers, 'options' => $options, 'rates' => array_diff_key($options['shipping'], [(string) $s->shipping_rates_id => 1]),
            'prices' => $offers->mapWithKeys(fn ($o) => [$o->id => $service->price($o, $s)]),
        ]);
    }

    public function saveForeign(Request $request, AllegroClient $client): RedirectResponse
    {
        $s = AllegroSetting::current();
        $rates = array_map(strval(...), array_keys($this->options($client, $s)['shipping']));
        $data = $request->validate([
            'action' => ['required', Rule::in(['on', 'off', 'prices'])],
            'ids' => ['required_unless:action,prices', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'shipping_rates_id' => ['required_if:action,on', 'nullable', Rule::in($rates)],
            'prices' => ['array'],
            'prices.*' => ['array:'.implode(',', array_keys(AllegroOffer::MARKETS))],
            'prices.*.*' => ['nullable', 'numeric', 'between:0.5,10000000'],
        ], ['ids.required_unless' => 'Zaznacz przynajmniej jeden produkt.', 'shipping_rates_id.*' => 'Wybierz cennik dostawy z krajami.', 'prices.*.*.*' => 'Cena musi być liczbą większą od zera.']);
        if ($data['action'] === 'off' && ! $s->shipping_rates_id) {
            return back()->withErrors(['ids' => 'Wybierz najpierw krajowy cennik dostawy w ustawieniach ofert.']);
        }
        // wpisane ceny zapisujemy zawsze; puste pole niczego nie zmienia
        foreach (AllegroOffer::whereIn('id', array_keys($data['prices'] ?? []))->get() as $o) {
            $new = array_map(floatval(...), array_filter($data['prices'][$o->id], fn ($v) => $v !== null)) + ($o->market_prices ?? []);
            $o->update(['market_prices' => $new ?: null]);
        }
        $done = 0;
        if ($data['action'] !== 'prices') {
            $done = AllegroOffer::whereIn('id', $data['ids'])->update($data['action'] === 'on' ? ['shipping_rates_id' => $data['shipping_rates_id']] : ['shipping_rates_id' => null, 'markets' => null]);
        }
        $s->update(['requested_at' => now()]);

        return redirect()->route('allegro.foreign')->with('status', match ($data['action']) {
            'on' => "Za granicę: {$done}. Allegro sprawdzi i przetłumaczy oferty, stan zobaczysz tutaj.",
            'off' => "Tylko Polska: {$done}. Zmiana trafi na Allegro w ciągu kilku minut.",
            default => 'Zapisano ceny. Trafią na Allegro w ciągu kilku minut.',
        });
    }

    /** Wszystkie zatrzymane produkty na jednej stronie, do hurtowego zatwierdzenia. */
    public function review(AllegroProductBuilder $builder): View
    {
        $offers = AllegroOffer::whereNull('allegro_offer_id')->where('status', '!=', 'queued')->orderBy('title')->get()
            ->filter(fn ($o) => $o->group(1) === 'fix')
            ->groupBy(fn ($o) => $o->problem === 'catalog' && ! $o->candidates ? 'other' : ($o->problem ?? 'other'));
        $photos = [];
        $error = null;
        try {
            $photos = $builder->photos($offers['photos'] ?? []);
        } catch (Throwable $e) {
            $error = 'Nie udało się pobrać zdjęć ze sklepu: '.$e->getMessage();
        }

        return view('allegro.review', ['groups' => $offers, 'photos' => $photos, 'error' => $error, 's' => AllegroSetting::current(),
            'busy' => AllegroOffer::whereIn('status', ['matching', 'queued'])->count()]);
    }

    public function saveReview(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['approve', 'remove'])],
            'product' => ['array'],
            'product.*' => ['string', 'max:64'],
            'images' => ['array'],
            'images.*' => ['array', 'max:16'],
            'images.*.*' => ['string', 'max:1000', 'url:https'],
            'notes' => ['array'],
            'notes.*' => ['nullable', 'string', 'max:2000'],
        ], ['ids.required' => 'Zaznacz przynajmniej jeden produkt.']);
        $done = 0;
        $skipped = [];
        foreach (AllegroOffer::whereIn('id', $data['ids'])->whereNull('allegro_offer_id')->where('status', '!=', 'queued')->get() as $o) {
            if ($data['action'] === 'remove') {
                $o->delete();
                $done++;

                continue;
            }
            $change = match ($o->problem) {
                'catalog' => in_array($data['product'][$o->id] ?? null, array_column($o->candidates ?? [], 'id'), true)
                    ? ['confirmed_product_id' => $data['product'][$o->id]] : null,
                'photos' => empty($data['images'][$o->id]) ? null : ['images' => $data['images'][$o->id]],
                'data' => ($notes = trim((string) ($data['notes'][$o->id] ?? ''))) === '' ? null : ['notes' => $notes],
                default => [],
            };
            if ($change === null) {
                $skipped[] = $o->sku;

                continue;
            }
            $o->update($change + ['status' => 'matching', 'message' => null]);
            $done++;
        }
        $back = redirect()->route('allegro.review')->with('status', $data['action'] === 'remove' ? "Usunięto z listy: {$done}."
            : "Zatwierdzono: {$done}. ".(AllegroSetting::current()->auto_enabled ? 'Automat wystawi je w ciągu kilku minut.' : 'Panel przygotuje je w ciągu kilku minut.'));

        return $skipped === [] ? $back : $back->withErrors(['ids' => 'Pominięto, bo nie wybrano zdjęcia lub nie dopisano danych: '.implode(', ', $skipped).'.']);
    }

    /** Strona zatrzymanego produktu: co jest nie tak i co można z tym zrobić. */
    public function fix(AllegroOffer $offer, AllegroProductBuilder $builder, AllegroOfferService $service): View
    {
        $images = [];
        $error = null;
        try {
            $images = $builder->shopContent($offer)['images'];
        } catch (Throwable $e) {
            $error = 'Nie udało się pobrać zdjęć ze sklepu: '.$e->getMessage();
        }
        $s = AllegroSetting::current();

        return view('allegro.fix', ['o' => $offer, 's' => $s, 'images' => $images, 'error' => $error, 'stock' => $service->stock($offer, $s)]);
    }

    public function saveFix(Request $request, AllegroOffer $offer): RedirectResponse
    {
        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'stock_reserve' => ['nullable', 'integer', 'between:0,1000'],
            'images' => ['nullable', 'array', 'max:16'],
            'images.*' => ['string', 'max:1000', 'url:https'],
            'confirmed_product_id' => ['nullable', Rule::in(array_column($offer->candidates ?? [], 'id'))],
        ], [], ['notes' => 'dane', 'stock_reserve' => 'zapas', 'images' => 'zdjęcia', 'confirmed_product_id' => 'produkt z katalogu']);
        $offer->fill(['stock_reserve' => $data['stock_reserve'] ?? null]);
        if ($offer->allegro_offer_id) {
            $offer->save();

            return $this->back('produkty')->with('status', "Zapisano: {$offer->sku}. Nowy stan trafi na Allegro przy najbliższej aktualizacji.");
        }
        $offer->fill([
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'images' => $data['images'] ?? null,
            'confirmed_product_id' => $data['confirmed_product_id'] ?? null,
        ]);
        if ($offer->status !== 'queued') {
            $offer->fill(['status' => 'matching', 'message' => null]);
        }
        $offer->save();

        return $this->back('produkty')->with('status', "Zapisano: {$offer->sku}. Panel sprawdza go jeszcze raz (do kilku minut)"
            .(AllegroSetting::current()->auto_enabled ? ' i sam wystawi, jeśli niczego nie zabraknie.' : '.'));
    }

    public function updateProduct(Request $request, AllegroOffer $offer): RedirectResponse
    {
        $data = $request->validate([
            'price_percent' => ['nullable', 'numeric', 'between:-50,300'],
            'fixed_price' => ['nullable', 'numeric', 'between:1,100000'],
            'product_id' => ['nullable', Rule::in(array_column($offer->candidates ?? [], 'id'))],
        ], [], ['price_percent' => 'procent', 'fixed_price' => 'stała cena', 'product_id' => 'produkt z katalogu']);
        $offer->update(['price_percent' => $data['price_percent'] ?? null, 'fixed_price' => $data['fixed_price'] ?? null]
            + (! empty($data['product_id']) && ! $offer->allegro_offer_id && $data['product_id'] !== $offer->product_id
                ? ['product_id' => $data['product_id'], 'product_data' => null, 'verified' => true, 'message' => null] : []));

        return $this->back('produkty')->with('status', "Zapisano: {$offer->sku}.".($offer->allegro_offer_id ? ' Nowa cena trafi na Allegro przy najbliższej aktualizacji.' : ''));
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['draft', 'publish', 'end', 'rematch', 'remove'])],
        ], ['ids.required' => 'Zaznacz przynajmniej jeden produkt.']);
        if ($data['action'] !== 'remove' && ! AllegroSetting::current()->isConnected()) {
            return $this->back('polaczenie')->withErrors(['allegro' => 'Najpierw połącz konto Allegro.']);
        }

        $done = $skipped = 0;
        foreach (AllegroOffer::whereIn('id', $data['ids'])->get() as $o) {
            $listed = (bool) $o->allegro_offer_id;
            $ok = $o->status !== 'queued' && match ($data['action']) {
                'draft' => ! $listed && $o->canBeListed(),
                'publish' => ($listed || $o->canBeListed()) && ! $o->isLive(),
                'end' => $listed && $o->isLive(),
                'rematch' => ! $listed,
                'remove' => ! $o->isLive(),
            };
            if (! $ok) {
                $skipped++;

                continue;
            }
            match ($data['action']) {
                'draft' => $o->update(['status' => 'queued', 'publish_as' => 'INACTIVE', 'message' => null]),
                'publish' => $o->update(['status' => 'queued', 'publish_as' => 'ACTIVE', 'message' => null]),
                'end' => $o->update(['status' => 'queued', 'publish_as' => 'ENDED', 'message' => null]),
                'rematch' => $o->update(['status' => 'matching', 'message' => null]),
                'remove' => $o->delete(),
            };
            $done++;
        }
        $msg = $data['action'] === 'remove' ? "Usunięto z listy: {$done}." : "Zlecono: {$done}. Serwer zacznie w ciągu minuty, odśwież potem stronę.";

        return $this->back('produkty')->with('status', $msg.($skipped ? " Pominięto {$skipped} (ta czynność ich nie dotyczy albo już czekają w kolejce)." : ''));
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('allegro.index').'#'.$anchor);
    }

    /** Cenniki, warunki i dane producentów z konta Allegro (pamiętane 10 min). */
    private function options(AllegroClient $client, AllegroSetting $s): array
    {
        $empty = ['shipping' => [], 'markets' => [], 'returns' => [], 'warranties' => [], 'producers' => [], 'persons' => [], 'errors' => []];
        if (! $s->isConnected()) {
            return $empty;
        }
        if ($cached = Cache::get(self::OPTIONS_CACHE)) {
            return $cached;
        }
        $out = $empty;
        foreach ([
            'shipping' => ['/sale/shipping-rates', 'shippingRates'],
            'returns' => ['/after-sales-service-conditions/return-policies', 'returnPolicies'],
            'warranties' => ['/after-sales-service-conditions/implied-warranties', 'impliedWarranties'],
            'producers' => ['/sale/responsible-producers', 'responsibleProducers'],
            'persons' => ['/sale/responsible-persons', 'responsiblePersons'],
        ] as $key => [$path, $field]) {
            try {
                foreach ($client->get($path)[$field] ?? [] as $row) {
                    if (($row['features']['managedByAllegro'] ?? false) || ($row['features']['isFulfillment'] ?? false)) {
                        continue; // gotowe cenniki Allegro: magazyn Allegro albo Smart, a wysyłamy sami lub od dostawcy
                    }
                    $out[$key][(string) $row['id']] = (string) ($row['name'] ?? $row['id']);
                    if ($key === 'shipping') { // zagraniczne serwisy, do których dowozi ten cennik
                        $out['markets'][(string) $row['id']] = array_values(array_intersect(array_keys(AllegroOffer::MARKETS), array_column($row['marketplaces'] ?? [], 'id')));
                    }
                }
            } catch (Throwable $e) {
                $out['errors'][] = $e->getMessage();
            }
        }
        if ($out['errors'] === []) {
            Cache::put(self::OPTIONS_CACHE, $out, 600);
        }

        return $out;
    }
}
