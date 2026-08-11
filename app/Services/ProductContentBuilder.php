<?php

namespace App\Services;

use App\Models\SyncSetting;

/**
 * Przygotowuje treści nowego produktu do wysłania do Shopify:
 * tytuł, opis (z doklejoną marką NELHOME.pl), tagi, kategoria, status.
 *
 * Na tym etapie BEZ AI — bierze surowe treści z pliku i doprawia je szablonem.
 * Warstwa AI (Etap 5) podłączy się przez metodę applyAiContent() bez zmiany reszty.
 *
 * Reguła "gotowy do publikacji" decyduje o statusie active vs draft.
 */
class ProductContentBuilder
{
    /** Stała stopka marki doklejana do każdego opisu. */
    public const BRAND_LINE = 'NELHOME.pl to gwarancja jakości — polski, oficjalny przedstawiciel znakomitych marek do Twojego domu!';

    /** Proste zamiany sztucznych nazw kolorów (zgodnie z briefem). */
    private const COLOR_REPLACEMENTS = [
        'chmura biała' => 'biały', 'cloud white' => 'biały',
        'rustic brown' => 'brązowy', 'ink black' => 'czarny',
        'greige' => 'beżowo-szary', 'oak' => 'dąb', 'walnut' => 'orzech',
    ];

    private const BRANDS = ['VASAGLE', 'SONGMICS', 'SONGMICSHOME', 'FEANDREA'];

    /**
     * @param array<string, mixed> $product  wpis z parsera
     * @param array<string, mixed>|null $aiContent  opcjonalne treści z AI (Etap 5)
     * @return array{
     *   title: string, body_html: string, tags: array<int,string>,
     *   product_type: ?string, ready: bool, missing: array<int,string>, status: string
     * }
     */
    public function build(array $product, SyncSetting $settings, ?array $aiContent = null): array
    {
        $title = $aiContent['title'] ?? $this->cleanTitle((string) ($product['title'] ?? ''), (string) ($product['sku'] ?? ''));

        $description = $aiContent['description'] ?? $this->buildDescription($product);
        $bodyHtml = $this->wrapDescriptionWithBrand($description);

        $category = trim((string) ($product['category'] ?? ''));
        $tags = [];
        if ($category !== '') {
            // Kategoria z pliku jako tag pomocniczy (np. ostatni segment ścieżki)
            $segments = preg_split('/[>\/|]+/', $category) ?: [$category];
            $tags[] = trim(end($segments));
        }

        // Reguła "gotowy do publikacji"
        $missing = [];
        if (($product['images'] ?? []) === []) {
            $missing[] = 'brak zdjęć';
        }
        if (($product['price'] ?? null) === null) {
            $missing[] = 'brak ceny';
        }
        if ($category === '') {
            $missing[] = 'brak kategorii';
        }
        if ((int) ($product['stock'] ?? 0) <= 0) {
            $missing[] = 'stock = 0';
        }

        $ready = $missing === [];

        // Status: respektuje ustawienie new_product_status.
        // 'draft' = zawsze draft (bezpieczny start).
        // 'active_if_stock' = active tylko gdy gotowy (spełnia regułę), inaczej draft.
        $status = 'DRAFT';
        if ($settings->new_product_status === 'active_if_stock' && $ready) {
            $status = 'ACTIVE';
        }

        return [
            'title' => $title,
            'body_html' => $bodyHtml,
            'tags' => $tags,
            'product_type' => $tags[0] ?? null,
            'ready' => $ready,
            'missing' => $missing,
            'status' => $status,
        ];
    }

    private function buildDescription(array $product): string
    {
        $parts = array_filter([
            $product['description'] ?? null,
            $product['description_1'] ?? null,
            $product['description_2'] ?? null,
        ]);

        $text = trim(implode("\n\n", $parts));

        if ($text === '') {
            $text = (string) ($product['title'] ?? 'Produkt');
        }

        return $text;
    }

    private function wrapDescriptionWithBrand(string $description): string
    {
        // Jeśli opis nie jest HTML-em, zawijamy akapity w <p>.
        $isHtml = $description !== strip_tags($description);
        if ($isHtml) {
            $body = $description;
        } else {
            $paragraphs = preg_split('/\n{2,}/', trim($description)) ?: [$description];
            $body = implode('', array_map(
                static fn ($p) => '<p>'.nl2br(e(trim($p))).'</p>',
                array_filter($paragraphs)
            ));
        }

        return $body.'<p><strong>'.e(self::BRAND_LINE).'</strong></p>';
    }

    /** Czyszczenie tytułu (bez AI): usuwa markę, SKU, sztuczne kolory, skraca. */
    public function cleanTitle(string $title, string $sku): string
    {
        foreach (self::BRANDS as $brand) {
            $title = preg_replace('/\b'.preg_quote($brand, '/').'\b/iu', '', $title) ?? $title;
        }
        if ($sku !== '') {
            $title = preg_replace('/'.preg_quote($sku, '/').'/iu', '', $title) ?? $title;
        }
        foreach (self::COLOR_REPLACEMENTS as $from => $to) {
            $title = preg_replace('/\b'.preg_quote($from, '/').'\b/iu', $to, $title) ?? $title;
        }
        $title = trim(preg_replace('/\s+/', ' ', $title) ?? $title, " \t\n\r\0\x0B-–—,|");

        if (mb_strlen($title) > 70) {
            $title = trim(mb_substr($title, 0, 67)).'...';
        }

        return $title !== '' ? mb_strtoupper(mb_substr($title, 0, 1)).mb_substr($title, 1) : 'Produkt';
    }
}
