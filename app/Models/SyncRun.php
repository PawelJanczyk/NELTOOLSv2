<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncRun extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'dry_run' => 'boolean',
        'settings_snapshot' => 'array',
        'ai_cost_pln' => 'float',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(SyncProduct::class);
    }

    public function refreshCounters(): void
    {
        $byStatus = $this->products()
            ->selectRaw('comparison_status, COUNT(*) as total')
            ->groupBy('comparison_status')
            ->pluck('total', 'comparison_status');

        $this->forceFill([
            'count_new' => (int) ($byStatus['new'] ?? 0),
            'count_existing' => (int) ($byStatus['existing'] ?? 0),
            'count_possible_match' => (int) ($byStatus['possible_match'] ?? 0),
            'count_missing_from_csv' => (int) ($byStatus['missing_from_csv'] ?? 0),
            'count_no_stock' => (int) ($byStatus['no_stock'] ?? 0),
            'count_invalid' => (int) ($byStatus['invalid'] ?? 0),
            'count_errors' => (int) $this->products()->whereNotNull('error_message')->count(),
        ])->save();
    }
}
