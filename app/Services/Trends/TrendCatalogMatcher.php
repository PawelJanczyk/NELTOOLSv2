<?php

namespace App\Services\Trends;

use App\Models\DropxlCategory;
use App\Models\DropxlImport;
use App\Models\DropxlPick;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlPricing;

/**
 * Szuka produktów DropXL pasujących do tematu trendu.
 * Tylko produkty gotowe do importu: na stanie, z EAN i zdjęciami, jeszcze nie wysłane do sklepu.
 */
class TrendCatalogMatcher
{
    public const PER_TOPIC = 8;

    public function __construct(private readonly DropXlPricing $pricing) {}

    /** Kategorie (poziom 1–2) do podpowiedzi dla AI: ścieżka => liczba produktów. */
    public function categoryOutline(int $maxLevel = 2): array
    {
        return DropxlCategory::where('level', '<=', $maxLevel)->where('product_count', '>', 0)
            ->orderBy('path')->pluck('product_count', 'path')->all();
    }

    /**
     * @param  array<int, string>  $terms  rdzenie słów, np. ["stolik kaw", "ratan"]
     * @param  array<int, string>  $categories  ścieżki kategorii (dowolny poziom)
     * @return array{products: array<int, array<string, mixed>>, categories: array<int, array<string, mixed>>}
     */
    public function match(array $terms, array $categories): array
    {
        $terms = array_values(array_filter(array_map(fn ($t) => mb_strtolower(trim((string) $t)), $terms), fn ($t) => self::words($t) !== []));
        $categories = array_values(array_filter(array_map('trim', $categories)));

        $products = $terms === [] ? [] : $this->products($terms, $categories);
        if ($products === [] && $terms !== [] && $categories !== []) {
            $products = $this->products($terms, []); // AI mogło wskazać złą kategorię — szukamy w całej bazie
        }

        return [
            'products' => $products,
            'categories' => $this->categoryInfo($categories),
        ];
    }

    /** Produkty gotowe do importu: na stanie, z EAN, ceną i zdjęciami. */
    private function readyQuery()
    {
        return DropxlProduct::query()
            ->select(['sku', 'ean', 'title', 'category_path', 'stock', 'b2b_price', 'webshop_price', 'images', 'parcel_or_pallet'])
            ->where('stock', '>', 0)
            ->whereNotNull('ean')->where('ean', '!=', '')
            ->whereNotNull('b2b_price')
            ->where('images', '!=', '[]');
    }

    private function products(array $terms, array $categories): array
    {
        $q = $this->readyQuery()
            ->where(function ($w) use ($terms): void {
                foreach ($terms as $t) {
                    // Wieloczłonowy rdzeń ("szafk nocn") = wszystkie słowa muszą wystąpić w tytule.
                    $w->orWhere(function ($a) use ($t): void {
                        foreach (self::words($t) as $word) {
                            $a->where('title', 'like', '%'.addcslashes($word, '%_\\').'%');
                        }
                    });
                }
            });

        if ($categories !== []) {
            $q->where(function ($w) use ($categories): void {
                foreach ($categories as $c) {
                    $w->orWhere('category_path', $c)->orWhere('category_path', 'like', addcslashes($c, '%_\\').' > %');
                }
            });
        }

        return $this->decorate($q->limit(400)->get(), $terms, self::PER_TOPIC);
    }

    /** Pomija już zaimportowane, liczy cenę sprzedaży i trafność, zwraca najlepsze. */
    private function decorate($rows, array $terms, int $limit): array
    {
        $imported = DropxlImport::pluck('sku')->flip();
        $rows = $rows->reject(fn ($p) => isset($imported[$p->sku]));
        if ($rows->isEmpty()) {
            return [];
        }

        $picked = DropxlPick::whereIn('sku', $rows->pluck('sku'))->pluck('sku')->flip();
        $s = DropxlSetting::current();
        $overrides = $this->pricing->categoryOverrides();

        return $rows
            ->map(function ($p) use ($terms, $picked, $s, $overrides) {
                $title = mb_strtolower((string) $p->title);
                $score = 0;
                foreach ($terms as $t) {
                    $all = true;
                    foreach (self::words($t) as $word) {
                        $all = $all && str_contains($title, $word);
                    }
                    $score += $all ? count(self::words($t)) : 0;
                }
                $quote = $this->pricing->quote((float) $p->b2b_price, $p->webshop_price !== null ? (float) $p->webshop_price : null,
                    $s, $this->pricing->markupForPath((string) $p->category_path, $overrides));
                $images = is_array($p->images) ? $p->images : (json_decode((string) $p->images, true) ?: []);

                return [
                    'sku' => $p->sku,
                    'title' => $p->title,
                    'category' => $p->category_path,
                    'stock' => (int) $p->stock,
                    'price' => $quote['price'],
                    'margin_percent' => $quote['margin_percent'],
                    'image' => $images[0] ?? null,
                    'picked' => isset($picked[$p->sku]),
                    'score' => $score,
                ];
            })
            ->sortBy([['score', 'desc'], ['stock', 'desc']])
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Produkty DropXL o tych samych kodach EAN (np. bestsellery z Google), gotowe do importu.
     *
     * @param  array<int, string>  $eans
     * @return array<int, array<string, mixed>>
     */
    public function byEans(array $eans): array
    {
        $eans = array_values(array_unique(array_filter(array_map(fn ($e) => ltrim(preg_replace('/\D/', '', (string) $e), '0'), $eans))));
        if ($eans === []) {
            return [];
        }
        // EAN w feedzie i GTIN w Google mogą różnić się zerami wiodącymi — porównujemy bez nich.
        $variants = [];
        foreach ($eans as $e) {
            $variants[] = $e;
            $variants[] = '0'.$e;
            $variants[] = '00'.$e;
        }

        return $this->decorate(
            $this->readyQuery()->whereIn('ean', $variants)->limit(200)->get(),
            [],
            self::PER_TOPIC * 3
        );
    }

    /** @return array<int, string> */
    public static function words(string $term): array
    {
        return array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim($term))) ?: [], fn ($w) => mb_strlen($w) >= 3));
    }

    private function categoryInfo(array $categories): array
    {
        if ($categories === []) {
            return [];
        }

        return DropxlCategory::whereIn('path', $categories)
            ->get(['path', 'product_count', 'in_stock_count', 'selected'])
            ->map(fn ($c) => ['path' => $c->path, 'product_count' => (int) $c->product_count,
                'in_stock' => (int) $c->in_stock_count, 'selected' => $this->isCovered($c->path)])
            ->values()->all();
    }

    /** Czy kategoria (lub jej przodek / potomek) jest zaznaczona w DropXL — wtedy jej produkty są w bazie. */
    private function isCovered(string $path): bool
    {
        return DropxlCategory::where('selected', true)
            ->where(fn ($w) => $w->where('path', $path)
                ->orWhere('path', 'like', addcslashes($path, '%_\\').' > %'))
            ->exists()
            || DropxlCategory::where('selected', true)->get(['path'])
                ->contains(fn ($c) => str_starts_with($path, $c->path.' > '));
    }
}
