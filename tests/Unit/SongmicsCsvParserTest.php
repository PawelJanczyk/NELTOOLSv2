<?php

namespace Tests\Unit;

use App\Services\SongmicsCsvParser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SongmicsCsvParserTest extends TestCase
{
    private SongmicsCsvParser $parser;

    protected function setUp(): void
    {
        $this->parser = new SongmicsCsvParser();
    }

    private function makeCsv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $content);

        return $path;
    }

    private const HEADER = 'Create Time,SKU,Origin SKU,EAN,Brand,Category,Title,Description,Price,Price Update Time,Previous Price,Stock,Shipping Fee,Product Link,image1,image2,image3,image4,image5,image6,image7,image8,image9,image10,image11,image12,Description 1,Description 2,Custom Stock Type,eya-DTC stock,eya-正品仓-通用渠道';

    public function test_parses_valid_row(): void
    {
        $csv = self::HEADER."\n".
            '2022-11-03 03:48:17,SYL30HBK,SYL30HBK,6955880396030,SONGMICS,Hantle,"Zestaw Hantli 2 x 15 kg","Opis",223.99,2026-01-01,297.99,45,0,https://example.com/p,https://img/1.jpg,,,,,,,,,,,,"D1","D2",FBM,45,0';

        $result = $this->parser->parseFile($this->makeCsv($csv));

        $this->assertCount(1, $result['products']);
        $p = $result['products'][0];
        $this->assertSame('SYL30HBK', $p['sku']);
        $this->assertSame('6955880396030', $p['ean']);
        $this->assertSame(223.99, $p['price']);
        $this->assertSame(297.99, $p['previous_price']);
        $this->assertSame(45, $p['stock']);
        $this->assertSame(['https://img/1.jpg'], $p['images']);
        $this->assertSame([], $p['validation_errors']);
    }

    public function test_rejects_wrong_format(): void
    {
        $this->expectException(RuntimeException::class);
        $this->parser->parseFile($this->makeCsv("Kolumna1,Kolumna2\na,b"));
    }

    public function test_flags_missing_images_as_invalid(): void
    {
        $csv = self::HEADER."\n".
            ',SKU1,SKU1,123,SONGMICS,Kat,Tytuł,Opis,10.00,,,5,0,https://x,,,,,,,,,,,,,,,FBM,5,0';

        $result = $this->parser->parseFile($this->makeCsv($csv));

        $this->assertContains('Brak zdjęć', $result['products'][0]['validation_errors']);
    }

    public function test_skips_duplicate_sku_with_warning(): void
    {
        $row = ',DUP1,DUP1,123,SONGMICS,Kat,Tytuł,Opis,10.00,,,5,0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,5,0';
        $csv = self::HEADER."\n{$row}\n{$row}";

        $result = $this->parser->parseFile($this->makeCsv($csv));

        $this->assertCount(1, $result['products']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('DUP1', $result['warnings'][0]);
    }

    public function test_handles_bom_and_decimal_comma(): void
    {
        $csv = "\xEF\xBB\xBF".self::HEADER."\n".
            ',BOM1,BOM1,123,SONGMICS,Kat,Tytuł,Opis,"12,50",,,3,0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,3,0';

        $result = $this->parser->parseFile($this->makeCsv($csv));

        $this->assertSame(12.50, $result['products'][0]['price']);
    }

    public function test_negative_stock_clamped_to_zero(): void
    {
        $csv = self::HEADER."\n".
            ',NEG1,NEG1,123,SONGMICS,Kat,Tytuł,Opis,10.00,,,-5,0,https://x,https://img/1.jpg,,,,,,,,,,,,,,FBM,0,0';

        $result = $this->parser->parseFile($this->makeCsv($csv));

        $this->assertSame(0, $result['products'][0]['stock']);
    }
}
