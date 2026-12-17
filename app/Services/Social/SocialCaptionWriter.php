<?php

namespace App\Services\Social;

use App\Models\SocialSetting;
use App\Services\AiContentService;
use App\Services\DropXl\DropXlBrandScrubber;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pisze treść posta (OpenAI, ten sam model co opisy produktów).
 * Fakty (cena, promocja, dostawa) dopisujemy sami — AI pisze tylko zachętę na podstawie danych produktu.
 * Nazwa hurtowni nie może się pojawić: czyścimy dane przed wysłaniem do AI i wynik po.
 */
class SocialCaptionWriter
{
    public function __construct(
        private readonly AiContentService $ai,
        private readonly DropXlBrandScrubber $scrubber,
    ) {}

    /**
     * @param array<string, mixed> $p produkt z SocialProductPicker
     * @return array{caption: string, cost_pln: float}
     */
    public function write(array $p, SocialSetting $s): array
    {
        if (! $this->ai->isConfigured()) {
            throw new RuntimeException('Brak klucza OpenAI (OPENAI_API_KEY) — agent nie napisze treści posta.');
        }

        $title = $this->scrubber->title((string) $p['title']);
        $desc = (string) $this->scrubber->text(mb_substr((string) $p['description'], 0, 700));

        $response = Http::withToken((string) config('neltools.openai.api_key'))
            ->acceptJson()->timeout(60)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $this->ai->model(),
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.8,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt()],
                    ['role' => 'user', 'content' => json_encode([
                        'nazwa' => $title,
                        'rodzaj' => $p['type'] ?? '',
                        'opis' => $desc,
                    ], JSON_UNESCAPED_UNICODE)],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('OpenAI HTTP '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }
        $json = $response->json();
        $decoded = json_decode((string) ($json['choices'][0]['message']['content'] ?? ''), true);
        $text = trim((string) ($decoded['tekst'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('OpenAI nie zwróciło treści posta.');
        }

        $caption = $this->compose($text, $p, $s);

        return [
            'caption' => $caption,
            'cost_pln' => $this->ai->costFromUsagePln((int) ($json['usage']['prompt_tokens'] ?? 0), (int) ($json['usage']['completion_tokens'] ?? 0)),
        ];
    }

    /** Tekst AI + fakty, które wstawiamy sami (bez ryzyka pomyłki w cenie). */
    public function compose(string $aiText, array $p, SocialSetting $s): string
    {
        $lines = [$this->clean($aiText), ''];
        $price = self::money((float) $p['price']);
        if (($p['compare_at'] ?? null) !== null && $p['compare_at'] > $p['price']) {
            $lines[] = "💰 Teraz {$price} zł zamiast ".self::money((float) $p['compare_at']).' zł';
        } else {
            $lines[] = "💰 Cena: {$price} zł";
        }
        if ((int) $s->free_shipping_from > 0 && $p['price'] >= (int) $s->free_shipping_from) {
            $lines[] = '🚚 Darmowa dostawa';
        }
        $lines[] = '🧾 Faktura VAT na życzenie';

        return trim(implode("\n", $lines));
    }

    public function clean(string $text): string
    {
        $text = (string) $this->scrubber->text(str_replace(["\r\n", "\r"], "\n", $text)) ?: '';
        // scrubber->text skleja białe znaki — przywróć akapity zapisane jako „ || ”
        $text = str_replace(' || ', "\n\n", $text);
        // bez linków i hasztagów od AI (dodajemy własne)
        $text = preg_replace('#https?://\S+#u', '', $text) ?? $text;
        $text = preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $text) ?? $text;

        if ($this->scrubber->containsBrand($text)) {
            throw new RuntimeException('Treść zawierała nazwę hurtowni — odrzucona.');
        }

        return trim($text);
    }

    public static function money(float $v): string
    {
        return number_format($v, fmod($v, 1.0) == 0.0 ? 0 : 2, ',', ' ');
    }

    private function systemPrompt(): string
    {
        return <<<'TXT'
Jesteś copywriterem polskiego sklepu z meblami i wyposażeniem wnętrz NELHOME.pl.
Piszesz krótki post na Facebooka i Instagram o jednym produkcie.

Zasady:
- Pisz po polsku, ciepło i konkretnie, bez przesady i bez wykrzykników w każdym zdaniu.
- Pierwsze zdanie ma zatrzymać przewijanie (pytanie albo obraz sytuacji z życia), max 1 emoji.
- Potem 2–3 krótkie zdania o korzyściach — TYLKO na podstawie podanej nazwy i opisu. Nie wymyślaj wymiarów,
  materiałów, kolorów ani cech, których nie ma w danych.
- Na końcu jedno zdanie zachęty do zakupu (bez linku).
- Nie podawaj ceny, dostawy ani terminów — dopiszemy je sami.
- Bez hasztagów, bez linków, bez nazw innych sklepów, producentów i hurtowni.
- Razem 300–550 znaków. Akapity oddziel znakami " || ".

Zwróć JSON: {"tekst": "..."}
TXT;
    }
}
