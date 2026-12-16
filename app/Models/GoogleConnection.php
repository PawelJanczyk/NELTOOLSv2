<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleConnection extends Model
{
    protected $guarded = [];

    protected $casts = [
        'client_secret' => 'encrypted',
        'refresh_token' => 'encrypted',
        'access_token' => 'encrypted',
        'access_expires_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    protected $hidden = ['client_secret', 'refresh_token', 'access_token'];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1])->refresh();
    }

    public function hasClient(): bool
    {
        return (string) $this->client_id !== '' && (string) $this->client_secret !== '';
    }

    public function isConnected(): bool
    {
        return $this->hasClient() && (string) $this->refresh_token !== '';
    }
}
