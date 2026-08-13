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
        $aiTitle = $aiContent['title'] ?? null;
        $aiDescription = $aiContent['description'] ?? null;

        $title = $aiTitle ?? $this->cleanTitle((string) ($product['title'] ?? ''), (string) ($product['sku'] ?? ''));

        $description = $aiDescription ?? $this->buildDescription($product);
        $bodyHtml = $this->wrapDescriptionWithBrand($description, (string) ($settings->delivery_note ?? ''));

        $category = trim((string) ($product['category'] ?? ''));
        $tags = [];
        if ($category !== '') {
            $segments = preg_split('/[>\/|]+/', $category) ?: [$category];
            $tags[] = trim(end($segments));
        }

        // Reguła "gotowy do publikacji" — wg ustaleń z użytkownikiem:
        // sensowny tytuł (z AI) + sformatowany opis (z AI) + zdjęcie + cena + stock > 0.
        $missing = [];
        if ($aiTitle === null || $aiTitle === '') {
            $missing[] = 'brak tytułu AI';
        }
        if ($aiDescription === null || $aiDescription === '') {
            $missing[] = 'brak opisu AI';
        }
        if (($product['images'] ?? []) === []) {
            $missing[] = 'brak zdjęć';
        }
        if (($product['price'] ?? null) === null) {
            $missing[] = 'brak ceny';
        }
        if ((int) ($product['stock'] ?? 0) <= 0) {
            $missing[] = 'stock = 0';
        }

        $ready = $missing === [];

        // BEZPIECZNIK: ACTIVE tylko gdy allow_active_publish=true, ustawienie active_if_stock i produkt gotowy.
        $status = 'DRAFT';
        $allowActive = (bool) ($settings->allow_active_publish ?? false);
        if ($allowActive && $settings->new_product_status === 'active_if_stock' && $ready) {
            $status = 'ACTIVE';
        }

        return [
            'title' => $title,
            'body_html' => $bodyHtml,
            'tags' => $tags,
            'product_type' => $tags[0] ?? null,
            'category_raw' => $category,
            'seo_title' => $aiContent['meta_title'] ?? null,
            'seo_description' => $aiContent['meta_description'] ?? null,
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

    private function wrapDescriptionWithBrand(string $description, string $deliveryNote = ''): string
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

        $body .= '<p><strong>'.e(self::BRAND_LINE).'</strong></p>';

        // Termin dostawy — drobnym tekstem, bez pogrubienia (na życzenie użytkownika).
        $deliveryNote = trim($deliveryNote);
        if ($deliveryNote !== '') {
            $body .= '<p style="font-size:0.9em;color:#666">'.e($deliveryNote).'</p>';
        }

        return $body;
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
