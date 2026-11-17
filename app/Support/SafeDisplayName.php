<?php

namespace App\Support;

use Normalizer;

class SafeDisplayName
{
    /**
     * Sanitize a display name to keep safe Unicode letters, marks, numbers, and allowed punctuation.
     */
    public static function make(string $raw, string $ext = ''): string
    {
        // 1. Last path segment splitting on / and \
        $segments = preg_split('/[\/\\\\]/', $raw);
        $name = (string) (end($segments) ?: '');

        $ext = ltrim($ext, '.');

        // If name already contains the given extension, strip it for sanitization
        if ($ext !== '' && str_ends_with(mb_strtolower($name, 'UTF-8'), '.'.mb_strtolower($ext, 'UTF-8'))) {
            $name = mb_substr($name, 0, mb_strlen($name, 'UTF-8') - mb_strlen('.'.$ext, 'UTF-8'), 'UTF-8');
        } elseif ($ext === '' && str_contains($name, '.')) {
            // If no extension provided, extract extension from name if present
            $parts = explode('.', $name);
            $ext = (string) array_pop($parts);
            $name = implode('.', $parts);
        }

        // 2. NFC normalization when Normalizer exists
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($name, Normalizer::FORM_C);
            if ($normalized !== false && $normalized !== null) {
                $name = $normalized;
            }
        }

        // 3. Remove \p{Cc} and every \p{Cf} EXCEPT U+200C (ZWNJ) and U+200D (ZWJ)
        $name = preg_replace('/[\p{Cc}]|(?!\x{200C}|\x{200D})\p{Cf}/u', '', $name) ?? '';

        // 4. Keep \p{L}, \p{M}, \p{N}, space, _ - . ( ) along with preserved ZWNJ/ZWJ
        $name = preg_replace('/[^\p{L}\p{M}\p{N}\s_\-\.\(\)\x{200C}\x{200D}]/u', '', $name) ?? '';

        // 5. Collapse repeated dots and spaces
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        $name = preg_replace('/\.{2,}/u', '.', $name) ?? '';

        // 6. Strip leading dots
        $name = preg_replace('/^\.+/u', '', $name) ?? '';

        // Trim whitespace and trailing dots
        $name = trim($name);
        $name = rtrim($name, '.');

        // 7. Limit 120 characters on a character boundary
        $name = mb_substr($name, 0, 120, 'UTF-8');
        $name = trim($name);
        $name = rtrim($name, '.');

        // 8. Fallback document
        if ($name === '') {
            $name = 'document';
        }

        return $ext !== '' ? "{$name}.{$ext}" : $name;
    }
}
