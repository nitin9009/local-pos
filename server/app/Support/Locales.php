<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The interface languages (ADR 0019). Translation keys are the English
 * text; lang/hi.json holds the Hindi, and lang/hi/*.php the framework's
 * validation and authentication messages.
 */
final class Locales
{
    public const DEFAULT = 'en';

    /** Code => the language's name in that language. */
    public const SUPPORTED = [
        'en' => 'English',
        'hi' => 'हिन्दी',
    ];

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && array_key_exists($locale, self::SUPPORTED);
    }

    /**
     * The JSON translations for $locale, shared with the front end. English
     * needs none: its keys are the text.
     *
     * @return array<string, string>
     */
    public static function translations(string $locale): array
    {
        if ($locale === self::DEFAULT || ! self::isSupported($locale)) {
            return [];
        }

        $path = lang_path("{$locale}.json");

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_filter($decoded, 'is_string') : [];
    }
}
