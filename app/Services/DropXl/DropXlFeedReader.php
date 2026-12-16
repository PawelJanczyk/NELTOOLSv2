<?php

namespace App\Services\DropXl;

use Generator;
use RuntimeException;
use ZipArchive;

/**
 * Czyta główny plik DropXL (vidaXL_pl_dropshipping.csv, ~2,4 GB, ~430 tys. wierszy)
 * wiersz po wierszu — bez wczytywania całości do pamięci i bez rozpakowywania ZIP na dysk.
 *
 * Zwraca znormalizowane wiersze. Wiersze bez SKU, tytułu, kategorii lub zdjęcia są pomijane
 * (produkt bez zdjęć nie może trafić do sklepu — zasada Google Merchant Center).
 */
class DropXlFeedReader
{
    public const REQUIRED_COLUMNS = [
        'SKU', 'Title', 'Category', 'Image 1', 'Stock', 'B2B price', 'Webshop price', 'EAN',
    ];

    /** Liczba pominiętych wierszy w ostatnim odczycie. */
    public int $skipped = 0;

    public function __construct(private readonly DropXlBrandScrubber $scrubber = new DropXlBrandScrubber())
    {
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(string $path): Generator
    {
        $this->skipped = 0;
        [$handle, $zip] = $this->open($path);

        try {
            $bom = fread($handle, 3);
            $headerLine = $bom === "\xEF\xBB\xBF" ? '' : $bom;
            $headers = $this->readHeader($handle, $headerLine);

            $missing = array_diff(self::REQUIRED_COLUMNS, $headers);
            if ($missing !== []) {
                throw new RuntimeException('Nieprawidłowy plik DropXL — brak kolumn: '.implode(', ', $missing));
            }
            $index = array_flip($headers);
            $imageCols = array_values(array_filter($headers, static fn ($h) => preg_match('/^image \d+$/i', $h)));
            usort($imageCols, static fn ($a, $b) => (int) preg_replace('/\D/', '', $a) <=> (int) preg_replace('/\D/', '', $b));

            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== count($headers)) {
                    $this->skipped++;
                    continue;
                }
                $get = static fn (string $col): string => isset($index[$col]) ? trim((string) $row[$index[$col]]) : '';

                $images = [];
                foreach ($imageCols as $col) {
                    $url = $get($col);
                    if ($url !== '' && preg_match('#^https?://#i', $url)) {
                        $images[] = $url;
                    }
                }

                $sku = $get('SKU');
                $title = $this->scrubber->title($get('Product_title') ?: $get('Title'), $sku);
                $category = $this->normalizeCategory($get('Category'));
                if ($sku === '' || $title === '' || $category === '' || $images === []) {
                    $this->skipped++;
                    continue;
                }

                yield [
                    'sku' => $sku,
                    'ean' => preg_replace('/\D/', '', $get('EAN')) ?: null,
                    'title' => $title,
                    'category_path' => $category,
                    'google_category_id' => $get('Category_id') ?: null,
                    'brand' => $this->scrubber->text($get('Brand') ?: null),
                    'stock' => max(0, (int) $get('Stock')),
                    'b2b_price' => $this->price($get('B2B price')),
                    'webshop_price' => $this->price($get('Webshop price')),
                    'parcel_or_pallet' => strtolower($get('Parcel_or_pallet')) ?: null,
                    'packages' => $get('Number_of_packages') !== '' ? (int) $get('Number_of_packages') : null,
                    'weight' => $this->price($get('Weight')),
                    'color' => $this->scrubber->text($get('Color') ?: null),
                    'size' => $this->scrubber->text(mb_substr($get('Size'), 0, 191) ?: null),
                    'delivery_days' => $get('estimated_total_delivery_time') !== '' ? (int) $get('estimated_total_delivery_time') : null,
                    'images' => $images,
                    'gpsr_url' => $this->scrubber->gpsrUrl($get('HTML_description') ?: $get('Description')),
                    'description_html' => $this->scrubber->html($get('HTML_description') ?: ($get('Description') ?: null)) ?: null,
                    'properties_html' => $this->scrubber->html($get('Properties') ?: null) ?: null,
                    'link' => mb_substr($get('Link'), 0, 500) ?: null,
                ];
            }
        } finally {
            fclose($handle);
            $zip?->close();
        }
    }

    /** Ścieżka kategorii w formie "A > B > C" (pojedyncze spacje wokół ">"). */
    public function normalizeCategory(string $category): string
    {
        $parts = array_values(array_filter(array_map('trim', explode('>', $category)), static fn ($p) => $p !== ''));

        return implode(' > ', $parts);
    }

    /** @return array{0: resource, 1: ?ZipArchive} */
    private function open(string $path)
    {
        if (! is_readable($path)) {
            throw new RuntimeException("Nie można odczytać pliku: {$path}");
        }

        // Rozpoznajemy po zawartości (nagłówek ZIP "PK"), nie po rozszerzeniu.
        $isZip = file_get_contents($path, false, null, 0, 2) === 'PK';
        if (! $isZip) {
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new RuntimeException("Nie można otworzyć pliku: {$path}");
            }

            return [$handle, null];
        }

        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Brak rozszerzenia PHP "zip" na serwerze — włącz je w panelu hostingu.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Nie można otworzyć archiwum ZIP z DropXL.');
        }
        $name = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if ($entry !== false && str_ends_with(strtolower($entry), '.csv')) {
                $name = $entry;
                break;
            }
        }
        if ($name === null) {
            $zip->close();
            throw new RuntimeException('W archiwum DropXL nie ma pliku CSV.');
        }
        $handle = $zip->getStream($name);
        if ($handle === false) {
            $zip->close();
            throw new RuntimeException('Nie można odczytać CSV z archiwum DropXL.');
        }

        return [$handle, $zip];
    }

    /** @return array<int, string> */
    private function readHeader($handle, string $prefix): array
    {
        // Nagłówek nie zawiera pól wielowierszowych — wystarczy jedna linia.
        $line = $prefix.(string) fgets($handle);
        $headers = str_getcsv(rtrim($line, "\r\n"), ',', '"', '');

        return array_map(static fn ($h) => trim((string) $h), $headers);
    }

    private function price(string $value): ?float
    {
        if ($value === '') {
            return null;
        }
        $normalized = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $value);

        return is_numeric($normalized) ? round((float) $normalized, 2) : null;
    }
}
