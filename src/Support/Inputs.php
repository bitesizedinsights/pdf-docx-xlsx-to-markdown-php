<?php

declare(strict_types=1);

namespace DocumentToMarkdown\Support;

/**
 * Mirrors how the Actor normalizes and deduplicates its URL input.
 *
 * @internal
 */
final class Inputs
{
    /**
     * Normalized values keyed by the original key; empty and repeated values are dropped (first occurrence wins).
     *
     * @param  array<int|string, string>  $urls
     * @return ($urls is array<int, string> ? array<int, string> : array<int|string, string>)
     */
    public static function unique(array $urls): array
    {
        $result = [];
        $seen = [];

        foreach ($urls as $key => $raw) {
            $value = self::normalize($raw);

            if ($value === '' || isset($seen[$value])) {
                continue;
            }

            $seen[$value] = true;
            $result[$key] = $value;
        }

        return $result;
    }

    /** Control characters and surrounding whitespace (Unicode spaces too) stripped; scheme-less gets `https://`. */
    public static function normalize(string $raw): string
    {
        $pattern = '/[\x00-\x1f\x7f]|[\x{80}-\x{9f}\x{200b}-\x{200f}\x{2028}-\x{202e}\x{2060}-\x{2069}\x{feff}]/u';
        $value = preg_replace($pattern, '', $raw) ?? $raw;
        $value = trim(preg_replace('/^\p{Zs}+|\p{Zs}+$/u', '', $value) ?? $value);

        if ($value !== '' && preg_match('#^https?://#i', $value) !== 1) {
            $value = 'https://'.$value;
        }

        return $value;
    }
}
