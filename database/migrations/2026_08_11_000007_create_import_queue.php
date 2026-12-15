<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kolejka masowego importu — jeden wiersz na produkt do utworzenia.
        // Pozwala wznowić import po przerwaniu (status per produkt).
        Schema::create('import_queue', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->json('product_data'); // pełne dane produktu z parsera
            // pending | processing | done | failed | skipped
            $table->string('status', 12)->default('pending')->index();
            $table->string('shopify_product_id')->nullable();
            $table->string('created_status')->nullable(); // ACTIVE / DRAFT
            $table->text('error_message')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_queue');
    }
};
