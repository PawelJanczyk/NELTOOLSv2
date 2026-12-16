<?php

namespace App\Services\DropXl;

/**
 * Usuwa z danych DropXL wszystkie ślady marki hurtowni („vidaXL”), zanim cokolwiek trafi do bazy.
 * Klient sklepu nie może nigdzie zobaczyć nazwy hurtowni: ani w tytule, ani w opisie, parametrach czy marce.
 *
 * Co robimy:
 *  - tytuł: wycinamy „vidaXL” (także sklejone, np. „vidaXL10-cz.”), numer SKU na początku i zbędne spacje,
 *  - opis i parametry: wycinamy linki do serwerów hurtowni (vdxl.im, vidaxl…, np. „GPSR”) razem z ich tekstem,
 *    potem samo słowo „vidaXL”,
 *  - marka „vidaXL” → brak marki (w sklepie i tak widnieje NELHOME.pl).
 */
class DropXlBrandScrubber
{
    /** Słowo marki w dowolnej pisowni: vidaXL, VidaXl, vida XL, vida-xl. */
    private const BRAND = '/vida[\s\-]*xl/iu';

    /** Hosty hurtowni, do których nie może prowadzić żaden link w opisie. */
    private const HOST = '(?:[a-z0-9.\-]*vidaxl[a-z0-9.\-]*|vdxl\.im)';

    public function containsBrand(?string $text): bool
    {
        return $text !== null && (preg_match(self::BRAND, $text) === 1 || preg_match('#'.self::HOST.'#i', $text) === 1);
    }

    public function title(string $title, ?string $sku = null): string
    {
        $t = preg_replace(self::BRAND, ' ', $title) ?? $title;
        if ($sku !== null && $sku !== '') {
            $t = preg_replace('/^\s*'.preg_quote($sku, '/').'\b/u', ' ', $t) ?? $t;
        }
        $t = $this->tidy($t);
        $t = ltrim($t, " ,;:-–—|/");

        return $t === '' ? $t : mb_strtoupper(mb_substr($t, 0, 1)).mb_substr($t, 1);
    }

    public function html(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }
        // 1. Linki do serwerów hurtowni — cały <a>…</a> razem z tekstem (np. „GPSR”).
        $h = preg_replace('#<a\b[^>]*\b(?:href|title)\s*=\s*["\']?https?://'.self::HOST.'[^>]*>.*?</a>#isu', '', $html) ?? $html;
        // 2. Gołe adresy URL hurtowni w tekście.
        $h = preg_replace('#https?://'.self::HOST.'\S*#iu', '', $h) ?? $h;
        // 3. Samo słowo marki.
        $h = preg_replace(self::BRAND, '', $h) ?? $h;
        // 4. Porządki: podwójne spacje, puste akapity/punkty po wycięciu.
        $h = preg_replace('/[ \t]{2,}/u', ' ', $h) ?? $h;
        $h = preg_replace('#[ \t]+(</(?:p|li|ul|ol|td|th)>)#iu', '$1', $h) ?? $h;
        $h = preg_replace('#<(p|li)>\s*(?:&nbsp;|\x{00A0})?\s*</\1>#iu', '', $h) ?? $h;
        $h = preg_replace('/\s+([,.;:!?])/u', '$1', $h) ?? $h;

        return trim($h);
    }

    /**
     * Link do karty bezpieczeństwa GPSR z oryginalnego opisu (przed czyszczeniem).
     * Zachowujemy go osobno — trafi do małej sekcji GPSR na dole strony produktu.
     */
    public function gpsrUrl(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return null;
        }
        if (preg_match_all('#<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>#isu', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $href, $text]) {
                if (preg_match('/gpsr/i', $text.' '.$href) && preg_match('#^https://#i', $href)) {
                    return mb_substr(html_entity_decode($href), 0, 500);
                }
            }
        }

        return null;
    }

    /** Krótkie pola tekstowe (kolor, rozmiar, marka). */
    public function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = $this->tidy(preg_replace(self::BRAND, ' ', $value) ?? $value);

        return $v === '' ? null : $v;
    }

    private function tidy(string $s): string
    {
        $s = preg_replace('/\s{2,}/u', ' ', $s) ?? $s;
        $s = preg_replace('/\s+([,.;:!?])/u', '$1', $s) ?? $s;

        return trim($s);
    }
}
