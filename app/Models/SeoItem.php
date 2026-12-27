<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pozycja sklepu, w której audytor SEO znalazł coś do poprawy. */
class SeoItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['issues' => 'array', 'price' => 'float', 'profit' => 'float', 'score' => 'float'];

    public function url(): string
    {
        return 'https://nelhome.pl/'.match ($this->kind) {
            'collection' => 'collections/',
            'page' => 'pages/',
            'article' => 'blogs/', // handle zawiera już nazwę bloga
            default => 'products/',
        }.$this->handle;
    }
}
