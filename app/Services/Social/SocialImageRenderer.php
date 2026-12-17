<?php

namespace App\Services\Social;

use App\Services\DropXl\DropXlBrandScrubber;
use GdImage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Grafika posta 1080×1350 (format 4:5 — najlepiej widoczny na Instagramie i Facebooku).
 * Prawdziwe zdjęcie produktu w ramce NELHOME: nazwa, cena (i stara cena przy promocji), zachęta.
 * Bez generowania obrazów przez AI — produkt na grafice wygląda dokładnie tak, jak klient go dostanie.
 */
class SocialImageRenderer
{
    public const W = 1080;

    public const H = 1350;

    private const BG = [245, 241, 234];      // ciepła biel

    private const DARK = [30, 42, 47];       // grafit

    private const GOLD = [217, 178, 111];    // akcent

    private const RED = [200, 55, 55];

    public function __construct(private readonly DropXlBrandScrubber $scrubber) {}

    public static function available(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagettftext') && function_exists('imagejpeg');
    }

    /** @param array<string, mixed> $p produkt z SocialProductPicker */
    public function render(array $p, string $targetPath, int $freeShippingFrom = 0): void
    {
        if (! self::available()) {
            throw new RuntimeException('Serwer nie ma biblioteki GD z obsługą czcionek — nie mogę zrobić grafiki.');
        }
        $photo = $this->download((string) $p['image']);

        $im = imagecreatetruecolor(self::W, self::H);
        imagealphablending($im, true);
        $bg = $this->color($im, self::BG);
        $dark = $this->color($im, self::DARK);
        $gold = $this->color($im, self::GOLD);
        $white = $this->color($im, [255, 255, 255]);
        $grey = $this->color($im, [150, 158, 162]);
        imagefilledrectangle($im, 0, 0, self::W, self::H, $bg);

        // Pasek z marką
        $this->text($im, 'NELHOME', 60, 82, 34, $dark, 'Bold', 0.18);
        $this->textRight($im, 'nelhome.pl', self::W - 60, 80, 24, $grey, 'SemiBold');

        // Karta ze zdjęciem
        $cx = 60;
        $cy = 120;
        $cw = self::W - 120;
        $ch = 860;
        imagefilledrectangle($im, $cx, $cy, $cx + $cw, $cy + $ch, $white);
        $pw = imagesx($photo);
        $ph = imagesy($photo);
        $scale = min(($cw - 60) / $pw, ($ch - 60) / $ph);
        $dw = (int) round($pw * $scale);
        $dh = (int) round($ph * $scale);
        imagecopyresampled($im, $photo, $cx + (int) (($cw - $dw) / 2), $cy + (int) (($ch - $dh) / 2), 0, 0, $dw, $dh, $pw, $ph);
        imagedestroy($photo);

        // Plakietka promocji
        $price = (float) $p['price'];
        $compare = $p['compare_at'] ?? null;
        if ($compare !== null && $compare > $price) {
            $pct = (int) round((1 - $price / $compare) * 100);
            if ($pct >= 5) {
                $red = $this->color($im, self::RED);
                imagefilledrectangle($im, $cx + 24, $cy + 24, $cx + 214, $cy + 100, $red);
                $this->textCenter($im, "-{$pct}%", $cx + 119, $cy + 80, 40, $white, 'Bold');
            }
        }

        // Dolny pas: nazwa, cena, zachęta
        $by = 1010;
        imagefilledrectangle($im, 0, $by, self::W, self::H, $dark);
        $title = $this->scrubber->title((string) $p['title']);
        $lines = $this->wrap($title, 36, 'SemiBold', self::W - 120, 2);
        $y = $by + 70;
        foreach ($lines as $line) {
            $this->text($im, $line, 60, $y, 36, $white, 'SemiBold');
            $y += 52;
        }

        $priceText = SocialCaptionWriter::money($price).' zł';
        $py = self::H - 60;
        $this->text($im, $priceText, 60, $py, 70, $gold, 'Bold');
        $x = 60 + $this->width($priceText, 70, 'Bold') + 28;
        if ($compare !== null && $compare > $price) {
            $old = SocialCaptionWriter::money((float) $compare).' zł';
            $this->text($im, $old, $x, $py - 8, 34, $grey, 'SemiBold');
            $ow = $this->width($old, 34, 'SemiBold');
            imagesetthickness($im, 3);
            imageline($im, $x - 2, $py - 20, $x + $ow + 2, $py - 20, $grey);
            imagesetthickness($im, 1);
        }

        // Przycisk „Sprawdź” po prawej
        $cta = 'Sprawdź w sklepie';
        $tw = $this->width($cta, 28, 'Bold');
        $bx2 = self::W - 60;
        $bx1 = $bx2 - $tw - 56;
        imagefilledrectangle($im, $bx1, $py - 62, $bx2, $py + 14, $gold);
        $this->text($im, $cta, $bx1 + 28, $py - 10, 28, $dark, 'Bold');
        if ($freeShippingFrom > 0 && $price >= $freeShippingFrom) {
            $this->textRight($im, 'Darmowa dostawa', $bx2, $py - 86, 24, $gold, 'SemiBold');
        }

        $dir = dirname($targetPath);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Nie mogę utworzyć katalogu {$dir}.");
        }
        imageinterlace($im, true);
        if (! imagejpeg($im, $targetPath, 88)) {
            throw new RuntimeException('Nie udało się zapisać grafiki.');
        }
        imagedestroy($im);
    }

    private function download(string $url): GdImage
    {
        if ($url === '') {
            throw new RuntimeException('Produkt nie ma zdjęcia.');
        }
        // CDN Shopify: poproś o rozsądny rozmiar
        if (str_contains($url, 'cdn.shopify.com') && ! str_contains($url, 'width=')) {
            $url .= (str_contains($url, '?') ? '&' : '?').'width=1400';
        }
        $res = Http::timeout(40)->get($url);
        if ($res->failed() || $res->body() === '') {
            throw new RuntimeException('Nie udało się pobrać zdjęcia produktu (HTTP '.$res->status().').');
        }
        $src = @imagecreatefromstring($res->body());
        if (! $src instanceof GdImage) {
            throw new RuntimeException('Nieobsługiwany format zdjęcia produktu.');
        }
        // przezroczyste PNG/WebP → na białe tło
        $w = imagesx($src);
        $h = imagesy($src);
        $flat = imagecreatetruecolor($w, $h);
        imagefilledrectangle($flat, 0, 0, $w, $h, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $src, 0, 0, 0, 0, $w, $h);
        imagedestroy($src);

        return $flat;
    }

    /** @return array<int, string> */
    public function wrap(string $text, int $size, string $weight, int $maxWidth, int $maxLines): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $cur = '';
        foreach ($words as $i => $w) {
            $try = $cur === '' ? $w : $cur.' '.$w;
            if ($this->width($try, $size, $weight) <= $maxWidth) {
                $cur = $try;

                continue;
            }
            if ($cur !== '') {
                $lines[] = $cur;
            }
            $cur = $w;
            if (count($lines) === $maxLines) {
                break;
            }
        }
        if ($cur !== '' && count($lines) < $maxLines) {
            $lines[] = $cur;
        }
        $used = implode(' ', $lines);
        if (mb_strlen($used) < mb_strlen(trim($text)) && $lines !== []) {
            $last = array_pop($lines);
            while ($last !== '' && $this->width($last.'…', $size, $weight) > $maxWidth) {
                $last = rtrim(mb_substr($last, 0, mb_strrpos($last, ' ') ?: mb_strlen($last) - 1), ' ,;-–');
            }
            $lines[] = rtrim($last, ' ,;-–').'…';
        }

        return $lines;
    }

    private function font(string $weight): string
    {
        return resource_path("fonts/Montserrat-{$weight}.ttf");
    }

    private function width(string $text, int $size, string $weight): int
    {
        $b = imagettfbbox($size, 0, $this->font($weight), $text);

        return $b === false ? 0 : (int) abs($b[2] - $b[0]);
    }

    private function text(GdImage $im, string $text, int $x, int $y, int $size, int $color, string $weight, float $spacing = 0.0): void
    {
        if ($spacing <= 0) {
            imagettftext($im, $size, 0, $x, $y, $color, $this->font($weight), $text);

            return;
        }
        foreach (mb_str_split($text) as $ch) {
            imagettftext($im, $size, 0, $x, $y, $color, $this->font($weight), $ch);
            $x += $this->width($ch, $size, $weight) + (int) round($size * $spacing);
        }
    }

    private function textRight(GdImage $im, string $text, int $right, int $y, int $size, int $color, string $weight): void
    {
        $this->text($im, $text, $right - $this->width($text, $size, $weight), $y, $size, $color, $weight);
    }

    private function textCenter(GdImage $im, string $text, int $cx, int $y, int $size, int $color, string $weight): void
    {
        $this->text($im, $text, $cx - (int) ($this->width($text, $size, $weight) / 2), $y, $size, $color, $weight);
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private function color(GdImage $im, array $rgb): int
    {
        return imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
    }
}
