<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Wrong-password limits. Only failures count, so a class logging in at
     * once from the centre's Wi-Fi never trips anything.
     *
     *   pair:    one username from one IP — someone who forgot a password.
     *   ip:      one IP across any usernames — one machine sweeping accounts.
     *   account: one username from any IPs — many machines on one account.
     *
     * [max wrong attempts, window in seconds]
     */
    private const LIMITS = [
        'pair' => [5, 15 * 60],
        'ip' => [30, 15 * 60],
        'account' => [20, 60 * 60],
    ];

    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $credentials = [
            'username' => $this->input('username'),
            'password' => $this->input('password'),
            'is_active' => true,
        ];

        if (! Auth::attempt($credentials)) {
            foreach ($this->throttleKeys() as $name => $key) {
                RateLimiter::hit($key, self::LIMITS[$name][1]);
            }

            throw ValidationException::withMessages([
                'username' => __('These credentials do not match our records.'),
            ]);
        }

        // The person got in, so the failures on this account were theirs.
        // The IP count is left alone: clearing it on any success would let
        // someone reset it by signing in to an account of their own.
        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->throttleKeys()['account']);
    }

    protected function ensureIsNotRateLimited(): void
    {
        foreach ($this->throttleKeys() as $name => $key) {
            if (! RateLimiter::tooManyAttempts($key, self::LIMITS[$name][0])) {
                continue;
            }

            event(new Lockout($this));

            $seconds = RateLimiter::availableIn($key);

            throw ValidationException::withMessages([
                'username' => __('Too many login attempts. Please try again in :minutes minutes.', [
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }
    }

    /** The username-and-IP key, as before; kept public for anything that clears it. */
    public function throttleKey(): string
    {
        return $this->throttleKeys()['pair'];
    }

    /** @return array<string, string> */
    private function throttleKeys(): array
    {
        $username = Str::transliterate(Str::lower((string) $this->input('username')));

        return [
            'pair' => $username.'|'.$this->ip(),
            'ip' => 'login-ip|'.$this->ip(),
            'account' => self::accountKey($username),
        ];
    }

    private static function accountKey(string $username): string
    {
        return 'login-account|'.Str::transliterate(Str::lower($username));
    }

    /**
     * Lift the any-IP lock on an account. Called when an admin sets a new
     * password, so a student locked out by someone else's guessing can get
     * back in without waiting out the hour.
     */
    public static function clearAccountLock(string $username): void
    {
        RateLimiter::clear(self::accountKey($username));
    }
}
