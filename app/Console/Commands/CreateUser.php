<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Servio has no public registration page, so this is how accounts are made:
 *   php artisan servio:user
 *
 * Running it again with an existing email resets that user's password
 * (your "forgot password" for a panel that has no email setup).
 */
#[Signature('servio:user {--name= : Display name} {--email= : Login email}')]
#[Description('Create a Servio user, or reset the password of an existing one')]
class CreateUser extends Command
{
    public function handle(): int
    {
        $email = $this->option('email') ?: text(
            label: 'Email',
            required: true,
            validate: fn (string $value) => filter_var($value, FILTER_VALIDATE_EMAIL) ? null : 'Enter a valid email address.',
        );

        $user = User::where('email', $email)->first();

        if ($user && ! confirm("{$email} already exists. Reset its password?", default: false)) {
            return self::SUCCESS;
        }

        $name = $user?->name ?? ($this->option('name') ?: text(label: 'Name', required: true));

        // Deliberately NOT a --password option: it would be saved in your shell history.
        // password() hides the typing.
        $password = password(
            label: 'Password',
            required: true,
            validate: fn (string $value) => strlen($value) < 12 ? 'Use at least 12 characters: this account controls your servers.' : null,
        );

        // The 'hashed' cast on User::$password bcrypt-hashes it automatically on save.
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => $password],
        );

        $this->components->info(
            ($user->wasRecentlyCreated ? 'Created' : 'Updated')." user {$user->email}. Log in at ".route('login')
        );

        return self::SUCCESS;
    }
}
