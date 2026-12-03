<?php

namespace App\Console\Commands;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Console\Command;

use function Laravel\Prompts\password;

/**
 * Set an account's password from the server's command line, typed hidden.
 *
 * For the case the web pages cannot cover: nobody can log in yet (a fresh
 * database with one admin account), or the only admin has forgotten their
 * password. Run it in an interactive terminal:
 *
 *     ssh -t root@<server> "cd /var/www/tuition && sudo -u www-data php artisan users:set-password admin"
 *
 * The password never appears on screen, in shell history or in the command.
 */
class SetUserPassword extends Command
{
    protected $signature = 'users:set-password {username : The account to set the password for}';

    protected $description = 'Set an account password, typed hidden at the prompt';

    public function handle(): int
    {
        $user = User::where('username', $this->argument('username'))->first();

        if (! $user) {
            $this->error('No account with that username.');

            return self::FAILURE;
        }

        $password = password(
            label: "New password for {$user->username}",
            required: true,
            validate: fn (string $value) => mb_strlen($value) < 6 ? 'At least 6 characters.' : null,
        );

        $again = password(label: 'Type it again', required: true);

        if (! hash_equals($password, $again)) {
            $this->error('The two passwords do not match. Nothing changed.');

            return self::FAILURE;
        }

        $user->password = $password;
        // An issued student password shown to admins no longer applies.
        $user->plain_password = null;
        $user->save();

        LoginRequest::clearAccountLock($user->username);

        $this->info("Password set for {$user->username}.");

        return self::SUCCESS;
    }
}
