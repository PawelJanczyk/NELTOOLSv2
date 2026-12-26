<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllegroOffer extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'shop_price' => 'float',
        'shop_stock' => 'integer',
        'price_percent' => 'float',
        'fixed_price' => 'float',
        'candidates' => 'array',
        'sent_price' => 'float',
        'sent_stock' => 'integer',
        'checked_at' => 'datetime',
    ];

    /** Wystawiona i widoczna dla kupujących (albo właśnie się aktywuje). */
    public function isLive(): bool
    {
        return in_array($this->allegro_status, ['ACTIVE', 'ACTIVATING'], true);
    }

    public function offerUrl(): ?string
    {
        return $this->allegro_offer_id ? 'https://allegro.pl/oferta/'.$this->allegro_offer_id : null;
    }
}
