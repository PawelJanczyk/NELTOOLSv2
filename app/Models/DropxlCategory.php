<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DropxlCategory extends Model
{
    protected $guarded = [];

    protected $casts = [
        'selected' => 'boolean',
        'level' => 'integer',
        'product_count' => 'integer',
        'in_stock_count' => 'integer',
        'min_b2b_price' => 'float',
        'max_b2b_price' => 'float',
        'markup_percent' => 'float',
    ];
}
