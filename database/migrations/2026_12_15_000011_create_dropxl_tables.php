<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Drzewo kategorii DropXL (poziomy 1–3) z licznikami z ostatniego pobrania katalogu.
        Schema::create('dropxl_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('path', 500)->unique();      // np. "Meble > Stoły > Stoliki"
            $table->string('parent_path', 500)->nullable()->index();
            $table->string('name');
            $table->unsignedTinyInteger('level');
            $table->unsignedInteger('product_count')->default(0);
            $table->unsignedInteger('in_stock_count')->default(0);
            $table->decimal('min_b2b_price', 10, 2)->nullable();
            $table->decimal('max_b2b_price', 10, 2)->nullable();
            $table->boolean('selected')->default(false)->index();
            $table->timestamps();
        });

        // Produkty z WYBRANYCH kategorii (cały katalog ma ~430 tys. pozycji — nie trzymamy go w bazie).
        Schema::create('dropxl_products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('ean', 32)->nullable()->index();
            $table->string('title', 500);
            $table->string('category_path', 500)->index();
            $table->string('google_category_id', 16)->nullable();
            $table->string('brand', 100)->nullable();
            $table->integer('stock')->default(0);
            $table->decimal('b2b_price', 10, 2)->nullable();
            $table->decimal('webshop_price', 10, 2)->nullable();
            $table->string('parcel_or_pallet', 16)->nullable();
            $table->unsignedSmallInteger('packages')->nullable();
            $table->decimal('weight', 10, 2)->nullable();
            $table->string('color', 100)->nullable();
            $table->string('size', 191)->nullable();
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->json('images');
            $table->mediumText('description_html')->nullable();
            $table->mediumText('properties_html')->nullable();
            $table->string('link', 500)->nullable();
            $table->unsignedBigInteger('catalog_run_id')->nullable()->index();
            $table->timestamps();
        });

        // Historia pobrań katalogu.
        Schema::create('dropxl_catalog_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 16)->default('running'); // running | completed | failed
            $table->string('source', 500)->nullable();
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_skipped')->default(0);
            $table->unsignedInteger('categories_total')->default(0);
            $table->unsignedInteger('products_stored')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropxl_catalog_runs');
        Schema::dropIfExists('dropxl_products');
        Schema::dropIfExists('dropxl_categories');
    }
};
