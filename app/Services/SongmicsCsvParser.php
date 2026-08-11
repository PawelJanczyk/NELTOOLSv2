<?php

namespace App\Services;

use RuntimeException;

/**
 * Parser pliku CSV Songmics (songmics-product-2b.csv).
 *
 * Jeden parser dla obu ścieżek: pobrania z URL i ręcznego uploadu.
 * Format jest stały (31 kolumn), więc walidujemy nagłówki jawnie
 * zamiast zgadywać kolumny po nazwach.
 */
class SongmicsCsvParser
{
    /** Kolumny wymagane — bez nich plik uznajemy za niepoprawny format. */
    private const REQUIRED_COLUMNS = [
        'SKU', 'Origin SKU', 'EAN', 'Brand', 'Category', 'Title',
        'Description', 'Price', 'Previous Price', 'Stock',
        'Shipping Fee', 'Product Link', 'image1',
    ];

    private const IMAGE_COLUMNS = [
        'image1', 'image2', 'image3', 'image4', 'image5', 'image6',
        'image7', 'image8', 'image9', 'image10', 'image11', 'image12',
    ];

    /**
     * @return array{products: array<int, array<string, mixed>>, warnings: array<int, string>}
     */
    public function parseFile(string $path): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("Nie można odczytać pliku: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Nie można otworzyć pliku: {$path}");
        }

        try {
            // BOM (EF BB BF) musi być usunięty PRZED fgetcsv — jeśli stoi przed
            // cudzysłowem pierwszego pola ("Create Time"), fgetcsv potraktuje
            // cudzysłowy jako zwykły tekst i nagłówek będzie uszkodzony.
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $headers = fgetcsv($handle, 0, ',', '"', '\\');
            if ($headers === false || $headers === [null]) {
                throw new RuntimeException('Plik CSV jest pusty.');
            }

            $headers = array_map(static fn ($h) => trim((string) $h), $headers);

            $missing = array_diff(self::REQUIRED_COLUMNS, $headers);
            if ($missing !== []) {
                throw new RuntimeException(
                    'Nieprawidłowy format CSV — brak kolumn: '.implode(', ', $missing)
                    .'. Czy to na pewno plik songmics-product-2b?'
                );
            }

            $index = array_flip($headers);
            $products = [];
            $warnings = [];
            $seenSkus = [];
            $line = 1;

            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                $line++;

                if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                    continue; // pusta linia
                }

                if (count($row) !== count($headers)) {
                    $warnings[] = "Linia {$line}: liczba pól (".count($row).') różni się od nagłówka ('.count($headers).') — pominięto.';
                    continue;
                }

                $get = static fn (string $col): string => isset($index[$col])
                    ? trim((string) ($row[$index[$col]] ?? ''))
                    : '';

                $sku = $get('SKU');

                $images = [];
                foreach (self::IMAGE_COLUMNS as $col) {
                    if (isset($index[$col])) {
                        $url = $get($col);
                        if ($url !== '' && str_starts_with($url, 'http')) {
                            $images[] = $url;
                        }
                    }
                }

                $product = [
                    'create_time' => $get('Create Time') ?: null,
                    'sku' => $sku,
                    'origin_sku' => $get('Origin SKU') ?: null,
                    'ean' => $this->normalizeEan($get('EAN')),
                    'brand' => $get('Brand') ?: null,
                    'category' => $get('Category') ?: null,
                    'title' => $get('Title') ?: null,
                    'description' => $get('Description') ?: null,
                    'description_1' => $get('Description 1') ?: null,
                    'description_2' => $get('Description 2') ?: null,
                    'price' => $this->parsePrice($get('Price')),
                    'previous_price' => $this->parsePrice($get('Previous Price')),
                    'stock' => $this->parseStock($get('Stock')),
                    'shipping_fee' => $this->parsePrice($get('Shipping Fee')),
                    'product_link' => $get('Product Link') ?: null,
                    'custom_stock_type' => $get('Custom Stock Type') ?: null,
                    'images' => $images,
                    'csv_line' => $line,
                ];

                // Walidacja — status invalid zamiast wyrzucania, żeby raport pokazał problem
                $product['validation_errors'] = $this->validate($product);

                if ($sku !== '') {
                    if (isset($seenSkus[$sku])) {
                        $warnings[] = "Linia {$line}: zduplikowane SKU {$sku} (pierwsze wystąpienie: linia {$seenSkus[$sku]}) — użyto pierwszego, duplikat pominięto.";
                        continue;
                    }
                    $seenSkus[$sku] = $line;
                }

                $products[] = $product;
            }

            return ['products' => $products, 'warnings' => $warnings];
        } finally {
            fclose($handle);
        }
    }

    /** @return array<int, string> */
    private function validate(array $product): array
    {
        $errors = [];

        if ($product['sku'] === '') {
            $errors[] = 'Brak SKU';
        }
        if ($product['title'] === null) {
            $errors[] = 'Brak tytułu';
        }
        if ($product['price'] === null) {
            $errors[] = 'Brak ceny';
        }
        if ($product['images'] === []) {
            $errors[] = 'Brak zdjęć';
        }

        return $errors;
    }

    private function parsePrice(string $value): ?float
    {
        if ($value === '') {
            return null;
        }
        // Tolerancja na przecinek dziesiętny i spacje tysięcy
        $normalized = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $value);
        if (! is_numeric($normalized)) {
            return null;
        }

        return round((float) $normalized, 2);
    }

    private function parseStock(string $value): int
    {
        if ($value === '' || ! is_numeric($value)) {
            return 0;
        }

        return max(0, (int) $value);
    }

    private function normalizeEan(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value);

        return $digits === '' ? null : $digits;
    }
}
