<?php

namespace Tests\Feature\Sites;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CertificatePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function site(string $domain = 'shop.example.com', SiteStatus $status = SiteStatus::Active): Site
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connected, 'provision_status' => ProvisionStatus::Provisioned, 'php_version' => '8.4'])->save();

        $site = Site::factory()->create(['server_id' => $server->id, 'domain' => $domain]);
        $site->forceFill(['status' => $status])->save();

        return $site;
    }

    private function url(Site $site): string
    {
        return "/servers/{$site->server_id}/sites/{$site->id}/certificate";
    }

    private function finish(Task $task, TaskStatus $status, string $output = ''): void
    {
        $task->forceFill(['status' => $status, 'output' => $output])->save();
        TaskFinished::dispatch($task);
    }

    public function test_turning_on_https_runs_the_recipe(): void
    {
        $site = $this->site();

        $response = $this->actingAs($site->server->user)->post($this->url($site));

        $task = Task::sole();
        $response->assertRedirect("/servers/{$site->server_id}/tasks/{$task->id}");
        $this->assertSame(SiteStatus::Securing, $site->refresh()->status);
        $this->assertSame($task->id, $site->task_id);
        $this->assertSame('Issue SSL certificate for shop.example.com', $task->name);
        Queue::assertPushed(RunTask::class);
    }

    public function test_a_finished_task_turns_ssl_on_and_stores_the_expiry(): void
    {
        $site = $this->site();
        $this->actingAs($site->server->user)->post($this->url($site));

        // A fake line earlier in the output doesn't count: the recipe's own line is last.
        $this->finish(Task::sole(), TaskStatus::Finished, "SERVIO_CERTIFICATE_EXPIRES=2099-01-01T00:00:00Z\n...\nSERVIO_CERTIFICATE_EXPIRES=2027-02-19T10:15:00Z\n");

        $site->refresh();
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertTrue($site->ssl_enabled);
        $this->assertSame('2027-02-19 10:15:00', $site->certificate_expires_at->utc()->toDateTimeString());
    }

    public function test_a_failed_task_leaves_ssl_as_it_was(): void
    {
        $site = $this->site();
        $this->actingAs($site->server->user)->post($this->url($site));

        $this->finish(Task::sole(), TaskStatus::Failed, "http://shop.example.com doesn't reach this server yet\n");

        $site->refresh();
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertFalse($site->ssl_enabled);
        $this->assertNull($site->certificate_expires_at);
    }

    public function test_an_expiry_that_does_not_look_like_one_is_ignored(): void
    {
        $site = $this->site();
        $this->actingAs($site->server->user)->post($this->url($site));

        $this->finish(Task::sole(), TaskStatus::Finished, "SERVIO_CERTIFICATE_EXPIRES=next tuesday\n");

        $this->assertTrue($site->refresh()->ssl_enabled);
        $this->assertNull($site->certificate_expires_at);
    }

    public function test_only_one_task_at_a_time(): void
    {
        $site = $this->site(status: SiteStatus::Deploying);

        $this->actingAs($site->server->user)->post($this->url($site))
            ->assertInertiaFlash('error', 'A task is already running for this site. Wait for it to finish.');

        $this->assertSame(0, Task::count());
        $this->assertSame(SiteStatus::Deploying, $site->refresh()->status);
    }

    public function test_test_domains_are_refused_before_anything_runs(): void
    {
        $site = $this->site('shop.test');

        $this->actingAs($site->server->user)->post($this->url($site))
            ->assertInertiaFlash('error', "Let's Encrypt only issues certificates for public domains. shop.test is a test or local name.");

        $this->assertSame(0, Task::count());
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
    }

    public function test_others_cannot_issue_certificates(): void
    {
        $site = $this->site();

        $this->actingAs(User::factory()->create())->post($this->url($site))->assertForbidden();
        $this->assertSame(0, Task::count());
    }

    public function test_the_site_page_shows_the_https_state_and_config(): void
    {
        $site = $this->site();
        $site->forceFill(['ssl_enabled' => true, 'certificate_expires_at' => '2027-02-19 10:15:00'])->save();

        $this->actingAs($site->server->user)->get("/servers/{$site->server_id}/sites/{$site->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('site.ssl_enabled', true)
                ->where('site.url', 'https://shop.example.com')
                ->where('site.can_have_certificate', true)
                ->where('site.certificate_expires_at', 'Fri, Feb 19, 2027')
                ->where('nginxConfig', fn (string $config) => str_contains($config, 'listen 443 ssl http2;'))
            );
    }
}
