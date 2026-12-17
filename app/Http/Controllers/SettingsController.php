<?php

namespace App\Http\Controllers;

use App\Services\PriceCalculator;
use App\Models\SyncSetting;
use App\Services\ShopifyClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(ShopifyClient $shopify): View
    {
        $settings = SyncSetting::current();

        return view('settings.edit', [
            'settings' => $settings,
            'shopifyConfigured' => $shopify->isConfigured(),
            'writesEnabled' => $shopify->writesEnabled(),
            'roundingModes' => PriceCalculator::ROUNDING_MODES,
        ]);
    }

    /** Ustawienia wspólne dla wszystkich dostawców (Songmics, DropXL): kanały sprzedaży, stan połączenia ze Shopify, AI. */
    public function general(ShopifyClient $shopify): View
    {
        return view('settings.general', [
            'settings' => SyncSetting::current(),
            'shopifyConfigured' => $shopify->isConfigured(),
            'writesEnabled' => $shopify->writesEnabled(),
        ]);
    }

    public function saveChannels(Request $request): RedirectResponse
    {
        $data = $request->validate(['sales_channels' => ['nullable', 'string', 'max:500']]);
        SyncSetting::current()->update(['sales_channels' => trim((string) ($data['sales_channels'] ?? ''))]);

        return redirect()->route('settings.general')->with('status', 'Zapisano kanały sprzedaży.');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'csv_url' => ['required', 'url'],
            'excluded_vendors' => ['nullable', 'string', 'max:500'],
            'supplier_discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'margin_percent' => ['required', 'numeric', 'min:0', 'max:1000'],
            'rounding_mode' => ['required', 'in:'.implode(',', PriceCalculator::ROUNDING_MODES)],
            'update_stock_existing' => ['nullable', 'boolean'],
            'price_mode_existing' => ['required', 'in:report_only,update'],
            'promo_drop_threshold' => ['required', 'numeric', 'min:0', 'max:100'],
            'price_report_threshold' => ['required', 'numeric', 'min:0', 'max:100'],
            'create_collections' => ['nullable', 'boolean'],
            'auto_taxonomy' => ['nullable', 'boolean'],
            'save_seo_meta' => ['nullable', 'boolean'],
            'auto_activate_drafts' => ['nullable', 'boolean'],
            'auto_activate_above' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'delivery_note' => ['nullable', 'string', 'max:200'],
            'add_new_products' => ['nullable', 'boolean'],
            'new_product_status' => ['required', 'in:draft,active_if_stock'],
            'allow_active_publish' => ['nullable', 'boolean'],
            'ai_titles_enabled' => ['nullable', 'boolean'],
            'ai_descriptions_enabled' => ['nullable', 'boolean'],
            'max_new_products_per_run' => ['required', 'integer', 'min:0', 'max:100000'],
            'set_stock_zero_for_missing' => ['nullable', 'boolean'],
            'archive_missing_after_days' => ['required', 'integer', 'min:1', 'max:365'],
            'archive_missing_auto' => ['nullable', 'boolean'],
            'schedule_enabled' => ['nullable', 'boolean'],
            'schedule_time_1' => ['required', 'date_format:H:i'],
            'schedule_time_2' => ['nullable', 'date_format:H:i'],
        ]);

        $settings = SyncSetting::current();
        $settings->update([
            'csv_url' => $data['csv_url'],
            'excluded_vendors' => $data['excluded_vendors'] ?? '',
            'supplier_discount_percent' => $data['supplier_discount_percent'],
            'margin_percent' => $data['margin_percent'],
            'rounding_mode' => $data['rounding_mode'],
            'update_stock_existing' => $request->boolean('update_stock_existing'),
            'price_mode_existing' => $data['price_mode_existing'],
            'promo_drop_threshold' => $data['promo_drop_threshold'],
            'price_report_threshold' => $data['price_report_threshold'],
            'create_collections' => $request->boolean('create_collections'),
            'auto_taxonomy' => $request->boolean('auto_taxonomy'),
            'save_seo_meta' => $request->boolean('save_seo_meta'),
            'draft_missing_products' => $request->boolean('draft_missing_products'),
            'auto_activate_drafts' => $request->boolean('auto_activate_drafts'),
            'auto_activate_above' => (int) ($data['auto_activate_above'] ?? 3),
            'delivery_note' => $data['delivery_note'] ?? '',
            'add_new_products' => $request->boolean('add_new_products'),
            'new_product_status' => $data['new_product_status'],
            'allow_active_publish' => $request->boolean('allow_active_publish'),
            'ai_titles_enabled' => $request->boolean('ai_titles_enabled'),
            'ai_descriptions_enabled' => $request->boolean('ai_descriptions_enabled'),
            'max_new_products_per_run' => $data['max_new_products_per_run'],
            'set_stock_zero_for_missing' => $request->boolean('set_stock_zero_for_missing'),
            'archive_missing_after_days' => $data['archive_missing_after_days'],
            'archive_missing_auto' => $request->boolean('archive_missing_auto'),
            'schedule_enabled' => $request->boolean('schedule_enabled'),
            'schedule_time_1' => $data['schedule_time_1'],
            'schedule_time_2' => ($data['schedule_time_2'] ?? null) ?: null,
        ]);

        return back()->with('status', 'Ustawienia zapisane.');
    }

    /** Podgląd wyliczenia ceny na żywo (AJAX). */
    public function previewPrice(Request $request, PriceCalculator $calc): array
    {
        $data = $request->validate([
            'price' => ['required', 'numeric', 'min:0'],
            'discount' => ['required', 'numeric', 'min:0', 'max:100'],
            'margin' => ['required', 'numeric', 'min:0', 'max:1000'],
            'rounding' => ['required', 'in:'.implode(',', PriceCalculator::ROUNDING_MODES)],
        ]);

        return [
            'purchase' => $calc->purchasePrice((float) $data['price'], (float) $data['discount']),
            'shop' => $calc->shopPrice((float) $data['price'], (float) $data['discount'], (float) $data['margin'], $data['rounding']),
        ];
    }
}
