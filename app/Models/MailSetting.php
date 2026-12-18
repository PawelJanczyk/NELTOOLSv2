<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'port' => 'integer',
        'password' => 'encrypted',
        'dropxl_import_mail' => 'boolean',
        'last_test_at' => 'datetime',
    ];

    protected $hidden = ['password'];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1])->refresh();
    }

    /** Czy wpisano komplet danych do wysyłki. */
    public function isComplete(): bool
    {
        return $this->host && $this->username && $this->password;
    }

    public function fromAddress(): string
    {
        return (string) ($this->from_address ?: $this->username);
    }
}
