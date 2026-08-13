<?php

namespace App\Http\Controllers;

use App\Models\PriceApproval;
use App\Services\ShopifyClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class PriceApprovalController extends Controller
{
    public function index(): View
    {
        $pending = PriceApproval::where('status', 'pending')->latest('id')->paginate(50);

        return view('prices.index', compact('pending'));
    }

    public function approve(Request $request, PriceApproval $priceApproval, ShopifyClient $shopify): RedirectResponse
    {
        if ($priceApproval->status !== 'pending') {
            return back()->withErrors(['price' => 'Ta pozycja została już rozpatrzona.']);
        }

        if (! $shopify->writesEnabled()) {
            return back()->withErrors(['price' => 'Zapisy do Shopify są wyłączone (dry-run). Włącz je, aby zatwierdzać ceny.']);
        }

        try {
            $shopify->updateVariantPrice(
                $priceApproval->shopify_product_id,
                $priceApproval->shopify_variant_id,
                $priceApproval->new_price,
            );
            $priceApproval->update(['status' => 'approved']);

            return back()->with('status', "Cena zatwierdzona: {$priceApproval->sku} → {$priceApproval->new_price} zł.");
        } catch (Throwable $e) {
            return back()->withErrors(['price' => 'Błąd przy zapisie ceny: '.$e->getMessage()]);
        }
    }

    public function reject(PriceApproval $priceApproval): RedirectResponse
    {
        if ($priceApproval->status === 'pending') {
            $priceApproval->update(['status' => 'rejected']);
        }

        return back()->with('status', "Odrzucono zmianę ceny dla {$priceApproval->sku}.");
    }

    public function approveAll(ShopifyClient $shopify): RedirectResponse
    {
        if (! $shopify->writesEnabled()) {
            return back()->withErrors(['price' => 'Zapisy do Shopify są wyłączone (dry-run).']);
        }

        $pending = PriceApproval::where('status', 'pending')->get();
        $ok = 0;
        $err = 0;
        foreach ($pending as $p) {
            try {
                $shopify->updateVariantPrice($p->shopify_product_id, $p->shopify_variant_id, $p->new_price);
                $p->update(['status' => 'approved']);
                $ok++;
            } catch (Throwable) {
                $err++;
            }
        }

        return back()->with('status', "Zatwierdzono {$ok} cen".($err ? ", błędy: {$err}" : '').'.');
    }
}
