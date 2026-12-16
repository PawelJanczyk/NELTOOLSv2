<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Jednorazowo: produkty już zaimportowane (albo trwale pominięte) znikają z „zaznaczonych do importu”. */
    public function up(): void
    {
        DB::table('dropxl_picks')
            ->whereIn('sku', DB::table('dropxl_imports')->whereIn('status', ['created', 'skipped'])->select('sku'))
            ->delete();
    }

    public function down(): void
    {
    }
};
