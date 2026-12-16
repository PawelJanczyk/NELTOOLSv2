<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Produkty DropXL wysłane do Shopify. Osobna tabela — przeżywa odświeżenie katalogu
        // (dropxl_products jest czyszczona z pozycji, których nie ma już w pliku).
        Schema::create('dropxl_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('ean', 32)->nullable()->index();
            $table->string('title', 500);
            $table->string('status', 16);                 // created | skipped | failed
            $table->string('shopify_product_id', 64)->nullable();
            $table->string('shopify_variant_id', 64)->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->decimal('b2b_price', 10, 2)->nullable();
            $table->text('message')->nullable();          // powód pominięcia / błąd
            $table->unsignedInteger('batch')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropxl_imports');
    }
};
