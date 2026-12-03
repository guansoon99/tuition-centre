<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts as Middleware;

/**
 * Answer only to our own host names.
 *
 * Every link and form action the app prints is built from the host the
 * request claims. Without this, a request sent with someone else's host name
 * got pages whose links pointed there: the login form posted to the other
 * domain. Nothing an attacker can make a student's browser send would do
 * that, but a cache in between (Cloudflare) could store such a page and hand
 * it to everyone, and password reset or other emailed links built during
 * that request would carry the other domain too.
 *
 * Trusted: the host in APP_URL and its www / non-www twin, because
 * production answers on both (nginx serves osterqin.com and
 * www.osterqin.com alike). Anything else is refused (400) before the app runs.
 * Staging, reached by bare IP, trusts exactly that IP.
 *
 * The framework skips this when APP_ENV=local and in the test suite, so
 * local development on localhost / 127.0.0.1 keeps working.
 */
class TrustHosts extends Middleware
{
    /**
     * @return array<int, string>
     */
    public function hosts(): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return [];
        }

        $host = strtolower($host);
        $hosts = [$host];

        // An IP has no www twin.
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $hosts[] = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;
        }

        return array_map(fn (string $h) => '^'.preg_quote($h).'$', $hosts);
    }
}
