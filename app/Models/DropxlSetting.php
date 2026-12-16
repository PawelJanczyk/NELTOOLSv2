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
        'offer_every_hours' => 'integer',
        'feed_url' => 'encrypted',
        'offer_url' => 'encrypted',
    ];

    protected $hidden = ['feed_url', 'offer_url'];

    /** Link do głównego pliku: z panelu, a jeśli pusty — z .env. */
    public function feedUrl(): ?string
    {
        return $this->feed_url ?: (config('neltools.dropxl.feed_url') ?: null);
    }

    public function offerUrl(): ?string
    {
        return $this->offer_url ?: (config('neltools.dropxl.offer_url') ?: null);
    }

    /** Link do wyświetlenia w panelu bez prywatnego klucza. */
    public static function mask(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        return preg_replace('#/download/[^/]+/#', '/download/••••••/', $url);
    }

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1])->refresh();
    }
}
