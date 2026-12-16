<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrendReport extends Model
{
    protected $guarded = [];

    protected $casts = [
        'sources' => 'array',
        'sales' => 'array',
        'cost_pln' => 'float',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'emailed_at' => 'datetime',
    ];

    public function topics(): HasMany
    {
        return $this->hasMany(TrendTopic::class)->orderBy('position');
    }
}
