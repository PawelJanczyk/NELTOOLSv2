<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DropxlSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'vat_percent' => 'float',
        'markup_percent' => 'float',
        'webshop_correction_percent' => 'float',
        'min_profit_pln' => 'float',
        'min_stock' => 'integer',
        'exclude_pallet' => 'boolean',
        'max_packages' => 'integer',
        'min_price' => 'float',
        'max_price' => 'float',
        'max_per_category' => 'integer',
    ];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1])->refresh();
    }
}
