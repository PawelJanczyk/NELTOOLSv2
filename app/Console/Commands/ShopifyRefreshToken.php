<?php

namespace App\Console\Commands;

use App\Services\ShopifyTokenManager;
use Illuminate\Console\Command;
use Throwable;

class ShopifyRefreshToken extends Command
{
    protected $signature = 'shopify:refresh-token';

    protected $description = 'Ręcznie odnawia token dostępu Shopify z client_id/client_secret';

    public function handle(ShopifyTokenManager $tokens): int
    {
        if (! $tokens->canRefresh()) {
            $this->error('Brak SHOPIFY_CLIENT_ID / SHOPIFY_CLIENT_SECRET w .env — nie można odnowić.');

            return self::FAILURE;
        }

        try {
            $tokens->refresh();
            $this->info('✓ Token odnowiony i zapisany. Automat będzie go teraz odnawiał sam po wygaśnięciu.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Nie udało się odnowić tokenu: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
