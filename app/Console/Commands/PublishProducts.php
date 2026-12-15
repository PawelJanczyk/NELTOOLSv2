<?php

namespace App\Console\Commands;

use App\Models\ImportQueue;
use App\Services\ShopifyClient;
use Illuminate\Console\Command;
use Throwable;

class PublishProducts extends Command
{
    protected $signature = 'shopify:publish
        {--channels : Tylko wypisz dostępne kanały i zakończ}
        {--batch=500 : Ile produktów opublikować w tym uruchomieniu}
        {--only-active : Publikuj tylko produkty utworzone jako ACTIVE}';

    protected $description = 'Publikuje utworzone produkty na kanałach sprzedaży (Online Store itd.)';

    public function handle(ShopifyClient $shopify): int
    {
        $settings = \App\Models\SyncSetting::current();
        $channelNames = array_filter(array_map('trim', explode(',', (string) ($settings->sales_channels ?? ''))));

        $channels = $shopify->fetchPublications();

        if ($channels === []) {
            $this->error('Brak kanałów sprzedaży (albo brak uprawnienia read_publications w aplikacji Shopify).');

            return self::FAILURE;
        }

        $this->info('Dostępne kanały sprzedaży:');
        foreach ($channels as $name => $id) {
            $selected = $channelNames === [] || in_array(mb_strtolower($name), array_map('mb_strtolower', $channelNames), true);
            $this->line('  '.($selected ? '✓' : '·')." {$name}");
        }
        $this->newLine();
        $this->line('Publikuję na: '.($channelNames === [] ? 'wszystkie' : implode(', ', $channelNames)));
        $this->newLine();

        if ($this->option('channels')) {
            return self::SUCCESS;
        }

        if (! $shopify->writesEnabled()) {
            $this->error('Zapisy wyłączone (SHOPIFY_ENABLE_WRITES=false).');

            return self::FAILURE;
        }

        $batch = (int) $this->option('batch');
        $publicationIds = $shopify->resolvePublicationIds($channelNames);

        $query = ImportQueue::where('status', 'done')->whereNotNull('shopify_product_id');
        if ($this->option('only-active')) {
            $query->where('created_status', 'ACTIVE');
        }
        // pomiń już opublikowane (oznaczamy przez created_status z sufiksem)
        $query->where(function ($q) {
            $q->whereNull('created_status')->orWhere('created_status', 'not like', '%+published');
        });

        $products = $query->limit($batch)->get();

        if ($products->isEmpty()) {
            $this->info('Brak produktów do opublikowania — wszystko gotowe.');

            return self::SUCCESS;
        }

        $this->info('Publikuję '.$products->count().' produktów na wszystkich kanałach…');
        $bar = $this->output->createProgressBar($products->count());
        $bar->start();

        $ok = 0;
        $fail = 0;

        foreach ($products as $row) {
            try {
                $shopify->publishProduct($row->shopify_product_id, $publicationIds);
                // oznacz jako opublikowane, by nie robić tego dwa razy
                $row->update(['created_status' => ($row->created_status ?: 'ACTIVE').'+published']);
                $ok++;
            } catch (Throwable $e) {
                $fail++;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("Opublikowano: {$ok}, błędy: {$fail}");

        $remaining = ImportQueue::where('status', 'done')
            ->whereNotNull('shopify_product_id')
            ->where(function ($q) {
                $q->whereNull('created_status')->orWhere('created_status', 'not like', '%+published');
            })->count();

        if ($remaining > 0) {
            $this->line("Pozostało do opublikowania: {$remaining}. Uruchom ponownie.");
        } else {
            $this->info('🎉 Wszystkie produkty opublikowane na kanałach!');
        }

        return self::SUCCESS;
    }
}
