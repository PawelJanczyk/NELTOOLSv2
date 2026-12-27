<?php

namespace App\Services\Seo;

use App\Services\ShopifyClient;
use RuntimeException;

/** Odczyt i zapis pól SEO jednego produktu w Shopify. */
class SeoProduct
{
    public function __construct(private readonly ShopifyClient $shopify) {}

    /**
     * @return array{id: string, status: string, title: string, html: string, type: string, seo_title: string,
     *   seo_description: string, images: array<string, array{alt: string, url: string}>}
     */
    public function read(string $id): array
    {
        $data = $this->shopify->graphql(<<<'GQL'
        query($id: ID!) {
          product(id: $id) {
            id status title descriptionHtml productType
            seo { title description }
            media(first: 20) { nodes { id alt mediaContentType preview { image { url } } } }
          }
        }
        GQL, ['id' => $id]);
        $p = $data['product'] ?? throw new RuntimeException('Tego produktu nie ma już w sklepie.');
        $images = [];
        foreach ($p['media']['nodes'] ?? [] as $m) {
            if (($m['mediaContentType'] ?? '') === 'IMAGE') {
                $images[$m['id']] = ['alt' => trim((string) ($m['alt'] ?? '')), 'url' => (string) ($m['preview']['image']['url'] ?? '')];
            }
        }

        return [
            'id' => $p['id'], 'status' => (string) ($p['status'] ?? ''), 'title' => trim((string) $p['title']),
            'html' => (string) ($p['descriptionHtml'] ?? ''), 'type' => trim((string) ($p['productType'] ?? '')),
            'seo_title' => trim((string) ($p['seo']['title'] ?? '')), 'seo_description' => trim((string) ($p['seo']['description'] ?? '')),
            'images' => $images,
        ];
    }

    /** @param array<string, mixed> $input pola ProductInput bez id */
    public function update(string $id, array $input): void
    {
        $this->guard();
        $data = $this->shopify->graphql(<<<'GQL'
        mutation($input: ProductInput!) {
          productUpdate(input: $input) { product { id } userErrors { field message } }
        }
        GQL, ['input' => ['id' => $id] + $input]);
        $this->check($data['productUpdate'] ?? null, 'userErrors');
    }

    /** @param array<string, string> $alts id zdjęcia => opis */
    public function updateAlts(string $id, array $alts): void
    {
        $this->guard();
        // productUpdateMedia zamiast fileUpdate: wystarcza uprawnienie write_products, które aplikacja już ma.
        $data = $this->shopify->graphql(<<<'GQL'
        mutation($id: ID!, $media: [UpdateMediaInput!]!) {
          productUpdateMedia(productId: $id, media: $media) { media { id } mediaUserErrors { field message } }
        }
        GQL, ['id' => $id, 'media' => array_map(fn ($mid, $alt) => ['id' => $mid, 'alt' => $alt], array_keys($alts), $alts)]);
        $this->check($data['productUpdateMedia'] ?? null, 'mediaUserErrors');
    }

    private function guard(): void
    {
        if (! $this->shopify->writesEnabled()) {
            throw new RuntimeException('Zapisy do Shopify są zablokowane na serwerze (SHOPIFY_ENABLE_WRITES=false).');
        }
    }

    private function check(?array $result, string $key): void
    {
        if ($result === null) {
            throw new RuntimeException('Shopify nie potwierdziło zapisu.');
        }
        if (($result[$key] ?? []) !== []) {
            throw new RuntimeException('Shopify odrzuciło zmianę: '.implode('; ', array_column($result[$key], 'message')));
        }
    }
}
