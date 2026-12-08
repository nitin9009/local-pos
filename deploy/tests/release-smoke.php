<?php

/*
 * Boots an unpacked release archive and checks what only a packaged release
 * can get wrong (CI job "Release package", ADR 0013, ADR 0019):
 *  - Hindi resolves, from lang/hi.json and from lang/hi/*.php;
 *  - the Vite manifest has the application entry, and the preloaded font ships;
 *  - routes and the permission catalogue load.
 *
 * Usage: php deploy/tests/release-smoke.php <unpacked-release-dir>
 * The directory needs a .env (APP_KEY) and a writable storage/ first.
 */

declare(strict_types=1);

$dir = $argv[1] ?? '';

if ($dir === '' || ! is_dir($dir)) {
    fwrite(STDERR, "usage: php release-smoke.php <unpacked-release-dir>\n");
    exit(2);
}

$dir = realpath($dir);
chdir($dir);

require $dir.'/vendor/autoload.php';
$app = require $dir.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$failures = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$failures): void {
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail === '' ? '' : " ({$detail})");
    if (! $ok) {
        $failures[] = $name;
    }
};
$isHindi = fn (mixed $text): bool => is_string($text) && preg_match('/\p{Devanagari}/u', $text) === 1;

$check('REVISION is packaged', is_file($dir.'/REVISION'));

app()->setLocale('hi');

$json = __('Log in');
$check('lang/hi.json resolves', $isHindi($json), (string) $json);

$validation = __('validation.required', ['attribute' => 'email']);
$check('lang/hi/validation.php resolves', $isHindi($validation), (string) $validation);

$auth = __('auth.failed');
$check('lang/hi/auth.php resolves', $isHindi($auth), (string) $auth);

app()->setLocale('en');
$check('English stays English', __('Log in') === 'Log in');

$manifest = json_decode((string) @file_get_contents($dir.'/public/build/manifest.json'), true);
$check('the Vite manifest has the app entry', is_array($manifest) && isset($manifest['resources/js/app.tsx']));

// ADR 0019: the regular weight is preloaded from its built URL, and that file ships.
$fonts = app(App\Support\FontPreload::class)->urls();
$fontPath = $fonts === [] ? '' : (string) parse_url($fonts[0], PHP_URL_PATH);
$check('the preloaded font resolves and ships', count($fonts) === 1 && str_ends_with($fontPath, '.woff2') && is_file($dir.'/public'.$fontPath), $fontPath);

$check('routes load', app('router')->has(['login', 'dashboard', 'locale.update', 'api.v1.devices.token']));

$catalogue = app(App\Authorization\PermissionCatalogue::class);
$check('the permission catalogue is well formed', $catalogue->problems() === [] && $catalogue->tenantKeys() !== []);

if ($failures !== []) {
    fwrite(STDERR, 'release smoke test failed: '.implode('; ', $failures)."\n");
    exit(1);
}

echo "release smoke test passed\n";
