<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Where browsers report what the Content-Security-Policy blocked.
 *
 * Two uses: after a deploy, a page the policy broke shows up here before a
 * teacher reports it; and an injected script that was stopped leaves a trace.
 *
 * Anyone can post here, so it trusts nothing: the body is capped, each field
 * is cut short, and the api throttle (60 a minute per address) limits how
 * much log one sender can write. Browser extensions trip the policy all the
 * time on pages they inject into; those are dropped as noise.
 */
class CspReportController extends Controller
{
    private const MAX_BODY_BYTES = 8192;

    public function __invoke(Request $request): Response
    {
        $body = $request->getContent();

        if (strlen($body) > self::MAX_BODY_BYTES) {
            return response()->noContent();
        }

        $report = json_decode($body, true)['csp-report'] ?? null;

        if (! is_array($report)) {
            return response()->noContent();
        }

        $blocked = (string) ($report['blocked-uri'] ?? '');
        $source = (string) ($report['source-file'] ?? '');

        $extension = '/^(chrome|moz|safari|safari-web)-extension:/';
        if (preg_match($extension, $blocked) || preg_match($extension, $source)) {
            return response()->noContent();
        }

        $field = fn (string $key) => Str::limit((string) ($report[$key] ?? ''), 300);

        Log::warning('Content-Security-Policy blocked something', [
            'page' => $field('document-uri'),
            'directive' => $field('violated-directive'),
            'blocked' => $field('blocked-uri'),
            'source' => $field('source-file'),
            'line' => (int) ($report['line-number'] ?? 0),
            'sample' => $field('script-sample'),
            'ip' => $request->ip(),
        ]);

        return response()->noContent();
    }
}
