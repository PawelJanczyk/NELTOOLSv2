<?php

namespace App\Http\Controllers;

use App\Models\ImportQueue;
use App\Models\MissingProduct;
use App\Models\SyncProduct;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProductHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $sku = trim((string) $request->query('sku', ''));

        $product = null;
        $timeline = [];
        $summary = null;

        if ($sku !== '') {
            // Wszystkie wpisy z przebiegów synchronizacji dla tego SKU (od najnowszego).
            $entries = SyncProduct::with('syncRun')
                ->where('sku', $sku)
                ->orderByDesc('id')
                ->get();

            if ($entries->isNotEmpty()) {
                $latest = $entries->first();
                $first = $entries->last();

                // Karta produktu — obecny obraz
                $product = [
                    'sku' => $sku,
                    'title' => $latest->title,
                    'brand' => $latest->brand,
                    'category' => $latest->category,
                    'shopify_product_id' => $latest->shopify_product_id,
                    'current_stock' => $latest->shopify_stock_after ?? $latest->csv_stock,
                    'current_price' => $latest->shopify_price_after ?? $latest->shop_price,
                    'status' => $latest->comparison_status,
                    'first_seen' => optional($first->syncRun)->created_at ?? $first->created_at,
                    'last_seen' => optional($latest->syncRun)->created_at ?? $latest->created_at,
                    'runs_count' => $entries->count(),
                ];

                // Oś czasu — tylko wpisy, w których faktycznie coś się zmieniło lub wykonano akcję.
                $prevStock = null;
                $prevPrice = null;
                foreach ($entries->reverse() as $e) {
                    $when = optional($e->syncRun)->created_at ?? $e->created_at;
                    $events = [];

                    // zmiana stanu
                    $stockAfter = $e->shopify_stock_after;
                    if ($stockAfter !== null && $stockAfter !== $prevStock) {
                        if ($prevStock !== null) {
                            $events[] = ['typ' => 'stan', 'z' => $prevStock, 'na' => $stockAfter];
                        }
                        $prevStock = $stockAfter;
                    }

                    // zmiana ceny
                    $priceAfter = $e->shopify_price_after ?? $e->shop_price;
                    if ($priceAfter !== null && $priceAfter != $prevPrice) {
                        if ($prevPrice !== null) {
                            $pct = $prevPrice > 0 ? round(($priceAfter - $prevPrice) / $prevPrice * 100, 1) : null;
                            $events[] = ['typ' => 'cena', 'z' => $prevPrice, 'na' => $priceAfter, 'pct' => $pct];
                        }
                        $prevPrice = $priceAfter;
                    }

                    // akcja (utworzenie, zerowanie itd.)
                    if (! in_array($e->action, ['none', ''], true)) {
                        $events[] = ['typ' => 'akcja', 'nazwa' => $e->action, 'wykonano' => $e->executed];
                    }

                    if ($events !== []) {
                        $timeline[] = [
                            'when' => $when,
                            'status' => $e->comparison_status,
                            'events' => $events,
                        ];
                    }
                }
                $timeline = array_reverse($timeline); // najnowsze na górze

                // czy jest sierotą / w kolejce importu
                $missing = MissingProduct::where('sku', $sku)->first();
                $inQueue = ImportQueue::where('sku', $sku)->first();
                $summary = [
                    'is_missing' => $missing !== null,
                    'first_missing' => $missing?->first_missing_date,
                    'stock_zeroed' => $missing?->stock_zeroed,
                    'import_status' => $inQueue?->status,
                ];
            }
        }

        return view('history.index', compact('sku', 'product', 'timeline', 'summary'));
    }
}
