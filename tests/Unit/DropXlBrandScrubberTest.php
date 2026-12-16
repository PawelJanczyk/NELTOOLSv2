<?php

namespace Tests\Unit;

use App\Services\DropXl\DropXlBrandScrubber;
use PHPUnit\Framework\TestCase;

class DropXlBrandScrubberTest extends TestCase
{
    private DropXlBrandScrubber $s;

    protected function setUp(): void
    {
        $this->s = new DropXlBrandScrubber();
    }

    public function test_titles_lose_brand_and_sku_prefix(): void
    {
        $this->assertSame('Obrotowe krzesło biurowe, brązowe', $this->s->title('vidaXL Obrotowe krzesło biurowe, brązowe'));
        $this->assertSame('10-cz. zestaw wypoczynkowy do ogrodu', $this->s->title('vidaXL10-cz. zestaw wypoczynkowy do ogrodu'));
        $this->assertSame('Koparka - jeździk plastikowy, żółty', $this->s->title('100089 vidaXl Koparka - jeździk plastikowy, żółty', '100089'));
        $this->assertSame('Stolik barowy z 4 krzesłami', $this->s->title('Stolik barowy z 4 krzesłami'));
        $this->assertSame('Szafka marki, czarna', $this->s->title('Szafka marki VIDA XL, czarna'));
    }

    public function test_description_loses_supplier_links_and_brand(): void
    {
        $html = '<p>Wygodne krzesło vidaXL do biura.</p><p>Uwaga. <a title="https://vdxl.im/share-gpsr_x.pdf?t=1" href="https://vdxl.im/share-gpsr_x.pdf?t=1" target="_blank">GPSR</a></p>'
            .'<p><a href="https://vidaxlpim.blob.core.windows.net/doc.pdf">Instrukcja</a></p><p>Zobacz https://www.vidaxl.pl/e/123.html</p>';
        $out = $this->s->html($html);

        $this->assertFalse($this->s->containsBrand($out), $out);
        $this->assertStringContainsString('<p>Wygodne krzesło do biura.</p>', $out);
        $this->assertStringNotContainsString('GPSR', $out);
        $this->assertStringNotContainsString('Instrukcja', $out);
        $this->assertStringContainsString('<p>Uwaga.</p>', $out);
    }

    public function test_brand_field_becomes_empty(): void
    {
        $this->assertNull($this->s->text('vidaXL'));
        $this->assertSame('Czarny', $this->s->text('Czarny'));
    }

    public function test_contains_brand_detects_hosts_and_word(): void
    {
        $this->assertTrue($this->s->containsBrand('https://vdxl.im/a.jpg'));
        $this->assertTrue($this->s->containsBrand('Vida-XL'));
        $this->assertFalse($this->s->containsBrand('Stół drewniany'));
    }
}
