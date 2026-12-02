<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Pins\PinPeppers;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /up: used by the deploy workflow after each release switch.
 *
 * Reports the release that is actually being served, so the deploy can tell
 * a new release apart from an old one still held in OPcache (H5), and whether
 * the database answers. It never reveals error details: failures are logged.
 */
final class HealthController
{
    public function __invoke(PinPeppers $peppers): JsonResponse
    {
        $database = 'ok';

        try {
            DB::select('SELECT 1');
        } catch (Throwable $e) {
            $database = 'fail';
            Log::error('Health check: database unreachable', ['exception' => $e::class]);
        }

        // Without its current pepper no cashier can sign in (ADR 0023): fail,
        // so the deploy's health gate rolls the release back.
        $pins = $peppers->hasCurrent() ? 'ok' : 'fail';
        if ($pins === 'fail') {
            Log::critical('Health check: the current PIN pepper is missing or too short');
        }

        $healthy = $database === 'ok' && $pins === 'ok';

        return response()->json([
            'status' => $healthy ? 'ok' : 'fail',
            'release' => self::release(),
            'database' => $database,
            'pins' => $pins,
        ], $healthy ? 200 : 503, [
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The git SHA written to REVISION when the release is packaged in CI.
     */
    public static function release(): string
    {
        $file = base_path('REVISION');

        if (! is_file($file)) {
            return 'dev';
        }

        $sha = trim((string) file_get_contents($file));

        return preg_match('/^[0-9a-f]{7,40}$/', $sha) === 1 ? $sha : 'unknown';
    }
}
