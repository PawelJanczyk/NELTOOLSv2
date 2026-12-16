<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DropxlPriceRule extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['markup_percent' => 'float', 'fixed_price' => 'float'];
}
