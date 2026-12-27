<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Propozycja redaktora SEO. Do sklepu trafia dopiero po zatwierdzeniu w panelu. */
class SeoProposal extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'issues' => 'array', 'before' => 'array', 'after' => 'array', 'applied' => 'array',
        'price' => 'float', 'profit' => 'float', 'cost_pln' => 'float', 'decided_at' => 'datetime',
    ];

    public function url(): string
    {
        return 'https://nelhome.pl/products/'.$this->handle;
    }

    public function label(): string
    {
        return ['pending' => 'czeka na decyzję', 'applying' => 'zapisywanie', 'applied' => 'zapisane w sklepie',
            'rejected' => 'odrzucone', 'reverted' => 'cofnięte'][$this->status] ?? $this->status;
    }
}
