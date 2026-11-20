<?php

namespace Tests\Feature\Sites;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Services\Ssh\CommandResult;
use App\Services\Ssh\SshConnectionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeSshConnection;
use Tests\Fakes\FakeSshConnectionFactory;
use Tests\TestCase;

/**
 * The .env editor. A fake SSH connection plays the server: it keeps "files" in an array and
 * answers the read/write scripts like the real server would.
 */
class SiteEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private const ENV = '/home/servio/shop.example.com/.env';

    private const EXAMPLE = '/home/servio/shop.example.com/.env.example';

    private const SECRET = 'DB_PASSWORD=hunter2-very-secret';

    /** @var array<string, string> the fake server's files */
    private array $files = [];

    private FakeSshConnection $ssh;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        $this->ssh = new FakeSshConnection;
        $this->ssh->runHandler = fn (string $script) => $this->server($script);
        $this->app->instance(SshConnectionFactory::class, new FakeSshConnectionFactory($this->ssh));
    }

    /** How the fake server answers each script SiteEnvironment sends. */
    private function server(string $script): CommandResult
    {
        if (str_contains($script, 'base64 -w0')) { // read()
            $line = fn (string $path, string $name) => $name.':'.(isset($this->files[$path]) ? base64_encode($this->files[$path]) : '-');

            return new CommandResult($line(self::ENV, 'ENV')."\n".$line(self::EXAMPLE, 'EXAMPLE')."\n", 0);
        }

        if (str_contains($script, 'EXPECTED=')) { // write(): check, then move the upload into place
            preg_match("/EXPECTED='([^']*)'/", $script, $expected);
            preg_match("/UPLOAD='([^']*)'/", $script, $upload);
            $current = isset($this->files[self::ENV]) ? hash('sha256', $this->files[self::ENV]) : 'none';

            if ($current !== $expected[1]) {
                return new CommandResult("changed on the server\n", 3);
            }

            $this->files[self::ENV] = $this->ssh->uploads[$upload[1]];

            return new CommandResult("Saved ".self::ENV."\nReloaded PHP 8.4-FPM\n", 0);
        }

        return new CommandResult('', 0); // install -d -m 700 /root/.servio
    }

    private function site(SiteStatus $status = SiteStatus::Active): Site
    {
        $server = Server::factory()->create();
        $server->forceFill(['status' => ServerStatus::Connected, 'provision_status' => ProvisionStatus::Provisioned, 'php_version' => '8.4'])->save();

        $site = Site::factory()->create(['server_id' => $server->id, 'domain' => 'shop.example.com']);
        $site->forceFill(['status' => $status])->save();

        return $site;
    }

    private function url(Site $site): string
    {
        return "/servers/{$site->server_id}/sites/{$site->id}/environment";
    }

    public function test_reading_returns_the_file_and_its_hash_without_caching(): void
    {
        $this->files[self::ENV] = "APP_NAME=Shop\n".self::SECRET."\n";
        $site = $this->site();

        $this->actingAs($site->server->user)->getJson($this->url($site))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJson([
                'exists' => true,
                'content' => "APP_NAME=Shop\n".self::SECRET."\n",
                'hash' => hash('sha256', "APP_NAME=Shop\n".self::SECRET."\n"),
            ]);

        $this->assertSame(0, Task::count(), 'secrets never go through the task system');
    }

    public function test_no_env_yet_suggests_the_example_with_a_fresh_app_key(): void
    {
        $this->files[self::EXAMPLE] = "APP_NAME=Laravel\nAPP_KEY=\nDB_PASSWORD=\n";
        $site = $this->site();

        $response = $this->actingAs($site->server->user)->getJson($this->url($site))
            ->assertJson(['exists' => false, 'content' => '', 'hash' => 'none']);

        $this->assertMatchesRegularExpression('/^APP_NAME=Laravel\nAPP_KEY=base64:[A-Za-z0-9+\/]{43}=\nDB_PASSWORD=\n$/', $response->json('suggested'));
    }

    public function test_saving_uploads_the_secret_and_never_puts_it_in_a_command(): void
    {
        $this->files[self::ENV] = "APP_NAME=Shop\n";
        $site = $this->site();

        $this->actingAs($site->server->user)->putJson($this->url($site), [
            'env_content' => "APP_NAME=Shop\r\n".self::SECRET."\r\n",
            'expected_hash' => hash('sha256', "APP_NAME=Shop\n"),
        ])->assertOk()->assertJson(['hash' => hash('sha256', "APP_NAME=Shop\n".self::SECRET."\n")]);

        // Saved, with Windows line endings removed.
        $this->assertSame("APP_NAME=Shop\n".self::SECRET."\n", $this->files[self::ENV]);

        // It travelled as an UPLOAD into the root-only folder…
        $this->assertCount(1, $this->ssh->uploads);
        $this->assertMatchesRegularExpression('#^/root/\.servio/env-[0-9a-f]{16}$#', array_key_first($this->ssh->uploads));

        // …and appears in NO command (where `ps` on the server could see it), not even encoded.
        foreach ($this->ssh->commands as $command) {
            $this->assertStringNotContainsString('hunter2', $command);
            $this->assertStringNotContainsString('hunter2', (string) base64_decode(preg_replace("/^printf '%s' '([^']*)'.*$/s", '$1', $command)));
        }

        $this->assertSame(0, Task::count());
    }

    public function test_the_file_is_saved_byte_for_byte(): void
    {
        // Laravel's global TrimStrings / ConvertEmptyStringsToNull must not touch the .env:
        // its final newline, leading spaces, and an empty file all have to survive.
        $site = $this->site();

        $this->actingAs($site->server->user)->putJson($this->url($site), ['env_content' => "  INDENTED=1\n\n", 'expected_hash' => 'none'])->assertOk();
        $this->assertSame("  INDENTED=1\n\n", $this->files[self::ENV]);

        $this->actingAs($site->server->user)->putJson($this->url($site), ['env_content' => '', 'expected_hash' => hash('sha256', "  INDENTED=1\n\n")])->assertOk();
        $this->assertSame('', $this->files[self::ENV]);
    }

    public function test_the_write_script_checks_for_changes_before_replacing_the_file(): void
    {
        $site = $this->site();
        $this->actingAs($site->server->user)->putJson($this->url($site), ['env_content' => "A=1\n", 'expected_hash' => 'none']);

        $script = collect($this->ssh->decodedScripts())->first(fn ($s) => str_contains($s, 'EXPECTED='));

        $this->assertLessThan(strpos($script, 'install -m 600 -o "$SITE_USER"'), strpos($script, 'if [ "$CURRENT" != "$EXPECTED" ]'));
        $this->assertStringContainsString('trap \'rm -f "$UPLOAD"\' EXIT', $script);
        $this->assertStringContainsString('mv -f "$ENV_FILE.servio-new" "$ENV_FILE"', $script);
        $this->assertStringContainsString('runuser -u "$SITE_USER" -- php artisan config:cache', $script);
    }

    public function test_a_change_made_meanwhile_is_not_overwritten(): void
    {
        $this->files[self::ENV] = "CHANGED_BY_SOMEONE_ELSE=1\n";
        $site = $this->site();

        $this->actingAs($site->server->user)->putJson($this->url($site), [
            'env_content' => "MINE=1\n",
            'expected_hash' => hash('sha256', "WHAT_I_LOADED=1\n"),
        ])->assertStatus(409)->assertJsonPath('message', 'The .env file changed on the server since you opened it. Reload it to see the current version, then make your change again.');

        $this->assertSame("CHANGED_BY_SOMEONE_ELSE=1\n", $this->files[self::ENV]);
    }

    public function test_others_can_neither_read_nor_write(): void
    {
        $this->files[self::ENV] = self::SECRET."\n";
        $site = $this->site();
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->getJson($this->url($site))->assertForbidden();
        $this->actingAs($intruder)->putJson($this->url($site), ['env_content' => "X=1\n", 'expected_hash' => 'none'])->assertForbidden();

        $this->assertSame([], $this->ssh->commands, 'not even a connection was opened');
    }

    public function test_bad_input_is_rejected_as_json_and_never_flashed_to_the_session(): void
    {
        $site = $this->site();

        $this->actingAs($site->server->user)->putJson($this->url($site), ['env_content' => self::SECRET."\0", 'expected_hash' => 'nope'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['env_content', 'expected_hash']);

        $this->assertNull(session()->get('_old_input'), 'nothing flashed');
        $this->assertSame([], $this->ssh->uploads);
    }

    public function test_dont_flash_protects_env_content_on_a_normal_form_post_too(): void
    {
        // Not how the editor sends it (it uses JSON), but if a regular form ever does, the
        // secret must not be flashed into the session.
        $site = $this->site();

        $this->actingAs($site->server->user)->from("/servers/{$site->server_id}/sites/{$site->id}")
            ->put($this->url($site), ['env_content' => self::SECRET, 'expected_hash' => 'nope']);

        $this->assertArrayNotHasKey('env_content', session()->get('_old_input', []));
    }

    public function test_nothing_is_written_while_a_task_runs(): void
    {
        $site = $this->site(SiteStatus::Deploying);

        $this->actingAs($site->server->user)->putJson($this->url($site), ['env_content' => "A=1\n", 'expected_hash' => 'none'])
            ->assertStatus(409);

        $this->assertSame([], $this->ssh->uploads);
    }

    public function test_an_unreachable_server_is_reported_as_json(): void
    {
        $this->app->instance(SshConnectionFactory::class, new FakeSshConnectionFactory(new FakeSshConnection(reachable: false)));
        $site = $this->site();

        $this->actingAs($site->server->user)->getJson($this->url($site))
            ->assertStatus(502)
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, "Couldn't read the .env:"));
    }
}
