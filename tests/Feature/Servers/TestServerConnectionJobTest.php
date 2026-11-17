<?php

namespace Tests\Feature\Servers;

use App\Enums\ServerStatus;
use App\Jobs\TestServerConnection;
use App\Models\Server;
use App\Services\Ssh\HostKey;
use App\Services\Ssh\ServerConnector;
use App\Services\Ssh\SshConnectionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeSshConnection;
use Tests\Fakes\FakeSshConnectionFactory;
use Tests\TestCase;

class TestServerConnectionJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Retries pause with Sleep::for(); faked = no real waiting, and we can assert it.
        Sleep::fake();
    }

    /** Swap the real phpseclib factory for our fake in the service container. */
    private function fakeServer(FakeSshConnection $connection): FakeSshConnection
    {
        $this->fakeServers($connection);

        return $connection;
    }

    /** One fake connection per attempt, in order. */
    private function fakeServers(FakeSshConnection ...$connections): FakeSshConnectionFactory
    {
        $factory = new FakeSshConnectionFactory(...$connections);
        $this->app->instance(SshConnectionFactory::class, $factory);

        return $factory;
    }

    public function test_an_unreachable_server_is_retried_once_and_can_recover(): void
    {
        // A VPN tunnel warming up: the first attempt times out, the second works.
        $factory = $this->fakeServers(
            new FakeSshConnection(reachable: false),
            new FakeSshConnection,
        );
        $server = Server::factory()->create();

        TestServerConnection::dispatchSync($server);

        $this->assertSame(ServerStatus::Connected, $server->refresh()->status);
        $this->assertSame(2, $factory->made, 'a fresh connection per attempt');
        Sleep::assertSleptTimes(1);
    }

    public function test_it_gives_up_after_the_second_unreachable_attempt(): void
    {
        $factory = $this->fakeServers(new FakeSshConnection(reachable: false));
        $server = Server::factory()->create();

        TestServerConnection::dispatchSync($server);

        $this->assertSame(ServerStatus::Failed, $server->refresh()->status);
        $this->assertSame(ServerConnector::CONNECT_ATTEMPTS, $factory->made);
    }

    public function test_a_rejected_key_is_not_retried(): void
    {
        $factory = $this->fakeServers(new FakeSshConnection(acceptsLogin: false));

        TestServerConnection::dispatchSync(Server::factory()->create());

        $this->assertSame(1, $factory->made, 'retrying a wrong key only hides the problem');
        Sleep::assertNeverSlept();
    }

    public function test_a_changed_host_key_is_not_retried(): void
    {
        $factory = $this->fakeServers(new FakeSshConnection(new HostKey('ssh-ed25519', 'SHA256:attacker')));

        TestServerConnection::dispatchSync(Server::factory()->pinned('SHA256:original')->create());

        $this->assertSame(1, $factory->made);
        Sleep::assertNeverSlept();
    }

    public function test_first_connection_pins_the_host_key_and_reads_the_os(): void
    {
        $ssh = $this->fakeServer(new FakeSshConnection(new HostKey('ssh-ed25519', 'SHA256:first-seen')));
        $server = Server::factory()->create();

        TestServerConnection::dispatchSync($server);

        $server->refresh();
        $this->assertSame(ServerStatus::Connected, $server->status);
        $this->assertSame('SHA256:first-seen', $server->host_key_fingerprint);
        $this->assertSame('Ubuntu 24.04.1 LTS', $server->os_name);
        $this->assertNotNull($server->last_connected_at);
        $this->assertTrue($ssh->disconnected, 'connection must always be closed');
    }

    public function test_a_changed_host_key_is_refused_before_logging_in(): void
    {
        $ssh = $this->fakeServer(new FakeSshConnection(new HostKey('ssh-ed25519', 'SHA256:attacker')));
        $server = Server::factory()->pinned('SHA256:original')->create();

        TestServerConnection::dispatchSync($server);

        $server->refresh();
        $this->assertSame(ServerStatus::Failed, $server->status);
        $this->assertStringContainsString('Host key changed', $server->last_error);
        $this->assertSame('SHA256:original', $server->host_key_fingerprint, 'pinned key must not be replaced');
        $this->assertFalse($ssh->loggedIn, 'must not authenticate to an impostor');
        $this->assertSame([], $ssh->commands);
    }

    public function test_a_matching_host_key_connects_normally(): void
    {
        $this->fakeServer(new FakeSshConnection(new HostKey('ssh-ed25519', 'SHA256:original')));
        $server = Server::factory()->pinned('SHA256:original')->create();

        TestServerConnection::dispatchSync($server);

        $this->assertSame(ServerStatus::Connected, $server->refresh()->status);
    }

    public function test_rejected_login_fails_and_does_not_pin_the_host_key(): void
    {
        $this->fakeServer(new FakeSshConnection(acceptsLogin: false));
        $server = Server::factory()->create();

        TestServerConnection::dispatchSync($server);

        $server->refresh();
        $this->assertSame(ServerStatus::Failed, $server->status);
        $this->assertStringContainsString('rejected the key', $server->last_error);
        $this->assertNull($server->host_key_fingerprint);
    }

    public function test_unreachable_server_fails_with_a_readable_error(): void
    {
        $this->fakeServer(new FakeSshConnection(reachable: false));
        $server = Server::factory()->create();

        TestServerConnection::dispatchSync($server);

        $server->refresh();
        $this->assertSame(ServerStatus::Failed, $server->status);
        $this->assertStringContainsString('Cannot connect', $server->last_error);
    }

    public function test_failed_hook_unsticks_a_crashed_job(): void
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connecting])->save();

        (new TestServerConnection($server))->failed(new \RuntimeException('Worker was killed'));

        $this->assertSame(ServerStatus::Failed, $server->refresh()->status);
        $this->assertSame('Worker was killed', $server->last_error);
    }
}
