<?php

namespace Tests\Feature\Sites;

use App\Models\Site;
use App\Recipes\CreateSite;
use App\Recipes\DeleteSite;
use App\Rules\Domain;
use InvalidArgumentException;
use Tests\TestCase;

/** The generated scripts and nginx config: text only, no database, no server. */
class SiteRecipesTest extends TestCase
{
    private function site(array $attributes = []): Site
    {
        // $attributes FIRST: with `+`, the left array's keys win.
        $site = new Site($attributes + ['domain' => 'shop.example.com', 'web_directory' => 'public']);
        $site->php_version = $attributes['php_version'] ?? '8.4';

        return $site;
    }

    public function test_the_nginx_config_serves_the_web_root_with_the_sites_php(): void
    {
        $config = (new CreateSite($this->site(['php_version' => '8.3'])))->nginxConfig();

        $this->assertStringContainsString('server_name shop.example.com;', $config);
        $this->assertStringContainsString('root /home/servio/shop.example.com/public;', $config);
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/php8.3-fpm.sock;', $config);
        // nginx variables survived PHP's heredoc (escaped as \$):
        $this->assertStringContainsString('try_files $uri $uri/ /index.php?$query_string;', $config);
        $this->assertStringContainsString('SCRIPT_FILENAME $realpath_root$fastcgi_script_name;', $config);
        // hidden files (.env, .git) are denied
        $this->assertStringContainsString('location ~ /\.(?!well-known).* {', $config);
    }

    public function test_a_broken_config_is_undone_before_nginx_reloads(): void
    {
        $script = (new CreateSite($this->site()))->script();

        $test = strpos($script, 'if ! nginx -t; then');
        $this->assertNotFalse($test);
        $this->assertLessThan(strpos($script, 'systemctl reload nginx'), $test);
        $this->assertStringContainsString('rm -f "$ENABLED" "$AVAILABLE"', $script);
    }

    public function test_the_placeholder_never_overwrites_a_deployed_site(): void
    {
        $script = (new CreateSite($this->site()))->script();

        $this->assertStringContainsString('if [ -z "$(ls -A "$WEB_ROOT")" ]; then', $script);
    }

    public function test_the_config_travels_in_a_quoted_heredoc(): void
    {
        $script = (new CreateSite($this->site()))->script();

        // Quoted delimiter: bash must not expand $uri inside the config.
        $this->assertStringContainsString("cat > \"\$AVAILABLE.new\" <<'SERVIO_NGINX'\n# Managed by Servio.", $script);
        $this->assertStringContainsString("\nSERVIO_NGINX\n", $script);
    }

    public function test_bad_inputs_are_refused_by_the_recipe_itself(): void
    {
        foreach (['../etc', 'Example.com', 'a b.com', "x.com\nSERVIO_NGINX", 'x.com;reboot', '-x.com', 'localhost'] as $domain) {
            try {
                new CreateSite($this->site(['domain' => $domain]));
                $this->fail("Domain [{$domain}] should be refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['../secret', 'public/../..', '/abs', 'a b', '.', '..'] as $directory) {
            try {
                new CreateSite($this->site(['web_directory' => $directory]));
                $this->fail("Web directory [{$directory}] should be refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_domain_pattern_accepts_real_domains(): void
    {
        foreach (['example.com', 'app.example.co.uk', 'my-shop.io', 'a1.b2.dev'] as $domain) {
            $this->assertMatchesRegularExpression(Domain::PATTERN, $domain);
        }
        foreach (['dist/public', 'web', '.output/public'] as $directory) {
            $this->assertMatchesRegularExpression(CreateSite::WEB_DIRECTORY_PATTERN, $directory);
        }
    }

    public function test_delete_checks_the_path_before_rm_rf(): void
    {
        $script = (new DeleteSite($this->site()))->script();

        $this->assertStringContainsString("SITE_DIR='/home/servio/shop.example.com'", $script);
        $this->assertLessThan(strpos($script, 'rm -rf -- "$SITE_DIR"'), strpos($script, 'case "$SITE_DIR" in'));
        // nginx stops serving the site before its files are deleted
        $this->assertLessThan(strpos($script, 'rm -rf -- "$SITE_DIR"'), strpos($script, 'rm -f "/etc/nginx/sites-enabled/$DOMAIN"'));
    }
}
