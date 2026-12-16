<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Szkic Songmics, który znów ma towar (stan > próg), wraca automatycznie do sprzedaży
            // (ACTIVE + publikacja w kanałach sprzedaży). Ustalenie z 16.12.2026: stan > 3.
            $table->boolean('auto_activate_drafts')->default(true)->after('draft_missing_products');
            $table->unsignedInteger('auto_activate_above')->default(3)->after('auto_activate_drafts');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn(['auto_activate_drafts', 'auto_activate_above']);
        });
    }
};
