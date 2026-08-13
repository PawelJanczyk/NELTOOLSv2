<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->boolean('ai_titles_enabled')->default(false)->after('allow_active_publish');
            $table->boolean('ai_descriptions_enabled')->default(false)->after('ai_titles_enabled');
        });

        Schema::table('sync_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('ai_input_tokens')->default(0);
            $table->unsignedBigInteger('ai_output_tokens')->default(0);
            $table->decimal('ai_cost_pln', 10, 4)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn(['ai_titles_enabled', 'ai_descriptions_enabled']);
        });
        Schema::table('sync_runs', function (Blueprint $table): void {
            $table->dropColumn(['ai_input_tokens', 'ai_output_tokens', 'ai_cost_pln']);
        });
    }
};
