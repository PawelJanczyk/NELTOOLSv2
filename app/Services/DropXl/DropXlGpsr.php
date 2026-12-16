<?php

namespace App\Services\DropXl;

use App\Models\DropxlProduct;
use App\Models\DropxlSetting;

/**
 * Wymagane prawem (rozporządzenie UE 2023/988, GPSR) informacje o bezpieczeństwie produktu:
 * dane producenta + karta bezpieczeństwa. Doklejane na samym dole opisu w Shopify,
 * małą szarą czcionką — poza tym miejscem nazwa hurtowni nie pojawia się nigdzie.
 */
class DropXlGpsr
{
    public function footerHtml(DropxlProduct $product, DropxlSetting $settings): string
    {
        $manufacturer = trim((string) $settings->gpsr_manufacturer);
        $url = (string) $product->gpsr_url;
        if ($manufacturer === '' && $url === '') {
            return '';
        }

        $parts = [];
        if ($manufacturer !== '') {
            $parts[] = 'Producent: '.nl2br(e($manufacturer), false).'.';
        }
        if ($url !== '') {
            $parts[] = '<a href="'.e($url).'" target="_blank" rel="noopener nofollow">Karta bezpieczeństwa produktu (PDF)</a>';
        }

        return '<p style="font-size:11px;color:#999;margin-top:28px;line-height:1.4">'
            .'Informacje o bezpieczeństwie produktu (GPSR). '.implode(' ', $parts).'</p>';
    }
}
