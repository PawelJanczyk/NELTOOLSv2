<?php

namespace Tests\Feature;

use App\Models\DropxlCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DropXlPanelTest extends TestCase
{
    use RefreshDatabase;

    private function seedTree(): void
    {
        DropxlCategory::create(['path' => 'Meble', 'name' => 'Meble', 'level' => 1, 'product_count' => 10, 'in_stock_count' => 8]);
        DropxlCategory::create(['path' => 'Meble > Szafki RTV', 'parent_path' => 'Meble', 'name' => 'Szafki RTV', 'level' => 2, 'product_count' => 6, 'in_stock_count' => 5]);
        DropxlCategory::create(['path' => 'Meble > Sofy', 'parent_path' => 'Meble', 'name' => 'Sofy', 'level' => 2, 'product_count' => 4, 'in_stock_count' => 3]);
    }

    public function test_page_requires_login(): void
    {
        $this->get('/dropxl')->assertRedirect('/login');
    }

    public function test_page_shows_category_tree(): void
    {
        $this->seedTree();
        $this->withSession(['admin_authenticated' => true])
            ->get('/dropxl')
            ->assertOk()
            ->assertSee('Szafki RTV')
            ->assertSee('Sofy');
    }

    public function test_saving_selection_replaces_previous_one(): void
    {
        $this->seedTree();
        DropxlCategory::where('path', 'Meble > Sofy')->update(['selected' => true]);

        $this->withSession(['admin_authenticated' => true])
            ->post('/dropxl/kategorie', ['paths' => ['Meble > Szafki RTV']])
            ->assertRedirect('/dropxl');

        $this->assertSame(['Meble > Szafki RTV'], DropxlCategory::where('selected', true)->pluck('path')->all());
    }

    public function test_selected_count_does_not_double_count_parent_and_child(): void
    {
        $this->seedTree();
        DropxlCategory::whereIn('path', ['Meble', 'Meble > Sofy'])->update(['selected' => true]);

        $this->withSession(['admin_authenticated' => true])
            ->get('/dropxl')
            ->assertViewHas('selectedCount', 10);
    }
}
