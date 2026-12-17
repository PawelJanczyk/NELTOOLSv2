<?php

namespace App\Services\Mail;

use App\Models\MailSetting;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Wysyłka poczty z danych wpisanych w panelu (Ustawienia → Poczta).
 * Jeśli w panelu nic nie ma, zostaje to, co jest w .env (MAIL_*).
 */
class PanelMailer
{
    public static function apply(): bool
    {
        try {
            if (! Schema::hasTable('mail_settings')) {
                return false;
            }
            $s = MailSetting::find(1);
            if (! $s || ! $s->isComplete()) {
                return false;
            }
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp' => array_merge((array) config('mail.mailers.smtp'), [
                    'transport' => 'smtp',
                    'scheme' => $s->security === 'ssl' ? 'smtps' : 'smtp',
                    'url' => null,
                    'host' => $s->host,
                    'port' => $s->port ?: ($s->security === 'ssl' ? 465 : 587),
                    'username' => $s->username,
                    'password' => $s->password,
                    'timeout' => 20,
                ]),
                'mail.from' => ['address' => $s->fromAddress(), 'name' => $s->from_name ?: 'NELHOME panel'],
            ]);
            Mail::purge('smtp');

            return true;
        } catch (Throwable) {
            return false; // brak bazy / zły klucz — panel ma działać dalej
        }
    }

    /** Czy serwer naprawdę wysyła maile (a nie tylko zapisuje je do logu). */
    public static function configured(): bool
    {
        return ! in_array((string) config('mail.default'), ['log', 'array', ''], true);
    }
}
