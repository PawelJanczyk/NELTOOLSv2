<?php

namespace App\Services\DropXl;

use App\Models\DropxlImport;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\ShopifyClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Cogodzinna aktualizacja stanów i cen produktów DropXL, które są już w Shopify.
 * Źródło: plik „stany i ceny” (vidaXL_pl_dropshipping_offer.csv, ~18 MB, ~430 tys. wierszy).
 *
 * Zasady (jak przy Songmics):
 *  - stan 0 → produkt zostaje, stan w Shopify = 0 (wyprzedany); gdy towar wróci, stan rośnie,
 *  - produktu nie ma w pliku → stan 0 i SZKIC (nic nie kasujemy),
 *  - stan > ACTIVATE_ABOVE (3) i produkt nie jest aktywny → AKTYWNY i opublikowany w kanałach jak Songmics
 *    (gdy w „Imporcie” wybrano „od razu aktywne”) — także szkice, które wróciły do oferty,
 *  - zmiana ceny zakupu → nowa cena według zasad z „Ceny i filtry”,
 *  - bezpiecznik: jeśli plik jest niepełny (za mało wierszy albo znika >20% naszych produktów) — nic nie zmieniamy.
 */
class DropXlOfferSync
{
    public const STATUS_KEY = 'dropxl:offer_status';

    public const MIN_ROWS = 100000;

    /** Zlecenie z panelu — wykona je proces na serwerze (harmonogram co minutę), nie przeglądarka. */
    public const REQUEST_KEY = 'dropxl:offer_requested';

    /** Od jakiego stanu produkt ma być aktywny (stan > 3). */
    public const ACTIVATE_ABOVE = 3;

    public function __construct(
        private readonly ShopifyClient $shopify,
        private readonly DropXlPricing $pricing,
        private readonly DropXlImportService $importer,
    ) {
    }

    public function status(): array
    {
        return Cache::get(self::STATUS_KEY, ['state' => 'idle']);
    }

    /** Czy aktualizacja właśnie trwa (status odświeżany w trakcie; po 10 min ciszy uznajemy, że padła). */
    public function isBusy(): bool
    {
        $s = $this->status();

        return in_array($s['state'] ?? null, ['queued', 'running'], true) && (time() - ($s['updated'] ?? 0)) < 600;
    }

    /** Zleca aktualizację — ruszy na serwerze w ciągu minuty. */
    public function request(): void
    {
        Cache::forever(self::REQUEST_KEY, time());
        $this->saveStatus(['state' => 'queued', 'stage' => 'czeka na serwer (do 1 min)']);
    }

    public function isConfigured(): bool
    {
        return (bool) DropxlSetting::current()->offerUrl();
    }

    /** Pobiera plik z panelu/.env i aktualizuje sklep. */
    public function run(?callable $log = null): array
    {
        $url = (string) DropxlSetting::current()->offerUrl();
        if ($url === '') {
            throw new RuntimeException('Brak linku do pliku stanów i cen DropXL (zakładka DropXL → Źródło danych).');
        }
        $path = tempnam(sys_get_temp_dir(), 'dropxl_offer_');
        try {
            $this->saveStatus(['state' => 'running', 'stage' => 'pobieranie']);
            $response = Http::timeout(300)->retry(2, 5000, throw: false)->sink($path)->get($url);
            if ($response->failed()) {
                throw new RuntimeException("Nie udało się pobrać pliku stanów DropXL (HTTP {$response->status()}).");
            }

            return $this->runFile($path, $log);
        } catch (Throwable $e) {
            $this->saveStatus(['state' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()->format('d.m H:i')]);
            $this->report('failed', ['error' => mb_substr($e->getMessage(), 0, 500)], []);
            throw $e;
        } finally {
            @unlink($path);
        }
    }

    public function runFile(string $path, ?callable $log = null): array
    {
        if (! $this->shopify->writesEnabled() || ! $this->shopify->isConfigured()) {
            throw new RuntimeException('Zapisy do Shopify są wyłączone albo brak połączenia — aktualizacja stanów pominięta.');
        }

        $imports = DropxlImport::where('status', 'created')->whereNotNull('shopify_product_id')->get()->keyBy('sku');
        [$offer, $rows] = $this->readOffer($path, $imports->keys()->flip()->all());

        if ($rows < self::MIN_ROWS) {
            throw new RuntimeException("Plik stanów wygląda na niepełny ({$rows} wierszy) — nic nie zmieniono.");
        }
        $missing = $imports->keys()->diff(array_keys($offer));
        if ($imports->count() >= 20 && $missing->count() > 0.2 * $imports->count()) {
            throw new RuntimeException("W pliku brakuje {$missing->count()} z {$imports->count()} naszych produktów — podejrzane, nic nie zmieniono.");
        }

        $items = [];
        $add = function (DropxlImport $imp, string $result, ?string $msg = null) use (&$items): void {
            $items[] = ['sku' => $imp->sku, 'title' => mb_substr((string) $imp->title, 0, 200), 'result' => $result,
                'message' => $msg ? mb_substr($msg, 0, 500) : null, 'product_id' => $imp->shopify_product_id];
        };
        $settings = DropxlSetting::current();
        $autoActivate = $this->importer->publishesActive($settings);
        $overrides = $this->pricing->categoryOverrides();
        $st = ['state' => 'running', 'stage' => 'aktualizacja', 'total' => $imports->count(), 'done' => 0,
            'stock_changed' => 0, 'price_changed' => 0, 'to_draft' => 0, 'back' => 0, 'activated' => 0, 'errors' => 0, 'rows' => $rows];
        $this->saveStatus($st);

        foreach ($imports as $sku => $imp) {
            try {
                $o = $offer[$sku] ?? null;
                if ($o === null) {
                    if ($imp->missing_since === null) {
                        $this->setStock($imp, 0);
                        $this->shopify->setProductStatus($imp->shopify_product_id, 'DRAFT');
                        $imp->update(['missing_since' => now(), 'shopify_status' => 'draft', 'message' => 'Zniknął z oferty DropXL '.now()->format('d.m H:i').' — stan 0, szkic.']);
                        $st['to_draft']++;
                        $add($imp, 'to_draft', 'Zniknął z oferty DropXL — stan 0, szkic.');
                    }
                } else {
                    DropxlProduct::where('sku', $sku)->update(['stock' => $o['stock'], 'b2b_price' => $o['b2b'], 'webshop_price' => $o['webshop']]);
                    if ($imp->missing_since !== null) {
                        $imp->missing_since = null;
                        $imp->message = 'Wrócił do oferty DropXL '.now()->format('d.m H:i').'.';
                        $st['back']++;
                        $add($imp, 'back', 'Wrócił do oferty DropXL (stan '.$o['stock'].').');
                    }
                    if ($imp->last_stock !== $o['stock']) {
                        $this->setStock($imp, $o['stock']);
                        $st['stock_changed']++;
                    }
                    if ($o['b2b'] !== null && $o['b2b'] > 0) {
                        $path = $imp->category_path ?? (string) DropxlProduct::where('sku', $sku)->value('category_path');
                        $q = $this->pricing->quoteFor($sku, $path, $o['b2b'], $o['webshop'], $settings, $overrides);
                        if ($imp->price === null || abs($q['price'] - $imp->price) >= 0.01) {
                            $add($imp, 'price', ($imp->price !== null ? number_format((float) $imp->price, 2, ',', ' ').' zł → ' : '').number_format($q['price'], 2, ',', ' ').' zł');
                            $this->shopify->updateVariantPrice($imp->shopify_product_id, $imp->shopify_variant_id, $q['price']);
                            $imp->price = $q['price'];
                            $imp->b2b_price = $o['b2b'];
                            $st['price_changed']++;
                        }
                    }
                    if ($autoActivate && $o['stock'] > self::ACTIVATE_ABOVE && $imp->shopify_status !== 'active') {
                        $warning = $this->importer->activateAndPublish($imp->shopify_product_id);
                        $imp->shopify_status = 'active';
                        $imp->message = $warning ?? 'Aktywny (stan '.$o['stock'].') '.now()->format('d.m H:i').'.';
                        $st['activated']++;
                        $add($imp, $warning ? 'warn' : 'activated', $warning ?? 'Stan '.$o['stock'].' szt.');
                    }
                    $imp->synced_at = now();
                    $imp->save();
                }
            } catch (Throwable $e) {
                $imp->update(['message' => 'Aktualizacja stanu/ceny nieudana: '.mb_substr($e->getMessage(), 0, 1000)]);
                $st['errors']++;
                $add($imp, 'failed', $e->getMessage());
            }
            $st['done']++;
            if ($st['done'] % 20 === 0) {
                $this->saveStatus($st);
            }
        }

        $st['state'] = 'completed';
        $st['finished_at'] = now()->format('d.m H:i');
        $st['report_id'] = $this->report('completed', array_intersect_key($st, array_flip(['total', 'stock_changed', 'price_changed', 'to_draft', 'back', 'activated', 'errors', 'rows'])), $items);
        $this->saveStatus($st);
        $log && $log("Stany: {$st['stock_changed']}, ceny: {$st['price_changed']}, do szkicu: {$st['to_draft']}, aktywowane: {$st['activated']}, błędy: {$st['errors']}.");

        return $st;
    }

    private function setStock(DropxlImport $imp, int $qty): void
    {
        if (! $imp->inventory_item_id && $imp->shopify_variant_id) {
            $imp->inventory_item_id = $this->shopify->variantInventoryItemId($imp->shopify_variant_id);
        }
        if (! $imp->inventory_item_id) {
            throw new RuntimeException('Brak pozycji magazynowej wariantu w Shopify.');
        }
        $this->shopify->setInventoryQuantity($imp->inventory_item_id, max(0, $qty));
        $imp->last_stock = max(0, $qty);
        $imp->save();
    }

    /**
     * @param array<string, int> $wanted  SKU => cokolwiek (tylko te zapamiętujemy)
     * @return array{0: array<string, array{stock: int, b2b: ?float, webshop: ?float}>, 1: int}
     */
    private function readOffer(string $path, array $wanted): array
    {
        $h = fopen($path, 'rb');
        if ($h === false) {
            throw new RuntimeException('Nie można otworzyć pliku stanów.');
        }
        try {
            $header = fgetcsv($h, 0, ',', '"', '');
            $header = array_map(fn ($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c)), $header ?: []);
            $idx = array_flip($header);
            foreach (['SKU', 'Stock', 'B2B price'] as $col) {
                if (! isset($idx[$col])) {
                    throw new RuntimeException('Nieprawidłowy plik stanów DropXL — brak kolumny '.$col.'.');
                }
            }
            $out = [];
            $rows = 0;
            $num = fn ($v) => ($v = trim((string) $v)) === '' ? null : (float) str_replace(',', '.', $v);
            while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
                if ($r === [null]) {
                    continue;
                }
                $rows++;
                $sku = trim((string) ($r[$idx['SKU']] ?? ''));
                if ($sku === '' || ! isset($wanted[$sku])) {
                    continue;
                }
                $out[$sku] = [
                    'stock' => max(0, (int) ($r[$idx['Stock']] ?? 0)),
                    'b2b' => $num($r[$idx['B2B price']] ?? ''),
                    'webshop' => isset($idx['Webshop price']) ? $num($r[$idx['Webshop price']] ?? '') : null,
                ];
            }

            return [$out, $rows];
        } finally {
            fclose($h);
        }
    }

    private function report(string $state, array $summary, array $items): ?int
    {
        try {
            return \App\Models\DropxlReport::record('offer', $state, null, $summary, $items)->id;
        } catch (Throwable) {
            return null;
        }
    }

    private function saveStatus(array $s): void
    {
        $s['updated'] = time();
        Cache::put(self::STATUS_KEY, $s, now()->addDays(3));
    }
}
