<?php

namespace App\Services\Allegro;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Pytania do AI przy wystawianiu na Allegro (tekst i zdjęcia); odpowiedź zawsze w JSON. */
class AllegroAi
{
    public function isConfigured(): bool
    {
        return (string) config('neltools.openai.api_key') !== '';
    }

    /**
     * @param array<int|string, string> $images podpis => adres zdjęcia
     * @return array<string, mixed>
     */
    public function ask(string $system, string $text, array $images = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Brak klucza OpenAI w ustawieniach serwera, a jest potrzebny do przygotowania oferty.');
        }
        $content = [['type' => 'text', 'text' => $text]];
        foreach ($images as $label => $url) {
            $content[] = ['type' => 'text', 'text' => $label.':'];
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => $url, 'detail' => 'high']];
        }
        $res = Http::withToken((string) config('neltools.openai.api_key'))->acceptJson()->timeout(120)
            ->retry(3, 3000, fn ($e) => ! $e instanceof \Illuminate\Http\Client\RequestException || in_array($e->response->status(), [429, 500, 502, 503], true), throw: false)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => (string) config('neltools.openai.model', 'gpt-4.1-mini'),
                'temperature' => 0,
                'response_format' => ['type' => 'json_object'],
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $content]],
            ]);
        $out = json_decode((string) $res->json('choices.0.message.content'), true);
        if ($res->failed() || ! is_array($out)) {
            throw new RuntimeException('AI nie odpowiedziało: '.self::error($res));
        }

        return $out;
    }

    private static function error(Response $res): string
    {
        return 'HTTP '.$res->status().' '.mb_substr((string) $res->json('error.message', ''), 0, 250);
    }
}
