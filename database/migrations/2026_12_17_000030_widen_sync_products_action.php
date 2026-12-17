<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Akcje złożone (np. "update_stock_and_price+activate") nie mieściły się w 30 znakach
        // i przerywały synchronizację na MySQL (17.12.2026).
        Schema::table('sync_products', function (Blueprint $table): void {
            $table->string('action', 80)->default('none')->change();
        });
    }

    public function down(): void
    {
        Schema::table('sync_products', function (Blueprint $table): void {
            $table->string('action', 30)->default('none')->change();
        });
    }
};
