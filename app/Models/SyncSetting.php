<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'supplier_discount_percent' => 'float',
        'margin_percent' => 'float',
        'update_stock_existing' => 'boolean',
        'add_new_products' => 'boolean',
        'set_stock_zero_for_missing' => 'boolean',
        'archive_missing_auto' => 'boolean',
        'schedule_enabled' => 'boolean',
    ];

    public static function current(): self
    {
        // refresh() jest konieczny: po utworzeniu wiersza model w pamięci nie zna
        // wartości domyślnych z bazy (rabat 18%, marża 30% itd.)
        return static::firstOrCreate(
            ['id' => 1],
            ['csv_url' => config('neltools.songmics.default_csv_url')]
        )->refresh();
    }
}
