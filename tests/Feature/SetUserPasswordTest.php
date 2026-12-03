<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetUserPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_sets_the_password_typed_twice(): void
    {
        $user = User::factory()->create(['username' => 'admin', 'plain_password' => 'old123']);

        $this->artisan('users:set-password admin')
            ->expectsQuestion('New password for admin', 'brand-new-pw')
            ->expectsQuestion('Type it again', 'brand-new-pw')
            ->expectsOutputToContain('Password set for admin')
            ->assertSuccessful();

        $user->refresh();
        $this->assertTrue(Hash::check('brand-new-pw', $user->password));
        $this->assertNull($user->plain_password);
    }

    public function test_a_mismatch_changes_nothing(): void
    {
        $user = User::factory()->create(['username' => 'admin', 'password' => 'keep-this']);

        $this->artisan('users:set-password admin')
            ->expectsQuestion('New password for admin', 'first-try')
            ->expectsQuestion('Type it again', 'second-try')
            ->assertFailed();

        $this->assertTrue(Hash::check('keep-this', $user->fresh()->password));
    }

    public function test_an_unknown_username_is_refused(): void
    {
        $this->artisan('users:set-password nobody')->assertFailed();
    }
}
