<?php

namespace Tests\Feature\Sites;

use App\Models\Site;
use App\Recipes\CreateSite;
use App\Recipes\DeleteSite;
use App\Recipes\DeploySite;
use InvalidArgumentException;
use Tests\TestCase;

/** The deploy-related scripts: text only, no database, no server. */
class DeployRecipeTest extends TestCase
{
    private function site(array $attributes = []): Site
    {
        $site = new Site($attributes + ['domain' => 'shop.example.com', 'web_directory' => 'public']);
        // $attributes on the LEFT: with `+`, the left array's keys win.
        $site->forceFill($attributes + ['php_version' => '8.4', 'repository' => 'git@github.com:acme/shop.git', 'branch' => 'main']);

        return $site;
    }

    public function test_git_and_the_deploy_script_run_as_servio_with_the_sites_key(): void
    {
        $script = (new DeploySite($this->site(), "composer install\nphp artisan migrate --force"))->script();

        $this->assertStringContainsString("REPOSITORY='git@github.com:acme/shop.git'", $script);
        $this->assertStringContainsString("DEPLOY_KEY='/home/servio/.ssh/deploy_shop.example.com'", $script);
        $this->assertStringContainsString('GIT_SSH_COMMAND="ssh -i $DEPLOY_KEY -o IdentitiesOnly=yes', $script);
        $this->assertStringContainsString('runuser -u "$SITE_USER" -- bash -euo pipefail <<\'SERVIO_GIT\'', $script);
        $this->assertStringContainsString('runuser -u "$SITE_USER" -- bash -euo pipefail "$SCRIPT_FILE"', $script);
        $this->assertStringContainsString("composer install\nphp artisan migrate --force\n", $script);
        $this->assertStringContainsString('export SITE_DIR REPOSITORY BRANCH', $script);
    }

    public function test_php_fpm_reloads_after_the_script_and_the_commit_is_printed_last(): void
    {
        $script = rtrim((new DeploySite($this->site(), 'echo hi'))->script());

        $this->assertLessThan(strpos($script, 'systemctl reload "php$PHP_VERSION-fpm"'), strpos($script, 'bash -euo pipefail "$SCRIPT_FILE"'));
        $this->assertStringEndsWith('echo "SERVIO_COMMIT=$(runuser -u "$SITE_USER" -- git -C "$SITE_DIR" rev-parse HEAD)"', $script);
    }

    public function test_the_users_script_travels_in_a_heredoc_with_a_random_end_marker(): void
    {
        $first = (new DeploySite($this->site(), 'echo hi'))->script();
        $second = (new DeploySite($this->site(), 'echo hi'))->script();

        preg_match("/<<'(SERVIO_DEPLOY_[0-9A-F]{16})'\n/", $first, $a);
        preg_match("/<<'(SERVIO_DEPLOY_[0-9A-F]{16})'\n/", $second, $b);

        $this->assertNotEmpty($a);
        $this->assertNotSame($a[1], $b[1], 'a new marker per deploy');
        $this->assertStringContainsString("\necho hi\n{$a[1]}\n", $first);
    }

    public function test_bad_repositories_and_branches_are_refused(): void
    {
        foreach (['https://github.com/acme/shop.git; reboot', 'git@github.com:-oProxyCommand=evil', 'file:///etc/passwd', 'ftp://x/y', 'git@github.com:acme/shop .git'] as $repository) {
            $this->assertRefused(['repository' => $repository], "repository [{$repository}]");
        }
        foreach (['-delete', 'a..b', 'main.lock', 'feature/', 'has space', '$(reboot)'] as $branch) {
            $this->assertRefused(['branch' => $branch], "branch [{$branch}]");
        }

        foreach (['git@github.com:acme/shop.git', 'https://github.com/acme/shop', 'git@gitlab.example.com:group/sub/app.git'] as $ok) {
            $this->assertMatchesRegularExpression(DeploySite::REPOSITORY_PATTERN, $ok);
        }
        foreach (['main', 'release/2026', 'feature-x_1.2'] as $ok) {
            $this->assertMatchesRegularExpression(DeploySite::BRANCH_PATTERN, $ok);
        }
    }

    private function assertRefused(array $attributes, string $what): void
    {
        try {
            new DeploySite($this->site($attributes), 'echo hi');
            $this->fail("The {$what} should be refused.");
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_create_site_makes_a_deploy_key_on_the_server_and_prints_only_the_public_half(): void
    {
        $script = (new CreateSite($this->site()))->script();

        $this->assertStringContainsString('runuser -u "$SITE_USER" -- ssh-keygen -q -t ed25519', $script);
        $this->assertStringContainsString('if [ -f "$DEPLOY_KEY" ]; then', $script, 'never replaced once it exists');
        $this->assertStringContainsString('echo "SERVIO_DEPLOY_KEY=$(cat "$DEPLOY_KEY.pub")"', $script);
        $this->assertStringNotContainsString('cat "$DEPLOY_KEY"', $script, 'the private key is never printed');
    }

    public function test_delete_site_removes_the_deploy_key(): void
    {
        $this->assertStringContainsString('rm -f "$DEPLOY_KEY" "$DEPLOY_KEY.pub"', (new DeleteSite($this->site()))->script());
    }
}
