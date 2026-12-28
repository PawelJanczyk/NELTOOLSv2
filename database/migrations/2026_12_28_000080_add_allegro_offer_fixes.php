<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Decyzje człowieka ze strony „Napraw”, których automat ma się trzymać. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allegro_offers', function (Blueprint $table): void {
            $table->text('notes')->nullable();                  // dopisane dane, np. „wysokość siedziska 45 cm”
            $table->text('images')->nullable();                 // JSON: zdjęcia wybrane ręcznie (bez oceny AI)
            $table->string('confirmed_product_id', 64)->nullable(); // „to ten sam produkt” mimo zastrzeżeń AI
            $table->unsignedInteger('stock_reserve')->nullable();   // własny zapas bezpieczeństwa
        });
    }

    public function down(): void
    {
        Schema::table('allegro_offers', fn (Blueprint $table) => $table->dropColumn(['notes', 'images', 'confirmed_product_id', 'stock_reserve']));
    }
};
