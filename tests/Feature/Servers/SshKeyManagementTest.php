<?php

namespace Tests\Feature\Servers;

use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use phpseclib4\Crypt\Common\PrivateKey;
use phpseclib4\Crypt\EC;
use phpseclib4\Crypt\PublicKeyLoader;
use Tests\TestCase;

class SshKeyManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_valid_key_is_stored_encrypted_with_its_public_key_and_fingerprint(): void
    {
        $user = User::factory()->create();
        $private = EC::createKey('Ed25519');

        $this->actingAs($user)->post('/ssh-keys', [
            'name' => 'laptop',
            'private_key' => $private->toString('OpenSSH'),
        ])->assertRedirect('/ssh-keys');

        $key = SshKey::sole();
        $this->assertSame('SHA256:'.$private->getPublicKey()->getFingerprint('sha256'), $key->fingerprint);
        $this->assertStringStartsWith('ssh-ed25519 ', $key->public_key);

        // In the database it's ciphertext, not the key...
        $raw = DB::table('ssh_keys')->value('private_key');
        $this->assertStringNotContainsString('PRIVATE KEY', $raw);
        // ...but through the model (encrypted cast) we get the real key back.
        $this->assertStringContainsString('BEGIN OPENSSH PRIVATE KEY', $key->private_key);
    }

    public function test_validation_errors_return_to_the_page_after_inertia_navigation(): void
    {
        $user = User::factory()->create();
        $inertia = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];

        // Navigate like the Vue app does (XHR visits, no Referer header): dashboard → ssh-keys.
        $this->actingAs($user)->get('/dashboard', $inertia);
        $this->actingAs($user)->get('/ssh-keys', $inertia);

        // Invalid submit: must land back on /ssh-keys (config inertia.store_previous_url).
        $this->actingAs($user)->post('/ssh-keys', ['name' => 'x', 'private_key' => 'nope'], $inertia)
            ->assertRedirect('/ssh-keys')
            ->assertSessionHasErrors('private_key');
    }

    public function test_garbage_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/ssh-keys', ['name' => 'x', 'private_key' => 'ssh-ed25519 AAAA... (this is a PUBLIC key)'])
            ->assertSessionHasErrors('private_key');

        $this->assertSame(0, SshKey::count());
    }

    public function test_a_passphrase_is_used_once_then_thrown_away(): void
    {
        $user = User::factory()->create();
        // rounds: 1 keeps the test fast. Real keys use 16+ bcrypt rounds (3-6s each in pure PHP).
        $encrypted = EC::createKey('Ed25519')->withPassword('correct horse')->toString('OpenSSH', ['rounds' => 1]);

        $this->actingAs($user)->post('/ssh-keys', ['name' => 'a', 'private_key' => $encrypted])
            ->assertSessionHasErrors(['passphrase' => 'This key is protected with a passphrase. Enter it below.']);

        $this->actingAs($user)->post('/ssh-keys', ['name' => 'a', 'private_key' => $encrypted, 'passphrase' => 'wrong'])
            ->assertSessionHasErrors('passphrase');

        $this->actingAs($user)->post('/ssh-keys', ['name' => 'a', 'private_key' => $encrypted, 'passphrase' => 'correct horse'])
            ->assertSessionHasNoErrors();

        // Stored key loads WITHOUT a passphrase (it was removed), and no passphrase column exists.
        $this->assertInstanceOf(PrivateKey::class, PublicKeyLoader::loadPrivateKey(SshKey::sole()->private_key));
        $this->assertFalse(Schema::hasColumn('ssh_keys', 'passphrase'));
    }

    public function test_the_key_list_never_contains_private_keys(): void
    {
        $key = SshKey::factory()->create();

        $response = $this->actingAs($key->user)->get('/ssh-keys')
            ->assertInertia(fn (Assert $page) => $page
                ->component('SshKeys/Index')
                ->where('keys.0.fingerprint', $key->fingerprint)
                ->missing('keys.0.private_key')
            );

        // JSON escapes "/" as "\/", so search the raw HTML only for a marker without slashes.
        $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
    }

    public function test_a_key_in_use_cannot_be_deleted(): void
    {
        $server = Server::factory()->create();

        $this->actingAs($server->user)->delete("/ssh-keys/{$server->ssh_key_id}");

        $this->assertModelExists($server->sshKey);
    }

    public function test_you_cannot_delete_another_users_key(): void
    {
        $key = SshKey::factory()->create();

        $this->actingAs(User::factory()->create())->delete("/ssh-keys/{$key->id}")->assertForbidden();
        $this->assertModelExists($key);
    }
}
