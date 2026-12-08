<?php

declare(strict_types=1);

use App\Support\FontPreload;
use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * The regular weight of Instrument Sans is preloaded from its built URL, so
 * the first paint doesn't use a fallback font (ADR 0019 amendment).
 */

/**
 * A Vite instance reading a manifest written for the test, under public/.
 *
 * @param  array<string, mixed>  $manifest
 */
function viteWithManifest(array $manifest): Vite
{
    $directory = 'font-preload-test-'.Str::lower(Str::random(8));
    File::ensureDirectoryExists(public_path($directory));
    File::put(public_path($directory.'/manifest.json'), (string) json_encode($manifest));

    return (new Vite)->useHotFile(storage_path('framework/testing/no-hot-file'))->useBuildDirectory($directory);
}

function builtFont(): array
{
    return [FontPreload::FONTS[0] => ['file' => 'assets/instrument-sans-latin-400-normal-Abc123.woff2', 'src' => FontPreload::FONTS[0]]];
}

afterEach(function () {
    foreach (File::glob(public_path('font-preload-test-*')) as $directory) {
        File::deleteDirectory($directory);
    }
});

it('preloads only the regular weight', function () {
    expect(FontPreload::FONTS)->toBe(['resources/fonts/instrument-sans/instrument-sans-latin-400-normal.woff2'])
        ->and(File::exists(base_path(FontPreload::FONTS[0])))->toBeTrue();
});

it('resolves the built, hashed URL from the Vite manifest', function () {
    $urls = (new FontPreload(viteWithManifest(builtFont())))->urls();

    expect($urls)->toHaveCount(1)
        ->and($urls[0])->toEndWith('/assets/instrument-sans-latin-400-normal-Abc123.woff2');
});

it('puts the preload in the page head, as a font fetched in CORS mode', function () {
    $this->app->instance(FontPreload::class, new FontPreload(viteWithManifest(builtFont())));

    $html = (string) $this->get('/login')->assertOk()->getContent();
    $url = app(FontPreload::class)->urls()[0];

    expect($html)->toContain('<link rel="preload" as="font" type="font/woff2" href="'.$url.'" crossorigin>')
        // Before the stylesheet, so the font request starts first.
        ->and(strpos($html, 'rel="preload" as="font"'))->toBeLessThan((int) strpos($html, '</head>'));
});

it('adds no preload without a manifest, as in the backend tests', function () {
    $vite = (new Vite)->useHotFile(storage_path('framework/testing/no-hot-file'))->useBuildDirectory('no-such-build-'.Str::random(8));

    $this->app->instance(FontPreload::class, new FontPreload($vite));

    expect(app(FontPreload::class)->urls())->toBe([])
        ->and((string) $this->get('/login')->assertOk()->getContent())->not->toContain('rel="preload" as="font"');
});

it('reports a font missing from the manifest, but still renders the page', function () {
    Exceptions::fake();
    $this->app->instance(FontPreload::class, new FontPreload(viteWithManifest(['resources/js/app.tsx' => ['file' => 'assets/app.js']])));

    $this->get('/login')->assertOk();

    expect(app(FontPreload::class)->urls())->toBe([]);
    Exceptions::assertReported(ViteException::class);
});
