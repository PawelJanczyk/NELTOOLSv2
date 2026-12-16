<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pojedyncze produkty zaznaczone do importu (osobno — przeżywa odświeżenie katalogu).
        Schema::create('dropxl_picks', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->timestamps();
        });

        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->string('import_mode', 16)->default('picked'); // picked = tylko zaznaczone | all = całe kategorie
            $table->unsignedTinyInteger('offer_every_hours')->default(3); // aktualizacja stanów i cen co N godzin
        });

        // Dane do cogodzinnej aktualizacji stanów i cen.
        Schema::table('dropxl_imports', function (Blueprint $table): void {
            $table->string('category_path', 500)->nullable();
            $table->string('inventory_item_id', 64)->nullable();
            $table->integer('last_stock')->nullable();
            $table->timestamp('missing_since')->nullable();
            $table->timestamp('synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropxl_picks');
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->dropColumn(['import_mode', 'offer_every_hours']);
        });
        Schema::table('dropxl_imports', function (Blueprint $table): void {
            $table->dropColumn(['category_path', 'inventory_item_id', 'last_stock', 'missing_since', 'synced_at']);
        });
    }
};
