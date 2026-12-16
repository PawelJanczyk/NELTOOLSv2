<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            // active = od razu aktywne i opublikowane w kanałach jak Songmics | draft = szkic bez kanałów
            $table->string('new_status', 16)->default('active');
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_settings', function (Blueprint $table): void {
            $table->dropColumn('new_status');
        });
    }
};
