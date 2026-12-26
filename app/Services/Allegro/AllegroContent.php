<?php

namespace App\Services\Allegro;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Tytuł i opis oferty z danych sklepu.
 * Allegro przyjmuje w opisie tylko h1, h2, p, ul, ol, li, b i nie pozwala kierować klientów do własnego sklepu,
 * więc akapity z nazwą sklepu, linkami i e-mailami wypadają.
 */
class AllegroContent
{
    private const BLOCKED = '/nelhome|https?:|www\.|\S+@\S+\.\w+|GPSR|darmow\w+ (dostaw|wysyłk)\w*/iu';

    public static function title(string $title): string
    {
        $title = trim(preg_replace(['/nelhome(\.pl)?/iu', '/\s*(\.{3}|…)$/u', '/\s+/u'], ['', '', ' '], $title), " \t\n-–—,|");
        if (mb_strlen($title) <= 75) {
            return $title;
        }

        return rtrim(preg_replace('/\s+\S*$/u', '', mb_substr($title, 0, 76)), ' -–—,|');
    }

    /** @param array<int, string> $skip  dokładne teksty akapitów do pominięcia (np. informacja o dostawie w sklepie) */
    public static function description(string $html, array $skip = []): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        $doc = new DOMDocument;
        $old = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        $body = $doc->getElementsByTagName('body')->item(0);

        $skip = array_filter(array_map(self::plain(...), $skip));
        $out = '';
        foreach ($body ? self::blocks($body) : [] as [$tag, $lines]) {
            if ($tag === 'p' && str_contains(implode(' ', $lines), 'GPSR')) {
                continue; // stopka z danymi producenta — Allegro ma na to osobne pola
            }
            $lines = array_map(self::withoutBlocked(...), $lines);
            $lines = array_values(array_filter($lines, function (string $l) use ($skip) {
                $text = self::text($l);

                return $text !== '' && ! in_array($text, $skip, true);
            }));
            if ($lines === []) {
                continue;
            }
            $out .= in_array($tag, ['ul', 'ol'], true)
                ? "<{$tag}><li>".implode('</li><li>', $lines)."</li></{$tag}>"
                : "<{$tag}>".implode("</{$tag}><{$tag}>", $lines)."</{$tag}>";
        }

        return $out;
    }

    /** Usuwa zdania z nazwą sklepu, linkiem itp.; gdy zdania nie da się wyciąć bez psucia znaczników — cały wiersz. */
    private static function withoutBlocked(string $line): string
    {
        if (! preg_match(self::BLOCKED, self::text($line))) {
            return trim($line);
        }
        $kept = implode(' ', array_filter(preg_split('/(?<=[.!?])\s+/u', $line),
            fn ($sentence) => ! preg_match(self::BLOCKED, self::text($sentence))));

        return substr_count($kept, '<b>') === substr_count($kept, '</b>') ? trim($kept) : '';
    }

    private static function text(string $html): string
    {
        return self::plain(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    /** @return array<int, array{0: string, 1: array<int, string>}>  [znacznik, wiersze] */
    private static function blocks(DOMNode $parent): array
    {
        $blocks = [];
        $inline = '';
        $flush = function () use (&$blocks, &$inline): void {
            $blocks[] = ['p', explode("\n", $inline)];
            $inline = '';
        };
        foreach ($parent->childNodes as $n) {
            $tag = $n instanceof DOMElement ? strtolower($n->tagName) : '';
            if (in_array($tag, ['script', 'style', 'img', 'iframe', 'video'], true)) {
                continue;
            }
            if (preg_match('/^h[1-6]$/', $tag)) {
                $flush();
                $blocks[] = [$tag === 'h1' ? 'h1' : 'h2', [e(self::plain($n->textContent))]];
            } elseif ($tag === 'ul' || $tag === 'ol') {
                $flush();
                $items = [];
                foreach ($n->childNodes as $li) {
                    if ($li instanceof DOMElement) {
                        $items[] = trim(str_replace("\n", ' ', self::inline($li)));
                    }
                }
                $blocks[] = [$tag, $items];
            } elseif ($tag === 'tr') {
                $flush();
                $cells = [];
                foreach ($n->childNodes as $c) {
                    if ($c instanceof DOMElement) {
                        $cells[] = e(self::plain($c->textContent));
                    }
                }
                $blocks[] = ['p', [implode(': ', array_filter($cells, fn ($c) => $c !== ''))]];
            } elseif (in_array($tag, ['p', 'div', 'section', 'article', 'table', 'thead', 'tbody', 'blockquote', 'details', 'summary'], true)) {
                $flush();
                array_push($blocks, ...self::blocks($n));
            } else {
                $inline .= self::inlineNode($n);
            }
        }
        $flush();

        return $blocks;
    }

    private static function inline(DOMNode $n): string
    {
        $s = '';
        foreach ($n->childNodes as $c) {
            $s .= self::inlineNode($c);
        }

        return $s;
    }

    private static function inlineNode(DOMNode $n): string
    {
        if (! $n instanceof DOMElement) {
            return $n->nodeType === XML_TEXT_NODE ? e(preg_replace('/[\s\x{00A0}]+/u', ' ', $n->textContent)) : '';
        }
        $tag = strtolower($n->tagName);
        if ($tag === 'br') {
            return "\n";
        }
        if (in_array($tag, ['script', 'style', 'img', 'iframe'], true)) {
            return '';
        }
        if ($tag === 'b' || $tag === 'strong') {
            $text = e(self::plain($n->textContent));

            return $text === '' ? '' : "<b>{$text}</b>".(preg_match('/\s$/u', $n->textContent) ? ' ' : '');
        }

        return self::inline($n);
    }

    private static function plain(string $s): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
    }
}
