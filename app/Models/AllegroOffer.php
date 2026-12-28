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
        'product_data' => 'array',
        'verified' => 'boolean',
        'images' => 'array',
        'stock_reserve' => 'integer',
        'sent_price' => 'float',
        'sent_stock' => 'integer',
        'checked_at' => 'datetime',
    ];

    /** Wystawiona i widoczna dla kupujących (albo właśnie się aktywuje). */
    public function isLive(): bool
    {
        return in_array($this->allegro_status, ['ACTIVE', 'ACTIVATING'], true);
    }

    /** Jest produkt z katalogu albo komplet danych do założenia nowego. */
    public function canBeListed(): bool
    {
        return $this->product_id !== null || isset($this->product_data['product']['name']);
    }

    /** Do czego należy na liście w panelu: live | wait | fix | busy. */
    public function group(int $stock): string
    {
        return match (true) {
            $this->isLive() => 'live',
            $this->allegro_status === 'ENDED' && $this->ended_by === 'EMPTY_STOCK' => 'wait',
            in_array($this->status, ['no_match', 'error'], true), $this->status === 'ready' && $this->verified === false => 'fix',
            $this->status === 'listed' && $this->message !== null => 'fix',
            $this->status === 'ready' && $stock < 1 => 'wait',
            default => 'busy',
        };
    }

    /** Oferty innych sprzedawców na Allegro; ich cen API nie udostępnia, więc panel daje tylko odnośnik. */
    public static function marketUrl(string $phrase, bool $highest = false): string
    {
        return 'https://allegro.pl/listing?'.http_build_query(['string' => $phrase, 'order' => $highest ? 'pd' : 'p']);
    }

    public function offerUrl(): ?string
    {
        return $this->allegro_offer_id ? 'https://allegro.pl/oferta/'.$this->allegro_offer_id : null;
    }
}
