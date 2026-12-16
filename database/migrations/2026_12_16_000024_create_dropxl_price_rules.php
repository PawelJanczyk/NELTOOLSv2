<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cena dla pojedynczego produktu: własny narzut od ceny zakupu albo stała cena brutto. Wygrywa z kategorią i ustawieniem ogólnym.
        Schema::create('dropxl_price_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->decimal('markup_percent', 6, 2)->nullable();
            $table->decimal('fixed_price', 10, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropxl_price_rules');
    }
};
