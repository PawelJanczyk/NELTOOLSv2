<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DropxlReport extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'summary' => 'array',
        'items' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public const KEEP = 200;

    public const KINDS = ['import' => 'Import produktów', 'activate' => 'Aktywacja szkiców', 'offer' => 'Aktualizacja stanów i cen'];

    public const RESULTS = [
        'created' => '✓ dodany', 'warn' => '⚠ dodany z uwagą', 'skipped' => 'pominięty', 'failed' => '✗ błąd',
        'activated' => '✓ aktywowany', 'to_draft' => 'do szkicu', 'back' => 'wrócił do oferty', 'price' => 'nowa cena',
    ];

    /** Zapisuje raport i sprząta najstarsze (zostawia ostatnie KEEP). */
    public static function record(string $kind, string $state, ?int $startedTs, array $summary, array $items): self
    {
        $r = static::create([
            'kind' => $kind, 'state' => $state,
            'started_at' => $startedTs ? \Illuminate\Support\Carbon::createFromTimestamp($startedTs) : now(),
            'finished_at' => now(), 'summary' => $summary, 'items' => $items,
        ]);
        $cut = static::orderByDesc('id')->skip(self::KEEP)->value('id');
        if ($cut) {
            static::where('id', '<=', $cut)->delete();
        }

        return $r;
    }

    public static function adminUrl(?string $productGid): ?string
    {
        if (! $productGid || ! preg_match('#/(\d+)$#', $productGid, $m)) {
            return null;
        }
        $store = preg_replace('/\.myshopify\.com$/', '', (string) config('neltools.shopify.shop_domain'));

        return "https://admin.shopify.com/store/{$store}/products/{$m[1]}";
    }
}
