<?php

namespace Tests\Feature;

use App\Services\AiContentService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiContentServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'neltools.openai.api_key' => 'sk-test',
            'neltools.openai.model' => 'gpt-4.1-mini',
            'neltools.openai.price_input_per_1m' => 0.40,
            'neltools.openai.price_output_per_1m' => 1.60,
            'neltools.openai.usd_pln' => 4.0,
        ]);
    }

    public function test_generates_title_and_description(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode([
                        'title' => 'Zestaw hantli regulowanych 2×15 kg',
                        'description_html' => '<p>Solidny zestaw.</p><ul><li>2×15 kg</li></ul>',
                        'meta_title' => 'Zestaw hantli 2×15 kg',
                        'meta_description' => 'Regulowany zestaw hantli do domu.',
                    ])],
                ]],
                'usage' => ['prompt_tokens' => 480, 'completion_tokens' => 320],
            ], 200),
        ]);

        $ai = new AiContentService();
        $result = $ai->generate([
            'sku' => 'SYL30LRA',
            'title' => 'Pomarańczowe rączki',
            'description' => 'Zestaw hantli...',
        ], ['title' => true, 'description' => true]);

        $this->assertSame('Zestaw hantli regulowanych 2×15 kg', $result['title']);
        $this->assertStringContainsString('<ul>', $result['description_html']);
        $this->assertSame(480, $result['usage']['input']);
        $this->assertSame(320, $result['usage']['output']);
    }

    public function test_sanitizes_dangerous_html(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'description_html' => '<p onclick="evil()">Opis</p><script>alert(1)</script>',
                ])]]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50],
            ], 200),
        ]);

        $ai = new AiContentService();
        $result = $ai->generate(['sku' => 'X', 'title' => 'T'], ['title' => false, 'description' => true]);

        $this->assertStringNotContainsString('<script>', $result['description_html']);
        $this->assertStringNotContainsString('onclick', $result['description_html']);
        $this->assertStringContainsString('<p>Opis</p>', $result['description_html']);
    }

    public function test_cost_estimation(): void
    {
        $ai = new AiContentService();
        // 4074 produktów × (500 in + 500 out) tokenów
        // in: 4074×500/1M × 0.40 = 0.8148 USD; out: ×1.60 = 3.2592 USD; suma 4.074 USD × 4 PLN = 16.30
        $this->assertEqualsWithDelta(16.30, $ai->estimateCostPln(4074), 0.5);
    }

    public function test_not_configured_throws(): void
    {
        config(['neltools.openai.api_key' => '']);
        $ai = new AiContentService();

        $this->expectExceptionMessage('OPENAI_API_KEY');
        $ai->generate(['sku' => 'X'], ['title' => true, 'description' => false]);
    }
}
