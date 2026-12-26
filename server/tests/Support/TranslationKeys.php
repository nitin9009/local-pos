<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Accounting\ChartOfAccounts;
use App\Authorization\PermissionCatalogue;
use App\Http\Navigation;
use App\Masters\DefaultMasters;
use App\Stock\AdjustmentReasons;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Every translation key the application uses (ADR 0019):
 *  - t('…') and tk('…') in resources/js (generated routes excluded) and
 *    in the shared components of packages/ui (ADR 0035);
 *  - __('…') and trans_choice('…') with a sentence key in app/ and
 *    resources/views (emails);
 *  - the permission descriptions and system role names in config;
 *  - the settings labels, groups and options (config/settings.php);
 *  - the navigation groups and titles;
 *  - the built-in chart of accounts (ADR 0031) and the stock adjustment reasons (ADR 0032);
 *  - the GST unit codes' names and the default units and tax rates (ADR 0026).
 * Framework keys such as auth.failed live in lang/hi/*.php instead.
 */
final class TranslationKeys
{
    private const JS_CALL = "/\\b(?:t|tk|tc)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/s";

    private const PHP_CALL = "/\\b(?:__|trans_choice)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/";

    private const FRAMEWORK_KEY = '/^[a-z_]+\\.[a-z_.]+$/';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $base = dirname(__DIR__, 2);
        $keys = [];

        foreach (self::interfaceFiles($base) as $path) {
            preg_match_all(self::JS_CALL, (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                $keys[self::unescape($key)] = true;
            }
        }

        foreach ([...self::files($base.'/app', ['php']), ...self::files($base.'/resources/views', ['php'])] as $path) {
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
        foreach ($catalogue->limitDefinitions() as $limit) {
            $keys[$limit['label']] = true;
        }
        foreach ((array) config('permissions.groups', []) as $label) {
            $keys[(string) $label] = true;
        }

        // The settings catalogue (ADR 0025): labels, groups and option labels.
        foreach ((array) config('settings.definitions', []) as $definition) {
            $keys[(string) $definition['label']] = true;
            foreach ((array) ($definition['options'] ?? []) as $label) {
                $keys[(string) $label] = true;
            }
        }
        foreach ((array) config('settings.groups', []) as $label) {
            $keys[(string) $label] = true;
        }

        // Masters shown in the reader's language (ADR 0026): the GST unit
        // codes' names, and the default units and tax rates while a
        // business hasn't renamed them.
        foreach (DB::table('uqc_codes')->pluck('name') as $name) {
            $keys[(string) $name] = true;
        }
        foreach ([...DefaultMasters::UNITS, ...DefaultMasters::TAX_RATES] as [$name]) {
            $keys[$name] = true;
        }
        // Their symbols (after a number) and plurals (in sentences).
        foreach (DefaultMasters::UNITS as [, $symbol]) {
            $keys[$symbol] = true;
        }
        foreach (DefaultMasters::UNIT_PLURALS as $plural) {
            $keys[$plural] = true;
        }
        foreach (DefaultMasters::UNIT_SINGULAR_SYMBOLS as $singular) {
            $keys[$singular] = true;
        }

        // The built-in chart of accounts (ADR 0031), while a business hasn't
        // renamed it: names, and each group's plain words.
        foreach (ChartOfAccounts::GROUPS as [$name, , , , $plainly]) {
            $keys[$name] = true;
            $keys[$plainly] = true;
        }
        foreach (ChartOfAccounts::accounts() as [$name]) {
            $keys[$name] = true;
        }
        foreach (ChartOfAccounts::UTGST_NAMES as $name) {
            $keys[$name] = true;
        }

        // Why stock is adjusted (ADR 0032).
        foreach (AdjustmentReasons::REASONS as [$label]) {
            $keys[$label] = true;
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
     * Where each key written in code is used: t()/tk()/tc() in the
     * interface files and __()/trans_choice() in app/ and resources/views,
     * each key with its files' paths from the repository root, sorted.
     * The English text is the key (ADR 0019), so a word used in two
     * meanings shares one Hindi; see the short words test.
     *
     * @return array<string, list<string>>
     */
    public static function usages(): array
    {
        $base = dirname(__DIR__, 2);
        $root = str_replace('\\', '/', dirname($base)).'/';
        $sources = [];

        foreach (self::interfaceFiles($base) as $path) {
            $sources[] = [$path, self::JS_CALL];
        }
        foreach ([...self::files($base.'/app', ['php']), ...self::files($base.'/resources/views', ['php'])] as $path) {
            $sources[] = [$path, self::PHP_CALL];
        }

        $usages = [];
        foreach ($sources as [$path, $pattern]) {
            preg_match_all($pattern, (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                $usages[self::unescape($key)][str_replace($root, '', $path)] = true;
            }
        }

        $sorted = [];
        foreach ($usages as $key => $files) {
            $files = array_keys($files);
            sort($files);
            $sorted[$key] = $files;
        }

        return $sorted;
    }

    /** Literal attribute values that are not language (an example address). */
    private const LITERAL_ALLOWED = ['email@example.com'];

    /**
     * Front-end files no user reads: generated route helpers, and the
     * Vitest tests and their fixtures (labelled markup made up to test
     * components, not interface text).
     */
    private const NOT_INTERFACE = [
        '/resources/js/routes/',
        '/resources/js/actions/',
        '/resources/js/wayfinder/',
        '/resources/js/test/',
        '.test.ts',
    ];

    /**
     * Places where a screen reader or a tooltip would read untranslated
     * text: a literal aria-label, title, placeholder or alt; literal text
     * inside an sr-only element; literal dialog or sheet titles and
     * descriptions. Each as "path:line: snippet".
     *
     * @return list<string>
     */
    public static function literalLabels(): array
    {
        $base = dirname(__DIR__, 2);
        $patterns = [
            '/\b(?:aria-label|title|placeholder|alt)="([^"]*\p{L}[^"]*)"/u',
            '/className="[^"]*\bsr-only\b[^"]*"[^>]*>\s*([^<{\s][^<{]*?)\s*</u',
            '/<(?:SheetTitle|SheetDescription|DialogTitle|DialogDescription)\b[^>]*>\s*([^<{\s][^<{]*?)\s*</u',
        ];

        $found = [];
        foreach (self::interfaceFiles($base) as $path) {
            $source = (string) file_get_contents($path);

            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

                foreach ($matches[1] as [$text, $offset]) {
                    if (in_array($text, self::LITERAL_ALLOWED, true)) {
                        continue;
                    }

                    $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                    $found[] = str_replace($base.'/', '', $path).":{$line}: {$text}";
                }
            }
        }

        return $found;
    }

    /**
     * The front end's own files and the shared components it uses.
     *
     * @return list<string>
     */
    private static function interfaceFiles(string $base): array
    {
        return [
            ...self::files($base.'/resources/js', ['ts', 'tsx'], self::NOT_INTERFACE),
            ...self::files(dirname($base).'/packages/ui/src', ['ts', 'tsx'], self::NOT_INTERFACE),
            // The counter app's screens (ADR 0047) use the same lang/hi.json.
            ...self::files(dirname($base).'/counter/src', ['ts', 'tsx'], self::NOT_INTERFACE),
        ];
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
