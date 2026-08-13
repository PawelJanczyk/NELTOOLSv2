<?php

namespace App\Console\Commands;

use App\Services\ShopifyClient;
use Illuminate\Console\Command;
use Throwable;

class ShopifyDoctor extends Command
{
    protected $signature = 'shopify:doctor';

    protected $description = 'Sprawdza połączenie z Shopify i wypisuje lokalizacje (Location ID) oraz liczbę produktów';

    public function handle(ShopifyClient $shopify): int
    {
        $this->info('Diagnostyka połączenia z Shopify');
        $this->newLine();

        // 1. Konfiguracja
        $this->line('Domena sklepu:  '.(config('neltools.shopify.shop_domain') ?: '✗ BRAK'));
        $this->line('Token Admin API: '.(config('neltools.shopify.admin_access_token') ? '✓ ustawiony' : '✗ BRAK'));
        $this->line('Wersja API:      '.config('neltools.shopify.api_version'));
        $configuredLocation = config('neltools.shopify.location_id');
        $this->line('Location ID (.env): '.($configuredLocation ?: '✗ BRAK / puste'));
        if ($configuredLocation && ! preg_match('#^gid://shopify/Location/\d+$#', (string) $configuredLocation)) {
            $this->warn('  ⚠ Location ID ma zły format! Oczekiwano gid://shopify/Location/123456');
        }
        $this->line('Zapisy:          '.($shopify->writesEnabled() ? 'WŁĄCZONE (live)' : 'wyłączone (dry-run)'));
        $this->newLine();

        if (! $shopify->isConfigured()) {
            $this->error('Brak domeny lub tokena. Uzupełnij .env: SHOPIFY_SHOP_DOMAIN i SHOPIFY_ADMIN_ACCESS_TOKEN.');

            return self::FAILURE;
        }

        // 2. Test zapytania — pobierz nazwę sklepu i lokalizacje
        try {
            $this->line('Łączę ze sklepem…');
            $data = $shopify->graphql(<<<'GQL'
            query {
              shop { name myshopifyDomain currencyCode }
              locations(first: 20) {
                nodes { id name isActive address { city country } }
              }
            }
            GQL);

            $shop = $data['shop'] ?? null;
            if ($shop) {
                $this->newLine();
                $this->info('✓ Połączono ze sklepem: '.$shop['name'].' ('.$shop['myshopifyDomain'].', '.$shop['currencyCode'].')');
            }

            $locations = $data['locations']['nodes'] ?? [];
            if ($locations === []) {
                $this->warn('Brak lokalizacji — sprawdź uprawnienie read_locations.');

                return self::FAILURE;
            }

            $this->newLine();
            $this->line('Lokalizacje (skopiuj ID do SHOPIFY_LOCATION_ID):');
            $rows = [];
            foreach ($locations as $loc) {
                $rows[] = [
                    $loc['id'],
                    $loc['name'],
                    ($loc['isActive'] ?? false) ? 'aktywna' : 'nieaktywna',
                    trim(($loc['address']['city'] ?? '').' '.($loc['address']['country'] ?? '')),
                ];
            }
            $this->table(['Location ID', 'Nazwa', 'Status', 'Adres'], $rows);

            if (count($locations) === 1) {
                $this->info('Masz jedną lokalizację — użyj jej ID powyżej.');
            } else {
                $this->warn('Masz kilka lokalizacji — wybierz tę, z której sprzedajesz (zwykle aktywna, główny magazyn).');
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->newLine();
            $this->error('Połączenie nieudane: '.$e->getMessage());
            $this->newLine();
            $this->line('Najczęstsze przyczyny:');
            $this->line('  • zły token (sprawdź, czy zaczyna się od shpat_ i nie ma spacji)');
            $this->line('  • brak uprawnień aplikacji (read_products, read_locations, read_inventory)');
            $this->line('  • zła domena sklepu');

            return self::FAILURE;
        }
    }
}
