<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allegro_settings', function (Blueprint $table): void {
            $table->boolean('auto_enabled')->default(false); // dodane produkty wystawiaj samodzielnie
        });
        Schema::table('allegro_offers', function (Blueprint $table): void {
            // JSON: {product: {name, category, parameters} | {parameters}, offer: [parametry oferty], category: opis}
            $table->text('product_data')->nullable();
            // true = dane sprawdzone, automat może wystawić; false = produkt w katalogu Allegro się nie zgadza; null = nie sprawdzano
            $table->boolean('verified')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('allegro_settings', fn (Blueprint $table) => $table->dropColumn('auto_enabled'));
        Schema::table('allegro_offers', fn (Blueprint $table) => $table->dropColumn(['product_data', 'verified']));
    }
};
