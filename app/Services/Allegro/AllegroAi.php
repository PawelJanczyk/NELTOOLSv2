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
     * @param array<string, string> $images podpis => zdjęcie z self::image()
     * @param bool $precise  dokładniejszy (droższy) model; gdy klucz nie ma do niego dostępu, pyta zwykły
     * @return array<string, mixed>
     */
    public function ask(string $system, string $text, array $images = [], bool $precise = false): array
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
                'model' => (string) ($precise ? config('neltools.openai.vision_model') : config('neltools.openai.model', 'gpt-4.1-mini')),
                'temperature' => 0,
                'response_format' => ['type' => 'json_object'],
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $content]],
            ]);
        if ($precise && in_array($res->status(), [400, 403, 404], true)) {
            return $this->ask($system, $text, $images);
        }
        $out = json_decode((string) $res->json('choices.0.message.content'), true);
        if ($res->failed() || ! is_array($out)) {
            throw new RuntimeException('AI nie odpowiedziało: '.self::error($res));
        }

        return $out;
    }

    /** Pobiera zdjęcie na serwer; OpenAI samo często nie zdąża pobrać go ze sklepu. */
    public function image(string $url): string
    {
        $res = Http::timeout(30)->retry(3, 1000, throw: false)->get($url);
        $type = strtolower(trim(explode(';', $res->header('Content-Type'))[0]));
        if ($res->failed() || ! in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new RuntimeException('Nie udało się pobrać zdjęcia do sprawdzenia (HTTP '.$res->status().').');
        }

        return 'data:'.$type.';base64,'.base64_encode($res->body());
    }

    private static function error(Response $res): string
    {
        return 'HTTP '.$res->status().' '.mb_substr((string) $res->json('error.message', ''), 0, 250);
    }
}
