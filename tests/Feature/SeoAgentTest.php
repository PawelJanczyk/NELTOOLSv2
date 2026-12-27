<?php

namespace Tests\Feature;

use App\Mail\SeoProposalsMail;
use App\Models\DropxlImport;
use App\Models\MailSetting;
use App\Models\SeoItem;
use App\Models\SeoProposal;
use App\Models\SeoSetting;
use App\Services\ProductContentBuilder;
use App\Services\Seo\SeoAgent;
use App\Services\Seo\SeoAuditor;
use App\Services\Seo\SeoText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SeoAgentTest extends TestCase
{
    use RefreshDatabase;

    private const LONG = 'Solidny regał do salonu z pięcioma półkami. ';

    /** @var array<string, array<string, mixed>> produkty w udawanym sklepie */
    private array $shop = [];

    /** @var array<int, array<string, mixed>> kolejne odpowiedzi Claude */
    private array $claude = [];

    private array $claudeRequests = [];

    private int $writes = 0;

    private bool $altsFail = false;

    private array $collections = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'neltools.shopify.shop_domain' => 'test.myshopify.com',
            'neltools.shopify.admin_access_token' => 'shpat_test',
            'neltools.shopify.enable_writes' => true,
        ]);
        $this->withSession(['admin_authenticated' => true]);
        Http::preventStrayRequests();
        Http::fake([
            'test.myshopify.com/*' => fn ($r) => $this->shopify($r->data()['query'], $r->data()['variables'] ?? []),
            'cdn.shopify.com/*' => Http::response('jpg', 200, ['Content-Type' => 'image/jpeg']),
            'api.anthropic.com/v1/models/*' => fn ($r) => $r->hasHeader('x-api-key', 'sk-ant-dobry')
                ? Http::response(['id' => 'x']) : Http::response(['error' => ['message' => 'invalid x-api-key']], 401),
            'api.anthropic.com/v1/messages' => function ($r) {
                $this->claudeRequests[] = $r->data();
                $next = count($this->claude) > 1 ? array_shift($this->claude) : $this->claude[0];

                return Http::response(['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 5000, 'output_tokens' => 2000],
                    'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => json_encode($next)]]]);
            },
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(int $id, string $title, string $html, float $price = 500, array $extra = []): string
    {
        $gid = "gid://shopify/Product/{$id}";
        $this->shop[$gid] = $extra + ['id' => $gid, 'status' => 'ACTIVE', 'title' => $title, 'handle' => "p-{$id}", 'productType' => "Typ {$id}",
            'totalInventory' => 5, 'descriptionHtml' => $html, 'seo' => ['title' => null, 'description' => null], 'variants' => ['nodes' => [['price' => (string) $price]]],
            'media' => ['nodes' => [['id' => "gid://shopify/MediaImage/{$id}", 'alt' => '', 'mediaContentType' => 'IMAGE', 'preview' => ['image' => ['url' => "https://cdn.shopify.com/{$id}.jpg?v=1"]]]]]];

        return $gid;
    }

    private function shopify(string $q, array $v)
    {
        $page = fn (array $nodes) => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $nodes];
        if (str_contains($q, 'productUpdateMedia')) {
            if ($this->altsFail) {
                return Http::response(['data' => ['productUpdateMedia' => ['media' => null, 'mediaUserErrors' => [['field' => null, 'message' => 'zdjęcie zajęte']]]]]);
            }
            $this->writes++;
            foreach ($v['media'] as $m) {
                foreach ($this->shop[$v['id']]['media']['nodes'] as &$node) {
                    if ($node['id'] === $m['id']) {
                        $node['alt'] = $m['alt'];
                    }
                }
                unset($node);
            }

            return Http::response(['data' => ['productUpdateMedia' => ['media' => [], 'mediaUserErrors' => []]]]);
        }
        if (str_contains($q, 'productUpdate(')) {
            $this->writes++;
            $id = $v['input']['id'];
            $this->shop[$id] = array_diff_key($v['input'], ['id' => 1]) + $this->shop[$id];

            return Http::response(['data' => ['productUpdate' => ['product' => ['id' => $id], 'userErrors' => []]]]);
        }

        return match (true) {
            str_contains($q, 'product(id:') => Http::response(['data' => ['product' => $this->shop[$v['id']] ?? null]]),
            str_contains($q, 'products(') && ! str_contains($q, 'published_status:published') => Http::response(['errors' => [['message' => 'Audyt ma czytać tylko opublikowane.']]]),
            str_contains($q, 'products(') => Http::response(['data' => ['products' => $page(array_values($this->shop))]]),
            str_contains($q, 'collections(') => Http::response(['data' => ['collections' => $page($this->collections)]]),
            default => Http::response(['errors' => [['message' => 'Access denied for pages field.', 'extensions' => ['code' => 'ACCESS_DENIED']]]]),
        };
    }

    private function key(): void
    {
        SeoSetting::current()->update(['claude_key' => 'sk-ant-dobry']);
    }

    private function answer(array $over = []): array
    {
        return $over + ['title' => 'Regał metalowy z 5 półkami, czarny, 80 cm', 'intro' => "Regał porządkuje salon & biuro.\n\n- 5 półek\n- czarna rama",
            'seo_title' => 'Regał metalowy czarny 80 cm', 'seo_description' => 'Czarny regał z 5 półkami do salonu.', 'alts' => ['Czarny regał przy ścianie']];
    }

    private function proposal(): SeoProposal
    {
        $this->key();
        $this->product(1, 'Regał czarny 80 x 30 x 180 cm', '<p>Regał ma 5 półek.</p><h3>Specyfikacja</h3><p>GPSR</p>');
        $this->claude = [$this->answer()];
        $this->assertSame([], app(SeoAgent::class)->run(true));

        return SeoProposal::firstOrFail();
    }

    private function approve(SeoProposal $p, array $over = [])
    {
        return $this->post(route('seo.approve', $p), $over + ['fields' => array_keys($p->after)] + $p->after);
    }

    public function test_audit_finds_problems_without_ai_or_writes(): void
    {
        $long = '<p>'.str_repeat(self::LONG, 10).'</p>';
        $gpsr = '<p style="font-size:11px">Informacje o bezpieczeństwie produktu (GPSR). Producent: vidaXL.<br>Holandia. <a href="https://vdxl.im/1.pdf">Karta</a></p>';
        $this->product(1, 'Krzesło', '<p><strong>'.ProductContentBuilder::BRAND_LINE.'</strong></p>'.$gpsr);
        $this->product(2, 'Regał vidaXL czarny 80 x 30 x 180 cm', $long.'<a href="https://nelhome.pl/products/nie-ma">x</a><a href="/collections/regaly/products/p-1">y</a>');
        $this->product(3, 'Regał do salonu z półkami dębowy', '<p>Inny regał.</p>'.$long.'<a href="/collections/regaly#a">x</a><a href="/collections/brak?x=1">y</a>');
        $ok = $this->product(4, 'Lustro ścienne okrągłe złote 60 cm', '<p>'.str_repeat('Lustro w złotej ramie pasuje do przedpokoju. ', 10).'</p>'.$gpsr, 500, ['seo' => ['title' => null, 'description' => 'Opis']]);
        $this->shop[$ok]['media']['nodes'][0]['alt'] = 'Lustro';
        $this->collections = [['id' => 'gid://shopify/Collection/1', 'title' => 'Regały', 'handle' => 'regaly', 'descriptionHtml' => '', 'seo' => ['description' => null]]];
        DropxlImport::create(['sku' => 'A', 'title' => 'x', 'status' => 'created', 'shopify_product_id' => 'gid://shopify/Product/2', 'b2b_price' => 200]);

        $this->assertSame([], app(SeoAgent::class)->run(true));

        $issues = SeoItem::all()->mapWithKeys(fn ($i) => [$i->handle => $i->issues]);
        $this->assertEqualsCanonicalizing(['opis_brak', 'tytul_krotki', 'google_opis', 'alt'], array_keys($issues['p-1']));
        $this->assertEqualsCanonicalizing(['tytul_marka', 'tytul_wymiary', 'google_opis', 'alt', 'link'], array_keys($issues['p-2']));
        $this->assertSame('/products/nie-ma', $issues['p-2']['link']);
        $this->assertSame('/collections/brak', $issues['p-3']['link']);
        $this->assertArrayNotHasKey('p-4', $issues);
        $this->assertArrayHasKey('opis_brak', $issues['regaly']);
        $this->assertEqualsWithDelta(254, SeoItem::firstWhere('handle', 'p-2')->profit, 0.01); // 500 - 200 * 1,23
        $this->assertSame(4, SeoSetting::current()->last_summary['checked']['product']);
        $this->assertCount(2, SeoSetting::current()->last_summary['notes']);
        $this->assertSame(0, $this->writes);
        $this->assertSame([], $this->claudeRequests);

        $this->get(route('seo.index', ['problem' => 'link']))->assertOk()->assertSee('/products/nie-ma')->assertSee('Wklej klucz Claude API');
    }

    public function test_duplicates_are_grouped_and_old_audit_survives_failure(): void
    {
        $html = '<p>'.str_repeat(self::LONG, 10).'</p>';
        $this->product(1, 'Regał do salonu z półkami dębowy', $html);
        $this->product(2, 'Regał do salonu z półkami dębowy', $html);
        app(SeoAuditor::class)->run();
        $this->assertSame('razem 2 produktów', SeoItem::firstWhere('handle', 'p-1')->issues['opis_duplikat']);
        $this->assertSame(2, SeoItem::whereNotNull('issues->tytul_duplikat')->count());

        config(['neltools.shopify.admin_access_token' => null]);
        $this->assertNotSame([], app(SeoAgent::class)->run(true));
        $this->assertSame(2, SeoItem::count());
        $this->assertStringContainsString('Audyt przerwany', SeoSetting::current()->last_error);
    }

    public function test_proposals_start_with_highest_profit_and_do_not_repeat(): void
    {
        $this->key();
        SeoSetting::current()->update(['daily_proposals' => 2]);
        foreach ([1 => 100, 2 => 2000, 3 => 1200] as $id => $price) {
            $this->product($id, "Regał nr {$id}", '<p>5 półek, 80 cm</p>', $price);
        }
        $this->product(4, 'Regał nr 4', '', 9000, ['totalInventory' => 0]); // brak na stanie
        $this->claude = [$this->answer(), $this->answer(['title' => 'Regał z 5 półkami, 80 cm']), $this->answer(['title' => 'Regał z półkami, 80 cm'])];

        app(SeoAgent::class)->run(true);
        $this->assertSame(['p-2', 'p-3'], SeoProposal::orderBy('id')->pluck('handle')->all());
        app(SeoAgent::class)->run(true);
        $this->assertSame(['p-2', 'p-3', 'p-1'], SeoProposal::orderBy('id')->pluck('handle')->all());

        $this->assertEqualsWithDelta(0.24, SeoProposal::first()->cost_pln, 0.0001); // (5000*4 + 2000*20) / 1 mln * 4 zł
        $this->assertSame('claude-opus-5-6', $this->claudeRequests[0]['model']);
        $this->assertSame('image', $this->claudeRequests[0]['messages'][0]['content'][0]['type']);
        $this->assertSame(0, $this->writes);
    }

    public function test_invented_numbers_are_sent_back_once_then_dropped(): void
    {
        $this->key();
        $this->product(1, 'Regał czarny 80 x 30 x 180 cm', '<p>Regał ma 5 półek.</p>');
        $this->claude = [$this->answer(['title' => 'Regał z udźwigiem 250 kg, czarny']), $this->answer()];
        $this->assertSame([], app(SeoAgent::class)->run(true));
        $this->assertCount(2, $this->claudeRequests);
        $this->assertStringContainsString('250', end($this->claudeRequests[1]['messages'][0]['content'])['text']);
        $this->assertSame('Regał metalowy z 5 półkami, czarny, 80 cm', SeoProposal::first()->after['title']);

        SeoProposal::query()->delete();
        $this->claude = [$this->answer(['intro' => 'Regał marki vidaXL.'])];
        $this->assertStringContainsString('nazwę hurtowni', app(SeoAgent::class)->run(true)[0]);
        $this->assertSame(0, SeoProposal::count());
    }

    public function test_twin_products_do_not_get_the_same_new_title(): void
    {
        $this->key();
        $this->product(1, 'Regał czarny 80 x 30 x 180 cm', '<p>Regał ma 5 półek.</p>', 900);
        $this->product(2, 'Regał czarny 80 x 30 x 180 cm', '<p>Regał ma 5 półek i drzwi.</p>', 800);
        $this->claude = [$this->answer(), $this->answer(), $this->answer(['title' => 'Regał z drzwiami i 5 półkami, 80 cm'])];
        $this->assertSame([], app(SeoAgent::class)->run(true));
        $this->assertCount(3, $this->claudeRequests);
        $this->assertSame('Regał z drzwiami i 5 półkami, 80 cm', SeoProposal::firstWhere('handle', 'p-2')->after['title']);
    }

    public function test_good_google_texts_and_needed_dimensions_are_kept(): void
    {
        $this->key();
        $seo = ['title' => 'Gabiony metalowe ocynkowane 10 szt. 100x90x30 cm', 'description' => 'Zestaw 10 koszy gabionowych ze stali ocynkowanej.'];
        $this->product(1, 'Zestaw 10 koszy gabionowych 100x90x30 cm', '<p>'.str_repeat(self::LONG, 20).'</p>', 900, ['seo' => $seo]);
        $this->claude = [['alts' => ['Kosz gabionowy z siatki']]];

        $this->assertSame([], app(SeoAgent::class)->run(true));
        $this->assertSame(['alt'], array_keys(SeoItem::firstWhere('handle', 'p-1')->issues));
        $this->assertSame(['alts'], array_keys(SeoProposal::sole()->after));
    }

    public function test_approve_writes_edited_text_and_revert_restores_it(): void
    {
        $p = $this->proposal();
        $id = $p->shopify_product_id;
        $original = $this->shop[$id];
        $this->get(route('seo.index'))->assertOk()->assertSee('Regał metalowy z 5 półkami')->assertSee('Zatwierdź i zapisz');

        $this->approve($p, ['title' => 'Regał poprawiony przez Pawła', 'intro' => "Porządek <b>w biurze</b>.\r\n\r\n- 5 półek"])->assertSessionHasNoErrors();
        $this->assertSame('Regał poprawiony przez Pawła', $this->shop[$id]['title']);
        $this->assertSame('<div class="nel-seo-intro"><p>Porządek &lt;b&gt;w biurze&lt;/b&gt;.</p><ul><li>5 półek</li></ul></div>'."\n".$original['descriptionHtml'], $this->shop[$id]['descriptionHtml']);
        $this->assertSame('Regał metalowy czarny 80 cm', $this->shop[$id]['seo']['title']);
        $this->assertSame('Czarny regał przy ścianie', $this->shop[$id]['media']['nodes'][0]['alt']);
        $this->assertSame('applied', $p->refresh()->status);
        $this->approve($p)->assertSessionHasErrors(); // drugi raz już nie

        $this->post(route('seo.revert', $p))->assertSessionHasNoErrors();
        $this->assertSame($original['title'], $this->shop[$id]['title']);
        $this->assertSame($original['descriptionHtml'], $this->shop[$id]['descriptionHtml']);
        $this->assertSame('', $this->shop[$id]['media']['nodes'][0]['alt']);
        $this->assertSame('reverted', $p->refresh()->status);
    }

    public function test_only_selected_fields_are_written(): void
    {
        $p = $this->proposal();
        $this->approve($p, ['fields' => ['seo_description']])->assertSessionHasNoErrors();
        $shop = $this->shop[$p->shopify_product_id];
        $this->assertSame('Regał czarny 80 x 30 x 180 cm', $shop['title']);
        $this->assertSame(['title' => '', 'description' => 'Czarny regał z 5 półkami do salonu.'], $shop['seo']);
        $this->assertSame(['seo_description'], array_keys($p->refresh()->applied));
        $this->post(route('seo.approve', $p), ['fields' => []])->assertSessionHasErrors('fields');
    }

    public function test_changes_made_in_shopify_are_not_overwritten(): void
    {
        $p = $this->proposal();
        $this->shop[$p->shopify_product_id]['title'] = 'Ręcznie zmieniony tytuł';
        $this->approve($p)->assertSessionHasErrors();
        $this->assertSame(0, $this->writes);
        $this->assertSame('pending', $p->refresh()->status);

        $this->approve($p, ['fields' => ['intro', 'seo_title']])->assertSessionHasNoErrors();
        $this->shop[$p->shopify_product_id]['seo']['title'] = 'Inny ręczny tytuł';
        $this->post(route('seo.revert', $p))->assertSessionHasNoErrors();
        $this->assertSame('Inny ręczny tytuł', $this->shop[$p->shopify_product_id]['seo']['title']);
        $this->assertStringNotContainsString('nel-seo-intro', $this->shop[$p->shopify_product_id]['descriptionHtml']);
        $this->assertStringContainsString('tytuł w Google', $p->refresh()->error_message);
    }

    public function test_partial_write_can_be_reverted_and_blocked_writes_change_nothing(): void
    {
        $p = $this->proposal();
        config(['neltools.shopify.enable_writes' => false]);
        $this->approve($p)->assertSessionHasErrors();
        $this->assertSame('pending', $p->refresh()->status);
        $this->assertSame(0, $this->writes);

        config(['neltools.shopify.enable_writes' => true]);
        $this->altsFail = true;
        $this->approve($p)->assertSessionHasErrors();
        $this->assertSame('applied', $p->refresh()->status);
        $this->assertArrayNotHasKey('alts', $p->applied);
        $this->assertStringContainsString('zdjęcie zajęte', $p->error_message);
        $this->post(route('seo.revert', $p))->assertSessionHasNoErrors();
        $this->assertSame('Regał czarny 80 x 30 x 180 cm', $this->shop[$p->shopify_product_id]['title']);
    }

    public function test_reject_and_validation_of_edited_text(): void
    {
        $p = $this->proposal();
        $this->approve($p, ['title' => 'Regał Vasagle'])->assertSessionHasErrors('seo');
        $this->assertSame(0, $this->writes);
        $this->post(route('seo.reject', $p))->assertSessionHasNoErrors();
        $this->assertSame('rejected', $p->refresh()->status);
        $this->get(route('seo.index'))->assertOk()->assertSee('odrzucone');
    }

    public function test_daily_run_is_due_once_and_sends_mail(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        MailSetting::current()->update(['notify_email' => 'sklep@example.test']);
        $this->key();
        $this->product(1, 'Regał czarny 80 x 30 x 180 cm', '<p>Regał ma 5 półek.</p>');
        $this->claude = [$this->answer()];

        Carbon::setTestNow(Carbon::parse('2026-12-28 07:14', 'Europe/Warsaw')->utc());
        $this->assertFalse(SeoAgent::isDue(SeoSetting::current()));
        Carbon::setTestNow(Carbon::parse('2026-12-28 07:40', 'Europe/Warsaw')->utc());
        $this->assertTrue(SeoAgent::isDue(SeoSetting::current()));
        $this->artisan('seo:run')->assertSuccessful();
        $this->assertFalse(SeoAgent::isDue(SeoSetting::current()));
        Mail::assertSent(SeoProposalsMail::class, fn ($m) => $m->hasTo('sklep@example.test') && str_contains($m->render(), 'Regał metalowy z 5 półkami'));

        $this->post(route('seo.run'))->assertRedirect();
        $this->get(route('seo.status'))->assertJson(['pending' => true]);
        $this->artisan('seo:run')->assertSuccessful();
        $this->get(route('seo.status'))->assertJson(['pending' => false]);
    }

    public function test_settings_verify_and_encrypt_key(): void
    {
        $form = ['run_time' => '08:00', 'daily_proposals' => 3, 'repeat_days' => 60, 'model' => 'claude-sonnet-5-6', 'enabled' => '1'];
        $this->post(route('seo.settings'), $form + ['claude_key' => 'sk-ant-zly'])->assertSessionHasErrors('claude_key');
        $this->assertFalse(SeoSetting::current()->hasKey());
        $this->post(route('seo.settings'), $form + ['claude_key' => 'sk-ant-dobry'])->assertSessionHasNoErrors();
        $this->post(route('seo.settings'), $form)->assertSessionHasNoErrors(); // puste pole zostawia klucz
        $s = SeoSetting::current();
        $this->assertSame(['sk-ant-dobry', '08:00', 'claude-sonnet-5-6', false], [$s->claude_key, $s->run_time, $s->model, $s->notify_mail]);
        $this->assertStringNotContainsString('sk-ant', $s->getRawOriginal('claude_key'));
        $this->get(route('seo.index'))->assertOk()->assertDontSee('sk-ant-dobry');
    }

    public function test_intro_round_trip(): void
    {
        $text = "Pierwszy akapit & „cytat”.\n\nDrugi.\n\n- raz\n- dwa";
        $html = SeoText::withIntro('<p>Stary</p>', $text);
        $this->assertSame($text, SeoText::intro($html));
        $this->assertSame('<p>Stary</p>', SeoText::withIntro($html, ''));
        $this->assertSame(1, substr_count(SeoText::withIntro($html, 'Nowy'), 'nel-seo-intro'));
    }
}
