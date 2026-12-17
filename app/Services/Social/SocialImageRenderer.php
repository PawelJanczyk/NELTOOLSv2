<?php

namespace App\Services\Social;

use App\Services\DropXl\DropXlBrandScrubber;
use GdImage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Grafika posta 1080×1350 (format 4:5 — najlepiej widoczny na Instagramie i Facebooku).
 * Prawdziwe zdjęcie produktu w jednej z ramek NELHOME (losowo, naprzemiennie), pod nim nazwa, cena i zachęta.
 * Wszystkie napisy mieszczą się w „oknie” ramki i są mierzone przed rysowaniem — nic na siebie nie nachodzi.
 * Czcionki: Lora (nazwa, cena — klasyczny, „magazynowy” krój) + Jost (drobne napisy, w stylu logotypu NELHOME).
 * Bez generowania obrazów przez AI — produkt na grafice wygląda dokładnie tak, jak klient go dostanie.
 */
class SocialImageRenderer
{
    public const W = 1080;

    public const H = 1350;

    private const NAVY = [9, 43, 80];        // granat z logotypu

    private const ACCENT = [83, 189, 248];   // błękit z logotypu

    private const INK = [33, 41, 52];        // tekst

    private const MUTED = [118, 128, 140];   // stara cena, dopiski

    private const LINE = [226, 230, 235];

    private const SALE = [196, 52, 52];

    private const PAD = 44;

    public function __construct(
        private readonly DropXlBrandScrubber $scrubber,
        private readonly SocialFrames $frames,
    ) {}

    public static function available(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagettftext') && function_exists('imagejpeg');
    }

    /**
     * @param  array<string, mixed>  $p  produkt z SocialProductPicker
     * @param  string|null  $frame  nazwa ramki (null = losowa, inna niż $avoid)
     * @param  array<int, string>  $avoid  ostatnio użyte ramki
     * @return string nazwa użytej ramki ('' gdy brak ramek)
     */
    public function render(array $p, string $targetPath, int $freeShippingFrom = 0, ?string $frame = null, array $avoid = []): string
    {
        if (! self::available()) {
            throw new RuntimeException('Serwer nie ma biblioteki GD z obsługą czcionek — nie mogę zrobić grafiki.');
        }
        $photo = $this->download((string) $p['image']);

        $frame ??= $this->frames->pick($avoid);
        if ($frame !== null && $frame !== '') {
            [$x0, $y0, $x1, $y1] = $this->frames->window($frame);
        } else {
            $frame = '';
            [$x0, $y0, $x1, $y1] = [40, 40, self::W - 40, self::H - 40];
        }

        $im = imagecreatetruecolor(self::W, self::H);
        imagealphablending($im, true);
        imagefilledrectangle($im, 0, 0, self::W, self::H, $this->color($im, [255, 255, 255]));

        $navy = $this->color($im, self::NAVY);
        $ink = $this->color($im, self::INK);
        $muted = $this->color($im, self::MUTED);
        $white = $this->color($im, [255, 255, 255]);

        $left = $x0 + self::PAD;
        $right = $x1 - self::PAD;
        $maxW = $right - $left;
        $price = (float) $p['price'];
        $compare = isset($p['compare_at']) && $p['compare_at'] !== null ? (float) $p['compare_at'] : null;
        $onSale = $compare !== null && $compare > $price;

        // ---- Blok tekstu — liczony od dołu okna, żeby wiedzieć, ile miejsca zostaje na zdjęcie ----
        $y = $y1 - self::PAD;

        // 1) Wiersz z przyciskiem i dopiskiem o dostawie
        $cta = 'Zobacz w sklepie';
        $ctaSize = 25;
        $ctaH = 66;
        $ctaW = $this->width($cta, $ctaSize, 'Jost-SemiBold') + 64;
        $ctaTop = $y - $ctaH;
        $this->pill($im, $left, $ctaTop, $left + $ctaW, $y, self::NAVY);
        $this->text($im, $cta, $left + 32, $this->baseline($ctaTop, $ctaH, $ctaSize, 'Jost-SemiBold'), $ctaSize, $white, 'Jost-SemiBold');
        if ($freeShippingFrom > 0 && $price >= $freeShippingFrom) {
            $note = 'Darmowa dostawa';
            $noteSize = 23;
            $nx = $left + $ctaW + 28;
            if ($nx + 22 + $this->width($note, $noteSize, 'Jost-Medium') <= $right) {
                $this->dot($im, $nx + 6, $ctaTop + (int) ($ctaH / 2), 6, self::ACCENT);
                $this->text($im, $note, $nx + 22, $this->baseline($ctaTop, $ctaH, $noteSize, 'Jost-Medium'), $noteSize, $navy, 'Jost-Medium');
            }
        }
        $y = $ctaTop - 30;

        // 2) Cena (+ stara cena obok, a jeśli się nie mieści — nad ceną)
        $priceText = SocialCaptionWriter::money($price).' zł';
        $priceSize = 58;
        $this->text($im, $priceText, $left, $y, $priceSize, $navy, 'Lora-Bold');
        $priceW = $this->width($priceText, $priceSize, 'Lora-Bold');
        $priceCap = $this->capHeight($priceSize, 'Lora-Bold');
        $blockTop = $y - $priceCap;
        if ($onSale) {
            $old = SocialCaptionWriter::money($compare).' zł';
            $oldSize = 27;
            $oldW = $this->width($old, $oldSize, 'Jost-Medium');
            if ($left + $priceW + 26 + $oldW <= $right) {
                $ox = $left + $priceW + 26;
                $oy = $y - 6;
            } else {
                $ox = $left;
                $oy = $blockTop - 16;
                $blockTop = $oy - $this->capHeight($oldSize, 'Jost-Medium');
            }
            $this->text($im, $old, $ox, $oy, $oldSize, $muted, 'Jost-Medium');
            $mid = $oy - (int) round($this->capHeight($oldSize, 'Jost-Medium') * 0.42);
            imagesetthickness($im, 2);
            imageline($im, $ox - 3, $mid, $ox + $oldW + 3, $mid, $muted);
            imagesetthickness($im, 1);
        }
        $y = $blockTop - 34;

        // 3) Nazwa produktu (maks. 2 linie, pełne słowa)
        $title = $this->scrubber->title((string) $p['title']);
        $titleSize = 33;
        $lineH = 50;
        $lines = $this->wrap($title, $titleSize, 'Lora-SemiBold', $maxW, 2);
        $ty = $y - (count($lines) - 1) * $lineH;
        foreach ($lines as $i => $line) {
            $this->text($im, $line, $left, $ty + $i * $lineH, $titleSize, $ink, 'Lora-SemiBold');
        }
        $textTop = $ty - $this->capHeight($titleSize, 'Lora-SemiBold') - 30;

        // cienka linia oddzielająca zdjęcie od opisu
        imagefilledrectangle($im, $left, $textTop, $left + 90, $textTop + 2, $this->color($im, self::ACCENT));

        // ---- Zdjęcie: nad tekstem, w oknie ramki (nigdy pod logo) ----
        $zx0 = $x0 + 30;
        $zx1 = $x1 - 30;
        $zy0 = $y0 + 30;
        $zy1 = $textTop - 28;
        $pw = imagesx($photo);
        $ph = imagesy($photo);
        $scale = min(($zx1 - $zx0) / $pw, ($zy1 - $zy0) / $ph);
        $dw = (int) round($pw * $scale);
        $dh = (int) round($ph * $scale);
        $dx = $zx0 + (int) (($zx1 - $zx0 - $dw) / 2);
        $dy = $zy0 + (int) (($zy1 - $zy0 - $dh) / 2);
        imagecopyresampled($im, $photo, $dx, $dy, 0, 0, $dw, $dh, $pw, $ph);
        imagedestroy($photo);

        // ---- Plakietka promocji — w rogu okna (na pewno poza logo) ----
        if ($onSale) {
            $pct = (int) round((1 - $price / $compare) * 100);
            if ($pct >= 5) {
                $badge = "−{$pct}%";
                $bSize = 30;
                $bw = $this->width($badge, $bSize, 'Jost-SemiBold') + 44;
                $bh = 60;
                $bxL = $x0 + 34;
                $byT = $y0 + 34;
                $this->pill($im, $bxL, $byT, $bxL + $bw, $byT + $bh, self::SALE);
                $this->text($im, $badge, $bxL + 22, $this->baseline($byT, $bh, $bSize, 'Jost-SemiBold'), $bSize, $white, 'Jost-SemiBold');
            }
        }

        // ---- Ramka na wierzch ----
        if ($frame !== '') {
            $f = imagecreatefrompng($this->frames->path($frame));
            if ($f !== false) {
                imagecopy($im, $f, 0, 0, 0, 0, self::W, self::H);
                imagedestroy($f);
            }
        }

        $dir = dirname($targetPath);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Nie mogę utworzyć katalogu {$dir}.");
        }
        imageinterlace($im, true);
        if (! imagejpeg($im, $targetPath, 90)) {
            throw new RuntimeException('Nie udało się zapisać grafiki.');
        }
        imagedestroy($im);

        return $frame;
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

        return $this->trimWhite($flat);
    }

    /** Obcina białe marginesy zdjęcia (zostawia mały zapas), żeby produkt był jak największy. */
    private function trimWhite(GdImage $im): GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $minX = $w;
        $minY = $h;
        $maxX = -1;
        $maxY = -1;
        $step = max(1, intdiv(min($w, $h), 400));
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $c = imagecolorat($im, $x, $y);
                if ((($c >> 16) & 0xFF) < 238 || (($c >> 8) & 0xFF) < 238 || ($c & 0xFF) < 238) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }
        if ($maxX < 0) {
            return $im;
        }
        $m = (int) round(max($maxX - $minX, $maxY - $minY) * 0.03);
        $minX = max(0, $minX - $m);
        $minY = max(0, $minY - $m);
        $maxX = min($w - 1, $maxX + $m);
        $maxY = min($h - 1, $maxY + $m);
        if ($minX === 0 && $minY === 0 && $maxX === $w - 1 && $maxY === $h - 1) {
            return $im;
        }
        $cw = $maxX - $minX + 1;
        $ch = $maxY - $minY + 1;
        $out = imagecreatetruecolor($cw, $ch);
        imagecopy($out, $im, 0, 0, $minX, $minY, $cw, $ch);
        imagedestroy($im);

        return $out;
    }

    /** @return array<int, string> */
    public function wrap(string $text, int $size, string $font, int $maxWidth, int $maxLines): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $cur = '';
        foreach ($words as $w) {
            $try = $cur === '' ? $w : $cur.' '.$w;
            if ($this->width($try, $size, $font) <= $maxWidth) {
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
            while ($last !== '' && $this->width($last.'…', $size, $font) > $maxWidth) {
                $cut = mb_strrpos($last, ' ');
                $last = mb_substr($last, 0, $cut === false ? mb_strlen($last) - 1 : $cut);
            }
            $lines[] = rtrim($last, ' ,;-–').'…';
        }

        return $lines;
    }

    private function font(string $name): string
    {
        return resource_path("fonts/{$name}.ttf");
    }

    public function width(string $text, int $size, string $font): int
    {
        $b = imagettfbbox($size, 0, $this->font($font), $text);

        return $b === false ? 0 : (int) abs($b[2] - $b[0]);
    }

    private function capHeight(int $size, string $font): int
    {
        $b = imagettfbbox($size, 0, $this->font($font), 'H');

        return $b === false ? $size : (int) abs($b[7] - $b[1]);
    }

    /** Linia bazowa, przy której napis jest wyśrodkowany w pionie w pasie [top, top+h]. */
    private function baseline(int $top, int $h, int $size, string $font): int
    {
        return $top + (int) round(($h + $this->capHeight($size, $font)) / 2);
    }

    private function text(GdImage $im, string $text, int $x, int $y, int $size, int $color, string $font): void
    {
        imagettftext($im, $size, 0, $x, $y, $color, $this->font($font), $text);
    }

    /**
     * Zaokrąglony prostokąt z wygładzonymi brzegami (rysowany 4× większy i zmniejszany).
     *
     * @param  array{0:int,1:int,2:int}  $rgb
     */
    private function pill(GdImage $im, int $x1, int $y1, int $x2, int $y2, array $rgb): void
    {
        $k = 4;
        $w = ($x2 - $x1) * $k;
        $h = ($y2 - $y1) * $k;
        $r = min((int) ($h / 2), 14 * $k);
        $t = imagecreatetruecolor($w, $h);
        imagealphablending($t, false);
        imagesavealpha($t, true);
        imagefilledrectangle($t, 0, 0, $w, $h, imagecolorallocatealpha($t, 0, 0, 0, 127));
        $c = imagecolorallocatealpha($t, $rgb[0], $rgb[1], $rgb[2], 0);
        imagefilledrectangle($t, $r, 0, $w - $r, $h, $c);
        imagefilledrectangle($t, 0, $r, $w, $h - $r, $c);
        foreach ([[$r, $r], [$w - $r, $r], [$r, $h - $r], [$w - $r, $h - $r]] as [$cx, $cy]) {
            imagefilledellipse($t, $cx, $cy, $r * 2, $r * 2, $c);
        }
        $this->paste($im, $t, $x1, $y1, $x2 - $x1, $y2 - $y1);
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private function dot(GdImage $im, int $cx, int $cy, int $radius, array $rgb): void
    {
        $k = 4;
        $d = $radius * 2 * $k;
        $t = imagecreatetruecolor($d, $d);
        imagealphablending($t, false);
        imagesavealpha($t, true);
        imagefilledrectangle($t, 0, 0, $d, $d, imagecolorallocatealpha($t, 0, 0, 0, 127));
        imagefilledellipse($t, (int) ($d / 2), (int) ($d / 2), $d, $d, imagecolorallocatealpha($t, $rgb[0], $rgb[1], $rgb[2], 0));
        $this->paste($im, $t, $cx - $radius, $cy - $radius, $radius * 2, $radius * 2);
    }

    private function paste(GdImage $im, GdImage $big, int $x, int $y, int $w, int $h): void
    {
        $small = imagecreatetruecolor($w, $h);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagefilledrectangle($small, 0, 0, $w, $h, imagecolorallocatealpha($small, 0, 0, 0, 127));
        imagecopyresampled($small, $big, 0, 0, 0, 0, $w, $h, imagesx($big), imagesy($big));
        imagecopy($im, $small, $x, $y, 0, 0, $w, $h);
        imagedestroy($big);
        imagedestroy($small);
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private function color(GdImage $im, array $rgb): int
    {
        return imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
    }
}
