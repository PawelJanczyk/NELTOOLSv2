<?php

namespace App\Services\DropXl;

/**
 * Kategoria Shopify na podstawie kategorii Google, którą DropXL podaje przy każdym produkcie (kolumna Category_id).
 *
 * Tabela przejścia pochodzi z oficjalnej taksonomii Shopify (github.com/Shopify/product-taxonomy,
 * dist/en/integrations/all_mappings.json — odwrócone mapowanie Shopify → Google; przy kilku kandydatach
 * wybieramy najogólniejszą kategorię Shopify, która dokładnie odpowiada danej kategorii Google).
 * Pokrywa 99,8% produktów DropXL (stan 16.12.2026).
 */
class DropXlTaxonomy
{
    private ?array $map = null;

    private ?array $names = null;

    /** Polska nazwa kategorii Shopify, np. „Meble > Meble RTV”. */
    public function name(?string $gid): ?string
    {
        if (! $gid) {
            return null;
        }
        $this->names ??= json_decode((string) file_get_contents(resource_path('data/shopify_taxonomy_names_pl.json')), true) ?: [];

        return $this->names[substr($gid, strrpos($gid, '/') + 1)] ?? null;
    }

    /** gid kategorii Shopify, np. gid://shopify/TaxonomyCategory/fr-9, albo null. */
    public function shopifyCategoryFor(?string $googleId): ?string
    {
        $googleId = trim((string) $googleId);
        if ($googleId === '') {
            return null;
        }
        $this->map ??= json_decode((string) file_get_contents(resource_path('data/google_to_shopify_taxonomy.json')), true) ?: [];
        $id = $this->map[$googleId] ?? null;

        return $id ? 'gid://shopify/TaxonomyCategory/'.$id : null;
    }
}
