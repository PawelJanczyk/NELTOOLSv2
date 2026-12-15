<?php

namespace App\Http\Controllers;

use App\Models\DropxlCatalogRun;
use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlPricing;
use App\Services\PriceCalculator;
use Illuminate\Pagination\LengthAwarePaginator;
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

    public function prices(Request $request, DropXlPricing $pricing): View
    {
        $settings = DropxlSetting::current();
        $result = $pricing->candidates($settings);
        $items = $result['items'];

        $sort = $request->query('sort', 'margin');
        $sorters = [
            'margin' => fn ($a, $b) => $a['margin_percent'] <=> $b['margin_percent'],
            'profit' => fn ($a, $b) => $a['profit_net'] <=> $b['profit_net'],
            'price' => fn ($a, $b) => $b['price'] <=> $a['price'],
            'stock' => fn ($a, $b) => $b['stock'] <=> $a['stock'],
        ];
        usort($items, $sorters[$sort] ?? $sorters['margin']);

        $perPage = 50;
        $page = max(1, (int) $request->query('page', 1));
        $paginator = new LengthAwarePaginator(
            array_slice($items, ($page - 1) * $perPage, $perPage),
            count($items), $perPage, $page,
            ['path' => route('dropxl.prices'), 'query' => ['sort' => $sort]],
        );

        $profits = array_column($items, 'profit_net');
        $margins = array_column($items, 'margin_percent');

        return view('dropxl.prices', [
            'settings' => $settings,
            'roundingModes' => PriceCalculator::ROUNDING_MODES,
            'categories' => DropxlCategory::where('selected', true)->orderBy('path')->get(),
            'rows' => $paginator,
            'excluded' => $result['excluded'],
            'total' => $result['total'],
            'count' => count($items),
            'avgProfit' => $profits ? array_sum($profits) / count($profits) : 0,
            'avgMargin' => $margins ? array_sum($margins) / count($margins) : 0,
            'sort' => $sort,
            'overrides' => $pricing->categoryOverrides(),
        ]);
    }

    public function savePrices(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'price_mode' => ['required', 'in:markup_b2b,vs_webshop'],
            'vat_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'markup_percent' => ['required', 'numeric', 'min:0', 'max:1000'],
            'webshop_correction_percent' => ['required', 'numeric', 'min:-90', 'max:200'],
            'rounding_mode' => ['required', 'in:'.implode(',', PriceCalculator::ROUNDING_MODES)],
            'min_profit_pln' => ['required', 'numeric', 'min:0'],
            'min_stock' => ['required', 'integer', 'min:0'],
            'exclude_pallet' => ['nullable', 'boolean'],
            'max_packages' => ['nullable', 'integer', 'min:1'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'max_per_category' => ['nullable', 'integer', 'min:1'],
            'category_markup' => ['array'],
            'category_markup.*' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);

        $categoryMarkup = $data['category_markup'] ?? [];
        unset($data['category_markup']);
        $data['exclude_pallet'] = $request->boolean('exclude_pallet');

        DropxlSetting::current()->update($data);

        foreach ($categoryMarkup as $id => $value) {
            DropxlCategory::whereKey((int) $id)->update(['markup_percent' => ($value === null || $value === '') ? null : (float) $value]);
        }

        return redirect()->route('dropxl.prices')->with('status', 'Zapisano zasady cen i filtry.');
    }
}
