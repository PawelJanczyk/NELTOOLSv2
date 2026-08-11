<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MissingProduct extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'first_missing_date' => 'date',
        'last_missing_date' => 'date',
        'stock_zeroed' => 'boolean',
        'archived' => 'boolean',
    ];
}
