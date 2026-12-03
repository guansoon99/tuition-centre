<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Models\SiteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function show(): View
    {
        return view('account.show');
    }

    public function updatePassword(UpdatePasswordRequest $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasRole('student') && ! SiteSettings::current()->students_can_change_password) {
            abort(403, 'Password changes are disabled for students.');
        }

        // Self-service password change. The stored copy of the issued
        // password is cleared, not replaced: a password the student chose
        // themselves may be one they use elsewhere, and staff must not be
        // able to read it. An admin can still set a new one if it's forgotten.
        $user->forceFill([
            'password' => $request->input('password'),
            'plain_password' => null,
        ])->save();

        return redirect()->route('account.show')->with('status', 'Password updated.');
    }
}
