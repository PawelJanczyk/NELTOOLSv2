<?php

namespace App\Services\Social;

use RuntimeException;

/**
 * Ramki NELHOME do grafik postów (PNG 1080×1350 z przezroczystym „oknem” na produkt).
 * Pliki leżą w resources/social-frames. Dla każdej ramki wyliczamy największy prostokąt,
 * który jest w całości przezroczysty — tam trafia zdjęcie i napisy, więc nic nie wejdzie na logo ani na wzór ramki.
 */
class SocialFrames
{
    private const STEP = 6; // rozdzielczość siatki przy szukaniu okna (px)

    public function dir(): string
    {
        return resource_path('social-frames');
    }

    /** @return array<int, string> nazwy plików bez rozszerzenia */
    public function names(): array
    {
        $out = [];
        foreach (glob($this->dir().'/*.png') ?: [] as $f) {
            $out[] = basename($f, '.png');
        }
        sort($out);

        return $out;
    }

    /** Losowa ramka, inna niż ostatnio użyte (jeśli się da). @param array<int, string> $avoid */
    public function pick(array $avoid = []): ?string
    {
        $all = $this->names();
        if ($all === []) {
            return null;
        }
        $fresh = array_values(array_diff($all, $avoid));
        $pool = $fresh !== [] ? $fresh : $all;

        return $pool[random_int(0, count($pool) - 1)];
    }

    public function path(string $name): string
    {
        $path = $this->dir().'/'.basename($name).'.png';
        if (! is_file($path)) {
            throw new RuntimeException("Brak ramki {$name}.");
        }

        return $path;
    }

    /**
     * Największy w pełni przezroczysty prostokąt ramki [x0, y0, x1, y1] — tu mieszczą się napisy.
     *
     * @return array{0:int,1:int,2:int,3:int}
     */
    public function window(string $name): array
    {
        return $this->info($name)['window'];
    }

    /**
     * Obrys całego przezroczystego obszaru [x0, y0, x1, y1] (np. łuk) — tu może sięgać zdjęcie.
     *
     * @return array{0:int,1:int,2:int,3:int}
     */
    public function bounds(string $name): array
    {
        return $this->info($name)['bounds'];
    }

    /** @return array{window: array{0:int,1:int,2:int,3:int}, bounds: array{0:int,1:int,2:int,3:int}} */
    private function info(string $name): array
    {
        $path = $this->path($name);
        $cacheFile = storage_path('app/social/frames-'.md5_file($path).'.json');
        if (is_file($cacheFile)) {
            $info = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($info) && isset($info['window'], $info['bounds'])) {
                return ['window' => array_map('intval', $info['window']), 'bounds' => array_map('intval', $info['bounds'])];
            }
        }
        $info = $this->compute($path);
        @mkdir(dirname($cacheFile), 0775, true);
        @file_put_contents($cacheFile, json_encode($info));

        return $info;
    }

    /** @return array{window: array{0:int,1:int,2:int,3:int}, bounds: array{0:int,1:int,2:int,3:int}} */
    private function compute(string $path): array
    {
        $im = imagecreatefrompng($path);
        if ($im === false) {
            throw new RuntimeException('Nie mogę odczytać ramki.');
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $s = self::STEP;
        $cols = intdiv($w, $s);
        $rows = intdiv($h, $s);

        // komórka „wolna”, gdy wszystkie piksele próbki są prawie przezroczyste (alpha GD: 127 = przezroczysty)
        $heights = array_fill(0, $cols, 0);
        $bb = [$cols, $rows, 0, 0];
        $best = [0, 0, 0, 0, 0]; // area, c0, r0, c1, r1
        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $free = true;
                foreach ([[0, 0], [$s - 1, 0], [0, $s - 1], [$s - 1, $s - 1], [intdiv($s, 2), intdiv($s, 2)]] as [$dx, $dy]) {
                    $a = (imagecolorat($im, $c * $s + $dx, $r * $s + $dy) >> 24) & 0x7F;
                    if ($a < 120) {
                        $free = false;
                        break;
                    }
                }
                $heights[$c] = $free ? $heights[$c] + 1 : 0;
                if ($free) {
                    $bb = [min($bb[0], $c), min($bb[1], $r), max($bb[2], $c + 1), max($bb[3], $r + 1)];
                }
            }
            // największy prostokąt w histogramie
            $stack = [];
            for ($c = 0; $c <= $cols; $c++) {
                $hgt = $c < $cols ? $heights[$c] : 0;
                $start = $c;
                while ($stack !== [] && end($stack)[1] >= $hgt) {
                    [$sc, $sh] = array_pop($stack);
                    $area = $sh * ($c - $sc);
                    if ($area > $best[0]) {
                        $best = [$area, $sc, $r - $sh + 1, $c, $r + 1];
                    }
                    $start = $sc;
                }
                $stack[] = [$start, $hgt];
            }
        }
        imagedestroy($im);
        if ($best[0] === 0) {
            return ['window' => [0, 0, $w, $h], 'bounds' => [0, 0, $w, $h]];
        }

        return [
            'window' => [$best[1] * $s, $best[2] * $s, min($w, $best[3] * $s), min($h, $best[4] * $s)],
            'bounds' => [$bb[0] * $s, $bb[1] * $s, min($w, $bb[2] * $s), min($h, $bb[3] * $s)],
        ];
    }
}
