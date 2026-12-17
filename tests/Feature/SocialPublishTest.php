<?php

namespace Tests\Feature;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\Social\SocialPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SocialPublishTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'EAAsystemusertoken1234567890';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin()
    {
        return $this->withSession(['admin_authenticated' => true]);
    }

    private function pagesResponse(bool $ig = true, int $count = 1): array
    {
        $data = [];
        for ($i = 1; $i <= $count; $i++) {
            $data[] = ['id' => "10{$i}", 'name' => "Strona {$i}", 'access_token' => "PAGETOKEN{$i}"]
                + ($ig ? ['instagram_business_account' => ['id' => "17{$i}", 'username' => "nelhome{$i}"]] : []);
        }

        return ['data' => $data];
    }

    private function connect(): SocialSetting
    {
        $s = SocialSetting::current();
        $s->update(['meta_token' => self::TOKEN, 'meta_page_id' => '101', 'meta_page_name' => 'NELHOME', 'meta_page_token' => 'PAGETOKEN1',
            'ig_user_id' => '171', 'ig_username' => 'nelhome', 'public_base_url' => 'https://tools.kalame.pl', 'meta_connected_at' => now(),
            'publish_enabled' => true]);

        return $s->refresh();
    }

    private function makePost(array $over = []): SocialPost
    {
        return SocialPost::create($over + ['post_date' => now()->toDateString(), 'scheduled_for' => now()->subMinutes(1), 'status' => 'approved',
            'shopify_product_id' => 'gid://shopify/Product/1', 'handle' => 'fotel', 'title' => 'Fotel', 'price' => 499,
            'image_token' => Str::random(40), 'caption' => 'Wygodny fotel.', 'hashtags' => '#nelhome']);
    }

    public function test_connect_with_single_page_saves_encrypted_tokens(): void
    {
        Http::fake(['graph.facebook.com/*/me/accounts*' => Http::response($this->pagesResponse())]);

        $this->admin()->post(route('social.meta.token'), ['meta_token' => self::TOKEN])->assertSessionHasNoErrors();

        $s = SocialSetting::current();
        $this->assertTrue($s->metaConnected());
        $this->assertSame('171', $s->ig_user_id);
        $this->assertSame('nelhome1', $s->ig_username);
        $this->assertFalse($s->publish_enabled); // automat włącza dopiero użytkownik
        $raw = \DB::table('social_settings')->first();
        $this->assertStringNotContainsString(self::TOKEN, (string) $raw->meta_token);
        $this->assertStringNotContainsString('PAGETOKEN1', (string) $raw->meta_page_token);
        $this->admin()->get('/social')->assertOk()->assertSee('@nelhome1')->assertDontSee(self::TOKEN);
    }

    public function test_connect_with_several_pages_asks_to_choose_and_reports_missing_instagram(): void
    {
        Http::fake(['graph.facebook.com/*/me/accounts*' => Http::response($this->pagesResponse(false, 2))]);

        $this->admin()->post(route('social.meta.token'), ['meta_token' => self::TOKEN])->assertSessionHasNoErrors();
        $this->assertFalse(SocialSetting::current()->metaConnected());

        $this->admin()->post(route('social.meta.page'), ['page_id' => '102'])->assertSessionHasErrors('meta');
        $s = SocialSetting::current();
        $this->assertSame('Strona 2', $s->meta_page_name);
        $this->assertNull($s->ig_user_id);
        $this->assertFalse($s->publish_instagram);
    }

    public function test_bad_token_shows_error(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]], 400)]);
        $this->admin()->post(route('social.meta.token'), ['meta_token' => self::TOKEN])->assertSessionHasErrors('meta');
        $this->assertFalse(SocialSetting::current()->metaConnected());
    }

    public function test_publishes_due_approved_posts_to_both_platforms(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 08:01', 'UTC'));
        $this->connect();
        $due = $this->makePost();
        $pending = $this->makePost(['status' => 'pending', 'shopify_product_id' => 'x2']);
        $later = $this->makePost(['scheduled_for' => now()->addHours(3), 'shopify_product_id' => 'x3']);
        $old = $this->makePost(['scheduled_for' => now()->subHours(5), 'shopify_product_id' => 'x4']);

        Http::fake([
            'graph.facebook.com/*/101/photos' => Http::response(['id' => 'p1', 'post_id' => '101_555']),
            'graph.facebook.com/*/171/media_publish' => Http::response(['id' => 'ig999']),
            'graph.facebook.com/*/171/media' => Http::response(['id' => 'c1']),
            'graph.facebook.com/*/c1*' => Http::response(['status_code' => 'FINISHED']),
        ]);

        $this->artisan('social:publish')->assertExitCode(0);

        $due->refresh();
        $this->assertSame('published', $due->status);
        $this->assertSame('101_555', $due->facebook_post_id);
        $this->assertSame('ig999', $due->instagram_media_id);
        $this->assertSame('pending', $pending->refresh()->status);
        $this->assertSame('approved', $later->refresh()->status);
        $this->assertSame('approved', $old->refresh()->status);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/101/photos')
            && $r['url'] === 'https://tools.kalame.pl/social/obraz/'.$due->image_token.'.jpg'
            && str_contains($r['caption'], 'https://nelhome.pl/products/fotel?utm_source=facebook')
            && $r['access_token'] === 'PAGETOKEN1');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/171/media') && str_contains($r['caption'], 'link w bio'));
        Http::assertSentCount(4);
    }

    public function test_partial_failure_retry_does_not_duplicate_facebook(): void
    {
        $this->connect();
        $post = $this->makePost();
        Http::fake([
            'graph.facebook.com/*/101/photos' => Http::response(['post_id' => '101_1']),
            'graph.facebook.com/*/171/media' => Http::response(['error' => ['message' => 'Media download failed', 'code' => 9004]], 400),
        ]);
        $post = app(SocialPublisher::class)->publish($post, 0);
        $this->assertSame('failed', $post->status);
        $this->assertSame('101_1', $post->facebook_post_id);
        $this->assertStringContainsString('Instagram', $post->error_message);

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'graph.facebook.com/*/101/photos' => Http::response(['post_id' => 'DUPLICATE']),
            'graph.facebook.com/*/171/media_publish' => Http::response(['id' => 'ig1']),
            'graph.facebook.com/*/171/media' => Http::response(['id' => 'c1']),
            'graph.facebook.com/*/c1*' => Http::response(['status_code' => 'FINISHED']),
        ]);
        $this->admin()->post(route('social.publish', $post))->assertSessionHasNoErrors();
        $post->refresh();
        $this->assertSame('published', $post->status);
        $this->assertSame('101_1', $post->facebook_post_id);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/101/photos'));
    }

    public function test_nothing_published_when_disabled_or_not_connected(): void
    {
        $this->makePost();
        Http::fake();
        $this->artisan('social:publish')->assertExitCode(0);
        $this->connect()->update(['publish_enabled' => false]);
        $this->artisan('social:publish')->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_publishing_toggle_and_disconnect(): void
    {
        $this->connect()->update(['publish_enabled' => false]);
        $this->admin()->post(route('social.meta.publishing'), ['publish_enabled' => 1, 'publish_facebook' => 1]);
        $s = SocialSetting::current();
        $this->assertTrue($s->publish_enabled);
        $this->assertFalse($s->publish_instagram);

        $this->admin()->post(route('social.meta.disconnect'));
        $s = SocialSetting::current();
        $this->assertFalse($s->metaConnected());
        $this->assertFalse($s->publish_enabled);
        $this->assertNull($s->meta_token);
    }

    public function test_publish_command_records_last_result(): void
    {
        $this->artisan('social:publish')->assertExitCode(0);
        $last = \Illuminate\Support\Facades\Cache::get(\App\Console\Commands\SocialPublish::LAST_KEY);
        $this->assertNotNull($last);
        $this->assertStringContainsString('wyłączona', $last['msg']);
    }
}
