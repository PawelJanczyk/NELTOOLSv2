<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Services\DropXl\DropXlCatalogService;
use App\Services\DropXl\DropXlFeedReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class DropXlCatalogTest extends TestCase
{
    use RefreshDatabase;

    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function csv(array $rows): string
    {
        $header = ['Link', 'SKU', 'Title', 'Category', 'Image 1', 'Image 2', 'Properties', 'Description', 'Color', 'Weight',
            'Product_title', 'Stock', 'B2B price', 'EAN', 'Number_of_packages', 'Parcel_or_pallet', 'HTML_description',
            'Size', 'Brand', 'Category_id', 'Webshop price', 'estimated_total_delivery_time'];
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $header, ',', '"', '');
        foreach ($rows as $r) {
            $row = array_merge([
                'Link' => 'https://www.vidaxl.pl/e/x.html', 'Title' => '1 vidaXL Produkt', 'Image 1' => 'https://vdxl.im/1.jpg',
                'Image 2' => '', 'Properties' => '<ul><li>Kolor: biały</li></ul>', 'Description' => 'Opis',
                'Color' => 'Biały', 'Weight' => '4.4', 'Product_title' => '', 'Stock' => '5', 'B2B price' => '100.00',
                'EAN' => '8718475000001', 'Number_of_packages' => '1', 'Parcel_or_pallet' => 'parcel',
                'HTML_description' => "<p>Opis \"wielo\nwierszowy\", z przecinkiem</p>", 'Size' => '10 x 10 cm',
                'Brand' => 'vidaXL', 'Category_id' => '457', 'Webshop price' => '151.99', 'estimated_total_delivery_time' => '5',
            ], $r);
            fputcsv($f, array_map(fn ($h) => $row[$h] ?? '', $header), ',', '"', '');
        }
        rewind($f);
        $path = tempnam(sys_get_temp_dir(), 'dxltest').'.csv';
        file_put_contents($path, stream_get_contents($f));
        $this->tmp[] = $path;

        return $path;
    }

    private function zip(string $csvPath): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dxltest').'.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($csvPath, 'vidaXL_pl_dropshipping.csv');
        $zip->close();
        $this->tmp[] = $path;

        return $path;
    }

    private function sample(): array
    {
        return [
            ['SKU' => 'A1', 'Category' => 'Meble > Szafki RTV', 'Stock' => '3', 'B2B price' => '200.00'],
            ['SKU' => 'A2', 'Category' => 'Meble > Szafki RTV', 'Stock' => '0', 'B2B price' => '150.00'],
            ['SKU' => 'B1', 'Category' => 'Meble > Stoły > Stoliki > Stoliki kawowe', 'B2B price' => '90.00'],
            ['SKU' => 'C1', 'Category' => 'Dom i ogród > Dekoracje > Dywaniki'],
            ['SKU' => 'NOIMG', 'Category' => 'Meble > Szafki RTV', 'Image 1' => ''],
        ];
    }

    public function test_reader_streams_csv_and_zip_and_skips_rows_without_images(): void
    {
        $reader = new DropXlFeedReader();
        $csv = $this->csv($this->sample());

        foreach ([$csv, $this->zip($csv)] as $path) {
            $rows = iterator_to_array($reader->rows($path), false);
            $this->assertCount(4, $rows);
            $this->assertSame(1, $reader->skipped);
            $this->assertSame('A1', $rows[0]['sku']);
            $this->assertSame(200.0, $rows[0]['b2b_price']);
            $this->assertSame(['https://vdxl.im/1.jpg'], $rows[0]['images']);
            $this->assertStringContainsString("wielo\nwierszowy", $rows[0]['description_html']);
            $this->assertSame('Meble > Stoły > Stoliki > Stoliki kawowe', $rows[2]['category_path']);
        }
    }

    public function test_reader_rejects_wrong_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dxltest').'.csv';
        file_put_contents($path, "SKU,Name\n1,x\n");
        $this->tmp[] = $path;

        $this->expectExceptionMessage('brak kolumn');
        iterator_to_array((new DropXlFeedReader())->rows($path));
    }

    public function test_catalog_builds_category_tree_with_counts(): void
    {
        $run = app(DropXlCatalogService::class)->processFile($this->csv($this->sample()));

        $this->assertSame('completed', $run->status);
        $this->assertSame(4, $run->rows_total);
        $this->assertSame(1, $run->rows_skipped);

        $meble = DropxlCategory::where('path', 'Meble')->first();
        $this->assertSame(1, $meble->level);
        $this->assertSame(3, $meble->product_count);
        $this->assertSame(2, $meble->in_stock_count);

        $rtv = DropxlCategory::where('path', 'Meble > Szafki RTV')->first();
        $this->assertSame('Meble', $rtv->parent_path);
        $this->assertSame('Szafki RTV', $rtv->name);
        $this->assertSame(2, $rtv->product_count);
        $this->assertSame(1, $rtv->in_stock_count);
        $this->assertSame(150.0, $rtv->min_b2b_price);
        $this->assertSame(200.0, $rtv->max_b2b_price);

        // Tylko do 3. poziomu
        $this->assertTrue(DropxlCategory::where('path', 'Meble > Stoły > Stoliki')->exists());
        $this->assertFalse(DropxlCategory::where('level', '>', 3)->exists());

        // Bez wybranych kategorii nie zapisujemy produktów
        $this->assertSame(0, DropxlProduct::count());
    }

    public function test_catalog_stores_only_products_from_selected_categories_and_drops_the_rest(): void
    {
        $service = app(DropXlCatalogService::class);
        $csv = $this->csv($this->sample());
        $service->processFile($csv);

        DropxlCategory::where('path', 'Meble > Szafki RTV')->update(['selected' => true]);
        DropxlCategory::where('path', 'Meble > Stoły')->update(['selected' => true]);
        $service->processFile($csv);
        $this->assertEqualsCanonicalizing(['A1', 'A2', 'B1'], DropxlProduct::pluck('sku')->all());

        // Odznaczenie kategorii → produkty znikają z lokalnej kopii przy następnym pobraniu
        DropxlCategory::where('path', 'Meble > Stoły')->update(['selected' => false]);
        $service->processFile($csv);
        $this->assertEqualsCanonicalizing(['A1', 'A2'], DropxlProduct::pluck('sku')->all());
    }

    public function test_feed_download_uses_url_from_env_and_never_stores_it(): void
    {
        $secretUrl = 'https://feed.vidaxl.io/api/v1/feeds/download/SECRET-KEY/PL/vidaXL_pl_dropshipping.csv.zip';
        config(['neltools.dropxl.feed_url' => $secretUrl]);
        $zip = file_get_contents($this->zip($this->csv($this->sample())));
        Http::fake(['feed.vidaxl.io/*' => Http::response($zip, 200)]);

        $run = app(DropXlCatalogService::class)->refreshFromFeed();

        $this->assertSame('completed', $run->status);
        $this->assertSame('vidaXL_pl_dropshipping.csv.zip', $run->source);
        $this->assertStringNotContainsString('SECRET-KEY', (string) $run->source);
    }
}
