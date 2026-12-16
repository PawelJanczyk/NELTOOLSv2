<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrendTopic extends Model
{
    protected $guarded = [];

    protected $casts = ['search_terms' => 'array', 'categories' => 'array', 'products' => 'array'];
}
