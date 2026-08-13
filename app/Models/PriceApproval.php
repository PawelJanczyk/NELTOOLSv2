<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceApproval extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'old_price' => 'float',
        'new_price' => 'float',
        'change_percent' => 'float',
    ];
}
