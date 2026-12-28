<?php

namespace App\Services\Allegro;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Średnie kursy NBP, do przeliczenia zamówień z zagranicznych serwisów Allegro na złote. */
class NbpRates
{
    public function rate(string $currency): float
    {
        if ($currency === 'PLN') {
            return 1.0;
        }

        return Cache::remember('neltools:nbp:'.$currency, 6 * 3600, function () use ($currency) {
            $rate = (float) Http::timeout(20)->acceptJson()->get('https://api.nbp.pl/api/exchangerates/rates/a/'.strtolower($currency).'/')->json('rates.0.mid');

            return $rate > 0 ? $rate : throw new RuntimeException("NBP nie podał kursu {$currency}. Panel spróbuje ponownie.");
        });
    }
}
