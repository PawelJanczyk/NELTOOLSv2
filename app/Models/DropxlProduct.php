<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DropxlProduct extends Model
{
    protected $guarded = [];

    protected $casts = [
        'images' => 'array',
        'stock' => 'integer',
        'b2b_price' => 'float',
        'webshop_price' => 'float',
        'weight' => 'float',
        'packages' => 'integer',
        'delivery_days' => 'integer',
    ];
}
