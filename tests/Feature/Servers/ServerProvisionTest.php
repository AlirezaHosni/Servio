<?php

namespace Tests\Feature\Servers;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ServerProvisionTest extends TestCase
{
    use RefreshDatabase;

    private function connectedServer(array $attributes = []): Server
    {
        $server = Server::factory()->create($attributes);
        // What a connection test to an Ubuntu 24.04 server records.
        $server->forceFill(['status' => ServerStatus::Connected, 'os_name' => 'Ubuntu 24.04.1 LTS', 'os_id' => 'ubuntu', 'os_version' => '24.04'])->save();

        return $server;
    }

    public function test_an_unsupported_os_is_refused_before_anything_runs(): void
    {
        Queue::fake();
        $server = $this->connectedServer();
        $server->forceFill(['os_name' => 'Rocky Linux 9.4 (Blue Onyx)', 'os_id' => 'rocky', 'os_version' => '9.4'])->save();

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4'])
            ->assertInertiaFlash('error', 'Rocky Linux 9.4 (Blue Onyx) isn\'t supported for provisioning. Servio provisions Ubuntu 22.04 or 24.04 LTS.');

        $this->assertSame(0, Task::count());
        $this->assertNull($server->refresh()->provision_status);
    }

    public function test_an_unsupported_ubuntu_version_is_refused(): void
    {
        Queue::fake();
        $server = $this->connectedServer();
        $server->forceFill(['os_name' => 'Ubuntu 26.04 LTS', 'os_version' => '26.04'])->save();

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4']);

        $this->assertSame(0, Task::count());
    }

    public function test_an_unknown_os_asks_for_a_new_connection_test(): void
    {
        // Tested before Servio stored the OS id: we don't know, so we don't guess.
        Queue::fake();
        $server = $this->connectedServer();
        $server->forceFill(['os_id' => null, 'os_version' => null])->save();

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4'])
            ->assertInertiaFlash('error', 'Servio doesn\'t know this server\'s OS yet: test the connection again. Servio provisions Ubuntu 22.04 or 24.04 LTS.');

        $this->assertSame(0, Task::count());
    }

    public function test_the_page_explains_why_an_os_is_unsupported(): void
    {
        $server = $this->connectedServer();
        $server->forceFill(['os_name' => 'Debian GNU/Linux 12 (bookworm)', 'os_id' => 'debian', 'os_version' => '12'])->save();

        $this->actingAs($server->user)->get("/servers/{$server->id}")
            ->assertInertia(fn (Assert $page) => $page->where(
                'server.provision.unsupported_reason',
                'Debian GNU/Linux 12 (bookworm) isn\'t supported for provisioning. Servio provisions Ubuntu 22.04 or 24.04 LTS.',
            ));
    }

    public function test_provisioning_records_a_linked_task_and_opens_its_log(): void
    {
        Queue::fake();
        $server = $this->connectedServer(['ssh_port' => 2222]);

        $response = $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.3']);

        $task = Task::sole();
        $response->assertRedirect("/servers/{$server->id}/tasks/{$task->id}");
        $server->refresh();
        $this->assertSame(ProvisionStatus::Provisioning, $server->provision_status);
        $this->assertSame('8.3', $server->php_version);
        $this->assertSame($task->id, $server->provision_task_id);
        $this->assertSame('Provision server (PHP 8.3)', $task->name);
        $this->assertSame(1800, $task->timeout);
        $this->assertStringContainsString("SSH_PORT='2222'", $task->script);
        Queue::assertPushed(RunTask::class);
    }

    public function test_an_unknown_php_version_is_rejected(): void
    {
        Queue::fake();
        $server = $this->connectedServer();

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '7.4'])
            ->assertSessionHasErrors('php_version');

        $this->assertSame(0, Task::count());
        $this->assertNull($server->refresh()->provision_status);
    }

    public function test_others_cannot_provision_my_server(): void
    {
        Queue::fake();
        $server = $this->connectedServer();

        $this->actingAs(User::factory()->create())->post("/servers/{$server->id}/provision", ['php_version' => '8.4'])
            ->assertForbidden();

        $this->assertSame(0, Task::count());
    }

    public function test_a_server_must_be_connected_first(): void
    {
        Queue::fake();
        $server = Server::factory()->create(); // status: new (never tested)

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4'])
            ->assertInertiaFlash('error', 'Test the connection first: provisioning needs a working, trusted SSH connection.');

        $this->assertSame(0, Task::count());
    }

    public function test_it_cannot_be_started_twice_at_once(): void
    {
        Queue::fake();
        $server = $this->connectedServer();

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4']);
        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4'])
            ->assertInertiaFlash('error', 'This server is already being provisioned.');

        $this->assertSame(1, Task::count());
    }

    public function test_a_finished_run_marks_the_server_provisioned(): void
    {
        Queue::fake();
        $server = $this->connectedServer();
        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4']);

        $task = Task::sole();
        $task->forceFill(['status' => TaskStatus::Finished, 'exit_code' => 0])->save();
        TaskFinished::dispatch($task);

        $server->refresh();
        $this->assertSame(ProvisionStatus::Provisioned, $server->provision_status);
        $this->assertNotNull($server->provisioned_at);
    }

    public function test_a_failed_run_marks_it_failed_and_can_be_run_again(): void
    {
        Queue::fake();
        $server = $this->connectedServer();
        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4']);

        $task = Task::sole();
        $task->forceFill(['status' => TaskStatus::Failed, 'exit_code' => 100])->save();
        TaskFinished::dispatch($task);
        $this->assertSame(ProvisionStatus::Failed, $server->refresh()->provision_status);
        $this->assertNull($server->provisioned_at);

        $this->actingAs($server->user)->post("/servers/{$server->id}/provision", ['php_version' => '8.4']);

        $this->assertSame(2, Task::count());
        $this->assertSame(ProvisionStatus::Provisioning, $server->refresh()->provision_status);
    }

    public function test_an_old_run_ending_late_does_not_overwrite_a_newer_one(): void
    {
        Queue::fake();
        $server = $this->connectedServer();
        $old = Task::factory()->create(['server_id' => $server->id]);
        $new = Task::factory()->create(['server_id' => $server->id]);
        $server->forceFill(['provision_status' => ProvisionStatus::Provisioning, 'provision_task_id' => $new->id])->save();

        $old->forceFill(['status' => TaskStatus::Failed])->save();
        TaskFinished::dispatch($old);

        $this->assertSame(ProvisionStatus::Provisioning, $server->refresh()->provision_status);
    }

    public function test_other_tasks_do_not_touch_provisioning(): void
    {
        $server = $this->connectedServer();
        $task = Task::factory()->create(['server_id' => $server->id]);
        $task->forceFill(['status' => TaskStatus::Finished])->save();

        TaskFinished::dispatch($task);

        $this->assertNull($server->refresh()->provision_status);
    }

    public function test_the_server_page_has_the_provision_card_data(): void
    {
        $server = $this->connectedServer();

        $this->actingAs($server->user)->get("/servers/{$server->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('server.provision.status', null)
                ->where('server.provision.unsupported_reason', null)
                ->where('phpVersions', ['8.3', '8.4', '8.5'])
                ->where('defaultPhpVersion', '8.4')
                ->where('ubuntuVersions', ['22.04', '24.04']));
    }
}
