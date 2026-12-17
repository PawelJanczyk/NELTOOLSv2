<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_settings', function (Blueprint $table): void {
            // Połączenie z Meta (Facebook + Instagram). Tokeny szyfrowane kluczem aplikacji.
            $table->text('meta_token')->nullable();            // token użytkownika systemowego
            $table->string('meta_page_id', 64)->nullable();
            $table->string('meta_page_name', 255)->nullable();
            $table->text('meta_page_token')->nullable();       // token strony (z /me/accounts)
            $table->string('ig_user_id', 64)->nullable();
            $table->string('ig_username', 255)->nullable();
            $table->string('public_base_url', 191)->nullable(); // adres panelu widoczny z internetu (do grafik)
            $table->timestamp('meta_connected_at')->nullable();
            $table->boolean('publish_enabled')->default(false); // automatyczna publikacja o godzinach
            $table->boolean('publish_facebook')->default(true);
            $table->boolean('publish_instagram')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('social_settings', function (Blueprint $table): void {
            $table->dropColumn(['meta_token', 'meta_page_id', 'meta_page_name', 'meta_page_token', 'ig_user_id', 'ig_username',
                'public_base_url', 'meta_connected_at', 'publish_enabled', 'publish_facebook', 'publish_instagram']);
        });
    }
};
