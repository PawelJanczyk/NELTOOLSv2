<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Raport po każdym imporcie / aktywacji / aktualizacji stanów: co się stało z każdym produktem.
        Schema::create('dropxl_reports', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);            // import | activate | offer
            $table->string('state', 16);           // completed | cancelled | failed
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('summary')->nullable();
            $table->longText('items')->nullable(); // JSON: [{sku,title,result,message,product_id}]
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropxl_reports');
    }
};
