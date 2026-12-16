<?php

namespace App\Services\Trends;

use App\Services\AiContentService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * "Specjalista ds. zakupów" — AI układa sygnały (Google Trends, sprzedaż, sezon) w listę tematów
 * produktowych, które da się znaleźć w katalogu DropXL.
 */
class TrendAnalyst
{
    public const MAX_TOPICS = 10;

    public function __construct(private readonly AiContentService $ai) {}

    public function isConfigured(): bool
    {
        return $this->ai->isConfigured();
    }

    /**
     * @param  array<int, array{keyword: string, growth_percent: ?float, recent_avg: ?float}>  $trends
     * @param  array<int, array{title: string, type: string, recent: int, before: int}>  $sales
     * @param  array<string, int>  $categories  ścieżka => liczba produktów
     * @return array{summary: string, topics: array<int, array<string, mixed>>, cost_pln: float}
     */
    public function analyse(array $trends, array $sales, array $categories, string $today, array $bestSellers = [], array $queries = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Brak klucza OpenAI — agent nie może przygotować raportu.');
        }

        $payload = [
            'dzisiaj' => $today,
            'google_trends_polska' => $trends,
            'sprzedaz_nelhome_14_dni_vs_poprzednie_14' => $sales,
            'kategorie_katalogu_dostawcy' => $categories,
        ];
        if ($bestSellers !== []) {
            $payload['bestsellery_google_zakupy_polska'] = $bestSellers;
        }
        if ($queries !== []) {
            $payload['zapytania_google_prowadzace_do_nelhome'] = $queries;
        }

        $res = Http::withToken((string) config('neltools.openai.api_key'))
            ->acceptJson()->timeout(120)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->ai->model(),
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.3,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt()],
                    ['role' => 'user', 'content' => json_encode($payload, JSON_UNESCAPED_UNICODE)],
                ],
            ]);

        if ($res->failed()) {
            throw new RuntimeException('OpenAI HTTP '.$res->status().': '.mb_substr($res->body(), 0, 300));
        }

        $content = (string) ($res->json('choices.0.message.content') ?? '');
        $json = json_decode($content, true);
        if (! is_array($json)) {
            throw new RuntimeException('AI zwróciło nieczytelną odpowiedź.');
        }

        $cost = $this->ai->costFromUsagePln((int) $res->json('usage.prompt_tokens', 0), (int) $res->json('usage.completion_tokens', 0));

        return [
            'summary' => self::clean((string) ($json['podsumowanie'] ?? '')),
            'topics' => self::normalizeTopics($json['tematy'] ?? [], array_keys($categories)),
            'cost_pln' => $cost,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public static function normalizeTopics(mixed $raw, array $knownCategories): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $known = array_flip($knownCategories);
        $out = [];
        foreach ($raw as $t) {
            if (! is_array($t) || trim((string) ($t['nazwa'] ?? '')) === '') {
                continue;
            }
            $dir = (string) ($t['kierunek'] ?? 'rosnie');
            $basis = (string) ($t['podstawa'] ?? 'dane');
            $out[] = [
                'name' => mb_substr(self::clean((string) $t['nazwa']), 0, 190),
                'direction' => in_array($dir, ['rosnie', 'stabilny', 'sezonowy'], true) ? $dir : 'rosnie',
                'basis' => in_array($basis, ['dane', 'opinia_ai'], true) ? $basis : 'opinia_ai',
                'why' => mb_substr(self::clean((string) ($t['dlaczego'] ?? '')), 0, 600),
                'search_terms' => array_values(array_slice(array_filter(array_map(
                    fn ($x) => mb_strtolower(trim((string) $x)), (array) ($t['slowa'] ?? [])), fn ($x) => mb_strlen($x) >= 3), 0, 8)),
                'categories' => array_values(array_slice(array_filter((array) ($t['kategorie'] ?? []),
                    fn ($c) => is_string($c) && isset($known[$c])), 0, 4)),
            ];
            if (count($out) >= self::MAX_TOPICS) {
                break;
            }
        }

        return $out;
    }

    /** Usuwa nazwę hurtowni i znaczniki — zasada: to słowo nie pojawia się nigdzie. */
    public static function clean(string $text): string
    {
        $text = strip_tags($text);

        return trim((string) preg_replace('/\s{2,}/u', ' ', (string) preg_replace('/vida\s*xl/iu', '', $text)));
    }

    private function systemPrompt(): string
    {
        return <<<'TXT'
        Jesteś doświadczonym specjalistą ds. zakupów w polskim sklepie internetowym z meblami i wyposażeniem domu i ogrodu (nelhome.pl).
        Sklep sprzedaje produkty z katalogu dostawcy (lista kategorii w danych). Twoje zadanie: na podstawie danych wskaż,
        co teraz warto dodać do oferty.

        Dane:
        - google_trends_polska: frazy z ostatnich 3 miesięcy w Polsce; growth_percent = zmiana zainteresowania (ostatnie 2 tygodnie
          vs wcześniej), recent_avg = poziom zainteresowania 0–100 (porównywalny tylko w przybliżeniu).
        - sprzedaz_nelhome: co sprzedaje się w naszym sklepie (recent = sztuki w ostatnich 14 dniach, before = 14 dni wcześniej).
        - kategorie_katalogu_dostawcy: ścieżka kategorii => liczba produktów.
        - bestsellery_google_zakupy_polska (jeśli są): co NAJCZĘŚCIEJ KUPUJĄ Polacy w Google Zakupy w tym tygodniu
          (pozycja w rankingu, poprzednia pozycja, popyt, zmiana popytu). To najmocniejszy sygnał „co się sprzedaje”.
          Szukaj w nim typów produktów (nie marek), które pasują do kategorii dostawcy.
        - zapytania_google_prowadzace_do_nelhome (jeśli są): czego ludzie szukali w Google, gdy pokazał im się nasz sklep
          (impressions = wyświetlenia teraz, impressions_before = 28 dni wcześniej).
        - dzisiaj: data (uwzględnij sezon i nadchodzące okazje w Polsce w ciągu 2–6 tygodni).

        Zwróć JSON:
        {
          "podsumowanie": "2–4 zdania po polsku, prosto, bez żargonu: co się teraz dzieje na rynku i co proponujesz",
          "tematy": [
            {
              "nazwa": "konkretny typ produktu, np. 'Okrągły stolik kawowy' (nie ogólnik typu 'meble')",
              "kierunek": "rosnie" | "stabilny" | "sezonowy",
              "podstawa": "dane" jeśli wynika z Google Trends, bestsellerów Google, zapytań lub sprzedaży, "opinia_ai" jeśli tylko z wiedzy o sezonie,
              "dlaczego": "1–2 zdania z liczbami z danych, jeśli są",
              "slowa": ["3–6 RDZENI słów po polsku do wyszukania w tytułach produktów, bez końcówek, np. 'stolik kaw', 'ratan', 'szafk nocn'"],
              "kategorie": ["1–3 ścieżki DOKŁADNIE z listy kategorie_katalogu_dostawcy"]
            }
          ]
        }
        Zasady: maksymalnie 10 tematów, od najważniejszego. Tylko produkty, które realnie mogą być w katalogu dostawcy
        (meble, dom, ogród, zwierzęta, sport, dekoracje). Nie wymyślaj liczb. Nie używaj nazw marek ani nazwy dostawcy.
        TXT;
    }
}
