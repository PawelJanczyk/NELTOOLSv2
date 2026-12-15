<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Kanały sprzedaży, na których publikowane są nowe produkty (nazwy po przecinku).
            // Pusty = wszystkie dostępne. Domyślnie 4 główne kanały.
            $table->string('sales_channels', 500)
                ->default('Sklep online,Shop,Google & YouTube,Facebook & Instagram')
                ->after('save_seo_meta');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn('sales_channels');
        });
    }
};
