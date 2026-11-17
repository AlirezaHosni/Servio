<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateUserCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_user_with_a_hashed_password(): void
    {
        $this->artisan('servio:user', ['--name' => 'Alireza', '--email' => 'admin@servio.test'])
            ->expectsQuestion('Password', 'a-long-enough-password')
            ->assertSuccessful();

        $user = User::where('email', 'admin@servio.test')->firstOrFail();

        $this->assertNotSame('a-long-enough-password', $user->password); // stored hashed
        $this->assertTrue(Hash::check('a-long-enough-password', $user->password));
    }

    public function test_it_resets_the_password_of_an_existing_user(): void
    {
        $user = User::factory()->create(['email' => 'admin@servio.test']);

        $this->artisan('servio:user', ['--email' => 'admin@servio.test'])
            ->expectsConfirmation('admin@servio.test already exists. Reset its password?', 'yes')
            ->expectsQuestion('Password', 'a-brand-new-password')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('a-brand-new-password', $user->fresh()->password));
        $this->assertSame(1, User::count());
    }
}
