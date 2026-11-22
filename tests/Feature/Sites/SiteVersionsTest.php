<?php

namespace Tests\Feature\Sites;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Ssh\CommandResult;
use App\Services\Ssh\SshConnectionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeSshConnection;
use Tests\Fakes\FakeSshConnectionFactory;
use Tests\TestCase;

/** Extra 1: the "Check versions" button on the site page. */
class SiteVersionsTest extends TestCase
{
    use RefreshDatabase;

    private FakeSshConnection $ssh;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        $this->ssh = new FakeSshConnection;
        $this->app->instance(SshConnectionFactory::class, new FakeSshConnectionFactory($this->ssh));
    }

    private function site(SiteStatus $status = SiteStatus::Active): Site
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connected, 'provision_status' => ProvisionStatus::Provisioned, 'php_version' => '8.3'])->save();
        $site = Site::factory()->create(['server_id' => $server->id, 'domain' => 'shop.example.com', 'php_version' => '8.3']);
        $site->forceFill(['status' => $status])->save();

        return $site;
    }

    private function serverAnswers(?array $lock, ?array $composer, string $php = '8.3.6'): void
    {
        $field = fn (string $name, ?array $data) => $name.':'.($data === null ? '-' : base64_encode(json_encode($data)));

        $this->ssh->runHandler = fn () => new CommandResult($field('composer.lock', $lock)."\n".$field('composer.json', $composer)."\nphp:{$php}\n", 0);
    }

    private function check(Site $site, ?User $as = null)
    {
        return $this->actingAs($as ?? $site->server->user)->post("/servers/{$site->server_id}/sites/{$site->id}/versions");
    }

    public function test_checking_stores_and_shows_the_versions(): void
    {
        $site = $this->site();
        $this->serverAnswers(
            ['packages' => [['name' => 'monolog/monolog', 'version' => '3.9.0'], ['name' => 'laravel/framework', 'version' => 'v12.40.1']]],
            ['require' => ['php' => '^8.2', 'laravel/framework' => '^12.0']],
        );

        $this->check($site)->assertInertiaFlash('success', 'Versions updated.');

        // The command reads the two composer files and the site's own PHP binary, nothing else.
        $script = $this->ssh->decodedScripts()[0];
        $this->assertStringContainsString("PHP_BIN='php8.3'", $script);
        $this->assertStringNotContainsString('.env', $script);

        $this->actingAs($site->server->user)->get("/servers/{$site->server_id}/sites/{$site->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('site.versions.laravel', '12.40.1')
                ->where('site.versions.php_constraint', '^8.2')
                ->where('site.versions.php', '8.3.6')
                ->where('site.versions.checked_at', fn ($value) => is_string($value)));
    }

    public function test_a_site_without_composer_lock_says_so(): void
    {
        $site = $this->site();
        $this->serverAnswers(null, null);

        $this->check($site)->assertInertiaFlash('error', "No composer.lock in the site folder yet: deploy the site first (or it isn't a Composer project).");

        $site->refresh();
        $this->assertNull($site->laravel_version);
        $this->assertSame('8.3.6', $site->php_runtime_version);
    }

    public function test_odd_values_from_the_server_are_not_stored(): void
    {
        $site = $this->site();
        $this->serverAnswers(
            ['packages' => [['name' => 'laravel/framework', 'version' => "13.0.0\nSERVIO_EVIL=1"]]],
            ['require' => ['php' => "^8.2\n"]], // a trailing newline: `$` alone would let it through
            php: 'PHP Warning: something',
        );

        $this->check($site);

        $site->refresh();
        $this->assertNull($site->laravel_version);
        $this->assertNull($site->php_constraint);
        $this->assertNull($site->php_runtime_version);
    }

    public function test_not_while_the_site_is_being_created_and_not_for_others(): void
    {
        $site = $this->site(SiteStatus::Creating);
        $this->check($site)->assertInertiaFlash('error', 'Wait until the site is set up before checking its versions.');

        $this->check($this->site(), User::factory()->create())->assertForbidden();
        $this->assertSame([], $this->ssh->commands);
    }
}
