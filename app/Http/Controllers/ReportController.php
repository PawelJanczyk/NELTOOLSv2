<?php

namespace App\Http\Controllers;

use App\Models\SyncProduct;
use App\Models\SyncRun;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;

class ReportController extends Controller
{
    /** Historia synchronizacji. */
    public function index(): View
    {
        $runs = SyncRun::latest('id')->paginate(20);

        return view('reports.index', compact('runs'));
    }

    /** Szczegóły raportu z filtrowaniem po statusie. */
    public function show(Request $request, SyncRun $run): View
    {
        $status = $request->query('status');
        $search = $request->query('q');

        $products = $run->products()
            ->when($status, fn ($q) => $q->where('comparison_status', $status))
            ->when($search, fn ($q) => $q->where(function ($sub) use ($search) {
                $sub->where('sku', 'like', "%{$search}%")
                    ->orWhere('ean', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%");
            }))
            ->orderByRaw("CASE comparison_status
                WHEN 'possible_match' THEN 1
                WHEN 'new' THEN 2
                WHEN 'existing' THEN 3
                WHEN 'no_stock' THEN 4
                WHEN 'missing_from_csv' THEN 5
                WHEN 'invalid' THEN 6
                ELSE 7 END")
            ->paginate(50)
            ->withQueryString();

        $statusCounts = [
            'new' => $run->count_new,
            'existing' => $run->count_existing,
            'possible_match' => $run->count_possible_match,
            'no_stock' => $run->count_no_stock,
            'missing_from_csv' => $run->count_missing_from_csv,
            'invalid' => $run->count_invalid,
        ];

        return view('reports.show', compact('run', 'products', 'statusCounts', 'status', 'search'));
    }

    /** Eksport raportu do CSV. */
    public function export(SyncRun $run): StreamedResponse
    {
        $filename = "raport-sync-{$run->id}-".now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($run) {
            $out = fopen('php://output', 'w');
            fprintf($out, "\xEF\xBB\xBF"); // BOM dla Excela

            fputcsv($out, [
                'SKU', 'Origin SKU', 'EAN', 'Tytuł', 'Kategoria',
                'Cena CSV', 'Cena zakupu', 'Cena sklepu',
                'Stary stock', 'Nowy stock', 'Stara cena Shopify', 'Nowa cena',
                'Status', 'Metoda', 'Akcja', 'Wykonano', 'Błąd',
            ]);

            $run->products()->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $p) {
                    fputcsv($out, [
                        $p->sku, $p->origin_sku, $p->ean, $p->title, $p->category,
                        $p->csv_price, $p->purchase_price, $p->shop_price,
                        $p->shopify_stock_before, $p->shopify_stock_after,
                        $p->shopify_price_before, $p->shopify_price_after,
                        $p->comparison_status, $p->match_method, $p->action,
                        $p->executed ? 'tak' : 'nie', $p->error_message,
                    ]);
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
