<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Wysyłka e-maili ustawiana w panelu (Ustawienia → Poczta). Hasło zaszyfrowane kluczem aplikacji.
        Schema::create('mail_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('host')->nullable();
            $table->unsignedInteger('port')->default(465);
            $table->string('security', 10)->default('ssl'); // ssl (465) | tls (587)
            $table->string('username')->nullable();
            $table->text('password')->nullable();
            $table->string('from_address')->nullable();
            $table->string('from_name')->default('NELHOME panel');
            $table->string('notify_email')->default('sklep@nelhome.pl');
            $table->boolean('dropxl_import_mail')->default(true);
            $table->timestamp('last_test_at')->nullable();
            $table->text('last_test_error')->nullable();
            $table->timestamps();
        });

        // Dotąd serwer nie miał prawdziwej wysyłki (maile szły tylko do logu), a raporty trendów
        // pokazywały „wysłany e-mailem ✓”. Kasujemy ten fałszywy znacznik.
        if (Schema::hasTable('trend_reports') && in_array((string) config('mail.default'), ['log', 'array', ''], true)) {
            \Illuminate\Support\Facades\DB::table('trend_reports')->update(['emailed_at' => null]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_settings');
    }
};
