<?php

namespace App\Models;

use App\Models\SocialSetting;
use Illuminate\Database\Eloquent\Model;

class SocialPost extends Model
{
    protected $guarded = [];

    protected $casts = [
        'post_date' => 'date',
        'scheduled_for' => 'datetime',
        'approved_at' => 'datetime',
        'reminded_at' => 'datetime',
        'published_at' => 'datetime',
        'price' => 'float',
        'compare_at_price' => 'float',
        'markup_percent' => 'float',
        'score' => 'float',
        'cost_pln' => 'float',
    ];

    public const LABELS = [
        'pending' => 'Czeka na akceptację',
        'approved' => 'Zatwierdzony',
        'skipped' => 'Pominięty',
        'replaced' => 'Zamieniony',
        'expired' => 'Minęła godzina',
        'published' => 'Opublikowany',
        'failed' => 'Błąd',
    ];

    public function label(): string
    {
        return self::LABELS[$this->status] ?? $this->status;
    }

    public function imagePath(): ?string
    {
        return $this->image_token ? storage_path('app/social/'.$this->image_token.'.jpg') : null;
    }

    /** Publiczny adres grafiki — Facebook/Instagram pobierają obraz z tego adresu. */
    public function imageUrl(): ?string
    {
        if (! $this->image_token) {
            return null;
        }
        $base = (string) SocialSetting::current()->public_base_url;

        return $base !== ''
            ? rtrim($base, '/').'/social/obraz/'.$this->image_token.'.jpg'
            : route('social.image', ['token' => $this->image_token]);
    }

    /** Link do produktu w sklepie z oznaczeniem źródła (widać w statystykach, ile wejść dały posty). */
    public function productUrl(string $source = 'facebook', ?SocialSetting $s = null): string
    {
        $base = rtrim((string) ($s ?? SocialSetting::current())->store_url, '/');

        return $base.'/products/'.$this->handle.'?'.http_build_query([
            'utm_source' => $source, 'utm_medium' => 'social', 'utm_campaign' => 'agent-postow',
        ]);
    }

    /** Pełna treść posta na Facebooka (z linkiem). */
    public function facebookText(?SocialSetting $s = null): string
    {
        return trim($this->caption."\n\n👉 ".$this->productUrl('facebook', $s)."\n\n".$this->hashtags);
    }

    /** Pełna treść posta na Instagram (linki w opisie nie są klikalne — kierujemy do sklepu). */
    public function instagramText(?SocialSetting $s = null): string
    {
        $host = parse_url((string) ($s ?? SocialSetting::current())->store_url, PHP_URL_HOST) ?: 'nelhome.pl';

        return trim($this->caption."\n\n👉 Znajdziesz go na {$host} (link w bio)\n\n".$this->hashtags);
    }
}
