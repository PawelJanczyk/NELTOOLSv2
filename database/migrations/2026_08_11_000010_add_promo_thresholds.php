<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Spadek ceny większy niż ten % → produkt trafia na promocję (compare_at + tag).
            $table->decimal('promo_drop_threshold', 5, 2)->default(20.00)->after('price_change_approval_threshold');
            // Zmiana ceny większa niż ten % (góra/dół) → tylko raport, bez blokady.
            $table->decimal('price_report_threshold', 5, 2)->default(25.00)->after('promo_drop_threshold');
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn(['promo_drop_threshold', 'price_report_threshold']);
        });
    }
};
