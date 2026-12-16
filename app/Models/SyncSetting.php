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
        'allow_active_publish' => 'boolean',
        'ai_titles_enabled' => 'boolean',
        'ai_descriptions_enabled' => 'boolean',
        'create_collections' => 'boolean',
        'auto_taxonomy' => 'boolean',
        'save_seo_meta' => 'boolean',
        'price_change_approval_threshold' => 'float',
        'promo_drop_threshold' => 'float',
        'price_report_threshold' => 'float',
        'set_stock_zero_for_missing' => 'boolean',
        'draft_missing_products' => 'boolean',
        'auto_activate_drafts' => 'boolean',
        'auto_activate_above' => 'integer',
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

    /**
     * Lista dostawców do pominięcia, znormalizowana (lowercase, bez spacji).
     * @return array<int, string>
     */
    public function excludedVendorsNormalized(): array
    {
        $raw = (string) ($this->excluded_vendors ?? '');
        $parts = preg_split('/[,;\n]+/', $raw) ?: [];

        return array_values(array_filter(array_map(
            static fn ($v) => strtolower(trim($v)),
            $parts
        )));
    }
}
