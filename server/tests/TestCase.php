<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * Passwords the fake breach service reports as breached.
     *
     * @var list<string>
     */
    private array $breachedPasswords = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Front-end assets are built in the separate frontend CI job, so the
        // backend tests render pages without the Vite manifest.
        $this->withoutVite();

        // Tests never reach the real Have I Been Pwned API, or any other host.
        Http::preventStrayRequests();
        Http::fake([
            'api.pwnedpasswords.com/range/*' => fn (Request $request) => Http::response($this->breachResponse($request)),
        ]);
    }

    /**
     * Makes the fake breach service report $password as breached.
     */
    protected function markPasswordAsBreached(string $password): void
    {
        $this->breachedPasswords[] = $password;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * The k-anonymity range response: SHA-1 suffixes that share the prefix.
     */
    private function breachResponse(Request $request): string
    {
        $prefix = strtoupper(substr($request->url(), -5));
        $lines = [];

        foreach ($this->breachedPasswords as $password) {
            $hash = strtoupper(sha1($password));
            if (str_starts_with($hash, $prefix)) {
                $lines[] = substr($hash, 5).':42';
            }
        }

        return implode("\r\n", $lines);
    }
}
