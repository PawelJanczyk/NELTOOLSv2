<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Zasady cen i filtry DropXL (jeden wiersz).
        Schema::create('dropxl_settings', function (Blueprint $table): void {
            $table->id();
            $table->decimal('vat_percent', 5, 2)->default(23);
            // markup_b2b: cena = B2B netto × (1 + VAT) × (1 + narzut)
            // vs_webshop: cena = cena sklepowa DropXL × (1 + korekta)
            $table->string('price_mode', 16)->default('markup_b2b');
            $table->decimal('markup_percent', 6, 2)->default(40);
            $table->decimal('webshop_correction_percent', 6, 2)->default(0);
            $table->string('rounding_mode', 16)->default('ending_099');
            $table->decimal('min_profit_pln', 10, 2)->default(0);   // minimalny zarobek netto na sztuce
            $table->unsignedInteger('min_stock')->default(3);
            $table->boolean('exclude_pallet')->default(true);
            $table->unsignedSmallInteger('max_packages')->nullable();
            $table->decimal('min_price', 10, 2)->nullable();          // cena sprzedaży brutto od
            $table->decimal('max_price', 10, 2)->nullable();          // cena sprzedaży brutto do
            $table->unsignedInteger('max_per_category')->nullable(); // limit produktów na kategorię
            $table->timestamps();
        });

        Schema::table('dropxl_categories', function (Blueprint $table): void {
            $table->decimal('markup_percent', 6, 2)->nullable()->after('selected'); // nadpisuje narzut globalny
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_categories', function (Blueprint $table): void {
            $table->dropColumn('markup_percent');
        });
        Schema::dropIfExists('dropxl_settings');
    }
};
