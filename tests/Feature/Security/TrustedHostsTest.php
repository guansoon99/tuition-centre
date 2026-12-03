<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\TrustHosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * The app answers only to its own host names, and a forwarded host header
 * cannot change the links it prints.
 *
 * The framework turns TrustHosts off in the test suite, so these bind a copy
 * that stays on.
 */
class TrustedHostsTest extends TestCase
{
    use RefreshDatabase;

    private const EDGE = '104.16.1.1'; // a Cloudflare edge

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://www.osterqin.com']);

        $this->app->bind(TrustHosts::class, fn ($app) => new class($app) extends TrustHosts
        {
            protected function shouldSpecifyTrustedHosts()
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        // Static on the Request class: would leak into later tests.
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    private function loginPageFor(string $host, array $headers = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::EDGE])
            ->withHeaders($headers)
            ->get("https://{$host}/login");
    }

    public function test_both_production_names_are_answered(): void
    {
        $this->loginPageFor('www.osterqin.com')->assertOk();
        $this->loginPageFor('osterqin.com')->assertOk();
    }

    public function test_another_host_name_gets_nothing(): void
    {
        $this->loginPageFor('evil.example')->assertBadRequest();
        $this->loginPageFor('osterqin.com.evil.example')->assertBadRequest();
        $this->loginPageFor('evilosterqin.com')->assertBadRequest();
    }

    /**
     * Cloudflare passes X-Forwarded-Host through from the caller. It used to
     * be believed, and the login form then posted to the caller's domain.
     */
    public function test_a_forwarded_host_from_cloudflare_does_not_change_links(): void
    {
        config(['trustedproxy.proxies' => 'cloudflare']);

        $response = $this->loginPageFor('www.osterqin.com', [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Port' => '8443',
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        $response->assertDontSee('evil.example');
        $response->assertDontSee(':8443');
        $response->assertSee('action="https://www.osterqin.com/login"', false);
    }

    public function test_staging_by_ip_trusts_exactly_that_ip(): void
    {
        config(['app.url' => 'http://135.181.95.15']);

        $this->assertSame(['^135\.181\.95\.15$'], (new TrustHosts($this->app))->hosts());
    }

    public function test_a_bare_domain_app_url_also_trusts_www(): void
    {
        config(['app.url' => 'https://osterqin.com']);

        $this->assertSame(['^osterqin\.com$', '^www\.osterqin\.com$'], (new TrustHosts($this->app))->hosts());
    }
}
