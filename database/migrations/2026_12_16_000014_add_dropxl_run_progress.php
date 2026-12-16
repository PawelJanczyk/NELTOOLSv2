<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Postęp synchronizacji DropXL widoczny na żywo w panelu.
        Schema::table('dropxl_catalog_runs', function (Blueprint $table): void {
            $table->string('stage', 32)->nullable()->after('status');          // pobieranie | czytanie | kategorie
            $table->unsignedBigInteger('bytes_done')->default(0)->after('stage');
            $table->unsignedBigInteger('bytes_total')->default(0)->after('bytes_done');
            $table->unsignedInteger('rows_expected')->default(0)->after('rows_total');
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_catalog_runs', function (Blueprint $table): void {
            $table->dropColumn(['stage', 'bytes_done', 'bytes_total', 'rows_expected']);
        });
    }
};
