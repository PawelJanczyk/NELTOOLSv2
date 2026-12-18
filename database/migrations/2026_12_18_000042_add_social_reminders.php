<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_settings', function (Blueprint $table) {
            $table->boolean('reminder_mail')->default(true)->after('require_approval');
            $table->unsignedSmallInteger('reminder_minutes')->default(60)->after('reminder_mail');
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable()->after('approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('social_settings', function (Blueprint $table) {
            $table->dropColumn(['reminder_mail', 'reminder_minutes']);
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropColumn('reminded_at');
        });
    }
};
