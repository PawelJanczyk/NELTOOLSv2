<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Do której kolekcji (ręcznej) i z jakimi tagami trafiają produkty danej kategorii DropXL.
        Schema::table('dropxl_categories', function (Blueprint $table): void {
            $table->string('collection_title')->nullable();
            $table->string('extra_tags', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dropxl_categories', function (Blueprint $table): void {
            $table->dropColumn(['collection_title', 'extra_tags']);
        });
    }
};
