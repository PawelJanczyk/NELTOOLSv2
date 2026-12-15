<?php

namespace App\Http\Controllers;

use App\Models\DropxlCatalogRun;
use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DropXlController extends Controller
{
    public function index(): View
    {
        $categories = DropxlCategory::orderByDesc('product_count')->orderBy('path')->get();
        $children = $categories->groupBy(fn ($c) => $c->parent_path ?? '');
        $selectedPaths = $categories->where('selected', true)->pluck('path')->all();

        // Szacunek: produkty w wybranych kategoriach (bez podwójnego liczenia, gdy wybrano też nadrzędną).
        $effective = array_filter($selectedPaths, function (string $path) use ($selectedPaths): bool {
            foreach ($selectedPaths as $other) {
                if ($other !== $path && str_starts_with($path, $other.' > ')) {
                    return false;
                }
            }

            return true;
        });
        $byPath = $categories->keyBy('path');
        $selectedCount = 0;
        $selectedInStock = 0;
        foreach ($effective as $p) {
            $selectedCount += $byPath[$p]->product_count;
            $selectedInStock += $byPath[$p]->in_stock_count;
        }

        return view('dropxl.index', [
            'roots' => $children[''] ?? collect(),
            'children' => $children,
            'lastRun' => DropxlCatalogRun::latest('id')->first(),
            'configured' => (bool) config('neltools.dropxl.feed_url'),
            'selectedCount' => $selectedCount,
            'selectedInStock' => $selectedInStock,
            'storedCount' => DropxlProduct::count(),
        ]);
    }

    public function saveSelection(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'paths' => ['array'],
            'paths.*' => ['string', 'max:500'],
        ]);
        $paths = array_values(array_unique($data['paths'] ?? []));

        DropxlCategory::query()->update(['selected' => false]);
        if ($paths !== []) {
            DropxlCategory::whereIn('path', $paths)->update(['selected' => true]);
        }

        return redirect()->route('dropxl.index')->with('status',
            'Zapisano wybór kategorii ('.count($paths).'). Produkty z nich pojawią się po najbliższym pobraniu katalogu.');
    }
}
