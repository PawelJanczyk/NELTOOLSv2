<?php

namespace App\Services\Allegro;

use App\Models\AllegroOffer;
use App\Models\AllegroOrder;
use App\Models\AllegroSetting;
use App\Services\ShopifyClient;
use App\Services\ShopifyUserErrors;
use RuntimeException;
use Throwable;

/**
 * Zamówienia z Allegro → Shopify.
 *
 *  - przenosimy tylko opłacone (lub za pobraniem), czyli READY_FOR_PROCESSING, kupione po włączeniu funkcji,
 *  - każde ma tag „allegro” i źródło „allegro”, żeby raporty reklam mogły je pominąć,
 *  - adres e-mail kupującego jest tylko w notatce: dzięki temu Shopify nie wysyła do niego wiadomości sklepu
 *    (Allegro nie pozwala na wiadomości marketingowe do swoich klientów),
 *  - anulowanego zamówienia nie kasujemy: dostaje tag i ostrzeżenie w panelu.
 */
class AllegroOrderService
{
    public const TAG = 'allegro';

    public const TAG_FOREIGN = 'allegro-zagranica';

    public const TAG_CANCELLED = 'allegro-anulowane';

    private const PAGE = 100;

    public function __construct(private readonly AllegroClient $allegro, private readonly ShopifyClient $shopify, private readonly NbpRates $rates) {}

    /** @return array{created: int, cancelled: int, errors: int} */
    public function sync(): array
    {
        $s = AllegroSetting::current();
        $st = ['created' => 0, 'cancelled' => 0, 'errors' => 0];
        $since = $s->orders_since ?? now();
        $started = now();
        // godzina zapasu, żeby nic nie wypadło między przebiegami
        $from = ($s->orders_checked_at ?? $since)->copy()->subHour();

        foreach ($this->fetch('CANCELLED', $from) as $form) {
            $this->cancel($form, $since) && $st['cancelled']++;
        }

        $forms = collect($this->fetch('READY_FOR_PROCESSING', $from))->keyBy('id');
        $known = AllegroOrder::whereIn('checkout_id', $forms->keys())->pluck('checkout_id')->flip();
        foreach ($forms as $id => $form) {
            if (isset($known[$id]) || self::boughtAt($form)->lt($since)) {
                continue;
            }
            $order = AllegroOrder::create(['checkout_id' => $id, 'status' => 'creating'] + $this->summary($form));
            $st[$this->import($order, $form, $s, retry: false) ? 'created' : 'errors']++;
        }
        $s->update(['orders_checked_at' => $started]);

        // Wcześniej nieudane albo przerwane w połowie
        $retry = AllegroOrder::whereIn('status', ['creating', 'error'])->where('updated_at', '<', $started)->get();
        foreach ($retry as $order) {
            try {
                $form = $this->allegro->get('/order/checkout-forms/'.$order->checkout_id);
            } catch (Throwable $e) {
                $order->update(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 2000)]);
                $st['errors']++;

                continue;
            }
            if (($form['status'] ?? '') === 'CANCELLED') {
                $this->cancel($form, $since) && $st['cancelled']++;

                continue;
            }
            $st[$this->import($order, $form, $s, retry: true) ? 'created' : 'errors']++;
        }

        return $st;
    }

    private function fetch(string $status, \DateTimeInterface $from): array
    {
        $all = [];
        do {
            $page = $this->allegro->get('/order/checkout-forms', [
                'status' => $status, 'updatedAt.gte' => $from->format('Y-m-d\TH:i:s\Z'), 'limit' => self::PAGE, 'offset' => count($all),
            ])['checkoutForms'] ?? [];
            array_push($all, ...$page);
        } while (count($page) === self::PAGE);

        return $all;
    }

    private function import(AllegroOrder $order, array $form, AllegroSetting $s, bool $retry): bool
    {
        try {
            $created = $retry ? $this->findInShopify($order) : null;
            if ($created === null) {
                $input = $this->orderInput($form, $s);
                try {
                    $created = $this->shopify->createOrder($input);
                } catch (ShopifyUserErrors $e) {
                    // Najczęstszy powód odrzucenia to format telefonu — numer i tak jest w notatce.
                    if (stripos($e->getMessage(), 'phone') === false || ! isset($input['shippingAddress']['phone'])) {
                        throw $e;
                    }
                    unset($input['shippingAddress']['phone']);
                    $created = $this->shopify->createOrder($input);
                }
            }
            $order->update(['status' => 'created', 'shopify_order_id' => $created['id'], 'shopify_order_name' => $created['name'], 'message' => null]);

            return true;
        } catch (Throwable $e) {
            $order->update(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 2000)]);

            return false;
        }
    }

    /** Poprzednia próba mogła się udać mimo błędu połączenia — sprawdzamy, zanim utworzymy drugi raz. */
    private function findInShopify(AllegroOrder $order): ?array
    {
        $cursor = null;
        do {
            $conn = $this->shopify->graphql(
                'query($q: String!, $after: String) { orders(first: 100, query: $q, after: $after) { pageInfo { hasNextPage endCursor } nodes { id name sourceIdentifier } } }',
                ['q' => 'tag:'.self::TAG.' created_at:>='.$order->created_at->copy()->subDay()->format('Y-m-d'), 'after' => $cursor],
            )['orders'] ?? throw new RuntimeException('Shopify nie zwróciło listy zamówień.');
            foreach ($conn['nodes'] as $n) {
                if (($n['sourceIdentifier'] ?? null) === $order->checkout_id) {
                    return ['id' => $n['id'], 'name' => $n['name']];
                }
            }
            $cursor = $conn['pageInfo']['endCursor'] ?? null;
        } while ($conn['pageInfo']['hasNextPage'] ?? false);

        return null;
    }

    private function cancel(array $form, \DateTimeInterface $since): bool
    {
        $order = AllegroOrder::firstWhere('checkout_id', $form['id']);
        if (! $order || $order->status === 'cancelled') {
            return false;
        }
        try {
            // Zapis mógł powstać w Shopify, mimo że panel tego nie odnotował.
            if (! $order->shopify_order_id && ($found = $this->findInShopify($order))) {
                $order->fill(['shopify_order_id' => $found['id'], 'shopify_order_name' => $found['name']]);
            }
            if ($order->shopify_order_id) {
                $this->shopify->addProductTags($order->shopify_order_id, [self::TAG_CANCELLED]);
            }
            $order->fill(['status' => 'cancelled', 'cancelled_at' => now(),
                'message' => $order->shopify_order_id ? 'Anulowane na Allegro — anuluj też w Shopify i nie wysyłaj.' : 'Anulowane na Allegro, zanim trafiło do Shopify.'])->save();

            return true;
        } catch (Throwable $e) {
            // Nieprzeniesione zostają do ponowienia; przeniesione od razu pokazujemy w panelu jako anulowane.
            $order->update(['message' => 'Anulowane na Allegro, ale nie udało się oznaczyć w Shopify: '.mb_substr($e->getMessage(), 0, 1500)]
                + ($order->shopify_order_id ? ['status' => 'cancelled', 'cancelled_at' => now()] : []));

            return false;
        }
    }

    private function orderInput(array $form, AllegroSetting $s): array
    {
        $delivery = $form['delivery'] ?? [];
        $address = $delivery['address'] ?? null;
        if (! $address) {
            throw new RuntimeException('Zamówienie z Allegro nie ma adresu dostawy.');
        }
        $offers = AllegroOffer::whereIn('allegro_offer_id', array_map(fn ($l) => (string) $l['offer']['id'], $form['lineItems']))->get()->keyBy('allegro_offer_id');

        $lines = [];
        $total = 0.0;
        foreach ($form['lineItems'] as $l) {
            $price = $this->pln($l['price']);
            $qty = (int) $l['quantity'];
            $total += $price * $qty;
            $offer = $offers[(string) $l['offer']['id']] ?? null;
            $lines[] = array_filter([
                'variantId' => $offer?->shopify_variant_id,
                'title' => $offer?->title ?? (string) $l['offer']['name'],
                'sku' => $offer?->sku ?? ($l['offer']['external']['id'] ?? null),
                'quantity' => $qty,
                'requiresShipping' => true,
                'priceSet' => self::money($price),
                'taxLines' => $this->tax($price * $qty, $s),
            ]);
        }
        $shipping = isset($delivery['cost']) ? $this->pln($delivery['cost']) : 0.0;
        $total = round($total + $shipping, 2);

        $point = $delivery['pickupPoint'] ?? null;
        $method = (string) ($delivery['method']['name'] ?? 'Dostawa Allegro');
        $order = [
            'currency' => 'PLN',
            'processedAt' => self::boughtAt($form)->toIso8601ZuluString(),
            'sourceName' => self::TAG,
            'sourceIdentifier' => (string) $form['id'],
            'tags' => self::isForeign($form) ? [self::TAG, self::TAG_FOREIGN] : [self::TAG],
            'taxesIncluded' => true,
            'lineItems' => $lines,
            'shippingAddress' => array_filter([
                'firstName' => $address['firstName'] ?? null,
                'lastName' => $address['lastName'] ?? null,
                'company' => $address['companyName'] ?? null,
                'address1' => $address['street'] ?? null,
                'address2' => $point ? 'Punkt odbioru: '.trim(($point['id'] ?? '').' '.($point['name'] ?? '')) : null,
                'city' => $address['city'] ?? null,
                'zip' => $address['zipCode'] ?? null,
                'countryCode' => $address['countryCode'] ?? 'PL',
                'phone' => $address['phoneNumber'] ?? null,
            ]),
            'shippingLines' => [['title' => $method, 'source' => self::TAG, 'priceSet' => self::money($shipping)]
                + ($shipping > 0 && $s->vat_percent > 0 ? ['taxLines' => $this->tax($shipping, $s)] : [])],
            'note' => $this->note($form, $method, $total),
        ];

        $paid = isset($form['payment']['paidAmount']) ? $this->pln($form['payment']['paidAmount']) : 0.0;
        if (abs($paid - $total) < 0.01 * (count($lines) + 2) && self::isForeign($form)) {
            $paid = $total; // różnica to tylko zaokrąglenia przy przeliczaniu waluty
        }
        if ($paid > 0) {
            $order['transactions'] = [['kind' => 'SALE', 'status' => 'SUCCESS', 'gateway' => 'Allegro', 'amountSet' => self::money(min($paid, $total))]];
        } else {
            $order['financialStatus'] = 'PENDING';
        }

        return $order;
    }

    private function note(array $form, string $method, float $total): string
    {
        $buyer = $form['buyer'] ?? [];
        $invoice = $form['invoice'] ?? [];
        $company = $invoice['address']['company'] ?? null;
        $toPay = isset($form['summary']['totalToPay']) ? $this->pln($form['summary']['totalToPay']) : null;
        $currency = $form['summary']['totalToPay']['currency'] ?? 'PLN';
        $foreign = self::isForeign($form);

        return implode("\n", array_filter([
            'Zamówienie z Allegro '.$form['id'],
            $foreign ? 'WYSYŁKA ZA GRANICĘ ('.($form['delivery']['address']['countryCode'] ?? '?').'): nadajesz z własnego magazynu, nie dostawca.' : null,
            $currency !== 'PLN' ? "Kupujący zapłacił w walucie: {$form['summary']['totalToPay']['amount']} {$currency}, przeliczone po średnim kursie NBP ".$this->rates->rate($currency).'.' : null,
            'Kupujący: '.($buyer['login'] ?? '?').(empty($buyer['email']) ? '' : ', '.$buyer['email']),
            empty($form['delivery']['address']['phoneNumber']) ? null : 'Telefon do dostawy: '.$form['delivery']['address']['phoneNumber'],
            'Dostawa: '.$method,
            ($form['payment']['type'] ?? '') === 'CASH_ON_DELIVERY' ? 'PŁATNOŚĆ PRZY ODBIORZE' : null,
            empty($invoice['required']) ? null : 'Faktura: '.implode(', ', array_filter([
                $company['name'] ?? trim(($invoice['address']['naturalPerson']['firstName'] ?? '').' '.($invoice['address']['naturalPerson']['lastName'] ?? '')),
                empty($company['taxId']) ? null : 'NIP '.$company['taxId'],
                $invoice['address']['street'] ?? null,
                trim(($invoice['address']['zipCode'] ?? '').' '.($invoice['address']['city'] ?? '')),
            ])),
            $toPay !== null && abs($toPay - $total) >= ($currency === 'PLN' ? 0.01 : 0.1) ? "Uwaga: na Allegro do zapłaty było {$toPay} zł (np. kupon)." : null,
            empty($form['messageToSeller']) ? null : 'Wiadomość kupującego: '.$form['messageToSeller'],
        ]));
    }

    private function tax(float $gross, AllegroSetting $s): array
    {
        $rate = $s->vat_percent / 100;

        return $rate <= 0 ? [] : [['title' => 'VAT', 'rate' => round($rate, 4), 'priceSet' => self::money($gross - $gross / (1 + $rate))]];
    }

    /** Kwota w złotych; zagraniczne serwisy podają ją w walucie kraju, więc przeliczamy po średnim kursie NBP. */
    private function pln(array $price): float
    {
        return round((float) $price['amount'] * $this->rates->rate($price['currency'] ?? 'PLN'), 2);
    }

    private static function isForeign(array $form): bool
    {
        return ($form['delivery']['address']['countryCode'] ?? 'PL') !== 'PL' || ! in_array($form['marketplace']['id'] ?? 'allegro-pl', ['allegro-pl', 'allegro-business-pl'], true);
    }

    private static function money(float $amount): array
    {
        return ['shopMoney' => ['amount' => number_format($amount, 2, '.', ''), 'currencyCode' => 'PLN']];
    }

    private static function boughtAt(array $form): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse(collect($form['lineItems'] ?? [])->max('boughtAt') ?: ($form['updatedAt'] ?? 'now'));
    }

    private function summary(array $form): array
    {
        return [
            'total' => rescue(fn () => $this->pln($form['summary']['totalToPay']), null, false),
            'items' => array_map(fn ($l) => ['name' => (string) $l['offer']['name'], 'qty' => (int) $l['quantity']], $form['lineItems'] ?? []),
            'bought_at' => self::boughtAt($form),
        ];
    }
}
