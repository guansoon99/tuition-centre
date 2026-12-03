<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response headers the browser uses to constrain the page.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Stop the browser second-guessing Content-Type. Matters most for the
        // file endpoints, which hand back whatever a teacher or student
        // uploaded — sniffing could turn a stored file into a script.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Clickjacking: the app is never framed by anything, including itself
        // across origins.
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        // Send the full URL only to ourselves. Course and material paths carry
        // ids that outside sites have no reason to receive as a Referer.
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // HTTPS only. Sending it over plain HTTP has no effect anyway, and the
        // guard keeps a locally served HTTP page from pinning the browser.
        // One year, without includeSubDomains or preload — both are hard to
        // walk back and neither is wanted until a domain is actually settled.
        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        $this->contentSecurityPolicy($response);

        return $response;
    }

    /**
     * A second line of defence behind HtmlSanitizer, not a replacement for it.
     *
     * What it does NOT do: stop a script written inline into a page. Alpine's
     * x-data / @click attributes and the inline onsubmit="confirm(...)"
     * handlers need 'unsafe-inline', and Alpine's expression evaluator needs
     * 'unsafe-eval'. Closing that needs Alpine's CSP build and every inline
     * handler moved into JS files: a larger piece of work.
     *
     * What it does do, if something ever gets a script onto a page:
     *   - no scripts from another site (script-src)
     *   - no sending data to another site with fetch/XHR (connect-src) —
     *     only this site and our R2 storage, which the uploads PUT to
     *   - no <form> that posts somewhere else, e.g. a fake login form
     *     collecting passwords (form-action)
     *   - no <base> tag rewriting where every relative link goes (base-uri)
     *   - no plugins (object-src), no framing by other sites (frame-ancestors)
     *
     * Images may come from any https site: teachers paste pictures from the
     * web into materials. Video, the PDF viewer and uploads use our R2
     * storage, whose host is read from the disk config.
     *
     * HTML pages only. A PDF or image served straight from here does not need
     * it, and object-src 'none' on a PDF stops Chrome's built-in viewer.
     */
    private function contentSecurityPolicy(Response $response): void
    {
        $mode = config('app.csp', 'enforce');

        if ($mode === 'off' || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return;
        }

        $storage = $this->storageOrigins();
        $dev = $this->viteDevOrigins();

        // Cloudflare Web Analytics: Cloudflare inserts its beacon script into
        // the pages it proxies, and the beacon reports the visit back. The
        // first production deploy of this policy blocked it, which stops the
        // visitor counts in the Cloudflare dashboard.
        $analyticsScript = 'https://static.cloudflareinsights.com';
        $analyticsReport = 'https://cloudflareinsights.com';

        $policy = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'unsafe-inline'", "'unsafe-eval'", $analyticsScript, ...$dev['http']],
            'style-src' => ["'self'", "'unsafe-inline'", ...$dev['http']],
            'img-src' => ["'self'", 'data:', 'blob:', 'https:'],
            'font-src' => ["'self'", 'data:'],
            'media-src' => ["'self'", 'blob:', ...$storage],
            'connect-src' => ["'self'", $analyticsReport, ...$storage, ...$dev['http'], ...$dev['ws']],
            'frame-src' => ["'self'", ...$storage],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'self'"],
            'report-uri' => ['/api/csp-report'],
        ];

        $header = implode('; ', array_map(
            fn (string $directive, array $sources) => $directive.' '.implode(' ', array_unique($sources)),
            array_keys($policy),
            $policy,
        ));

        $response->headers->set(
            $mode === 'report' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy',
            $header,
        );
    }

    /**
     * Origins of the S3-type disks (R2): the presigned URLs the browser loads
     * video and PDFs from, and uploads straight to.
     *
     * @return array<int, string>
     */
    private function storageOrigins(): array
    {
        $origins = [];

        foreach (config('filesystems.disks', []) as $disk) {
            if (($disk['driver'] ?? null) !== 's3') {
                continue;
            }
            foreach ([$disk['endpoint'] ?? null, $disk['url'] ?? null] as $url) {
                if ($origin = $this->origin($url)) {
                    $origins[] = $origin;
                }
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * `npm run dev` serves scripts and hot reload from its own port. Only when
     * public/hot exists, which it never does on a server.
     *
     * @return array{http: array<int, string>, ws: array<int, string>}
     */
    private function viteDevOrigins(): array
    {
        if (! Vite::isRunningHot()) {
            return ['http' => [], 'ws' => []];
        }

        $origin = $this->origin(trim((string) file_get_contents(Vite::hotFile())));

        return $origin === null
            ? ['http' => [], 'ws' => []]
            : ['http' => [$origin], 'ws' => [preg_replace('/^http/', 'ws', $origin)]];
    }

    private function origin(?string $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[')
            ? '['.$parts['host'].']'
            : $parts['host'];

        return strtolower($parts['scheme']).'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
