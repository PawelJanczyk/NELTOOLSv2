<?php

namespace Tests\Unit;

use App\Models\SyncSetting;
use App\Services\ProductContentBuilder;
use PHPUnit\Framework\TestCase;

class ProductContentBuilderTest extends TestCase
{
    private ProductContentBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new ProductContentBuilder();
    }

    private function settings(string $newStatus = 'draft'): SyncSetting
    {
        $s = new SyncSetting();
        $s->new_product_status = $newStatus;

        return $s;
    }

    private function product(array $overrides = []): array
    {
        return array_merge([
            'sku' => 'SYL30HBK',
            'title' => 'SONGMICS Zestaw hantli SYL30HBK cloud white',
            'description' => 'Solidny zestaw hantli.',
            'description_1' => null,
            'description_2' => null,
            'price' => 100.0,
            'stock' => 5,
            'category' => 'Sport > Hantle',
            'images' => ['https://img/1.jpg'],
        ], $overrides);
    }

    public function test_brand_line_is_appended_to_description(): void
    {
        $result = $this->builder->build($this->product(), $this->settings());
        $this->assertStringContainsString('NELHOME.pl to gwarancja jakości', $result['body_html']);
    }

    public function test_title_is_cleaned_of_brand_sku_and_fake_colors(): void
    {
        $result = $this->builder->build($this->product(), $this->settings());
        $this->assertStringNotContainsString('SONGMICS', $result['title']);
        $this->assertStringNotContainsString('SYL30HBK', $result['title']);
        $this->assertStringNotContainsString('cloud white', $result['title']);
        $this->assertStringContainsString('biały', $result['title']);
    }

    public function test_ready_product_is_active_when_setting_allows(): void
    {
        $result = $this->builder->build($this->product(), $this->settings('active_if_stock'));
        $this->assertTrue($result['ready']);
        $this->assertSame('ACTIVE', $result['status']);
        $this->assertSame([], $result['missing']);
    }

    public function test_draft_setting_forces_draft_even_if_ready(): void
    {
        $result = $this->builder->build($this->product(), $this->settings('draft'));
        $this->assertTrue($result['ready']);
        $this->assertSame('DRAFT', $result['status']);
    }

    public function test_missing_category_marks_not_ready_and_draft(): void
    {
        $result = $this->builder->build($this->product(['category' => '']), $this->settings('active_if_stock'));
        $this->assertFalse($result['ready']);
        $this->assertContains('brak kategorii', $result['missing']);
        $this->assertSame('DRAFT', $result['status']);
    }

    public function test_zero_stock_marks_not_ready(): void
    {
        $result = $this->builder->build($this->product(['stock' => 0]), $this->settings('active_if_stock'));
        $this->assertFalse($result['ready']);
        $this->assertContains('stock = 0', $result['missing']);
        $this->assertSame('DRAFT', $result['status']);
    }

    public function test_category_becomes_tag(): void
    {
        $result = $this->builder->build($this->product(), $this->settings());
        $this->assertContains('Hantle', $result['tags']);
    }

    public function test_ai_content_overrides_when_provided(): void
    {
        $result = $this->builder->build($this->product(), $this->settings(), [
            'title' => 'Profesjonalny zestaw hantli 2×15 kg',
            'description' => 'Opis od AI.',
        ]);
        $this->assertSame('Profesjonalny zestaw hantli 2×15 kg', $result['title']);
        $this->assertStringContainsString('Opis od AI', $result['body_html']);
        // marka doklejana zawsze, także do treści AI
        $this->assertStringContainsString('NELHOME.pl to gwarancja', $result['body_html']);
    }
}
