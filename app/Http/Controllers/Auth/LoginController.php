<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();
        $request->session()->regenerate();

        $user = Auth::user();
        $user->increment('login_count', 1, ['last_login_at' => now()]);

        // Single-session-per-account: invalidate any other active sessions for this user.
        // AuthenticateSession middleware (registered in Kernel) catches the mismatch on
        // the other devices' next request and redirects them to /login.
        Auth::logoutOtherDevices($request->input('password'));

        // That re-hashed the password, but login() already put the old hash's
        // fingerprint in this session (Laravel 13.3x+), so AuthenticateSession
        // would end this session too on its next request. Keep this one.
        $request->session()->put(
            'password_hash_'.Auth::getDefaultDriver(),
            Auth::guard()->hashPasswordForCookie($user->getAuthPassword()),
        );

        return redirect()->intended('/');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
