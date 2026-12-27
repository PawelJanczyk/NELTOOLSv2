<?php

namespace App\Services\Seo;

use App\Models\SeoProposal;
use RuntimeException;
use Throwable;

/** Zapisuje zatwierdzoną propozycję w Shopify i potrafi ją cofnąć. */
class SeoPublisher
{
    public const NAMES = ['title' => 'tytuł', 'intro' => 'wstęp opisu', 'seo_title' => 'tytuł w Google',
        'seo_description' => 'opis w Google', 'alts' => 'opisy zdjęć'];

    public function __construct(private readonly SeoProduct $products) {}

    /** @param array<int, string> $fields pola zaznaczone przez Pawła */
    public function apply(SeoProposal $proposal, array $fields): void
    {
        $values = array_intersect_key($proposal->after, array_flip($fields));
        if ($values === []) {
            throw new RuntimeException('Zaznacz przynajmniej jedno pole do zapisania.');
        }
        $this->lock($proposal, 'pending');
        $done = [];
        try {
            $now = $this->products->read($proposal->shopify_product_id);
            // Ktoś mógł w międzyczasie zmienić produkt w Shopify. Nie nadpisujemy cudzej pracy.
            foreach ($values as $field => $value) {
                foreach (self::pairs($field, $proposal->before[$field] ?? '', $value, $now) as [$before, $after, $current]) {
                    if ($current !== $before && $current !== $after) {
                        throw new RuntimeException('Pole „'.self::NAMES[$field].'” zmieniło się w sklepie od czasu przygotowania propozycji. Odznacz je albo odrzuć propozycję.');
                    }
                }
            }
            $this->write($now, $values, $done);
            $proposal->update(['status' => 'applied', 'applied' => $done, 'error_message' => null, 'decided_at' => now()]);
        } catch (Throwable $e) {
            // Część pól mogła już wejść: wtedy propozycja jest „zapisana” z uwagą i można ją cofnąć.
            $proposal->update($done === []
                ? ['status' => 'pending', 'error_message' => $e->getMessage()]
                : ['status' => 'applied', 'applied' => $done, 'decided_at' => now(), 'error_message' => 'Nie wszystko zapisano: '.$e->getMessage()]);
            throw $e;
        }
    }

    /** @return array<int, string> nazwy pól, których nie cofnięto, bo zmieniono je później w sklepie */
    public function revert(SeoProposal $proposal): array
    {
        $this->lock($proposal, 'applied');
        $done = $restore = $skipped = [];
        try {
            $now = $this->products->read($proposal->shopify_product_id);
            foreach ($proposal->applied as $field => $value) {
                $before = $proposal->before[$field] ?? '';
                foreach (self::pairs($field, $before, $value, $now) as [$old, $ours, $current]) {
                    if ($current !== $ours && $current !== $old) {
                        $skipped[] = self::NAMES[$field];

                        continue 2;
                    }
                }
                $restore[$field] = $before;
            }
            if ($restore === []) {
                throw new RuntimeException('Nic nie cofnięto: te pola zmieniono później w sklepie.');
            }
            $this->write($now, $restore, $done);
            $proposal->update(['status' => 'reverted', 'decided_at' => now(), 'error_message' => $skipped === [] ? null
                : 'Nie cofnięto, bo zmieniono później w sklepie: '.implode(', ', $skipped).'.']);
        } catch (Throwable $e) {
            $proposal->update(['status' => 'applied', 'error_message' => $e->getMessage()]);
            throw $e;
        }

        return $skipped;
    }

    /** Dwa kliknięcia naraz nie zapiszą tego samego dwa razy. */
    private function lock(SeoProposal $proposal, string $from): void
    {
        if (SeoProposal::whereKey($proposal->id)->where('status', $from)->update(['status' => 'applying']) !== 1) {
            throw new RuntimeException('Ta propozycja ma już inny status. Odśwież stronę.');
        }
        $proposal->refresh();
    }

    /**
     * @param array<string, mixed> $now    produkt z SeoProduct::read()
     * @param array<string, mixed> $values
     * @param array<string, mixed> $done   uzupełniane po każdym udanym zapisie
     */
    private function write(array $now, array $values, array &$done): void
    {
        $input = [];
        if (isset($values['title'])) {
            $input['title'] = $values['title'];
        }
        if (isset($values['intro'])) {
            $input['descriptionHtml'] = SeoText::withIntro($now['html'], $values['intro']);
        }
        if (isset($values['seo_title']) || isset($values['seo_description'])) {
            $input['seo'] = ['title' => $values['seo_title'] ?? $now['seo_title'], 'description' => $values['seo_description'] ?? $now['seo_description']];
        }
        if ($input !== []) {
            $this->products->update($now['id'], $input);
            $done = array_diff_key($values, ['alts' => 1]);
        }
        if (isset($values['alts'])) {
            $alts = array_intersect_key($values['alts'], $now['images']); // zdjęcie mogło zostać usunięte
            if ($alts !== []) {
                $this->products->updateAlts($now['id'], $alts);
            }
            $done['alts'] = $alts;
        }
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> [było, propozycja, jest teraz] */
    private static function pairs(string $field, mixed $before, mixed $after, array $now): array
    {
        if ($field !== 'alts') {
            $current = $field === 'intro' ? SeoText::intro($now['html']) : $now[$field];

            return [[self::flat($before), self::flat($after), self::flat($current)]];
        }
        $out = [];
        foreach ($after as $id => $alt) {
            if (isset($now['images'][$id])) {
                $out[] = [self::flat($before[$id] ?? ''), self::flat($alt), self::flat($now['images'][$id]['alt'])];
            }
        }

        return $out;
    }

    private static function flat(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
