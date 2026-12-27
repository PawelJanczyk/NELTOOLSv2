<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllegroSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'client_secret' => 'encrypted',
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'access_expires_at' => 'datetime',
        'connected_at' => 'datetime',
        'price_percent' => 'float',
        'vat_percent' => 'float',
        'stock_reserve' => 'integer',
        'gpsr' => 'array',
        'sync_enabled' => 'boolean',
        'auto_enabled' => 'boolean',
        'orders_enabled' => 'boolean',
        'orders_since' => 'datetime',
        'orders_checked_at' => 'datetime',
        'requested_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    protected $hidden = ['client_secret', 'access_token', 'refresh_token'];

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

    /** @return array{producer: ?string, person: ?string, safety: ?string} */
    public function gpsrFor(?string $supplier): array
    {
        return ($this->gpsr[$supplier ?? ''] ?? []) + ['producer' => null, 'person' => null, 'safety' => null];
    }
}
