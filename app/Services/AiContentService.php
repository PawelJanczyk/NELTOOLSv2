<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Generuje treści produktowe przez OpenAI:
 *  - mądry tytuł (model CZYTA produkt i rozumie, czym jest — "pomarańczowe rączki"
 *    → "Zestaw hantli regulowanych 2×15 kg"),
 *  - poprawny, SFORMATOWANY opis HTML (akapit wstępny + wypunktowane dane techniczne),
 *  - meta title / meta description (SEO).
 *
 * Zwraca też zużycie tokenów, żeby liczyć realny koszt.
 */
class AiContentService
{
    public function isConfigured(): bool
    {
        return (string) config('neltools.openai.api_key') !== '';
    }

    public function model(): string
    {
        return (string) config('neltools.openai.model', 'gpt-4.1-mini');
    }

    /**
     * Generuje treści dla jednego produktu.
     *
     * @param array<string, mixed> $product  wpis z parsera (raw z pliku)
     * @param array{title: bool, description: bool} $what  co generować
     * @return array{
     *   title: ?string, description_html: ?string,
     *   meta_title: ?string, meta_description: ?string,
     *   usage: array{input: int, output: int}
     * }
     */
    public function generate(array $product, array $what): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Brak OPENAI_API_KEY w .env — nie można użyć AI.');
        }

        $response = Http::withToken((string) config('neltools.openai.api_key'))
            ->acceptJson()
            ->timeout(90)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->model(),
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt($what)],
                    ['role' => 'user', 'content' => $this->userPayload($product)],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('OpenAI HTTP '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        $json = $response->json();
        $content = $json['choices'][0]['message']['content'] ?? '';
        $decoded = json_decode($content, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('OpenAI nie zwróciło poprawnego JSON.');
        }

        $usage = [
            'input' => (int) ($json['usage']['prompt_tokens'] ?? 0),
            'output' => (int) ($json['usage']['completion_tokens'] ?? 0),
        ];

        return [
            'title' => isset($decoded['title']) ? trim((string) $decoded['title']) : null,
            'description_html' => isset($decoded['description_html'])
                ? $this->sanitizeHtml((string) $decoded['description_html'])
                : null,
            'meta_title' => isset($decoded['meta_title']) ? mb_substr(trim((string) $decoded['meta_title']), 0, 70) : null,
            'meta_description' => isset($decoded['meta_description']) ? mb_substr(trim((string) $decoded['meta_description']), 0, 160) : null,
            'taxonomy_query' => isset($decoded['taxonomy_query']) ? trim((string) $decoded['taxonomy_query']) : null,
            'usage' => $usage,
        ];
    }

    /** Szacowany koszt w PLN dla N produktów (na podstawie średnich tokenów). */
    public function estimateCostPln(int $productCount): float
    {
        // Konserwatywne średnie: ~500 tokenów wejścia, ~500 wyjścia na produkt.
        $inputTokens = $productCount * 500;
        $outputTokens = $productCount * 500;

        $priceIn = (float) config('neltools.openai.price_input_per_1m', 0.40);
        $priceOut = (float) config('neltools.openai.price_output_per_1m', 1.60);
        $usdPln = (float) config('neltools.openai.usd_pln', 4.0);

        $usd = ($inputTokens / 1_000_000 * $priceIn) + ($outputTokens / 1_000_000 * $priceOut);

        return round($usd * $usdPln, 2);
    }

    /** Realny koszt w PLN na podstawie zużytych tokenów. */
    public function costFromUsagePln(int $inputTokens, int $outputTokens): float
    {
        $priceIn = (float) config('neltools.openai.price_input_per_1m', 0.40);
        $priceOut = (float) config('neltools.openai.price_output_per_1m', 1.60);
        $usdPln = (float) config('neltools.openai.usd_pln', 4.0);

        $usd = ($inputTokens / 1_000_000 * $priceIn) + ($outputTokens / 1_000_000 * $priceOut);

        return round($usd * $usdPln, 4);
    }

    /**
     * Wybiera najtrafniejszą kategorię z listy kandydatów Shopify.
     * Zwraca ID wybranej kategorii albo null.
     *
     * @param array<int, array{id: string, full_name: string}> $candidates
     */
    public function pickCategory(string $productTitle, string $productDescription, array $candidates): ?string
    {
        if (! $this->isConfigured() || $candidates === []) {
            return null;
        }
        if (count($candidates) === 1) {
            return $candidates[0]['id'];
        }

        $list = [];
        foreach ($candidates as $i => $c) {
            $list[] = ($i + 1).'. '.$c['full_name'];
        }
        $listStr = implode("\n", $list);

        $system = 'Jesteś klasyfikatorem produktów. Wybierz JEDNĄ, najtrafniejszą kategorię z listy '
            .'dla podanego produktu. Zwróć wyłącznie JSON: {"choice": NUMER} — numer z listy. '
            .'Jeśli żadna nie pasuje dobrze, zwróć {"choice": 0}.';

        $user = "Produkt: {$productTitle}\nOpis: ".mb_substr(strip_tags($productDescription), 0, 300)
            ."\n\nKategorie:\n{$listStr}";

        try {
            $response = Http::withToken((string) config('neltools.openai.api_key'))
                ->acceptJson()->timeout(30)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $this->model(),
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                ]);

            if ($response->failed()) {
                return $candidates[0]['id']; // fallback: pierwszy kandydat
            }

            $content = $response->json('choices.0.message.content') ?? '';
            $decoded = json_decode($content, true);
            $choice = (int) ($decoded['choice'] ?? 0);

            if ($choice >= 1 && $choice <= count($candidates)) {
                return $candidates[$choice - 1]['id'];
            }

            return null; // AI uznało, że żadna nie pasuje
        } catch (\Throwable) {
            return $candidates[0]['id'] ?? null;
        }
    }

    private function systemPrompt(array $what): string
    {
        $wantTitle = $what['title'] ?? false;
        $wantDesc = $what['description'] ?? false;

        $tasks = [];
        if ($wantTitle) {
            $tasks[] = <<<'T'
        - "title": krótki, naturalny polski tytuł produktu (maks. ok. 60 znaków).
          MUSISZ zrozumieć, CZYM jest produkt, czytając opis — nie tłumacz dosłownie.
          Przykład: surowe "Pomarańczowe rączki" dla zestawu ciężarków → "Zestaw hantli regulowanych 2×15 kg".
          Bez SKU. Bez marek (SONGMICS, VASAGLE, FEANDREA). Bez sztucznych nazw kolorów
          (cloud white → biały, rustic brown → brązowy, oak → dąb).
          Kolory proste: biały, czarny, szary, beżowy, dąb. Gabion = "kosz gabionowy" (NIGDY kojec/klatka/wybieg).
        T;
        }
        if ($wantDesc) {
            $tasks[] = <<<'T'
        - "description_html": poprawny, naturalny polski opis w HTML. STRUKTURA OBOWIĄZKOWA:
          * jeden akapit wstępny <p> (2-4 zdania, sprzedażowo, naturalnie, bez lania wody),
          * lista cech/zalet <ul><li>...</li></ul> (3-6 punktów),
          * jeśli są dane techniczne (wymiary, materiał, waga, zawartość zestawu) —
            osobny nagłówek <p><strong>Dane techniczne:</strong></p> i <ul> z punktami.
          NAPRAW błędy zepsutego tłumaczenia — surowy opis bywa bełkotem
          ("Miłoj bawi się w ogrodzie"), masz napisać poprawnie i sensownie po polsku.
          Używaj TYLKO danych z produktu — nie wymyślaj cech, których nie ma.
          Dozwolone tagi: <p>, <ul>, <li>, <strong>. Bez <script>, <style>, bez inline CSS.
        - "meta_title": SEO, do 60 znaków, po polsku.
        - "meta_description": SEO, do 155 znaków, po polsku.
        T;
        }

        // Zawsze prosimy o angielską frazę kategorii do taksonomii Shopify (jest anglojęzyczna)
        $tasks[] = <<<'T'
        - "taxonomy_query": 1-3 słowa PO ANGIELSKU nazywające typ produktu do wyszukania
          w taksonomii Shopify (np. "Trampolines", "Dumbbells", "Bookcases", "Office Chairs").
          To ma być ogólna nazwa kategorii produktu, nie cała nazwa produktu.
        T;

        $tasksStr = implode("\n", $tasks);

        return <<<PROMPT
        Jesteś polskim copywriterem e-commerce dla sklepu NELHOME.pl.
        Tworzysz konkretne, naturalne treści produktowe po polsku — bez sztucznego stylu AI,
        bez lania wody, bez obietnic spoza danych produktu.

        Zwróć WYŁĄCZNIE obiekt JSON (bez markdown, bez komentarzy) z polami:
        {$tasksStr}

        Jeśli jakiegoś pola nie masz generować, po prostu go nie dołączaj.
        PROMPT;
    }

    private function userPayload(array $product): string
    {
        $data = [
            'surowy_tytul' => $product['title'] ?? null,
            'surowy_opis' => trim(implode("\n", array_filter([
                $product['description'] ?? null,
                $product['description_1'] ?? null,
                $product['description_2'] ?? null,
            ]))),
            'kategoria' => $product['category'] ?? null,
            'marka' => $product['brand'] ?? null,
            'ean' => $product['ean'] ?? null,
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Usuwa niedozwolone tagi/atrybuty, zostawia prosty, bezpieczny HTML. */
    private function sanitizeHtml(string $html): string
    {
        // Usuń markdown code fences, jeśli model je dodał
        $html = preg_replace('/```html|```/', '', $html) ?? $html;
        // Zostaw tylko dozwolone tagi
        $html = strip_tags($html, '<p><ul><li><strong><br>');
        // Usuń ewentualne atrybuty (np. style, onclick)
        $html = preg_replace('/<(\w+)\s+[^>]*>/', '<$1>', $html) ?? $html;

        return trim($html);
    }
}
