<?php

namespace Tests\Unit;

use App\Services\Allegro\AllegroContent;
use Tests\TestCase;

class AllegroContentTest extends TestCase
{
    public function test_title_is_cut_on_word_and_without_shop_name(): void
    {
        $this->assertSame('Wieszak stojący czarny', AllegroContent::title('Wieszak stojący czarny – NELHOME.pl'));
        $long = AllegroContent::title(str_repeat('Szafka na buty z siedziskiem ', 5));
        $this->assertLessThanOrEqual(75, mb_strlen($long));
        $this->assertStringEndsNotWith(' ', $long);
        $this->assertSame('Szafka na buty', AllegroContent::title('Szafka na buty...'));
    }

    public function test_description_keeps_only_allowed_tags_and_drops_shop_mentions(): void
    {
        $html = '<h3 style="x">Zalety</h3><p class="a">Mocna <span>stalowa</span> rama &amp; <strong>łatwy </strong>montaż.<br>Druga linia.</p>'
            .'<ul><li><em>Waga:</em> 5 kg</li><li>Kup na www.nelhome.pl</li></ul>'
            .'<p>Solidna półka. W NELHOME.pl kupisz taniej! Pasuje do przedpokoju.</p>'
            .'<table><tr><td>Kolor</td><td>czarny</td></tr></table>'
            .'<p><strong>NELHOME.pl to gwarancja jakości</strong></p><p>Dostawa w 3 dni.</p>'
            .'<p style="font-size:11px">Informacje o bezpieczeństwie produktu (GPSR). Producent: Firma<br>ul. Długa 1. <a href="https://x.pl/a.pdf">Karta</a></p><img src="a.jpg">Luźny tekst';

        $this->assertSame(
            '<h2>Zalety</h2><p>Mocna stalowa rama &amp; <b>łatwy</b> montaż.</p><p>Druga linia.</p>'
            .'<ul><li>Waga: 5 kg</li></ul><p>Solidna półka. Pasuje do przedpokoju.</p><p>Kolor: czarny</p><p>Luźny tekst</p>',
            AllegroContent::description($html, ['Dostawa w 3 dni.']),
        );
        $this->assertSame('', AllegroContent::description(''));
    }
}
