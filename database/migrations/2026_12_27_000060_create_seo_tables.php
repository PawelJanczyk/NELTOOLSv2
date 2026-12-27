<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ustawienia agenta SEO (jeden wiersz, id = 1).
        Schema::create('seo_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(true);              // codzienny przegląd sklepu
            $table->string('run_time', 5)->default('07:15');        // czas polski
            $table->unsignedTinyInteger('daily_proposals')->default(4);
            $table->unsignedSmallInteger('repeat_days')->default(90); // ten sam produkt nie wcześniej niż po N dniach
            $table->boolean('notify_mail')->default(true);
            $table->text('claude_key')->nullable();                 // szyfrowany
            $table->string('model', 64)->default('claude-opus-5-6');
            $table->string('last_auto_date', 10)->nullable();       // dzień (czas polski) ostatniego automatu
            $table->timestamp('requested_at')->nullable();          // przycisk „Sprawdź sklep teraz”
            $table->timestamp('last_audit_at')->nullable();
            $table->json('last_summary')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        // Wynik ostatniego audytu: tylko pozycje, w których coś znaleziono.
        Schema::create('seo_items', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);                             // product | collection | page | article
            $table->string('shopify_id', 64)->index();
            $table->string('handle', 255);
            $table->string('title', 500);
            $table->string('product_type', 255)->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->integer('stock')->nullable();
            $table->decimal('profit', 10, 2)->nullable();           // szacowany zysk na sztuce
            $table->json('issues');                                 // kod => szczegół
            $table->decimal('score', 12, 2)->default(0)->index();   // kolejność dla redaktora
        });

        Schema::create('seo_proposals', function (Blueprint $table): void {
            $table->id();
            // pending | applying | applied | rejected | reverted
            $table->string('status', 16)->default('pending')->index();
            $table->string('shopify_product_id', 64)->index();
            $table->string('handle', 255);
            $table->string('product_title', 500);
            $table->decimal('price', 10, 2)->nullable();
            $table->decimal('profit', 10, 2)->nullable();
            $table->json('issues');
            $table->json('before');
            $table->json('after');
            $table->json('applied')->nullable();                    // to, co naprawdę zapisano w sklepie
            $table->string('model', 64)->nullable();
            $table->decimal('cost_pln', 8, 4)->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_proposals');
        Schema::dropIfExists('seo_items');
        Schema::dropIfExists('seo_settings');
    }
};
