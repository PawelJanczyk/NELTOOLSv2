<?php

namespace App\Services\Seo;

/**
 * Wstęp do opisu produktu. W panelu to zwykły tekst (akapity i punkty od „- ”), w sklepie HTML w stałej ramce
 * na początku opisu. Reszta opisu (specyfikacja, GPSR) zostaje nietknięta.
 */
class SeoText
{
    private const BLOCK = '#<div class="nel-seo-intro">(.*?)</div>\s*#isu';

    public static function intro(string $html): string
    {
        if (! preg_match(self::BLOCK, $html, $m)) {
            return '';
        }
        $text = preg_replace(['#<li>\s*#iu', '#</li>\s*#iu', '#</(p|ul)>\s*#iu'], ['- ', "\n", "\n\n"], $m[1]) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::tidy($text);
    }

    /** Wstawia, podmienia albo (przy pustym tekście) usuwa wstęp. */
    public static function withIntro(string $html, string $intro): string
    {
        $rest = preg_replace(self::BLOCK, '', $html) ?? $html;
        $body = self::toHtml($intro);

        return $body === '' ? $rest : '<div class="nel-seo-intro">'.$body.'</div>'."\n".$rest;
    }

    public static function toHtml(string $text): string
    {
        $html = '';
        $list = [];
        $flush = function () use (&$html, &$list): void {
            if ($list !== []) {
                $html .= '<ul>'.implode('', array_map(fn ($l) => '<li>'.$l.'</li>', $list)).'</ul>';
                $list = [];
            }
        };
        foreach (explode("\n", self::tidy($text)) as $line) {
            $line = trim($line);
            if (preg_match('/^[-•*]\s+(.+)$/u', $line, $m)) {
                $list[] = e($m[1]);

                continue;
            }
            $flush();
            if ($line !== '') {
                $html .= '<p>'.e($line).'</p>';
            }
        }
        $flush();

        return $html;
    }

    public static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/u', "\n", $text) ?? $text;

        return trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? $text);
    }
}
