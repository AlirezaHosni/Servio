<?php

namespace Tests\Feature\Servers;

use App\Enums\ServerStatus;
use App\Jobs\TestServerConnection;
use App\Models\Server;
use App\Models\User;
use App\Services\Ssh\HostKey;
use App\Services\Ssh\SshConnectionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeSshConnection;
use Tests\Fakes\FakeSshConnectionFactory;
use Tests\TestCase;

class ServerHostKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgetting_clears_the_pin_and_queues_a_new_test(): void
    {
        Queue::fake();
        $server = Server::factory()->pinned('SHA256:old')->create();

        $this->actingAs($server->user)->delete("/servers/{$server->id}/host-key")->assertRedirect();

        $server->refresh();
        $this->assertNull($server->host_key_fingerprint);
        $this->assertNull($server->host_key_type);
        $this->assertSame(ServerStatus::Connecting, $server->status);
        Queue::assertPushed(TestServerConnection::class, fn ($job) => $job->server->is($server));
    }

    public function test_only_the_owner_can_forget_the_host_key(): void
    {
        Queue::fake();
        $server = Server::factory()->pinned('SHA256:old')->create();

        $this->actingAs(User::factory()->create())
            ->delete("/servers/{$server->id}/host-key")
            ->assertForbidden();

        $this->assertSame('SHA256:old', $server->refresh()->host_key_fingerprint);
        Queue::assertNothingPushed();
    }

    public function test_it_is_refused_while_a_test_is_running(): void
    {
        Queue::fake();
        $server = Server::factory()->pinned('SHA256:old')->create();
        $server->forceFill(['status' => ServerStatus::Connecting])->save();

        $this->actingAs($server->user)->delete("/servers/{$server->id}/host-key");

        $this->assertSame('SHA256:old', $server->refresh()->host_key_fingerprint);
        Queue::assertNothingPushed();
    }

    public function test_the_reinstalled_server_story(): void
    {
        // The server was reinstalled: it now presents a NEW host key.
        $this->app->instance(SshConnectionFactory::class, new FakeSshConnectionFactory(
            new FakeSshConnection(new HostKey('ssh-ed25519', 'SHA256:after-reinstall'))
        ));
        $server = Server::factory()->pinned('SHA256:before-reinstall')->create();

        // 1. Servio refuses: the key doesn't match the pin.
        TestServerConnection::dispatchSync($server);
        $this->assertSame(ServerStatus::Failed, $server->refresh()->status);
        $this->assertStringStartsWith('Host key changed', $server->last_error);

        // 2. The owner forgets the old key (the sync queue runs the re-test immediately).
        $this->actingAs($server->user)->delete("/servers/{$server->id}/host-key");

        // 3. Connected again, and the NEW key is pinned.
        $server->refresh();
        $this->assertSame(ServerStatus::Connected, $server->status);
        $this->assertSame('SHA256:after-reinstall', $server->host_key_fingerprint);
    }
}
