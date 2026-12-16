<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropxl_imports', function (Blueprint $table): void {
            // ostatni status ustawiony przez nas w Shopify: active | draft (null = nieznany, np. stare szkice)
            $table->string('shopify_status', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_imports', function (Blueprint $table): void {
            $table->dropColumn('shopify_status');
        });
    }
};
