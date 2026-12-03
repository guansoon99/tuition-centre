<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Wrong-password limits on top of the old one-username-one-IP lock: 30 per
 * IP across any usernames (15 min) and 20 per account across any IPs (1 h).
 * Only failures count.
 */
class LoginLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }
    }

    private function student(string $username): User
    {
        $user = User::factory()->create(['username' => $username, 'password' => 'right123']);
        $user->assignRole('student');

        return $user;
    }

    private function attempt(string $username, string $password, string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['username' => $username, 'password' => $password]);
    }

    public function test_one_ip_sweeping_many_usernames_is_stopped_at_30(): void
    {
        $this->student('victim');

        // 30 wrong guesses spread over 10 usernames: never 5 on any one.
        for ($i = 0; $i < 30; $i++) {
            $this->attempt('user'.($i % 10), 'nope', '10.0.0.1');
        }

        // Now even a right password for a fresh account from that IP waits.
        $this->attempt('victim', 'right123', '10.0.0.1')
            ->assertSessionHasErrors(['username' => 'Too many login attempts. Please try again in 15 minutes.']);
        $this->assertGuest();

        // Another IP is unaffected.
        $this->attempt('victim', 'right123', '10.0.0.2')->assertRedirect('/');
    }

    public function test_one_account_guessed_from_many_ips_is_stopped_at_20(): void
    {
        $this->student('target');

        // 4 guesses from each of 5 IPs: never 5 from any one.
        for ($i = 0; $i < 20; $i++) {
            $this->attempt('target', 'nope', '10.1.0.'.intdiv($i, 4));
        }

        $this->attempt('target', 'right123', '10.9.9.9')
            ->assertSessionHasErrors(['username' => 'Too many login attempts. Please try again in 60 minutes.']);
        $this->assertGuest();
    }

    public function test_successful_logins_never_count(): void
    {
        // A class of 40 signing in from the centre's one Wi-Fi address.
        for ($i = 0; $i < 40; $i++) {
            $this->student('pupil'.$i);
            $this->attempt('pupil'.$i, 'right123', '10.2.0.1')->assertRedirect('/');
            $this->post('/logout');
        }

        $this->assertFalse(RateLimiter::tooManyAttempts('login-ip|10.2.0.1', 30));
    }

    public function test_an_admin_setting_a_new_password_lifts_the_account_lock(): void
    {
        $student = $this->student('locked');
        for ($i = 0; $i < 20; $i++) {
            $this->attempt('locked', 'nope', '10.3.0.'.intdiv($i, 4));
        }

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin)->patch(route('users.update', $student), [
            'name' => $student->name,
            'username' => 'locked',
            'role' => 'student',
            'password' => 'fresh456',
            'password_confirmation' => 'fresh456',
        ])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->attempt('locked', 'fresh456', '10.3.9.9')->assertRedirect('/');
    }
}
