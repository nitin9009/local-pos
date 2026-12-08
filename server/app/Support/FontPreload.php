<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteException;
use Illuminate\Foundation\ViteManifestNotFoundException;

/**
 * The self-hosted fonts the first paint needs, preloaded so text doesn't
 * render in a fallback font first (ADR 0019 amendment). Only the regular
 * weight: 500 and 600 are used for headings and buttons, and preloading
 * every weight would delay the stylesheet instead.
 */
final readonly class FontPreload
{
    /** Sources as Vite knows them; the build gives each a hashed URL. */
    public const FONTS = [
        'resources/fonts/instrument-sans/instrument-sans-latin-400-normal.woff2',
    ];

    public function __construct(private Vite $vite) {}

    /**
     * The built URLs. A preload is only a hint: without a manifest (backend
     * tests) there is none, and a font missing from the manifest is reported
     * but never breaks the page.
     *
     * @return list<string>
     */
    public function urls(): array
    {
        $urls = [];

        foreach (self::FONTS as $font) {
            try {
                $urls[] = $this->vite->asset($font);
            } catch (ViteManifestNotFoundException) {
                return [];
            } catch (ViteException $e) {
                report($e);
            }
        }

        return $urls;
    }
}
