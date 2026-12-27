<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'enabled' => 'boolean',
        'notify_mail' => 'boolean',
        'daily_proposals' => 'integer',
        'repeat_days' => 'integer',
        'claude_key' => 'encrypted',
        'requested_at' => 'datetime',
        'last_audit_at' => 'datetime',
        'last_summary' => 'array',
    ];

    protected $hidden = ['claude_key'];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1])->refresh();
    }

    public function hasKey(): bool
    {
        return (string) $this->claude_key !== '';
    }
}
