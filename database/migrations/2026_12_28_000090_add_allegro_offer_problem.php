<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allegro_offers', function (Blueprint $table): void {
            $table->string('problem', 10)->nullable(); // co zatrzymało produkt: catalog | photos | data; null = nic albo inny błąd
        });
        // zatrzymane produkty przechodzą sprawdzenie od nowa, już według łagodniejszych zasad
        DB::table('allegro_offers')->whereNull('allegro_offer_id')
            ->where(fn ($q) => $q->whereIn('status', ['error', 'no_match'])->orWhere(fn ($q) => $q->where('status', 'ready')->where('verified', false)))
            ->update(['status' => 'matching', 'message' => null]);
    }

    public function down(): void
    {
        Schema::table('allegro_offers', fn (Blueprint $table) => $table->dropColumn('problem'));
    }
};
