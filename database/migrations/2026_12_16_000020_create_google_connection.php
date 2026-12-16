<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Połączenie z Google (Merchant Center + Search Console) — jeden wiersz, id = 1.
        // Sekrety szyfrowane kluczem aplikacji (APP_KEY).
        Schema::create('google_connections', function (Blueprint $table): void {
            $table->id();
            $table->text('client_id')->nullable();
            $table->text('client_secret')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->string('scopes', 500)->nullable();
            $table->string('merchant_account_id', 32)->nullable();
            $table->string('search_console_site', 191)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_connections');
    }
};
