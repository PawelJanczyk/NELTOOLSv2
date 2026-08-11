<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Lista dostawców (Vendor w Shopify) całkowicie pomijanych przez
            // synchronizację. Domyślnie vidaXL — ma osobną automatyzację.
            $table->string('excluded_vendors')->default('vidaXL')->after('csv_url');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn('excluded_vendors');
        });
    }
};
