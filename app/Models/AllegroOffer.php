<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllegroOffer extends Model
{
    protected $guarded = ['id'];

    /** Zagraniczne serwisy Allegro: nazwa kraju i waluta ceny. */
    public const MARKETS = [
        'allegro-cz' => ['Czechy', 'CZK'],
        'allegro-sk' => ['Słowacja', 'EUR'],
        'allegro-hu' => ['Węgry', 'HUF'],
    ];

    private const REFUSALS = [
        'VQR001' => 'brak ceny w walucie kraju',
        'VQR002' => 'brak tłumaczenia',
        'VQR003' => 'cennik dostawy nie ma metody do tego kraju',
        'VQR006' => 'Allegro jeszcze tłumaczy ofertę',
        'VQR007' => 'ta kategoria nie jest dostępna w tym kraju',
        'VQR008' => 'oferta nie jest połączona z katalogiem Allegro',
        'VQR009' => 'cena za bardzo różni się od polskiej',
    ];

    protected $casts = [
        'market_prices' => 'array',
        'sent_market_prices' => 'array',
        'markets' => 'array',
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

    /** Stan w zagranicznym serwisie do pokazania w panelu: [klasa, opis]. */
    public function marketState(string $market): array
    {
        $m = $this->markets[$market] ?? [];

        return match ($m['state'] ?? null) {
            'APPROVED' => ['existing', 'Widoczna'],
            'REFUSED' => ['invalid', 'Odrzucona: '.(implode(', ', array_map(
                fn ($r) => self::REFUSALS[substr((string) ($r['code'] ?? ''), 0, 6)] ?? $r['userMessage'] ?? $r['code'] ?? '?', $m['reasons'] ?? [])) ?: 'bez podanego powodu')],
            'IN_PROGRESS', 'PENDING' => ['possible_match', 'Allegro sprawdza'],
            default => ['no_stock', 'Nie'],
        };
    }

    /** Sprzęt elektryczny wymaga za granicą osobnej rejestracji (WEEE). */
    public function looksElectric(): bool
    {
        return (bool) preg_match('/\bled\b|elektr|podświetl|lamp|akumulator|bateri|silnik|usb/iu', (string) $this->title);
    }

    public function offerUrl(): ?string
    {
        return $this->allegro_offer_id ? 'https://allegro.pl/oferta/'.$this->allegro_offer_id : null;
    }
}
