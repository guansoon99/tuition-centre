<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> directive => sources */
    private function policy(string $header = 'Content-Security-Policy'): array
    {
        $raw = (string) $this->get('/login')->assertOk()->headers->get($header);
        $this->assertNotSame('', $raw, "{$header} missing");

        $out = [];
        foreach (explode(';', $raw) as $part) {
            $bits = explode(' ', trim($part), 2);
            $out[$bits[0]] = $bits[1] ?? '';
        }

        return $out;
    }

    public function test_the_protections_that_matter_are_in_the_policy(): void
    {
        $p = $this->policy();

        $this->assertSame("'self'", $p['default-src']);
        $this->assertSame("'none'", $p['object-src']);
        $this->assertSame("'self'", $p['base-uri']);
        $this->assertSame("'self'", $p['form-action']);
        $this->assertSame("'self'", $p['frame-ancestors']);
        // No other site's scripts, and nowhere else to send data to.
        // Named sites only: never the blanket "any https site" source.
        $this->assertNotContains('https:', explode(' ', $p['script-src']));
        $this->assertStringNotContainsString('*', $p['script-src'].$p['connect-src']);
        $this->assertSame('/api/csp-report', $p['report-uri']);
    }

    /** Cloudflare inserts its analytics beacon into proxied pages; blocking it stops the visit counts. */
    public function test_cloudflare_web_analytics_is_allowed(): void
    {
        $p = $this->policy();

        $this->assertStringContainsString('https://static.cloudflareinsights.com', $p['script-src']);
        $this->assertStringContainsString('https://cloudflareinsights.com', $p['connect-src']);
    }

    /** Uploads PUT to R2 and video / PDFs load from it: its host must be allowed. */
    public function test_the_r2_endpoint_is_allowed_where_the_browser_uses_it(): void
    {
        config([
            'filesystems.disks.r2.endpoint' => 'https://abc123.r2.cloudflarestorage.com',
            'filesystems.disks.r2_public.url' => 'https://media.example.test/some/path',
        ]);

        $p = $this->policy();

        foreach (['connect-src', 'media-src', 'frame-src'] as $directive) {
            $this->assertStringContainsString('https://abc123.r2.cloudflarestorage.com', $p[$directive]);
            $this->assertStringContainsString('https://media.example.test', $p[$directive]);
            $this->assertStringNotContainsString('/some/path', $p[$directive]);
        }
    }

    public function test_report_mode_only_reports(): void
    {
        config(['app.csp' => 'report']);

        $this->get('/login')->assertHeaderMissing('Content-Security-Policy');
        $this->assertArrayHasKey('object-src', $this->policy('Content-Security-Policy-Report-Only'));
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['app.csp' => 'off']);

        $this->get('/login')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    /** object-src 'none' on a PDF stops Chrome's built-in viewer. */
    public function test_files_are_left_without_a_policy(): void
    {
        Route::get('/_csp-pdf', fn () => response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']));

        $this->get('/_csp-pdf')
            ->assertOk()
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_violation_report_is_logged(): void
    {
        Log::spy();

        $this->call('POST', '/api/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
            'csp-report' => [
                'document-uri' => 'https://www.osterqin.com/courses/1',
                'violated-directive' => 'script-src-elem',
                'blocked-uri' => 'https://evil.example/x.js',
            ],
        ]))->assertNoContent();

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn ($message, $context) => $context['blocked'] === 'https://evil.example/x.js'
                && $context['directive'] === 'script-src-elem'
        );
    }

    public function test_extension_noise_and_junk_are_not_logged(): void
    {
        Log::spy();

        $send = fn (string $body) => $this->call('POST', '/api/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $body)
            ->assertNoContent();

        $send(json_encode(['csp-report' => ['blocked-uri' => 'chrome-extension://abcdef/inject.js']]));
        $send('not json');
        $send(json_encode(['csp-report' => ['blocked-uri' => str_repeat('a', 9000)]]));

        Log::shouldNotHaveReceived('warning');
    }
}
