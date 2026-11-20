<?php

namespace Tests\Feature\Sites;

use App\Enums\DeploymentStatus;
use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Jobs\RunTask;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Recipes\DeploySite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DeployPagesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGq7fakefakefakefakefakefakefakefakefakefake servio-deploy@shop.example.com';

    private const COMMIT = '3f2c9e0b1a2d3c4e5f60718293a4b5c6d7e8f901';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /** An active site, connected to a repository, with a deploy key. */
    private function deployableSite(array $overrides = []): Site
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connected, 'provision_status' => ProvisionStatus::Provisioned, 'php_version' => '8.4'])->save();

        $site = Site::factory()->active()->create(['server_id' => $server->id, 'domain' => 'shop.example.com']);
        // $overrides on the LEFT: with `+`, the left array's keys win.
        $site->forceFill($overrides + ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'deploy_key' => self::KEY])->save();

        return $site;
    }

    private function url(Site $site, string $suffix = ''): string
    {
        return "/servers/{$site->server_id}/sites/{$site->id}{$suffix}";
    }

    private function finish(Task $task, TaskStatus $status, string $output = ''): void
    {
        $task->forceFill(['status' => $status, 'output' => $output])->save();
        TaskFinished::dispatch($task);
    }

    public function test_deploying_records_a_deployment_and_runs_the_recipe(): void
    {
        $site = $this->deployableSite();

        $response = $this->actingAs($site->server->user)->post($this->url($site, '/deployments'));

        $deployment = Deployment::sole();
        $response->assertRedirect("/servers/{$site->server_id}/tasks/{$deployment->task_id}");
        $this->assertSame(SiteStatus::Deploying, $site->refresh()->status);
        $this->assertSame(DeploymentStatus::Running, $deployment->status);
        $this->assertSame('main', $deployment->branch);
        $this->assertTrue($deployment->user->is($site->server->user));
        $this->assertSame('Deploy shop.example.com (main)', $deployment->task->name);
        $this->assertStringContainsString('composer install --no-dev', $deployment->task->script, 'the default script');
        Queue::assertPushed(RunTask::class);
    }

    public function test_a_finished_deploy_records_the_live_commit(): void
    {
        $site = $this->deployableSite();
        $this->actingAs($site->server->user)->post($this->url($site, '/deployments'));

        // A deploy script printing a fake marker can't fool Servio: the recipe's own line is last.
        $this->finish(Deployment::sole()->task, TaskStatus::Finished, "SERVIO_COMMIT=fake\n…\nSERVIO_COMMIT=".self::COMMIT."\n");

        $deployment = Deployment::sole();
        $this->assertSame(DeploymentStatus::Finished, $deployment->status);
        $this->assertSame(self::COMMIT, $deployment->commit);
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
    }

    public function test_a_failed_deploy_keeps_the_site_active(): void
    {
        $site = $this->deployableSite();
        $this->actingAs($site->server->user)->post($this->url($site, '/deployments'));

        $this->finish(Deployment::sole()->task, TaskStatus::Failed, "composer: not found\n");

        $this->assertSame(DeploymentStatus::Failed, Deployment::sole()->status);
        $this->assertNull(Deployment::sole()->commit);
        $this->assertSame(SiteStatus::Active, $site->refresh()->status, 'the old code is still served');
    }

    public function test_a_second_deploy_cannot_start_while_one_runs(): void
    {
        $site = $this->deployableSite();

        $this->actingAs($site->server->user)->post($this->url($site, '/deployments'));
        $this->actingAs($site->server->user)->post($this->url($site, '/deployments'))
            ->assertInertiaFlash('error', 'Only an active site can be deployed. Wait for the running task, or run the setup again.');

        $this->assertSame(1, Deployment::count());
    }

    public function test_a_repository_and_a_deploy_key_are_needed(): void
    {
        $noRepo = $this->deployableSite(['repository' => null]);
        $this->actingAs($noRepo->server->user)->post($this->url($noRepo, '/deployments'))
            ->assertInertiaFlash('error', 'Connect a repository first.');

        $noKey = $this->deployableSite(['deploy_key' => null]);
        $this->actingAs($noKey->server->user)->post($this->url($noKey, '/deployments'))
            ->assertInertiaFlash('error', 'This site has no deploy key yet: run its setup again to create one.');

        $this->assertSame(0, Deployment::count());
    }

    public function test_saving_deploy_settings(): void
    {
        $site = $this->deployableSite(['repository' => null]);

        $this->actingAs($site->server->user)->put($this->url($site, '/repository'), [
            'repository' => ' git@github.com:acme/shop.git ',
            'branch' => 'release/2026',
            'deploy_script' => "composer install\r\nphp artisan migrate --force\r\n",
        ])->assertSessionHasNoErrors();

        $site->refresh();
        $this->assertSame('git@github.com:acme/shop.git', $site->repository);
        $this->assertSame('release/2026', $site->branch);
        $this->assertSame("composer install\nphp artisan migrate --force", $site->deploy_script, 'Windows line endings removed');
    }

    public function test_the_default_script_is_stored_as_null(): void
    {
        // So a better default in a later Servio version reaches every site that never changed it.
        $site = $this->deployableSite(['deploy_script' => 'echo custom']);

        $this->actingAs($site->server->user)->put($this->url($site, '/repository'), [
            'repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'deploy_script' => DeploySite::DEFAULT_SCRIPT,
        ]);

        $this->assertNull($site->refresh()->deploy_script);
    }

    public function test_bad_deploy_settings_are_rejected(): void
    {
        $site = $this->deployableSite();

        $this->actingAs($site->server->user)->put($this->url($site, '/repository'), [
            'repository' => 'git@github.com:-oProxyCommand=evil', 'branch' => '-delete',
        ])->assertSessionHasErrors(['repository', 'branch']);

        $this->assertSame('git@github.com:acme/shop.git', $site->refresh()->repository);
    }

    public function test_others_cannot_deploy_or_change_settings(): void
    {
        $site = $this->deployableSite();
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->post($this->url($site, '/deployments'))->assertForbidden();
        $this->actingAs($intruder)->put($this->url($site, '/repository'), ['repository' => 'git@evil.com:x/y.git', 'branch' => 'main'])->assertForbidden();

        $this->assertSame(0, Deployment::count());
        $this->assertSame('git@github.com:acme/shop.git', $site->refresh()->repository);
    }

    public function test_creating_a_site_stores_the_deploy_key_it_printed(): void
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connected, 'provision_status' => ProvisionStatus::Provisioned, 'php_version' => '8.4'])->save();
        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'shop.example.com', 'web_directory' => 'public']);

        $this->finish(Site::sole()->task, TaskStatus::Finished, "==> Deploy key\nSERVIO_DEPLOY_KEY=".self::KEY."\n");

        $this->assertSame(self::KEY, Site::sole()->deploy_key);
    }

    public function test_a_deploy_key_that_does_not_look_like_one_is_ignored(): void
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connected, 'provision_status' => ProvisionStatus::Provisioned, 'php_version' => '8.4'])->save();
        $this->actingAs($server->user)->post("/servers/{$server->id}/sites", ['domain' => 'shop.example.com', 'web_directory' => 'public']);

        $this->finish(Site::sole()->task, TaskStatus::Finished, "SERVIO_DEPLOY_KEY=<script>alert(1)</script>\n");

        $this->assertNull(Site::sole()->deploy_key);
    }

    public function test_the_site_page_shows_deploy_settings_and_history(): void
    {
        $site = $this->deployableSite();
        $this->actingAs($site->server->user)->post($this->url($site, '/deployments'));

        $this->actingAs($site->server->user)->get($this->url($site))
            ->assertInertia(fn (Assert $page) => $page
                ->where('site.repository', 'git@github.com:acme/shop.git')
                ->where('site.deploy_key', self::KEY)
                ->where('deployScript', DeploySite::DEFAULT_SCRIPT)
                ->has('deployments', 1)
                ->where('deployments.0.status', 'running'));
    }
}
