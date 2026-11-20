<?php

namespace Tests\Feature\Sites;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Http\Requests\StoreSiteRequest;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SitePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function provisionedServer(): Server
    {
        $server = Server::factory()->create();
        $server->forceFill([
            'status' => ServerStatus::Connected,
            'provision_status' => ProvisionStatus::Provisioned,
            'php_version' => '8.4',
        ])->save();

        return $server;
    }

    private function activeSite(?Server $server = null): Site
    {
        return Site::factory()->active()->create(['server_id' => ($server ?? $this->provisionedServer())->id, 'domain' => 'shop.example.com']);
    }

    private function finish(Task $task, TaskStatus $status = TaskStatus::Finished): void
    {
        $task->forceFill(['status' => $status])->save();
        TaskFinished::dispatch($task);
    }

    public function test_creating_a_site_records_it_and_runs_the_recipe(): void
    {
        $server = $this->provisionedServer();

        $response = $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => '  Shop.Example.COM ', 'web_directory' => '/public/']);

        $site = Site::sole();
        $response->assertRedirect("/servers/{$server->id}/sites/{$site->id}");
        $this->assertSame('shop.example.com', $site->domain, 'normalized to lowercase');
        $this->assertSame('public', $site->web_directory);
        $this->assertSame('8.4', $site->php_version, 'the server\'s PHP');
        $this->assertSame(SiteStatus::Creating, $site->status);
        $this->assertSame('Create site shop.example.com', $site->task->name);
        $this->assertStringContainsString('server_name shop.example.com;', $site->task->script);
        Queue::assertPushed(RunTask::class);
    }

    public function test_a_finished_create_makes_the_site_active_and_a_failed_one_failed(): void
    {
        $server = $this->provisionedServer();
        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'a.example.com', 'web_directory' => 'public']);
        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'b.example.com', 'web_directory' => 'public']);
        [$a, $b] = Site::orderBy('domain')->get()->all();

        $this->finish($a->task);
        $this->finish($b->task, TaskStatus::Failed);

        $this->assertSame(SiteStatus::Active, $a->refresh()->status);
        $this->assertSame(SiteStatus::Failed, $b->refresh()->status);
    }

    public function test_invalid_domains_and_folders_are_rejected(): void
    {
        $server = $this->provisionedServer();

        $this->actingAs($server->user)
            ->post("/servers/{$server->id}/sites", ['domain' => 'http://example.com/path', 'web_directory' => '../etc'])
            ->assertSessionHasErrors(['domain', 'web_directory']);

        $this->assertSame(0, Site::count());
        Queue::assertNothingPushed();
    }

    public function test_the_same_domain_cannot_be_added_twice_to_a_server(): void
    {
        $site = $this->activeSite();

        $this->actingAs($site->server->user)
            ->post("/servers/{$site->server_id}/sites", ['domain' => 'SHOP.example.com', 'web_directory' => 'public'])
            ->assertSessionHasErrors(['domain' => 'This server already has a site with this domain.']);
    }

    public function test_a_duplicate_created_between_validation_and_insert_is_caught(): void
    {
        // Simulate the race: validation's SELECT finds nothing, then "another request"
        // inserts the same domain before our INSERT. Only the unique index can stop us.
        // The row is added right AFTER validation (afterResolving runs once the form request
        // has validated) and OUTSIDE the controller's transaction, like a real competing
        // request that already committed. Inserting it inside our transaction would be
        // rolled back with it, and wouldn't be a race at all.
        $server = $this->provisionedServer();
        $this->app->afterResolving(StoreSiteRequest::class, function () use ($server) {
            DB::table('sites')->insert([
                'server_id' => $server->id, 'domain' => 'shop.example.com', 'web_directory' => 'public',
                'php_version' => '8.4', 'type' => 'native', 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'shop.example.com', 'web_directory' => 'public'])
            ->assertInertiaFlash('error', 'This server already has a site with this domain.');

        $this->assertSame(1, Site::count(), 'only the other request\'s row');
        $this->assertSame(0, Task::count(), 'our transaction rolled back');
    }

    public function test_any_other_unique_violation_is_not_hidden_as_a_duplicate(): void
    {
        // A unique index on another table failing inside the transaction is a real bug:
        // it must surface (500 + logged), not be shown as "domain already exists".
        $server = $this->provisionedServer();
        Task::creating(function () {
            throw new UniqueConstraintViolationException('sqlite', 'insert into tasks …', [], new RuntimeException('UNIQUE constraint failed: tasks.something'));
        });

        $this->withoutExceptionHandling();
        $this->expectException(UniqueConstraintViolationException::class);

        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'shop.example.com', 'web_directory' => 'public']);
    }

    public function test_a_server_must_be_provisioned_first(): void
    {
        $server = Server::factory()->create();

        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'shop.example.com', 'web_directory' => 'public'])
            ->assertInertiaFlash('error', 'Provision this server first: sites need nginx and PHP.');

        $this->assertSame(0, Site::count());
    }

    public function test_others_cannot_create_view_or_delete_sites(): void
    {
        $site = $this->activeSite();
        $intruder = User::factory()->create();
        $base = "/servers/{$site->server_id}/sites";

        $this->actingAs($intruder)->post($base, ['domain' => 'x.example.com', 'web_directory' => 'public'])->assertForbidden();
        $this->actingAs($intruder)->get("{$base}/{$site->id}")->assertForbidden();
        $this->actingAs($intruder)->delete("{$base}/{$site->id}", ['confirm_domain' => 'shop.example.com'])->assertForbidden();

        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
    }

    public function test_a_site_is_only_reachable_through_its_own_server(): void
    {
        $site = $this->activeSite();
        $otherServer = $this->provisionedServer();
        $otherServer->forceFill(['user_id' => $site->server->user_id])->save();

        $this->actingAs($site->server->user)->get("/servers/{$otherServer->id}/sites/{$site->id}")->assertNotFound();
    }

    public function test_deleting_needs_the_domain_typed_exactly(): void
    {
        $site = $this->activeSite();

        $this->actingAs($site->server->user)->delete("/servers/{$site->server_id}/sites/{$site->id}", ['confirm_domain' => 'shop.example'])
            ->assertInertiaFlash('error', 'Type the domain exactly to confirm deleting the site.');

        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        $this->assertSame(0, Task::count());
    }

    public function test_deleting_runs_the_recipe_and_removes_the_site_when_it_finishes(): void
    {
        $site = $this->activeSite();

        $response = $this->actingAs($site->server->user)
            ->delete("/servers/{$site->server_id}/sites/{$site->id}", ['confirm_domain' => 'shop.example.com']);

        $task = Task::sole();
        $response->assertRedirect("/servers/{$site->server_id}/tasks/{$task->id}");
        $this->assertSame(SiteStatus::Deleting, $site->refresh()->status);
        $this->assertSame('Delete site shop.example.com', $task->name);

        $this->finish($task);

        $this->assertModelMissing($site);
        $this->assertModelExists($task); // the log stays in the server's history
    }

    public function test_a_failed_delete_keeps_the_site_as_failed(): void
    {
        $site = $this->activeSite();
        $this->actingAs($site->server->user)->delete("/servers/{$site->server_id}/sites/{$site->id}", ['confirm_domain' => 'shop.example.com']);

        $this->finish(Task::sole(), TaskStatus::Failed);

        $this->assertSame(SiteStatus::Failed, $site->refresh()->status);
    }

    public function test_nothing_new_starts_while_a_task_is_running(): void
    {
        $site = Site::factory()->create(['server_id' => $this->provisionedServer()->id, 'domain' => 'shop.example.com']); // creating

        $this->actingAs($site->server->user)->delete("/servers/{$site->server_id}/sites/{$site->id}", ['confirm_domain' => 'shop.example.com'])
            ->assertInertiaFlash('error', 'A task is already running for this site. Wait for it to finish.');
        $this->actingAs($site->server->user)->post("/servers/{$site->server_id}/sites/{$site->id}/install")
            ->assertInertiaFlash('error', 'A task is already running for this site. Wait for it to finish.');

        $this->assertSame(0, Task::count());
    }

    public function test_a_failed_site_can_be_set_up_again(): void
    {
        $site = $this->activeSite();
        $site->forceFill(['status' => SiteStatus::Failed])->save();

        $this->actingAs($site->server->user)->post("/servers/{$site->server_id}/sites/{$site->id}/install");

        $this->assertSame(SiteStatus::Creating, $site->refresh()->status);
        $this->assertSame('Create site shop.example.com', Task::sole()->name);
    }

    public function test_the_pages_show_the_sites(): void
    {
        $site = $this->activeSite();

        $this->actingAs($site->server->user)->get("/servers/{$site->server_id}")
            ->assertInertia(fn (Assert $page) => $page->where('sites.0.domain', 'shop.example.com'));

        $this->actingAs($site->server->user)->get("/servers/{$site->server_id}/sites/{$site->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sites/Show')
                ->where('site.web_root', '/home/servio/shop.example.com/public')
                ->where('nginxConfig', fn (string $config) => str_contains($config, 'server_name shop.example.com;')));
    }
}
