<?php

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Deliberately empty. The app is server-rendered Blade and has no API
| surface; the only route here was the skeleton's /api/user behind
| auth:sanctum, which went when Sanctum was removed during the Laravel 13
| upgrade. Sanctum was never used — no tokens were ever issued, and its
| stateful middleware sat commented out.
|
| RouteServiceProvider still loads this file, so anything added here is
| served under the /api prefix with the `api` middleware group.
|
*/

use App\Http\Controllers\CspReportController;
use Illuminate\Support\Facades\Route;

// Browsers post Content-Security-Policy violations here (report-uri in
// SecurityHeaders). No session or CSRF in this group, which is what a
// browser-sent report needs.
Route::post('/csp-report', CspReportController::class)->name('csp-report');
