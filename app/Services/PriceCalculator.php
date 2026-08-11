<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Kalkulator cen sklepu:
 *
 *   cena_zakupu = Price × (1 − rabat/100)
 *   cena_sklepu = cena_zakupu × (1 + marża/100)  → zaokrąglenie wg trybu
 *
 * Tryby zaokrąglania:
 *   none       – bez zaokrąglenia (2 miejsca po przecinku)
 *   ending_099 – w górę do najbliższej końcówki x.99      (np. 114.80 → 114.99)
 *   ending_499 – w górę do najbliższej końcówki 4.99/9.99  (np. 112.30 → 114.99)
 *   ending_999 – w górę do najbliższej końcówki 9.99       (np. 112.30 → 119.99)
 *   full_pln   – w górę do pełnych złotych                 (np. 114.80 → 115.00)
 */
class PriceCalculator
{
    public const ROUNDING_MODES = ['none', 'ending_099', 'ending_499', 'ending_999', 'full_pln'];

    public function purchasePrice(float $csvPrice, float $discountPercent): float
    {
        $this->assertPercent($discountPercent, 'rabat');

        return round($csvPrice * (1 - $discountPercent / 100), 2);
    }

    public function shopPrice(
        float $csvPrice,
        float $discountPercent,
        float $marginPercent,
        string $roundingMode = 'none',
    ): float {
        $this->assertPercent($marginPercent, 'marża', allowAbove100: true);

        $purchase = $this->purchasePrice($csvPrice, $discountPercent);
        $raw = $purchase * (1 + $marginPercent / 100);

        return $this->applyRounding($raw, $roundingMode);
    }

    public function applyRounding(float $price, string $mode): float
    {
        return match ($mode) {
            'none' => round($price, 2),
            'full_pln' => ceil(round($price, 2)),
            'ending_099' => $this->roundUpToEnding($price, [0.99]),
            'ending_499' => $this->roundUpToEnding($price, [4.99, 9.99]),
            'ending_999' => $this->roundUpToEnding($price, [9.99]),
            default => throw new InvalidArgumentException("Nieznany tryb zaokrąglania: {$mode}"),
        };
    }

    /**
     * Zaokrągla w górę do najbliższej ceny o podanej końcówce.
     * Dla ending_099: końcówka .99 w obrębie każdej złotówki.
     * Dla ending_499/999: końcówki liczone w obrębie dziesiątek.
     */
    private function roundUpToEnding(float $price, array $endings): float
    {
        $price = round($price, 2);

        if (count($endings) === 1 && $endings[0] === 0.99) {
            // najbliższe x.99 >= price
            $candidate = floor($price) + 0.99;
            if ($candidate + 1e-9 < $price) {
                $candidate += 1.0;
            }

            return round($candidate, 2);
        }

        // Końcówki w obrębie dziesiątek: base = pełne dziesiątki w dół
        $base = floor($price / 10) * 10;
        $best = null;
        for ($i = 0; $i < 3; $i++) { // sprawdzamy bieżącą i kolejne dziesiątki
            foreach ($endings as $ending) {
                $candidate = $base + $i * 10 + $ending;
                if ($candidate + 1e-9 >= $price && ($best === null || $candidate < $best)) {
                    $best = $candidate;
                }
            }
            if ($best !== null) {
                break;
            }
        }

        return round($best, 2);
    }

    private function assertPercent(float $value, string $label, bool $allowAbove100 = false): void
    {
        if ($value < 0 || (! $allowAbove100 && $value > 100)) {
            throw new InvalidArgumentException("Nieprawidłowa wartość ({$label}): {$value}");
        }
    }
}
