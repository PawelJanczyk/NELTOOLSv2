<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SocialSetting extends Model
{
    protected $guarded = [];

    protected $casts = [
        'enabled' => 'boolean',
        'require_approval' => 'boolean',
        'reminder_mail' => 'boolean',
        'reminder_minutes' => 'integer',
        'prepare_requested_at' => 'datetime',
        'last_prepared_at' => 'datetime',
        'meta_token' => 'encrypted',
        'meta_page_token' => 'encrypted',
        'meta_connected_at' => 'datetime',
        'publish_enabled' => 'boolean',
        'publish_facebook' => 'boolean',
        'publish_instagram' => 'boolean',
    ];

    protected $hidden = ['meta_token', 'meta_page_token'];

    public function metaConnected(): bool
    {
        return (string) $this->meta_page_id !== '' && (string) $this->meta_page_token !== '';
    }

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1])->refresh();
    }

    /** @return array<int, string> godziny "HH:MM" (czas polski), rosnąco */
    public function times(): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) $this->post_times) ?: [] as $t) {
            if (preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
                $out[] = sprintf('%02d:%02d', $m[1], $m[2]);
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }
}
