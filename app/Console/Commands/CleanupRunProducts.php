<?php

namespace App\Console\Commands;

use App\Models\SyncProduct;
use App\Services\ShopifyClient;
use Illuminate\Console\Command;
use Throwable;

class CleanupRunProducts extends Command
{
    protected $signature = 'songmics:cleanup-products {run : ID przebiegu (sync_run_id)} {--force : Pomiń potwierdzenie}';

    protected $description = 'Usuwa ze sklepu produkty utworzone w danym przebiegu (do sprzątania po testach)';

    public function handle(ShopifyClient $shopify): int
    {
        $runId = (int) $this->argument('run');

        $products = SyncProduct::where('sync_run_id', $runId)
            ->whereIn('action', ['create_draft', 'create_active'])
            ->where('executed', true)
            ->whereNotNull('shopify_product_id')
            ->get();

        if ($products->isEmpty()) {
            $this->warn("Brak utworzonych produktów w przebiegu #{$runId}.");

            return self::SUCCESS;
        }

        $this->info("Znaleziono {$products->count()} produktów do usunięcia z przebiegu #{$runId}:");
        foreach ($products as $p) {
            $this->line("  {$p->sku} — {$p->title} ({$p->shopify_product_id})");
        }

        if (! $shopify->writesEnabled()) {
            $this->error('Zapisy do Shopify są wyłączone (SHOPIFY_ENABLE_WRITES=false). Włącz je, aby usuwać.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Usunąć te produkty ze sklepu na stałe?')) {
            $this->line('Anulowano.');

            return self::SUCCESS;
        }

        $deleted = 0;
        $errors = 0;
        foreach ($products as $p) {
            try {
                $shopify->deleteProduct($p->shopify_product_id);
                $deleted++;
                $this->line("  ✓ usunięto {$p->sku}");
            } catch (Throwable $e) {
                $errors++;
                $this->error("  ✗ {$p->sku}: ".$e->getMessage());
            }
        }

        $this->newLine();
        $this->info("Usunięto: {$deleted}, błędy: {$errors}");

        return self::SUCCESS;
    }
}
