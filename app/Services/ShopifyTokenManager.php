<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Zarządza tokenem dostępu Shopify.
 *
 * - Aktualny token trzymamy w cache (przetrwa restart, w przeciwieństwie do .env).
 * - Jeśli w cache go nie ma, bierzemy z .env (pierwsze uruchomienie).
 * - Gdy token wygaśnie (401), aplikacja sama generuje nowy z client_id/client_secret
 *   (grant_type=client_credentials) i zapisuje do cache — bez ingerencji użytkownika.
 */
class ShopifyTokenManager
{
    private const CACHE_KEY = 'shopify_access_token';

    public function currentToken(): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $fromEnv = config('neltools.shopify.admin_access_token');

        return $fromEnv ?: null;
    }

    public function canRefresh(): bool
    {
        return (bool) config('neltools.shopify.client_id')
            && (bool) config('neltools.shopify.client_secret')
            && (bool) config('neltools.shopify.shop_domain');
    }

    /**
     * Generuje nowy token z danych aplikacji i zapisuje w cache.
     * Zwraca nowy token albo rzuca wyjątek, jeśli nie da się odnowić.
     */
    public function refresh(): string
    {
        if (! $this->canRefresh()) {
            throw new RuntimeException(
                'Nie można odnowić tokenu Shopify — brak SHOPIFY_CLIENT_ID / SHOPIFY_CLIENT_SECRET w .env.'
            );
        }

        $domain = config('neltools.shopify.shop_domain');
        $response = Http::acceptJson()->timeout(30)->post(
            "https://{$domain}/admin/oauth/access_token",
            [
                'client_id' => config('neltools.shopify.client_id'),
                'client_secret' => config('neltools.shopify.client_secret'),
                'grant_type' => 'client_credentials',
            ],
        );

        if ($response->failed()) {
            throw new RuntimeException('Odnowienie tokenu Shopify nieudane (HTTP '.$response->status().'): '.mb_substr($response->body(), 0, 200));
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Shopify nie zwróciło access_token przy odnawianiu.');
        }

        // token bez sztywnego TTL — trzymamy, dopóki nie przestanie działać
        Cache::forever(self::CACHE_KEY, $token);

        return $token;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
