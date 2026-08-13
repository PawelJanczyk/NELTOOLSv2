<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Twardy bezpiecznik: dopóki false, ŻADEN nowy produkt nie może być active.
            // Chroni przed przypadkową publikacją niedopracowanych produktów.
            $table->boolean('allow_active_publish')->default(false)->after('new_product_status');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn('allow_active_publish');
        });
    }
};
