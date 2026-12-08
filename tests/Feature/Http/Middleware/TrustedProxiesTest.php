<?php

namespace Tests\Feature\Http\Middleware;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Trusted proxy handling in bootstrap/app.php: behind a TLS-terminating proxy
 * (Render) only X-Forwarded-Proto is trusted, and only from the proxies in
 * config/trustedproxy.php (TRUSTED_PROXIES). With none configured, as in the
 * local lab, forwarded headers are ignored.
 */
class TrustedProxiesTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_no_proxy_is_trusted_by_default(): void
    {
        $this->assertNull(config('trustedproxy.proxies'));
    }

    public function test_forwarded_https_is_ignored_when_no_proxy_is_trusted(): void
    {
        $response = $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get(route('dashboard'));

        $this->assertSame($this->appUrl('http', '/login'), $response->headers->get('Location'));
    }

    public function test_redirects_use_https_behind_a_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $response = $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get(route('dashboard'));

        $this->assertSame($this->appUrl('https', '/login'), $response->headers->get('Location'));
    }

    public function test_form_and_asset_urls_use_https_behind_a_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $response = $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get(route('login'));

        $response->assertOk()
            ->assertSee('action="'.$this->appUrl('https', '/login').'"', false)
            ->assertSee('href="'.$this->appUrl('https', '/images/branding/sqliguard-mark.png').'"', false)
            ->assertDontSee($this->appUrl('http', '/'), false);
    }

    public function test_plain_http_from_a_trusted_proxy_stays_http(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $response = $this->withHeaders(['X-Forwarded-Proto' => 'http'])->get(route('dashboard'));

        $this->assertSame($this->appUrl('http', '/login'), $response->headers->get('Location'));
    }

    public function test_forwarded_host_is_ignored_even_from_a_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $response = $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'attacker.example',
        ])->get(route('dashboard'));

        $this->assertSame($this->appUrl('https', '/login'), $response->headers->get('Location'));
    }

    public function test_forwarded_for_cannot_bypass_the_login_throttle_behind_a_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '*']);
        $this->freezeTime();
        $user = User::factory()->create(['password' => 'Valid-Lab-Pass-42!']);

        foreach (range(1, 5) as $attempt) {
            $this->withHeaders(['X-Forwarded-For' => "198.51.100.{$attempt}"])
                ->post(route('login.store'), ['email' => $user->email, 'password' => 'Wrong-Pass-42!']);
        }

        $response = $this->withHeaders(['X-Forwarded-For' => '198.51.100.99'])
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'Valid-Lab-Pass-42!']);

        $response->assertSessionHasErrors(['email' => 'Too many login attempts. Please try again in 60 seconds.']);
        $this->assertGuest();
    }

    /**
     * The test application's URL (host and port from app.url) with the given scheme.
     */
    private function appUrl(string $scheme, string $path): string
    {
        $root = parse_url((string) config('app.url'));
        $port = isset($root['port']) ? ':'.$root['port'] : '';

        return $scheme.'://'.$root['host'].$port.$path;
    }
}
