<?php

namespace App\Services\Seo;

use App\Models\SeoSetting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Zapytania do Claude API z odpowiedzią w ustalonym formacie JSON. */
class ClaudeClient
{
    private const URL = 'https://api.anthropic.com/v1';

    /** Dostępne modele: nazwa i cena w USD za 1 mln tokenów (wejście, wyjście). */
    public const MODELS = [
        'claude-opus-5-6' => ['Claude Opus 5.6 (zalecany)', 4.0, 20.0],
        'claude-sonnet-5-6' => ['Claude Sonnet 5.6 (o połowę tańszy)', 2.0, 10.0],
    ];

    /** Sprawdza klucz bez kosztu. Zwraca komunikat błędu albo null. */
    public function checkKey(string $key, string $model): ?string
    {
        $r = $this->http($key)->timeout(20)->get(self::URL.'/models/'.$model);

        return match (true) {
            $r->successful() => null,
            $r->status() === 401 => 'Claude nie przyjmuje tego klucza. Skopiuj go jeszcze raz w całości.',
            default => 'Nie udało się sprawdzić klucza (HTTP '.$r->status().'): '.$this->error($r->json(), $r->body()),
        };
    }

    /**
     * @param array<int, array<string, mixed>> $content
     * @param array<string, mixed> $schema
     * @return array{data: array<string, mixed>, cost_pln: float}
     */
    public function json(string $system, array $content, array $schema): array
    {
        $s = SeoSetting::current();
        if (! $s->hasKey()) {
            throw new RuntimeException('Brak klucza Claude API.');
        }
        $r = $this->http((string) $s->claude_key)->timeout(240)
            ->retry([5000, 20000], throw: false, when: fn ($e) => $e instanceof \Illuminate\Http\Client\RequestException
                && in_array($e->response->status(), [429, 500, 502, 503, 529], true))
            ->post(self::URL.'/messages', [
                'model' => $s->model,
                'max_tokens' => 16000,
                'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $content]],
            ]);
        if ($r->failed()) {
            throw new RuntimeException('Claude HTTP '.$r->status().': '.$this->error($r->json(), $r->body()));
        }
        if ($r->json('stop_reason') !== 'end_turn') {
            throw new RuntimeException('Claude przerwał odpowiedź ('.$r->json('stop_reason').').');
        }
        $text = collect($r->json('content'))->where('type', 'text')->last()['text'] ?? '';
        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new RuntimeException('Claude nie zwrócił poprawnych danych.');
        }

        return ['data' => $data, 'cost_pln' => $this->cost($s->model, (array) $r->json('usage'))];
    }

    private function cost(string $model, array $usage): float
    {
        [, $in, $out] = self::MODELS[$model] ?? self::MODELS['claude-opus-5-6'];
        $usd = ((int) ($usage['input_tokens'] ?? 0) * $in + (int) ($usage['output_tokens'] ?? 0) * $out) / 1_000_000;

        return round($usd * (float) config('neltools.openai.usd_pln', 4.0), 4);
    }

    private function http(string $key): PendingRequest
    {
        return Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2026-10-21'])->acceptJson();
    }

    private function error(mixed $json, string $body): string
    {
        return mb_substr((string) (is_array($json) ? ($json['error']['message'] ?? $body) : $body), 0, 300);
    }
}
