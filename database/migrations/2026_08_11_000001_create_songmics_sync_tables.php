<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ustawienia synchronizacji (jeden wiersz, klucz-wartość byłoby przerostem — trzymamy kolumnowo)
        Schema::create('sync_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('csv_url')->nullable();
            $table->decimal('supplier_discount_percent', 5, 2)->default(18.00);
            $table->decimal('margin_percent', 5, 2)->default(30.00);
            // none | ending_099 | ending_499 | ending_999 | full_pln
            $table->string('rounding_mode', 20)->default('none');
            $table->boolean('update_stock_existing')->default(true);
            // report_only | update
            $table->string('price_mode_existing', 20)->default('report_only');
            $table->boolean('add_new_products')->default(true);
            // draft | active_if_stock
            $table->string('new_product_status', 20)->default('draft');
            $table->boolean('set_stock_zero_for_missing')->default(true);
            $table->unsignedInteger('archive_missing_after_days')->default(7);
            $table->boolean('archive_missing_auto')->default(false);
            $table->boolean('schedule_enabled')->default(false);
            $table->string('schedule_time_1', 5)->default('06:00');
            $table->string('schedule_time_2', 5)->nullable();
            $table->timestamps();
        });

        // Historia uruchomień synchronizacji
        Schema::create('sync_runs', function (Blueprint $table): void {
            $table->id();
            // url | upload
            $table->string('source_type', 10);
            $table->string('source_reference')->nullable(); // URL albo nazwa pliku
            // running | completed | failed
            $table->string('status', 20)->default('running');
            $table->boolean('dry_run')->default(true);
            $table->unsignedInteger('csv_total')->default(0);
            $table->unsignedInteger('count_new')->default(0);
            $table->unsignedInteger('count_existing')->default(0);
            $table->unsignedInteger('count_possible_match')->default(0);
            $table->unsignedInteger('count_missing_from_csv')->default(0);
            $table->unsignedInteger('count_no_stock')->default(0);
            $table->unsignedInteger('count_invalid')->default(0);
            $table->unsignedInteger('count_stock_updated')->default(0);
            $table->unsignedInteger('count_price_changed')->default(0);
            $table->unsignedInteger('count_created')->default(0);
            $table->unsignedInteger('count_set_stock_zero')->default(0);
            $table->unsignedInteger('count_errors')->default(0);
            $table->json('settings_snapshot')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        // Produkty z danego przebiegu — pełny raport różnic
        Schema::create('sync_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sync_run_id')->constrained('sync_runs')->cascadeOnDelete();
            $table->string('sku')->index();
            $table->string('origin_sku')->nullable()->index();
            $table->string('ean', 32)->nullable()->index();
            $table->string('brand', 64)->nullable();
            $table->string('category')->nullable();
            $table->string('title')->nullable();
            $table->decimal('csv_price', 10, 2)->nullable();
            $table->decimal('purchase_price', 10, 2)->nullable(); // po rabacie
            $table->decimal('shop_price', 10, 2)->nullable();     // po marży i zaokrągleniu
            $table->integer('csv_stock')->nullable();
            $table->integer('shopify_stock_before')->nullable();
            $table->integer('shopify_stock_after')->nullable();
            $table->decimal('shopify_price_before', 10, 2)->nullable();
            $table->decimal('shopify_price_after', 10, 2)->nullable();
            // new | existing | possible_match | missing_from_csv | no_stock | invalid
            $table->string('comparison_status', 30)->index();
            $table->string('match_method', 30)->nullable(); // sku | origin_sku | ean | null
            $table->string('shopify_product_id')->nullable();
            $table->string('shopify_variant_id')->nullable();
            $table->string('shopify_inventory_item_id')->nullable();
            // none | update_stock | update_price | create_draft | create_active | set_stock_zero | skipped | needs_decision
            $table->string('action', 30)->default('none');
            $table->boolean('executed')->default(false);
            $table->text('error_message')->nullable();
            $table->json('image_urls')->nullable();
            $table->json('raw_data')->nullable();
            $table->timestamps();
        });

        // Śledzenie produktów znikniętych z feedu (logika dni 1..7 → archiwizacja)
        Schema::create('missing_products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->string('shopify_product_id')->nullable();
            $table->date('first_missing_date');
            $table->date('last_missing_date');
            $table->boolean('stock_zeroed')->default(false);
            $table->boolean('archived')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('missing_products');
        Schema::dropIfExists('sync_products');
        Schema::dropIfExists('sync_runs');
        Schema::dropIfExists('sync_settings');
    }
};
