<?php

namespace Tests\Feature;

use App\Models\DropxlImport;
use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\Social\SocialCaptionWriter;
use App\Services\Social\SocialImageRenderer;
use App\Services\Social\SocialPostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SocialAgentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! SocialImageRenderer::available()) {
            $this->markTestSkipped('Brak GD z FreeType.');
        }
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.openai.api_key' => 'sk-test',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob(storage_path('app/social/*.jpg')) ?: [] as $f) {
            @unlink($f);
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function node(int $id, string $title, string $type, float $price, int $stock, ?float $compare = null, bool $image = true): array
    {
        return [
            'id' => "gid://shopify/Product/{$id}", 'title' => $title, 'handle' => 'p-'.$id, 'productType' => $type,
            'totalInventory' => $stock, 'description' => 'Opis produktu '.$title.' vidaXL',
            'featuredMedia' => $image ? ['preview' => ['image' => ['url' => "https://cdn.shopify.com/p{$id}.jpg"]]] : null,
            'variants' => ['nodes' => [['price' => (string) $price, 'compareAtPrice' => $compare !== null ? (string) $compare : null]]],
            'supplier' => ['value' => 'dropxl'],
        ];
    }

    private function fakeAll(array $nodes, string $aiText = 'Wieczór z książką? || Ten fotel daje wygodę na lata. || Zamów już dziś.'): void
    {
        $img = imagecreatetruecolor(800, 600);
        imagefilledrectangle($img, 100, 100, 700, 500, imagecolorallocate($img, 120, 80, 40));
        ob_start();
        imagepng($img);
        $png = ob_get_clean();

        Http::fake([
            'test.myshopify.com/*' => Http::response(['data' => ['products' => [
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $nodes,
            ]]]),
            'cdn.shopify.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['tekst' => $aiText])]]],
                'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 200],
            ]),
        ]);
    }

    public function test_prepares_three_posts_with_rules(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 06:00', 'Europe/Warsaw')->utc());
        $this->fakeAll([
            $this->node(1, 'Fotel welurowy zielony', 'Fotele', 799, 10, 999),
            $this->node(2, 'Fotel skórzany', 'Fotele', 899, 8),
            $this->node(3, 'Stolik kawowy dębowy', 'Stoliki', 399, 5),
            $this->node(4, 'Lampa stojąca', 'Lampy', 249, 6),
            $this->node(5, 'Sofa bez zdjęcia', 'Sofy', 1999, 9, image: false),
            $this->node(6, 'Regał niski stan', 'Regały', 299, 2),
        ]);
        DropxlImport::create(['sku' => 'A1', 'title' => 'x', 'status' => 'created', 'shopify_product_id' => 'gid://shopify/Product/3', 'b2b_price' => 200]);

        $res = app(SocialPostService::class)->prepareDay();

        $this->assertSame(3, $res['created'], implode('; ', $res['errors']));
        $posts = SocialPost::orderBy('scheduled_for')->get();
        $this->assertSame(['09:00', '13:00', '19:00'], $posts->map(fn ($p) => $p->scheduled_for->setTimezone('Europe/Warsaw')->format('H:i'))->all());
        $ids = $posts->pluck('shopify_product_id')->all();
        $this->assertNotContains('gid://shopify/Product/5', $ids); // bez zdjęcia
        $this->assertNotContains('gid://shopify/Product/6', $ids); // stan ≤ 3
        $this->assertCount(3, array_unique($posts->pluck('product_type')->all())); // różne rodzaje
        foreach ($posts as $p) {
            $this->assertSame('pending', $p->status);
            $this->assertFileExists($p->imagePath());
            $this->assertSame([1080, 1350], array_slice(getimagesize($p->imagePath()), 0, 2));
            $this->assertStringNotContainsStringIgnoringCase('vidaxl', $p->caption.$p->facebookText());
            $this->assertStringContainsString('zł', $p->caption);
        }
        $stolik = $posts->firstWhere('shopify_product_id', 'gid://shopify/Product/3');
        $this->assertEqualsWithDelta(62.2, $stolik->markup_percent, 0.1);
        $fotel = $posts->firstWhere('product_type', 'Fotele');
        if ($fotel->shopify_product_id === 'gid://shopify/Product/1') {
            $this->assertStringContainsString('Teraz 799 zł zamiast 999 zł', $fotel->caption);
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'test.myshopify.com') && str_contains($r->body(), 'mutation'));
        // AI nie dostaje nazwy hurtowni
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'openai') && stripos($r->body(), 'vidaxl') !== false);

        // drugi przebieg tego samego dnia nic nie dubluje
        $this->assertSame(0, app(SocialPostService::class)->prepareDay()['created']);
    }

    public function test_past_slots_are_skipped_unless_manual_and_recent_products_excluded(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 14:00', 'Europe/Warsaw')->utc());
        $this->fakeAll([$this->node(1, 'Fotel', 'Fotele', 500, 9), $this->node(2, 'Stolik', 'Stoliki', 300, 9)]);
        SocialPost::create(['post_date' => '2026-12-10', 'scheduled_for' => now(), 'status' => 'published', 'shopify_product_id' => 'gid://shopify/Product/1',
            'handle' => 'p-1', 'title' => 'Fotel', 'price' => 500]);

        $res = app(SocialPostService::class)->prepareDay();
        $this->assertSame(1, $res['created']); // tylko 19:00
        $this->assertSame('gid://shopify/Product/2', SocialPost::latest('id')->first()->shopify_product_id);

        $res = app(SocialPostService::class)->prepareDay(includePast: true);
        $this->assertSame(0, $res['created']);
        $this->assertNotEmpty($res['errors']); // brak kolejnych produktów
    }

    public function test_panel_actions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 06:00', 'Europe/Warsaw')->utc());
        $this->fakeAll([$this->node(1, 'Fotel', 'Fotele', 500, 9), $this->node(2, 'Stolik', 'Stoliki', 300, 9),
            $this->node(3, 'Lampa', 'Lampy', 200, 9), $this->node(4, 'Regał', 'Regały', 350, 9)]);
        app(SocialPostService::class)->prepareDay();
        $post = SocialPost::orderBy('id')->first();
        $before = SocialPost::pluck('shopify_product_id')->all();

        $this->admin()->get('/social')->assertOk()->assertSee('Zatwierdź')->assertSee($post->title);
        $this->get(route('social.image', ['token' => $post->image_token]))->assertOk(); // publiczna grafika bez logowania
        $this->flushSession()->get('/social')->assertRedirect();                                   // panel wymaga logowania

        $this->admin()->post(route('social.update', $post), ['caption' => 'Nowa treść vidaXL', 'hashtags' => '#a'])->assertSessionHasErrors();
        $this->admin()->post(route('social.update', $post), ['caption' => 'Nowa treść', 'hashtags' => '#a'])->assertSessionHasNoErrors();
        $this->assertSame('Nowa treść', $post->refresh()->caption);

        $this->admin()->post(route('social.approve', $post))->assertSessionHasNoErrors();
        $this->assertSame('approved', $post->refresh()->status);

        $this->admin()->post(route('social.replace', $post))->assertSessionHasNoErrors();
        $this->assertSame('replaced', $post->refresh()->status);
        $new = SocialPost::latest('id')->first();
        $this->assertNotContains($new->shopify_product_id, $before); // produkt spoza dzisiejszych
        $this->assertTrue($new->scheduled_for->equalTo($post->scheduled_for));
        $this->assertFileDoesNotExist($post->imagePath());

        $this->admin()->post(route('social.skip', $new))->assertSessionHasNoErrors();
        $this->assertSame('skipped', $new->refresh()->status);

        $this->admin()->post(route('social.prepare'));
        $this->assertNotNull(SocialSetting::current()->prepare_requested_at);

        $this->admin()->post(route('social.settings'), ['post_times' => '19:00, 9:00', 'prepare_time' => '06:30', 'min_stock' => 5, 'repeat_days' => 20,
            'free_shipping_from' => 200, 'store_url' => 'https://nelhome.pl', 'hashtags' => '#nelhome', 'enabled' => 1])->assertSessionHasNoErrors();
        $s = SocialSetting::current();
        $this->assertSame('09:00, 19:00', $s->post_times);
        $this->assertFalse($s->require_approval);
    }

    public function test_auto_mode_approves_and_old_pending_expire(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 06:00', 'Europe/Warsaw')->utc());
        SocialSetting::current()->update(['require_approval' => false, 'post_times' => '09:00']);
        $old = SocialPost::create(['post_date' => '2026-12-16', 'scheduled_for' => now()->subDay(), 'status' => 'pending',
            'shopify_product_id' => 'gid://shopify/Product/9', 'handle' => 'x', 'title' => 'x', 'price' => 1]);
        $this->fakeAll([$this->node(1, 'Fotel', 'Fotele', 500, 9)]);

        app(SocialPostService::class)->prepareDay();

        $this->assertSame('expired', $old->refresh()->status);
        $this->assertSame('approved', SocialPost::latest('id')->first()->status);
    }

    public function test_caption_cleaning(): void
    {
        $w = app(SocialCaptionWriter::class);
        $out = $w->clean('Super fotel #meble od vidaXL https://vidaxl.pl/x || Kup teraz');
        $this->assertStringNotContainsStringIgnoringCase('vidaxl', $out);
        $this->assertStringNotContainsString('#meble', $out);
        $this->assertStringContainsString("\n\nKup teraz", $out);
        $this->assertSame('1 299', SocialCaptionWriter::money(1299.0));
        $this->assertSame('49,99', SocialCaptionWriter::money(49.99));
    }

    public function test_prepare_due_uses_polish_time(): void
    {
        $s = SocialSetting::current();
        $this->assertTrue(SocialPostService::isPrepareDue($s, Carbon::parse('2026-12-17 07:00', 'Europe/Warsaw')));
        $this->assertFalse(SocialPostService::isPrepareDue($s, Carbon::parse('2026-12-17 07:00', 'UTC')));
    }

    public function test_frames_have_safe_window_and_rotate(): void
    {
        $frames = app(\App\Services\Social\SocialFrames::class);
        $names = $frames->names();
        $this->assertGreaterThanOrEqual(7, count($names));
        foreach ($names as $n) {
            [$x0, $y0, $x1, $y1] = $frames->window($n);
            $this->assertGreaterThan(800, $x1 - $x0, $n);
            $this->assertGreaterThan(800, $y1 - $y0, $n);
        }
        $avoid = array_slice($names, 0, 3);
        for ($i = 0; $i < 20; $i++) {
            $this->assertNotContains($frames->pick($avoid), $avoid);
        }
    }

    public function test_renderer_uses_frame_and_long_texts_fit(): void
    {
        $img = imagecreatetruecolor(900, 600);
        imagefilledrectangle($img, 0, 0, 900, 600, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 200, 100, 700, 500, imagecolorallocate($img, 40, 40, 40));
        ob_start();
        imagejpeg($img);
        Http::fake(['*' => Http::response(ob_get_clean())]);

        $r = app(SocialImageRenderer::class);
        $out = storage_path('app/social/test-render.jpg');
        $frame = $r->render([
            'image' => 'https://cdn.shopify.com/x.jpg',
            'title' => 'Bardzo długa nazwa produktu vidaXL która na pewno nie zmieści się w dwóch liniach tekstu na grafice posta w mediach społecznościowych',
            'price' => 12549.99, 'compare_at' => 25499.99,
        ], $out, 200, '02-granat');
        $this->assertSame('02-granat', $frame);
        [$w, $h] = getimagesize($out);
        $this->assertSame([1080, 1350], [$w, $h]);

        $lines = $r->wrap('Bardzo długa nazwa produktu która na pewno nie zmieści się w dwóch liniach tekstu na grafice', 33, 'Lora-SemiBold', 900, 2);
        $this->assertCount(2, $lines);
        $this->assertStringEndsWith('…', $lines[1]);
        foreach ($lines as $l) {
            $this->assertLessThanOrEqual(900, $r->width($l, 33, 'Lora-SemiBold'));
        }
    }

    public function test_prepare_rerenders_old_look_posts_and_reframe_button(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 06:00', 'Europe/Warsaw')->utc());
        $this->fakeAll([
            $this->node(1, 'Fotel welurowy zielony', 'Fotele', 799, 10, 999),
            $this->node(3, 'Stolik kawowy dębowy', 'Stoliki', 399, 5),
            $this->node(4, 'Lampa stojąca', 'Lampy', 249, 6),
        ]);
        $service = app(SocialPostService::class);
        $service->prepareDay();
        $posts = SocialPost::orderBy('id')->get();
        $this->assertCount(3, $posts);
        $this->assertTrue($posts->every(fn ($p) => $p->frame !== null));

        // symulacja postów zrobionych przed wdrożeniem ramek
        SocialPost::query()->update(['frame' => null]);
        $published = $posts[2];
        $published->update(['status' => 'published', 'facebook_post_id' => 'fb1']);
        $oldTokens = SocialPost::orderBy('id')->pluck('image_token')->all();

        $res = $service->prepareDay();
        $this->assertSame(0, $res['created']);
        $after = SocialPost::orderBy('id')->get();
        $this->assertNotNull($after[0]->frame);
        $this->assertNotSame($oldTokens[0], $after[0]->image_token);
        $this->assertFileExists($after[0]->imagePath());
        $this->assertNull($after[2]->frame); // opublikowanego nie ruszamy
        $this->assertSame($oldTokens[2], $after[2]->image_token);

        $before = $after[1]->frame;
        $this->admin()->post(route('social.reframe', $after[1]))->assertRedirect();
        $this->assertNotSame($before, $after[1]->fresh()->frame);
    }

    public function test_unapprove_returns_post_to_queue(): void
    {
        $post = SocialPost::create([
            'post_date' => now()->setTimezone('Europe/Warsaw')->toDateString(), 'scheduled_for' => now()->addHours(3), 'status' => 'approved', 'approved_at' => now(),
            'shopify_product_id' => 'gid://shopify/Product/1', 'handle' => 'p-1', 'title' => 'Fotel', 'price' => 100,
            'image_token' => str_repeat('a', 40), 'caption' => 'x',
        ]);
        $this->admin()->get(route('social.index'))->assertOk()->assertSee('Cofnij zatwierdzenie');
        $this->admin()->post(route('social.unapprove', $post))->assertRedirect();
        $this->assertSame('pending', $post->fresh()->status);
        $this->assertNull($post->fresh()->approved_at);

        $post->update(['status' => 'published', 'facebook_post_id' => 'fb1']);
        $this->admin()->post(route('social.unapprove', $post));
        $this->assertSame('published', $post->fresh()->status);
    }
}
