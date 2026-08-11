<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncProduct extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'csv_price' => 'float',
        'purchase_price' => 'float',
        'shop_price' => 'float',
        'shopify_price_before' => 'float',
        'shopify_price_after' => 'float',
        'executed' => 'boolean',
        'image_urls' => 'array',
        'raw_data' => 'array',
    ];

    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }
}
