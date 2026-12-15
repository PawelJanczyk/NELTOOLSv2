<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Czy produkty znikłe z pliku (sieroty) mają być ustawiane jako wersja robocza (draft).
            // Domyślnie true — zgodnie z ustaleniem "stan 0 + draft".
            $table->boolean('draft_missing_products')->default(true)->after('set_stock_zero_for_missing');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn('draft_missing_products');
        });
    }
};
