<?php

namespace App\Services\Allegro;

use App\Models\AllegroOffer;
use App\Models\AllegroSetting;
use App\Models\SyncProduct;
use App\Services\PriceCalculator;
use App\Services\ShopifyClient;
use RuntimeException;
use Throwable;

/**
 * Oferty na Allegro z produktów sklepu.
 *
 * Zasady:
 *  - na Allegro trafiają tylko produkty dodane ręcznie do listy,
 *  - automat (gdy włączony) sam wystawia te, których dane się zgadzają; resztę opisuje i zostawia człowiekowi,
 *  - cena Allegro = stała cena produktu albo cena w sklepie + procent (własny produktu lub ogólny),
 *  - stan Allegro = stan w sklepie minus zapas bezpieczeństwa; szkic lub usunięty produkt = 0,
 *  - stan 0 kończy ofertę (tak działa Allegro); gdy towar wróci, oferta jest wznawiana,
 *  - oferty zakończonej przez człowieka automat nie rusza,
 *  - wysyłamy tylko zmiany, żeby nie nadpisać stanu pomniejszonego przez świeżą sprzedaż na Allegro.
 */
class AllegroOfferService
{
    public function __construct(
        private readonly AllegroClient $allegro,
        private readonly ShopifyClient $shopify,
        private readonly PriceCalculator $calculator,
        private readonly AllegroProductBuilder $builder,
    ) {}

    public function price(AllegroOffer $o, AllegroSetting $s): ?float
    {
        if ($o->fixed_price !== null) {
            return $o->fixed_price;
        }
        if ($o->shop_price === null || $o->shop_price <= 0) {
            return null;
        }

        return $this->calculator->applyRounding($o->shop_price * (1 + ($o->price_percent ?? $s->price_percent) / 100), $s->rounding_mode);
    }

    public function stock(AllegroOffer $o, AllegroSetting $s): int
    {
        return max(0, $o->shop_stock - self::reserve($o, $s));
    }

    private static function waiting(AllegroOffer $o, AllegroSetting $s): string
    {
        return "Czeka na towar: w sklepie {$o->shop_stock} szt., zapas bezpieczeństwa ".self::reserve($o, $s).' szt. Automat wystawi, gdy stan wzrośnie. Zapas tego produktu zmienisz w „Napraw”.';
    }

    private static function reserve(AllegroOffer $o, AllegroSetting $s): int
    {
        return $o->stock_reserve ?? $s->stock_reserve;
    }

    /**
     * Dodaje produkty ze sklepu do listy Allegro.
     *
     * @param array<int, string> $skus
     * @param array<string, float|string> $prices  stałe ceny na Allegro (SKU => zł)
     * @return array{added: array<int, string>, missing: array<int, string>}
     */
    public function addSkus(array $skus, array $prices = []): array
    {
        $prices = array_change_key_case($prices);
        $added = [];
        foreach (array_chunk($skus, 20) as $chunk) {
            $q = implode(' OR ', array_map(fn ($sku) => 'sku:"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $sku).'"', $chunk));
            $data = $this->shopify->graphql(<<<'GQL'
            query($q: String!) {
              productVariants(first: 100, query: $q) {
                nodes {
                  id sku barcode price inventoryQuantity
                  product { id title status featuredMedia { preview { image { url } } } supplier: metafield(namespace: "nelhome", key: "supplier") { value } }
                }
              }
            }
            GQL, ['q' => $q]);
            foreach ($data['productVariants']['nodes'] ?? [] as $v) {
                $sku = (string) ($v['sku'] ?? '');
                // wyszukiwarka Shopify bywa nieprecyzyjna — potwierdzamy dokładne SKU; przy dublach bierzemy pierwszy
                $wanted = collect($chunk)->first(fn ($s) => strcasecmp($s, $sku) === 0);
                if ($wanted === null || isset($added[$wanted])) {
                    continue;
                }
                $added[$wanted] = $sku;
                $offer = AllegroOffer::firstOrNew(['sku' => $sku]);
                $offer->fill([
                    'ean' => preg_replace('/\D/', '', (string) ($v['barcode'] ?? '')) ?: self::feedEan($sku),
                    'shopify_product_id' => $v['product']['id'],
                    'shopify_variant_id' => $v['id'],
                    'title' => mb_substr((string) $v['product']['title'], 0, 500),
                    'image' => $v['product']['featuredMedia']['preview']['image']['url'] ?? null,
                    'supplier' => ShopifyClient::normalizeSupplier($v['product']['supplier']['value'] ?? null),
                ] + self::shopState($v));
                if (isset($prices[strtolower($sku)])) {
                    $offer->fixed_price = round((float) $prices[strtolower($sku)], 2);
                }
                if (! $offer->exists || in_array($offer->status, ['no_match', 'error'], true) && ! $offer->allegro_offer_id) {
                    $offer->fill(['status' => 'matching', 'message' => null]);
                }
                $offer->save();
            }
        }

        return ['added' => array_values($added), 'missing' => array_values(array_diff($skus, array_keys($added)))];
    }

    /** Kod EAN z ostatniego pliku Songmics — dla produktów, które w sklepie nie mają kodu kreskowego. */
    private static function feedEan(string $sku): ?string
    {
        $ean = SyncProduct::where('sku', $sku)->whereNotNull('ean')->where('ean', '!=', '')->latest('id')->value('ean');

        return preg_replace('/\D/', '', (string) $ean) ?: null;
    }

    /** Szuka produktu w katalogu Allegro po kodzie EAN. */
    public function match(AllegroOffer $o): void
    {
        $o->problem = null;
        try {
            if (! $o->ean) {
                $o->ean = self::feedEan($o->sku);
            }
            if (! $o->ean) {
                $o->update(['status' => 'no_match', 'problem' => 'data', 'message' => 'Produkt nie ma kodu EAN ani w sklepie, ani w pliku Songmics.']);

                return;
            }
            $products = $this->allegro->get('/sale/products', ['phrase' => $o->ean, 'mode' => 'GTIN', 'language' => 'pl-PL'])['products'] ?? [];
            $candidates = array_map(self::candidate(...), array_slice($products, 0, 10));

            $ai = $this->builder->isConfigured();
            if ($candidates === []) {
                $o->fill(['candidates' => null, 'product_id' => null, 'product_data' => null, 'verified' => null]);
                if (! $ai) {
                    $o->fill(['status' => 'no_match', 'message' => 'Allegro nie ma w katalogu produktu o kodzie '.$o->ean.', a do założenia nowego panel potrzebuje klucza OpenAI na serwerze.'])->save();

                    return;
                }
                try {
                    $o->fill(['product_data' => $this->builder->newProduct($o), 'verified' => true, 'status' => 'ready', 'message' => null]);
                } catch (AllegroDataMissing $e) {
                    $o->fill(['status' => 'no_match', 'problem' => 'data', 'message' => self::short($e)]);
                }
                $o->save();

                return;
            }

            $this->useCatalog($o, array_slice($products, 0, 10), $candidates);
        } catch (Throwable $e) {
            $o->update(['status' => 'error', 'message' => self::short($e)]);
        }
    }

    /** Przypisuje produkt z katalogu, po sprawdzeniu przez AI, że to ten sam towar. */
    private function useCatalog(AllegroOffer $o, array $products, array $candidates): void
    {
        $index = array_search($o->product_id, array_column($candidates, 'id'), true) ?: 0;
        $o->fill(['status' => 'ready', 'candidates' => $candidates, 'product_id' => $candidates[$index]['id'], 'product_data' => null, 'verified' => null, 'problem' => null,
            'message' => count($candidates) > 1 ? 'W katalogu Allegro jest kilka produktów z tym kodem. Sprawdź, czy wybrany jest właściwy.' : null]);
        if ($this->builder->isConfigured()) {
            // człowiek potwierdził ten produkt na stronie „Napraw”, więc nie pytamy AI o zgodność
            $confirmed = array_search($o->confirmed_product_id, array_column($candidates, 'id'), true);
            $pick = $confirmed !== false ? ['index' => $confirmed, 'reason' => ''] : $this->builder->pickFromCatalog($o, $products);
            if ($pick['index'] === null) {
                $o->fill(['verified' => false, 'problem' => 'catalog', 'message' => 'Automat tego nie wystawi, bo produkt w katalogu Allegro się nie zgadza: '.$pick['reason']]);
            } else {
                $o->fill(['product_id' => $candidates[$pick['index']]['id'], 'message' => null]);
                try {
                    $o->fill(['product_data' => $this->builder->completeCatalogProduct($o, $products[$pick['index']]) ?: null, 'verified' => true]);
                } catch (AllegroDataMissing $e) {
                    $o->fill(['verified' => false, 'problem' => 'data', 'message' => self::short($e)]);
                }
            }
        }
        $o->save();
    }

    /** Produkty z katalogu wskazane w błędzie: numerem albo kodem EAN (gdy producent zmienił kod). */
    private function knownProducts(AllegroException $e): array
    {
        if ($id = $e->knownProductId()) {
            return [$this->allegro->get('/sale/products/'.$id)];
        }
        if (! preg_match('/EAN.*?"\s*(\d{8,14})\b/su', $e->getMessage(), $m)) {
            return [];
        }

        return array_slice($this->allegro->get('/sale/products', ['phrase' => $m[1], 'mode' => 'GTIN', 'language' => 'pl-PL'])['products'] ?? [], 0, 10);
    }

    private static function candidate(array $p): array
    {
        return [
            'id' => (string) $p['id'],
            'name' => (string) ($p['name'] ?? ''),
            'image' => $p['images'][0]['url'] ?? null,
            'category' => implode(' > ', array_column($p['category']['path'] ?? [], 'name')),
        ];
    }

    /**
     * Automat: zleca wystawienie produktów sprawdzonych i dostępnych. Reszta czeka, np. aż wróci towar.
     *
     * @return int ile zlecono
     */
    public function queueReady(): int
    {
        $s = AllegroSetting::current();
        // błędy (np. chwilowa awaria) ponawiamy po 6 godzinach, brakujące dane sprawdzamy raz na dobę
        foreach (['error' => 6, 'no_match' => 24] as $status => $hours) {
            AllegroOffer::where('status', $status)->whereNull('allegro_offer_id')->where('updated_at', '<', now()->subHours($hours))
                ->update(['status' => 'matching']);
        }
        $offers = AllegroOffer::where('status', 'ready')->where('verified', true)->whereNull('allegro_offer_id')->get();
        $this->refreshShop($offers->all());
        $n = 0;
        foreach ($offers as $o) {
            if (! $o->canBeListed() || $this->price($o, $s) === null) {
                continue;
            }
            if ($this->stock($o, $s) < 1) {
                $o->update(['message' => self::waiting($o, $s)]);

                continue;
            }
            $o->update(['status' => 'queued', 'publish_as' => 'ACTIVE', 'message' => null]);
            $n++;
        }

        return $n;
    }

    /** Wykonuje zlecenie z panelu: szkic, wystawienie albo zakończenie oferty. */
    public function processQueued(AllegroOffer $o): void
    {
        $s = AllegroSetting::current();
        try {
            if ($o->publish_as === 'ENDED') {
                $res = $this->allegro->patch('/sale/product-offers/'.$o->allegro_offer_id, ['publication' => ['status' => 'ENDED']]);
                $this->storeState($o, $res);
                $o->update(['status' => 'listed', 'publish_as' => null, 'message' => null]);

                return;
            }

            $this->refreshShop([$o]);
            $price = $this->price($o, $s);
            $stock = $this->stock($o, $s);
            if ($price === null) {
                throw new RuntimeException('Brak ceny produktu w sklepie.');
            }
            $active = $o->publish_as === 'ACTIVE';
            if ($active && $stock < 1 && ! $o->allegro_offer_id && $o->canBeListed()) {
                // to nie błąd: automat wystawi, gdy wróci towar
                $o->update(['status' => 'ready', 'publish_as' => null, 'message' => self::waiting($o, $s)]);

                return;
            }
            if ($active && $stock < 1) {
                throw new RuntimeException("Za mały stan, żeby wystawić: w sklepie {$o->shop_stock} szt., zapas bezpieczeństwa ".self::reserve($o, $s).' szt.');
            }

            // Ochrona przed dublem: poprzednia próba mogła się udać mimo błędu połączenia, albo oferta z tym SKU już jest.
            if (! $o->allegro_offer_id) {
                $existing = collect($this->allegro->get('/sale/offers', ['external.id' => $o->sku, 'limit' => 100])['offers'] ?? [])
                    ->first(fn ($x) => ($x['external']['id'] ?? null) === $o->sku && ($x['publication']['status'] ?? '') !== 'ENDED');
                if ($existing) {
                    $o->allegro_offer_id = (string) $existing['id'];
                    $o->allegro_status = $existing['publication']['status'] ?? null;
                    $o->save();
                }
            }

            if ($o->allegro_offer_id) {
                $foreign = $this->foreignBody($o, $s);
                $res = $this->allegro->patch('/sale/product-offers/'.$o->allegro_offer_id, self::priceBody($price) + self::stockBody($stock) + $foreign
                    + ($active && ! $o->isLive() ? ['publication' => ['status' => 'ACTIVE']] : []));
            } else {
                if (! $o->canBeListed()) {
                    throw new RuntimeException('Najpierw trzeba dopasować produkt z katalogu Allegro.');
                }
                $res = $this->allegro->post('/sale/product-offers', $this->payload($o, $s, $price, $stock));
                if (empty($res['id'])) {
                    throw new RuntimeException('Allegro nie zwróciło numeru oferty.');
                }
                $o->allegro_offer_id = (string) $res['id'];
            }
            $o->fill(['status' => 'listed', 'publish_as' => null, 'message' => null, 'sent_price' => $price, 'sent_stock' => $stock,
                'sent_shipping_rates_id' => $o->shipping_rates_id, 'sent_market_prices' => $o->market_prices]);
            $o->save();
            $this->storeState($o, $res);
        } catch (Throwable $e) {
            // Allegro rozpoznało w „nowym” produkcie znany z katalogu: sprawdzamy go i wystawiamy na nim
            if ($e instanceof AllegroException && ! $o->allegro_offer_id && ! $o->product_id) {
                try {
                    if ($products = $this->knownProducts($e)) {
                        $o->publish_as = null;
                        $this->useCatalog($o, $products, array_map(self::candidate(...), $products));

                        return;
                    }
                } catch (Throwable) {
                    $o->refresh(); // pokazujemy pierwotny błąd
                }
            }
            // Allegro zna już ten produkt w innej kategorii: przygotowujemy go jeszcze raz w tej wskazanej
            if ($e instanceof AllegroException && ! $o->allegro_offer_id && ! $o->product_id
                && preg_match('/zmień kategorię .*? na `([^`]+)` \((\d+)\)/su', $e->getMessage(), $m)
                && $m[2] !== (string) ($o->product_data['product']['category']['id'] ?? '')) {
                try {
                    $o->update(['product_data' => $this->builder->newProduct($o, ['id' => $m[2], 'path' => $m[1]])]); // zostaje w kolejce

                    return;
                } catch (AllegroDataMissing $missing) {
                    $o->update(['status' => 'no_match', 'publish_as' => null, 'problem' => 'data', 'message' => self::short($missing)]);

                    return;
                } catch (Throwable) {
                    // pokazujemy pierwotny błąd
                }
            }
            // karta w katalogu nie przyjmuje naszego uzupełnienia parametrów: wystawiamy bez niego
            if ($e instanceof AllegroException && ! $o->allegro_offer_id && $o->product_id && isset($o->product_data['product'])
                && str_contains($e->getMessage(), 'nie ma ustawionej wartości tego parametru')) {
                $o->update(['product_data' => array_diff_key($o->product_data, ['product' => 1]) ?: null]); // zostaje w kolejce

                return;
            }
            $o->update(['status' => $o->allegro_offer_id ? 'listed' : 'error', 'publish_as' => null, 'message' => self::short($e),
                'problem' => $e instanceof AllegroPhotosMissing ? 'photos' : null]);
        }
    }

    /** Odświeża stan wystawionych ofert i wysyła zmienione ceny oraz stany. */
    public function sync(): array
    {
        $s = AllegroSetting::current();
        $st = ['offers' => 0, 'price' => 0, 'stock' => 0, 'ended' => 0, 'resumed' => 0, 'errors' => 0];
        $offers = AllegroOffer::where('status', 'listed')->whereNotNull('allegro_offer_id')->get();
        $this->refreshShop($offers->all());

        foreach ($offers as $o) {
            $st['offers']++;
            try {
                $this->storeState($o, $this->allegro->get('/sale/product-offers/'.$o->allegro_offer_id));
                $emptied = $o->allegro_status === 'ENDED' && $o->ended_by === 'EMPTY_STOCK';
                if ($o->allegro_status === 'ENDED' && ! $emptied) {
                    continue; // zakończona świadomie — nie wznawiamy
                }
                $price = $this->price($o, $s);
                $stock = $this->stock($o, $s);
                $body = [];
                if ($price !== null && ($o->sent_price === null || abs($price - $o->sent_price) >= 0.01)) {
                    $body += self::priceBody($price);
                }
                if ($stock !== $o->sent_stock) {
                    $body += self::stockBody($stock);
                }
                $body += $this->foreignBody($o, $s);
                if ($emptied) {
                    if ($stock < 1 || $stock === $o->sent_stock) {
                        $o->update(['sent_stock' => $stock]);
                        continue; // nadal nie ma czego sprzedawać (albo sklep nie odnotował jeszcze sprzedaży)
                    }
                    $body += ['publication' => ['status' => 'ACTIVE']];
                }
                if ($body === []) {
                    continue;
                }
                $res = $this->allegro->patch('/sale/product-offers/'.$o->allegro_offer_id, $body);
                $wasLive = $o->isLive();
                $o->fill(array_filter(['sent_price' => isset($body['sellingMode']) ? $price : null], fn ($v) => $v !== null)
                    + (isset($body['stock']) ? ['sent_stock' => $stock] : [])
                    + ['sent_shipping_rates_id' => $o->shipping_rates_id, 'sent_market_prices' => $o->market_prices])->save();
                $this->storeState($o, $res);
                $st['price'] += isset($body['sellingMode']) ? 1 : 0;
                $st['stock'] += isset($body['stock']) ? 1 : 0;
                $st['resumed'] += isset($body['publication']) ? 1 : 0;
                $st['ended'] += $wasLive && $stock === 0 && isset($body['stock']) ? 1 : 0;
            } catch (Throwable $e) {
                $st['errors']++;
                $o->update(['message' => self::short($e)]);
            }
        }

        return $st;
    }

    /**
     * Aktualna cena i stan ze sklepu. Produkt usunięty lub nieaktywny = stan 0.
     *
     * @param array<int, AllegroOffer> $offers
     */
    private function refreshShop(array $offers): void
    {
        foreach (array_chunk($offers, 100) as $chunk) {
            $data = $this->shopify->graphql(
                'query($ids: [ID!]!) { nodes(ids: $ids) { ... on ProductVariant { id price inventoryQuantity product { status } } } }',
                ['ids' => array_map(fn ($o) => $o->shopify_variant_id, $chunk)],
            );
            if (! isset($data['nodes'])) {
                throw new RuntimeException('Shopify nie zwróciło stanów produktów — nic nie zmieniono na Allegro.');
            }
            $nodes = collect($data['nodes'])->filter()->keyBy('id');
            foreach ($chunk as $o) {
                $o->update(isset($nodes[$o->shopify_variant_id]) ? self::shopState($nodes[$o->shopify_variant_id]) : ['shop_stock' => 0]);
            }
        }
    }

    /** @return array{shop_price: ?float, shop_stock: int} */
    private static function shopState(array $variant): array
    {
        return [
            'shop_price' => isset($variant['price']) ? (float) $variant['price'] : null,
            'shop_stock' => ($variant['product']['status'] ?? '') === 'ACTIVE' ? max(0, (int) ($variant['inventoryQuantity'] ?? 0)) : 0,
        ];
    }

    private function storeState(AllegroOffer $o, array $offer): void
    {
        $errors = AllegroClient::messages($offer['validation']['errors'] ?? []);
        if (isset($offer['additionalMarketplaces'])) {
            $o->markets = $o->shipping_rates_id === null ? null : array_map(fn ($m) => [
                'state' => $m['publication']['state'] ?? null,
                'reasons' => $m['publication']['refusalReasons'] ?? [],
                'price' => $m['sellingMode']['price'] ?? null,
            ], $offer['additionalMarketplaces']);
        }
        $o->update([
            'allegro_status' => $offer['publication']['status'] ?? $o->allegro_status,
            'ended_by' => $offer['publication']['endedBy'] ?? null,
            'message' => $errors !== '' ? mb_substr($errors, 0, 2000) : null,
            'checked_at' => now(),
        ]);
    }

    private function payload(AllegroOffer $o, AllegroSetting $s, float $price, int $stock): array
    {
        $gpsr = $s->gpsrFor($o->supplier);
        $content = $s->content_source === 'shop' || ! $o->product_id ? $this->shopContent($o) : [];
        $product = ($o->product_id ? ['id' => $o->product_id] : []) + ($o->product_data['product'] ?? []);
        if (! $o->product_id) {
            $product['images'] = $content['images'] ?? [];
        }
        $body = [
            'name' => AllegroContent::title($o->title),
            'language' => 'pl-PL',
            'external' => ['id' => $o->sku],
            'productSet' => [array_filter([
                'product' => $product,
                'quantity' => ['value' => 1],
                'responsibleProducer' => $gpsr['producer'] ? ['type' => 'ID', 'id' => $gpsr['producer']] : null,
                'responsiblePerson' => $gpsr['person'] ? ['id' => $gpsr['person']] : null,
                'safetyInformation' => $gpsr['safety'] ? ['type' => 'TEXT', 'description' => self::plainDashes($gpsr['safety'])] : null,
            ])],
            'publication' => ['status' => $o->publish_as === 'ACTIVE' ? 'ACTIVE' : 'INACTIVE'],
            'payments' => ['invoice' => 'VAT'],
            'delivery' => array_filter([
                'handlingTime' => $s->handling_time,
                'shippingRates' => ($rates = $o->shipping_rates_id ?? $s->shipping_rates_id) ? ['id' => $rates] : null,
            ]),
        ] + self::priceBody($price) + self::stockBody($stock) + self::marketsBody($o->market_prices ?? []);

        $after = array_filter([
            'returnPolicy' => $s->return_policy_id ? ['id' => $s->return_policy_id] : null,
            'impliedWarranty' => $s->implied_warranty_id ? ['id' => $s->implied_warranty_id] : null,
        ]);
        if ($after !== []) {
            $body['afterSalesServices'] = $after;
        }
        if (! empty($o->product_data['offer'])) {
            $body['parameters'] = $o->product_data['offer'];
        }

        return $body + $content;
    }

    /** Zdjęcia i opis ze sklepu; czego brakuje, Allegro bierze ze swojego katalogu. */
    private function shopContent(AllegroOffer $o): array
    {
        ['html' => $html, 'images' => $images] = $this->builder->shopContent($o);

        if ($o->images) {
            $images = $o->images; // wybrane ręcznie na stronie „Napraw”
        } elseif ($this->builder->isConfigured()) {
            try {
                $images = $this->builder->cleanImages($images);
            } catch (AllegroDataMissing $e) {
                if (! $o->product_id) {
                    throw $e;
                }
                $images = []; // produkt z katalogu ma tam własne zdjęcia
            }
        }

        return array_filter([
            'images' => $images,
            'description' => $html !== '' ? ['sections' => [['items' => [['type' => 'TEXT', 'content' => $html]]]]] : null,
        ]);
    }

    /** Allegro odrzuca w informacjach o bezpieczeństwie długie myślniki (i pomija wtedy także producenta). */
    private static function plainDashes(string $s): string
    {
        return str_replace(['—', '–'], '-', $s);
    }

    /** Zmiana cennika dostawy (to on decyduje o krajach) i cen za granicą, jeśli jeszcze nie są na Allegro. */
    private function foreignBody(AllegroOffer $o, AllegroSetting $s): array
    {
        $body = [];
        if ($o->shipping_rates_id !== $o->sent_shipping_rates_id) {
            $rates = $o->shipping_rates_id ?? $s->shipping_rates_id
                ?? throw new RuntimeException('Żeby wycofać ofertę z zagranicy, wybierz najpierw krajowy cennik dostawy w ustawieniach ofert.');
            $body['delivery'] = ['shippingRates' => ['id' => $rates]];
        }

        return $body + self::marketsBody(array_filter($o->market_prices ?? [], fn ($p, $m) => ($o->sent_market_prices[$m] ?? null) != $p, ARRAY_FILTER_USE_BOTH));
    }

    /** @param array<string, float> $prices serwis => cena */
    private static function marketsBody(array $prices): array
    {
        $out = [];
        foreach ($prices as $market => $price) {
            $currency = AllegroOffer::MARKETS[$market][1];
            $out[$market] = ['sellingMode' => ['price' => ['amount' => number_format($price, $currency === 'HUF' ? 0 : 2, '.', ''), 'currency' => $currency]]];
        }

        return $out === [] ? [] : ['additionalMarketplaces' => $out];
    }

    private static function priceBody(float $price): array
    {
        return ['sellingMode' => ['format' => 'BUY_NOW', 'price' => ['amount' => number_format($price, 2, '.', ''), 'currency' => 'PLN']]];
    }

    private static function stockBody(int $stock): array
    {
        return ['stock' => ['available' => $stock, 'unit' => 'UNIT']];
    }

    private static function short(Throwable $e): string
    {
        return mb_substr($e->getMessage(), 0, 2000);
    }
}
