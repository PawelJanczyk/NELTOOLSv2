<?php

namespace App\Console\Commands;

use App\Services\AiContentService;
use App\Services\SongmicsCsvParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiPreview extends Command
{
    protected $signature = 'songmics:ai-preview
        {--count=3 : Ile produktów przetworzyć}
        {--sku= : Konkretny SKU do podglądu}
        {--url= : URL CSV (domyślnie z ustawień/konfiguracji)}';

    protected $description = 'Podgląd treści generowanych przez AI na kilku produktach (bez zapisu do Shopify)';

    public function handle(SongmicsCsvParser $parser, AiContentService $ai): int
    {
        if (! $ai->isConfigured()) {
            $this->error('Brak OPENAI_API_KEY w .env.');

            return self::FAILURE;
        }

        $url = $this->option('url') ?: config('neltools.songmics.default_csv_url');
        $this->line('Pobieranie CSV…');
        $response = Http::timeout(120)->get($url);
        if ($response->failed()) {
            $this->error('Nie udało się pobrać CSV.');

            return self::FAILURE;
        }
        $path = tempnam(sys_get_temp_dir(), 'aiprev_');
        file_put_contents($path, $response->body());

        try {
            $parsed = $parser->parseFile($path);
            $products = $parsed['products'];

            if ($sku = $this->option('sku')) {
                $products = array_values(array_filter($products, fn ($p) => strcasecmp($p['sku'], $sku) === 0));
                if ($products === []) {
                    $this->error("Nie znaleziono SKU {$sku} w pliku.");

                    return self::FAILURE;
                }
            } else {
                // weź kilka z niepustym opisem, żeby podgląd był sensowny
                $products = array_slice(array_values(array_filter(
                    $products,
                    fn ($p) => ($p['title'] ?? '') !== ''
                )), 0, (int) $this->option('count'));
            }

            $totalIn = 0;
            $totalOut = 0;

            foreach ($products as $p) {
                $this->newLine();
                $this->line(str_repeat('=', 70));
                $this->line('SKU: '.$p['sku']);
                $this->line('SUROWY tytuł:  '.($p['title'] ?? '—'));
                $rawDesc = trim((string) ($p['description'] ?? ''));
                $this->line('SUROWY opis:   '.mb_substr($rawDesc, 0, 160).(mb_strlen($rawDesc) > 160 ? '…' : ''));

                try {
                    $result = $ai->generate($p, ['title' => true, 'description' => true]);
                    $totalIn += $result['usage']['input'];
                    $totalOut += $result['usage']['output'];

                    $this->newLine();
                    $this->info('AI tytuł:      '.($result['title'] ?? '—'));
                    $this->line('AI opis (HTML):');
                    $this->line($this->prettyHtml($result['description_html'] ?? '—'));
                    $this->line('meta_title:    '.($result['meta_title'] ?? '—'));
                    $this->line('meta_desc:     '.($result['meta_description'] ?? '—'));
                } catch (Throwable $e) {
                    $this->error('Błąd AI: '.$e->getMessage());
                }
            }

            $this->newLine();
            $this->line(str_repeat('=', 70));
            $cost = $ai->costFromUsagePln($totalIn, $totalOut);
            $perProduct = count($products) > 0 ? $cost / count($products) : 0;
            $this->info('Zużycie: '.$totalIn.' + '.$totalOut.' tokenów | koszt: '.number_format($cost, 4).' zł'
                .' | na produkt: '.number_format($perProduct, 4).' zł');
            $this->line('Szacunek dla 4074 produktów: ~'.number_format($perProduct * 4074, 2).' zł');

            return self::SUCCESS;
        } finally {
            @unlink($path);
        }
    }

    private function prettyHtml(string $html): string
    {
        $html = str_replace(['</p>', '</li>', '</ul>'], ["</p>\n", "</li>\n", "</ul>\n"], $html);

        return trim($html);
    }
}
