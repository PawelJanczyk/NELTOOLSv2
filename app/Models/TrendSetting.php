<?php

namespace App\Models;

use App\Services\Trends\TrendKeywords;
use Illuminate\Database\Eloquent\Model;

class TrendSetting extends Model
{
    protected $guarded = [];

    protected $casts = [
        'enabled' => 'boolean',
        'google_trends_enabled' => 'boolean',
    ];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1], [
            'email' => 'sklep@nelhome.pl',
            'keywords' => implode("\n", TrendKeywords::DEFAULT),
        ])->refresh();
    }

    /** @return array<int, string> godziny "HH:MM" (czas polski) */
    public function times(): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) $this->report_times) ?: [] as $t) {
            if (preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
                $out[] = sprintf('%02d:%02d', $m[1], $m[2]);
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<int, string> */
    public function keywordList(): array
    {
        $list = array_map(fn ($k) => mb_strtolower(trim($k)), preg_split('/\R/', (string) $this->keywords) ?: []);

        return array_values(array_unique(array_filter($list, fn ($k) => $k !== '' && mb_strlen($k) <= 100)));
    }
}
