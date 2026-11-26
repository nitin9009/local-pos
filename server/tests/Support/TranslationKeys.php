<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Authorization\PermissionCatalogue;
use App\Http\Navigation;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Every translation key the application uses (ADR 0019):
 *  - t('…') and tk('…') in resources/js (generated routes excluded);
 *  - __('…') with a sentence key in app/;
 *  - the permission descriptions and system role names in config;
 *  - the navigation groups and titles.
 * Framework keys such as auth.failed live in lang/hi/*.php instead.
 */
final class TranslationKeys
{
    private const JS_CALL = "/\\b(?:t|tk)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/s";

    private const PHP_CALL = "/__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/";

    private const FRAMEWORK_KEY = '/^[a-z_]+\\.[a-z_.]+$/';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $base = dirname(__DIR__, 2);
        $keys = [];

        foreach (self::files($base.'/resources/js', ['ts', 'tsx'], ['/resources/js/routes/', '/resources/js/actions/', '/resources/js/wayfinder/']) as $path) {
            preg_match_all(self::JS_CALL, (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                $keys[self::unescape($key)] = true;
            }
        }

        foreach (self::files($base.'/app', ['php']) as $path) {
            preg_match_all(self::PHP_CALL, (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                $key = self::unescape($key);
                if (preg_match(self::FRAMEWORK_KEY, $key) !== 1) {
                    $keys[$key] = true;
                }
            }
        }

        $catalogue = app(PermissionCatalogue::class);
        foreach ($catalogue->tenantPermissions() as $description) {
            $keys[$description] = true;
        }
        foreach ($catalogue->systemRoles() as $role) {
            $keys[$role['name']] = true;
        }

        $navigation = new ReflectionClass(Navigation::class);
        foreach (['TENANT', 'PLATFORM'] as $constant) {
            /** @var list<array{string, string, string, string, string|null}> $entries */
            $entries = $navigation->getConstant($constant);
            foreach ($entries as [$group, $title]) {
                $keys[$group] = true;
                $keys[$title] = true;
            }
        }

        $keys = array_keys($keys);
        sort($keys);

        return $keys;
    }

    /**
     * @param  list<string>  $extensions
     * @param  list<string>  $exclude  path fragments
     * @return list<string>
     */
    private static function files(string $directory, array $extensions, array $exclude = []): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string) $file);

            if (! in_array(pathinfo($path, PATHINFO_EXTENSION), $extensions, true)) {
                continue;
            }

            foreach ($exclude as $fragment) {
                if (str_contains($path, $fragment)) {
                    continue 2;
                }
            }

            $files[] = $path;
        }

        return $files;
    }

    private static function unescape(string $key): string
    {
        return str_replace(["\\'", '\\\\'], ["'", '\\'], $key);
    }
}
