<?php

namespace App\Support;

/** Masks objectionable words (config/moderation.php) in user-written text. */
class ContentFilter
{
    public static function clean(?string $text): ?string
    {
        if ($text === null || $text === '') return $text;

        $words = config('moderation.blocked_words', []);
        if ($words === []) return $text;

        $pattern = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(fn ($w) => preg_quote($w, '/'), $words)) . ')(?![\p{L}\p{N}])/iu';

        return preg_replace_callback($pattern, fn ($m) => str_repeat('*', mb_strlen($m[1])), $text) ?? $text;
    }
}
