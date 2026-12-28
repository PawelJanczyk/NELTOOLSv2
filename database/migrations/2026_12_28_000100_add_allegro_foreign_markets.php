<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allegro_offers', function (Blueprint $table): void {
            $table->string('shipping_rates_id', 64)->nullable();      // własny cennik dostawy, np. z dostawą do Czech; null = z ustawień
            $table->string('sent_shipping_rates_id', 64)->nullable(); // własny cennik ustawiony już na Allegro
            $table->text('market_prices')->nullable();                // serwis => cena w jego walucie; bez wpisu przelicza Allegro
            $table->text('sent_market_prices')->nullable();
            $table->text('markets')->nullable();                      // serwis => stan widoczności, cena i powód odmowy z Allegro
        });
    }

    public function down(): void
    {
        Schema::table('allegro_offers', fn (Blueprint $table) => $table->dropColumn(['shipping_rates_id', 'sent_shipping_rates_id', 'market_prices', 'sent_market_prices', 'markets']));
    }
};
