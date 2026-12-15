<?php

namespace App\Services;

/**
 * Porównuje produkty z CSV Songmics z wariantami w Shopify.
 *
 * Priorytet dopasowania (zgodnie z briefem):
 *   1. SKU  → SKU wariantu
 *   2. Origin SKU → SKU wariantu
 *   3. EAN  → Barcode wariantu
 *
 * Dopasowanie po SKU/Origin SKU = existing (pewne).
 * Dopasowanie TYLKO po EAN = possible_match (wymaga decyzji człowieka),
 * bo różne SKU przy tym samym EAN może oznaczać inny wariant/zestaw.
 *
 * Statusy wynikowe: new | existing | possible_match | no_stock | invalid | missing_from_csv
 */
class ProductMatcher
{
    /**
     * @param array<int, array<string, mixed>> $csvProducts  wynik SongmicsCsvParser
     * @param array<int, array<string, mixed>> $shopifyVariants  wynik ShopifyClient::fetchAllVariants
     * @param array<int, string> $excludedVendors  dostawcy do pominięcia (lowercase), np. ['vidaxl']
     * @param string|null $onlySupplier  gdy podany (np. "songmics"), jako zniknięte z pliku traktujemy
     *   WYŁĄCZNIE produkty z takim ukrytym oznaczeniem dostawcy. Produkty innych dostawców
     *   i produkty bez oznaczenia nigdy nie trafią do zerowania/draftu.
     * @return array{matched: array<int, array<string, mixed>>, missing_from_csv: array<int, array<string, mixed>>, excluded_count: int, skipped_other_supplier: int}
     */
    public function match(array $csvProducts, array $shopifyVariants, array $excludedVendors = [], ?string $onlySupplier = null): array
    {
        // Produkty obcych dostawców (np. vidaXL) całkowicie odfiltrowujemy —
        // nie biorą udziału ani w dopasowaniu, ani w wykrywaniu "zniknionych".
        $excludedCount = 0;
        if ($excludedVendors !== []) {
            $filtered = [];
            foreach ($shopifyVariants as $variant) {
                $vendor = strtolower(trim((string) ($variant['vendor'] ?? '')));
                if ($vendor !== '' && in_array($vendor, $excludedVendors, true)) {
                    $excludedCount++;
                    continue;
                }
                $filtered[] = $variant;
            }
            $shopifyVariants = $filtered;
        }

        // Indeksy Shopify: SKU → wariant, EAN → wariant (pierwsze wystąpienie wygrywa)
        $bySku = [];
        $byEan = [];
        foreach ($shopifyVariants as $variant) {
            $sku = $this->normalizeSku($variant['sku'] ?? null);
            if ($sku !== null && ! isset($bySku[$sku])) {
                $bySku[$sku] = $variant;
            }
            $ean = $variant['barcode'] ?? null;
            if ($ean !== null && $ean !== '' && ! isset($byEan[$ean])) {
                $byEan[$ean] = $variant;
            }
        }

        $matched = [];
        $matchedShopifySkus = [];

        foreach ($csvProducts as $product) {
            $result = $product;
            $result['match_method'] = null;
            $result['shopify_variant'] = null;

            // invalid ma pierwszeństwo — brak wymaganych danych
            if (($product['validation_errors'] ?? []) !== []) {
                $result['comparison_status'] = 'invalid';
                $matched[] = $result;
                continue;
            }

            $csvSku = $this->normalizeSku($product['sku']);
            $csvOriginSku = $this->normalizeSku($product['origin_sku'] ?? null);
            $csvEan = $product['ean'] ?? null;

            $variant = null;
            $method = null;

            if ($csvSku !== null && isset($bySku[$csvSku])) {
                $variant = $bySku[$csvSku];
                $method = 'sku';
            } elseif ($csvOriginSku !== null && isset($bySku[$csvOriginSku])) {
                $variant = $bySku[$csvOriginSku];
                $method = 'origin_sku';
            } elseif ($csvEan !== null && isset($byEan[$csvEan])) {
                $variant = $byEan[$csvEan];
                $method = 'ean';
            }

            if ($variant !== null) {
                $result['match_method'] = $method;
                $result['shopify_variant'] = $variant;
                // EAN-only match jest niepewny → possible_match do ręcznej decyzji
                $result['comparison_status'] = $method === 'ean' ? 'possible_match' : 'existing';
                $matchedShopifySkus[$this->normalizeSku($variant['sku'] ?? null) ?? spl_object_id((object) $variant)] = true;
            } else {
                // Brak w Shopify → nowy; Stock=0 oznaczamy osobno (nadal do dodania, ale z flagą)
                $result['comparison_status'] = ($product['stock'] ?? 0) === 0 ? 'no_stock' : 'new';
            }

            $matched[] = $result;
        }

        // Produkty w Shopify, których nie ma w CSV (kandydaci do stock 0 / archiwizacji).
        // Uwaga: bierzemy tylko warianty z SKU — bez SKU nie jesteśmy w stanie ich śledzić.
        $csvSkuSet = [];
        foreach ($csvProducts as $product) {
            foreach ([$this->normalizeSku($product['sku']), $this->normalizeSku($product['origin_sku'] ?? null)] as $s) {
                if ($s !== null) {
                    $csvSkuSet[$s] = true;
                }
            }
        }
        $csvEanSet = [];
        foreach ($csvProducts as $product) {
            if (($product['ean'] ?? null) !== null) {
                $csvEanSet[$product['ean']] = true;
            }
        }

        $missingFromCsv = [];
        $skippedOtherSupplier = 0;
        foreach ($shopifyVariants as $variant) {
            $sku = $this->normalizeSku($variant['sku'] ?? null);
            if ($sku === null) {
                continue;
            }
            $inCsv = isset($csvSkuSet[$sku])
                || (($variant['barcode'] ?? null) !== null && isset($csvEanSet[$variant['barcode']]));
            if (! $inCsv) {
                if ($onlySupplier !== null && ($variant['supplier'] ?? null) !== $onlySupplier) {
                    // Inny dostawca albo brak oznaczenia — nie ruszamy (ochrona przed zerowaniem cudzych produktów).
                    $skippedOtherSupplier++;
                    continue;
                }
                $missingFromCsv[] = $variant;
            }
        }

        return [
            'matched' => $matched,
            'missing_from_csv' => $missingFromCsv,
            'excluded_count' => $excludedCount,
            'skipped_other_supplier' => $skippedOtherSupplier,
        ];
    }

    private function normalizeSku(?string $sku): ?string
    {
        if ($sku === null) {
            return null;
        }
        $sku = strtoupper(trim($sku));

        return $sku === '' ? null : $sku;
    }
}
