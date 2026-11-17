<?php

namespace Tests\Feature\Servers;

use App\Enums\ServerStatus;
use App\Jobs\TestServerConnection;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ServerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_adding_a_server_queues_a_connection_test(): void
    {
        Queue::fake(); // record dispatched jobs instead of running them
        $user = User::factory()->create();
        $key = SshKey::factory()->for($user)->create();

        $this->actingAs($user)->post('/servers', [
            'name' => 'production-1',
            'ip_address' => '203.0.113.10',
            'ssh_port' => 22,
            'ssh_user' => 'root',
            'ssh_key_id' => $key->id,
        ])->assertRedirect();

        $server = Server::sole();
        $this->assertSame(ServerStatus::Connecting, $server->status);
        Queue::assertPushed(TestServerConnection::class, fn ($job) => $job->server->is($server));
    }

    public function test_server_list_includes_only_my_keys_for_the_add_server_modal(): void
    {
        $user = User::factory()->create();
        $mine = SshKey::factory()->for($user)->create();
        SshKey::factory()->create(); // someone else's

        $response = $this->actingAs($user)->get('/servers')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Servers/Index')
                ->has('keys', 1)
                ->where('keys.0', ['id' => $mine->id, 'name' => $mine->name, 'fingerprint' => $mine->fingerprint])
            );

        $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
    }

    public function test_invalid_modal_submit_returns_to_the_server_list(): void
    {
        $user = User::factory()->create();
        $inertia = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];

        $this->actingAs($user)->get('/servers', $inertia);

        // Back to /servers (where the modal lives), so it can show the errors.
        $this->actingAs($user)->post('/servers', ['name' => ''], $inertia)
            ->assertRedirect('/servers')
            ->assertSessionHasErrors('name');
    }

    public function test_the_old_create_page_is_gone(): void
    {
        // Matches /servers/{server} with "create" as the ID → route model binding finds nothing → 404.
        $this->actingAs(User::factory()->create())->get('/servers/create')->assertNotFound();
    }

    public function test_server_input_is_validated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/servers', [
            'name' => '',
            'ip_address' => 'not an ip; rm -rf /',
            'ssh_port' => 70000,
            'ssh_user' => 'Root User',
            'ssh_key_id' => 999,
        ])->assertSessionHasErrors(['name', 'ip_address', 'ssh_port', 'ssh_user', 'ssh_key_id']);
    }

    public function test_you_cannot_use_another_users_key(): void
    {
        $user = User::factory()->create();
        $someoneElsesKey = SshKey::factory()->create();

        $this->actingAs($user)->post('/servers', [
            'name' => 'sneaky',
            'ip_address' => '203.0.113.10',
            'ssh_port' => 22,
            'ssh_user' => 'root',
            'ssh_key_id' => $someoneElsesKey->id,
        ])->assertSessionHasErrors('ssh_key_id');
    }

    public function test_you_cannot_see_or_touch_another_users_server(): void
    {
        $server = Server::factory()->create();
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->get("/servers/{$server->id}")->assertForbidden();
        $this->actingAs($intruder)->post("/servers/{$server->id}/connection-test")->assertForbidden();
        $this->actingAs($intruder)->delete("/servers/{$server->id}")->assertForbidden();
    }

    public function test_server_page_never_contains_the_private_key(): void
    {
        $server = Server::factory()->create();

        $response = $this->actingAs($server->user)->get("/servers/{$server->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('Servers/Show')
                ->where('server.id', $server->id)
                ->missing('server.ssh_key.private_key')
            );

        // Belt and braces: search the whole HTML response.
        $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
    }

    public function test_connection_test_button_dispatches_unless_already_running(): void
    {
        Queue::fake();
        $server = Server::factory()->create();

        $this->actingAs($server->user)->post("/servers/{$server->id}/connection-test")->assertRedirect();
        Queue::assertPushed(TestServerConnection::class, 1);

        // Now it's "connecting": a second click must not queue another job.
        $this->actingAs($server->user)->post("/servers/{$server->id}/connection-test");
        Queue::assertPushed(TestServerConnection::class, 1);
    }
}
