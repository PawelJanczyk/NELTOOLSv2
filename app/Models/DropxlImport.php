<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DropxlImport extends Model
{
    protected $guarded = [];

    protected $casts = ['price' => 'float', 'b2b_price' => 'float', 'batch' => 'integer'];

    /** Link do produktu w panelu Shopify. */
    public function adminUrl(): ?string
    {
        if (! $this->shopify_product_id || ! preg_match('#/(\d+)$#', $this->shopify_product_id, $m)) {
            return null;
        }
        $domain = (string) config('neltools.shopify.shop_domain');
        $store = preg_replace('/\.myshopify\.com$/', '', $domain);

        return "https://admin.shopify.com/store/{$store}/products/{$m[1]}";
    }
}
