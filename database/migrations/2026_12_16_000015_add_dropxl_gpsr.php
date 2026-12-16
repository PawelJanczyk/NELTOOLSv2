<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // GPSR: link do karty bezpieczeństwa produktu (wycięty z opisu) + dane producenta wpisane w panelu.
        Schema::table('dropxl_products', function (Blueprint $table): void {
            $table->string('gpsr_url', 500)->nullable();
        });
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->text('gpsr_manufacturer')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_products', function (Blueprint $table): void {
            $table->dropColumn('gpsr_url');
        });
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->dropColumn('gpsr_manufacturer');
        });
    }
};
