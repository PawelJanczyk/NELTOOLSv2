<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ustawienia agenta trendów (jeden wiersz, id = 1).
        Schema::create('trend_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->string('report_times', 64)->default('07:00,15:00'); // czas polski
            $table->string('email', 191)->nullable();
            $table->text('keywords')->nullable();                        // frazy do Google Trends, jedna na linię
            $table->boolean('google_trends_enabled')->default(true);
            $table->unsignedSmallInteger('trends_per_run')->default(40);
            $table->unsignedInteger('trends_offset')->default(0);        // rotacja fraz między raportami
            $table->timestamps();
        });

        // Ostatni znany wynik Google Trends dla każdej frazy.
        Schema::create('trend_keywords', function (Blueprint $table): void {
            $table->id();
            $table->string('keyword', 191)->unique();
            $table->decimal('growth_percent', 8, 1)->nullable();  // ostatnie 2 tyg. vs poprzednie ~10 tyg.
            $table->decimal('recent_avg', 6, 1)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('trend_reports', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 16)->default('queued'); // queued | running | completed | failed
            $table->string('trigger', 16)->default('schedule'); // schedule | manual
            $table->text('summary')->nullable();
            $table->json('sources')->nullable();               // stan każdego źródła
            $table->json('sales')->nullable();                 // najlepiej sprzedające się u nas
            $table->decimal('cost_pln', 8, 4)->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->text('email_error')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        Schema::create('trend_topics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trend_report_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('name');
            $table->string('direction', 16)->default('rosnie'); // rosnie | stabilny | sezonowy
            $table->string('basis', 16)->default('dane');       // dane | opinia_ai
            $table->text('why')->nullable();
            $table->json('search_terms')->nullable();
            $table->json('categories')->nullable();             // [{path, product_count, in_stock, selected}]
            $table->json('products')->nullable();               // migawka dopasowanych produktów DropXL
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trend_topics');
        Schema::dropIfExists('trend_reports');
        Schema::dropIfExists('trend_keywords');
        Schema::dropIfExists('trend_settings');
    }
};
