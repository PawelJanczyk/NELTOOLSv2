<?php

namespace Tests\Feature;

use App\Services\ShopifyTokenManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyTokenManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_from_env',
            'neltools.shopify.client_id' => 'cid',
            'neltools.shopify.client_secret' => 'secret',
        ]);
    }

    public function test_uses_env_token_when_cache_empty(): void
    {
        $this->assertSame('shpat_from_env', app(ShopifyTokenManager::class)->currentToken());
    }

    public function test_refresh_mints_and_caches_new_token(): void
    {
        Http::fake([
            'test.myshopify.com/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new_123'], 200),
        ]);

        $manager = app(ShopifyTokenManager::class);
        $token = $manager->refresh();

        $this->assertSame('shpat_new_123', $token);
        // po odnowieniu currentToken zwraca nowy (z cache), nie ten z .env
        $this->assertSame('shpat_new_123', $manager->currentToken());
    }

    public function test_can_refresh_requires_credentials(): void
    {
        config(['neltools.shopify.client_id' => null]);
        $this->assertFalse(app(ShopifyTokenManager::class)->canRefresh());
    }
}
