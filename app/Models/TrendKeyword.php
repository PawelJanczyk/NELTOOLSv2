<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrendKeyword extends Model
{
    protected $guarded = [];

    protected $casts = ['checked_at' => 'datetime', 'growth_percent' => 'float', 'recent_avg' => 'float'];
}
