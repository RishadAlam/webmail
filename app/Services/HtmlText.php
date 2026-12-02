<?php

namespace App\Services;

/** Readable plain text from an HTML-only message, for snippets and search. */
class HtmlText
{
    public static function from(string $html): string
    {
        $html = (string) preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = (string) preg_replace('#</?(p|div|tr|li|h[1-6]|blockquote|table|section|article|header|footer)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = (string) preg_replace("/ *\n[ \n]*/", "\n", $text);

        return trim(str_replace("\n", "\n\n", $text));
    }
}
