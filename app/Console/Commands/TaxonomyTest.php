<?php

namespace App\Console\Commands;

use App\Services\ShopifyClient;
use Illuminate\Console\Command;

class TaxonomyTest extends Command
{
    protected $signature = 'shopify:taxonomy-test {query : Fraza do wyszukania, np. Trampoline}';

    protected $description = 'Testuje wyszukiwanie kategorii taksonomii Shopify';

    public function handle(ShopifyClient $shopify): int
    {
        $search = $this->argument('query');
        $this->line("Szukam kategorii dla: \"{$search}\"");

        $gql = <<<'GQL'
        query($search: String!) {
          taxonomy {
            categories(search: $search, first: 10) {
              nodes { id name fullName isLeaf level }
            }
          }
        }
        GQL;

        try {
            $data = $shopify->graphql($gql, ['search' => $search]);
            $nodes = $data['taxonomy']['categories']['nodes'] ?? [];

            if ($nodes === []) {
                $this->warn('Brak wyników.');

                return self::SUCCESS;
            }

            $rows = [];
            foreach ($nodes as $n) {
                $rows[] = [$n['id'], $n['fullName'] ?? $n['name'], $n['isLeaf'] ? 'liść' : 'gałąź', $n['level']];
            }
            $this->table(['ID', 'Pełna nazwa', 'Typ', 'Poziom'], $rows);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Błąd: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
