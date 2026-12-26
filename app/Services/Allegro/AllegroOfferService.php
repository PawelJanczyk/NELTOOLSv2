<?php

namespace App\Services\Allegro;

use App\Models\AllegroOffer;
use App\Models\AllegroSetting;
use App\Models\SyncProduct;
use App\Models\SyncSetting;
use App\Services\PriceCalculator;
use App\Services\ShopifyClient;
use RuntimeException;
use Throwable;

/**
 * Oferty na Allegro z produktów sklepu.
 *
 * Zasady:
 *  - na Allegro trafiają tylko produkty dodane ręcznie do listy (po SKU),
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
        return max(0, $o->shop_stock - $s->stock_reserve);
    }

    /**
     * Dodaje produkty ze sklepu do listy Allegro.
     *
     * @param array<int, string> $skus
     * @return array{added: array<int, string>, missing: array<int, string>}
     */
    public function addSkus(array $skus): array
    {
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
        try {
            if (! $o->ean) {
                $o->ean = self::feedEan($o->sku);
            }
            if (! $o->ean) {
                $o->update(['status' => 'no_match', 'message' => 'Produkt nie ma kodu EAN ani w sklepie, ani w pliku Songmics.']);

                return;
            }
            $products = $this->allegro->get('/sale/products', ['phrase' => $o->ean, 'mode' => 'GTIN', 'language' => 'pl-PL'])['products'] ?? [];
            $candidates = array_map(fn ($p) => [
                'id' => (string) $p['id'],
                'name' => (string) ($p['name'] ?? ''),
                'image' => $p['images'][0]['url'] ?? null,
                'category' => implode(' > ', array_column($p['category']['path'] ?? [], 'name')),
            ], array_slice($products, 0, 10));

            if ($candidates === []) {
                $o->update(['status' => 'no_match', 'candidates' => null, 'product_id' => null,
                    'message' => 'Allegro nie ma w katalogu produktu o kodzie '.$o->ean.'. Taki trzeba wystawić ręcznie na Allegro (z SKU w polu „Sygnatura”), a panel go potem przejmie.']);

                return;
            }
            $keep = in_array($o->product_id, array_column($candidates, 'id'), true) ? $o->product_id : $candidates[0]['id'];
            $o->update(['status' => 'ready', 'candidates' => $candidates, 'product_id' => $keep,
                'message' => count($candidates) > 1 ? 'W katalogu Allegro jest kilka produktów z tym kodem — sprawdź, czy wybrany jest właściwy.' : null]);
        } catch (Throwable $e) {
            $o->update(['status' => 'error', 'message' => self::short($e)]);
        }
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
            if ($active && $stock < 1) {
                throw new RuntimeException("Za mały stan, żeby wystawić: w sklepie {$o->shop_stock} szt., zapas bezpieczeństwa {$s->stock_reserve} szt.");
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
                $res = $this->allegro->patch('/sale/product-offers/'.$o->allegro_offer_id, self::priceBody($price) + self::stockBody($stock)
                    + ($active && ! $o->isLive() ? ['publication' => ['status' => 'ACTIVE']] : []));
            } else {
                if (! $o->product_id) {
                    throw new RuntimeException('Najpierw trzeba dopasować produkt z katalogu Allegro.');
                }
                $res = $this->allegro->post('/sale/product-offers', $this->payload($o, $s, $price, $stock));
                if (empty($res['id'])) {
                    throw new RuntimeException('Allegro nie zwróciło numeru oferty.');
                }
                $o->allegro_offer_id = (string) $res['id'];
            }
            $o->fill(['status' => 'listed', 'publish_as' => null, 'message' => null, 'sent_price' => $price, 'sent_stock' => $stock]);
            $o->save();
            $this->storeState($o, $res);
        } catch (Throwable $e) {
            $o->update(['status' => $o->allegro_offer_id ? 'listed' : 'error', 'publish_as' => null, 'message' => self::short($e)]);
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
                    + (isset($body['stock']) ? ['sent_stock' => $stock] : []))->save();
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
        $body = [
            'name' => AllegroContent::title($o->title),
            'language' => 'pl-PL',
            'external' => ['id' => $o->sku],
            'productSet' => [array_filter([
                'product' => ['id' => $o->product_id],
                'quantity' => ['value' => 1],
                'responsibleProducer' => $gpsr['producer'] ? ['type' => 'ID', 'id' => $gpsr['producer']] : null,
                'responsiblePerson' => $gpsr['person'] ? ['id' => $gpsr['person']] : null,
                'safetyInformation' => $gpsr['safety'] ? ['type' => 'TEXT', 'description' => $gpsr['safety']] : null,
            ])],
            'publication' => ['status' => $o->publish_as === 'ACTIVE' ? 'ACTIVE' : 'INACTIVE'],
            'payments' => ['invoice' => 'VAT'],
            'delivery' => array_filter([
                'handlingTime' => $s->handling_time,
                'shippingRates' => $s->shipping_rates_id ? ['id' => $s->shipping_rates_id] : null,
            ]),
        ] + self::priceBody($price) + self::stockBody($stock);

        $after = array_filter([
            'returnPolicy' => $s->return_policy_id ? ['id' => $s->return_policy_id] : null,
            'impliedWarranty' => $s->implied_warranty_id ? ['id' => $s->implied_warranty_id] : null,
        ]);
        if ($after !== []) {
            $body['afterSalesServices'] = $after;
        }
        if ($s->content_source === 'shop') {
            $body += $this->shopContent($o);
        }

        return $body;
    }

    /** Zdjęcia i opis ze sklepu; czego brakuje, Allegro bierze ze swojego katalogu. */
    private function shopContent(AllegroOffer $o): array
    {
        $data = $this->shopify->graphql(
            'query($id: ID!) { product(id: $id) { descriptionHtml media(first: 16, query: "media_type:IMAGE") { nodes { preview { image { url } } } } } }',
            ['id' => $o->shopify_product_id],
        )['product'] ?? [];
        $description = AllegroContent::description((string) ($data['descriptionHtml'] ?? ''), [(string) SyncSetting::current()->delivery_note]);
        $images = array_values(array_filter(array_map(fn ($m) => $m['preview']['image']['url'] ?? null, $data['media']['nodes'] ?? [])));

        return array_filter([
            'images' => $images,
            'description' => $description !== '' ? ['sections' => [['items' => [['type' => 'TEXT', 'content' => $description]]]]] : null,
        ]);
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
