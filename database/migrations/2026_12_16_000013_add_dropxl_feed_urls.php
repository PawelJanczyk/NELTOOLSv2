<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Linki do plików DropXL wpisywane w panelu (szyfrowane w bazie — zawierają prywatny klucz).
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->text('feed_url')->nullable();
            $table->text('offer_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->dropColumn(['feed_url', 'offer_url']);
        });
    }
};
