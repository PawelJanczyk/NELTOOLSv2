<?php

namespace App\Console\Commands;

use App\Services\SongmicsSyncService;
use Illuminate\Console\Command;
use Throwable;

class SongmicsSync extends Command
{
    protected $signature = 'songmics:sync
        {--url= : Nadpisz URL pliku CSV}
        {--file= : Użyj lokalnego pliku CSV zamiast pobierania z URL}
        {--test : Tylko test pobrania i parsowania, bez synchronizacji}
        {--zlecone : Wykonaj synchronizację zleconą przyciskiem w panelu (jeśli czeka)}';

    protected $description = 'Synchronizacja Songmics CSV → Shopify (dry-run przy SHOPIFY_ENABLE_WRITES=false)';

    public function handle(SongmicsSyncService $service): int
    {
        $log = fn (string $msg) => $this->line($msg);

        try {
            if ($this->option('zlecone')) {
                $queue = app(\App\Services\SongmicsQueue::class);
                if ($queue->running() !== null) {
                    $this->line('Synchronizacja już trwa — zlecenie poczeka.');

                    return self::SUCCESS;
                }
                $req = $queue->take();
                if ($req === null) {
                    return self::SUCCESS;
                }
                try {
                    $run = ($req['file'] ?? null)
                        ? $service->syncFromFile($req['file'], $req['name'] ?: basename($req['file']), $log)
                        : $service->syncFromUrl(null, $log);
                } finally {
                    if (($req['file'] ?? null) && str_starts_with($req['file'], storage_path('app/songmics-upload'))) {
                        @unlink($req['file']);
                    }
                }
                $this->info("Raport #{$run->id}");

                return self::SUCCESS;
            }

            if ($this->option('test')) {
                $result = $service->testDownload($this->option('url'));
                $this->info('Test pobrania OK');
                $this->table(['URL', 'Rozmiar', 'Produkty', 'Ostrzeżenia'], [[
                    $result['url'],
                    number_format($result['size_bytes'] / 1024 / 1024, 1).' MB',
                    $result['products'],
                    $result['warnings'],
                ]]);

                return self::SUCCESS;
            }

            $run = $this->option('file')
                ? $service->syncFromFile($this->option('file'), basename($this->option('file')), $log)
                : $service->syncFromUrl($this->option('url'), $log);

            $this->newLine();
            $this->info(($run->dry_run ? '[DRY-RUN] ' : '')."Raport #{$run->id}");
            $this->table(['Metryka', 'Wartość'], [
                ['Produktów w CSV', $run->csv_total],
                ['new (do dodania)', $run->count_new],
                ['existing', $run->count_existing],
                ['possible_match (decyzja)', $run->count_possible_match],
                ['no_stock (nowe, stock 0)', $run->count_no_stock],
                ['invalid', $run->count_invalid],
                ['missing_from_csv', $run->count_missing_from_csv],
                ['stany do aktualizacji', $run->count_stock_updated],
                ['różnice cen', $run->count_price_changed],
                ['do utworzenia (draft)', $run->count_created],
                ['stock 0 dla znikniętych', $run->count_set_stock_zero],
                ['błędy', $run->count_errors],
            ]);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
