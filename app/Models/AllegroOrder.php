<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllegroOrder extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'total' => 'float',
        'items' => 'array',
        'bought_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function adminUrl(): ?string
    {
        if (! $this->shopify_order_id || ! preg_match('#/(\d+)$#', $this->shopify_order_id, $m)) {
            return null;
        }
        $store = preg_replace('/\.myshopify\.com$/', '', (string) config('neltools.shopify.shop_domain'));

        return "https://admin.shopify.com/store/{$store}/orders/{$m[1]}";
    }
}
