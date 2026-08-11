<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Limit tworzonych produktów na jeden przebieg (0 = bez limitu).
            // Pozwala bezpiecznie przetestować pierwszą partię (np. 5 sztuk).
            $table->unsignedInteger('max_new_products_per_run')->default(0)->after('new_product_status');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn('max_new_products_per_run');
        });
    }
};
