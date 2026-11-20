<?php

namespace Tests\Feature\Servers;

use App\Models\Server;
use App\Recipes\ProvisionServer;
use App\Recipes\Recipe;
use InvalidArgumentException;
use Tests\TestCase;

/** The generated script itself: no database, no server, just the text. */
class ProvisionServerRecipeTest extends TestCase
{
    private function script(int $sshPort = 22, string $php = '8.4'): string
    {
        return (new ProvisionServer(new Server(['ssh_port' => $sshPort]), $php))->script();
    }

    public function test_every_script_starts_with_the_safety_header(): void
    {
        $this->assertStringStartsWith("#!/usr/bin/env bash\nset -euo pipefail\n", $this->script());
        $this->assertStringContainsString('export DEBIAN_FRONTEND=noninteractive', $this->script());
    }

    public function test_inputs_become_escaped_bash_variables(): void
    {
        $script = $this->script(sshPort: 2222, php: '8.3');

        $this->assertStringContainsString("PHP_VERSION='8.3'\n", $script);
        $this->assertStringContainsString("SSH_PORT='2222'\n", $script);
        $this->assertStringContainsString("SITE_USER='servio'\n", $script);
    }

    public function test_arg_quotes_for_bash_on_every_os(): void
    {
        // escapeshellarg() would give "…" with double quotes on Windows (WAMP).
        $this->assertSame("'8.4'", Recipe::arg('8.4'));
        $this->assertSame("'it'\\''s'", Recipe::arg("it's"));
        $this->assertSame("'\$(reboot); rm -rf /'", Recipe::arg('$(reboot); rm -rf /'));
        $this->assertSame("'100%'", Recipe::arg('100%'));
    }

    public function test_the_ubuntu_version_is_checked_before_anything_is_installed(): void
    {
        $script = $this->script();

        $this->assertStringContainsString("UBUNTU_VERSIONS='22.04 24.04'\n", $script);
        $this->assertLessThan(
            strpos($script, 'Installing base packages'),
            strpos($script, 'case " $UBUNTU_VERSIONS " in'),
        );
    }

    public function test_the_firewall_allows_the_ssh_port_before_it_is_enabled(): void
    {
        // Enabling UFW first would lock everyone out, Servio included.
        $script = $this->script();

        $allowSsh = strpos($script, 'ufw allow "$SSH_PORT/tcp"');
        $enable = strpos($script, 'ufw --force enable');

        $this->assertNotFalse($allowSsh);
        $this->assertNotFalse($enable);
        $this->assertLessThan($enable, $allowSsh);
    }

    public function test_the_php_variables_are_left_for_bash_not_php(): void
    {
        // The fixed part is a nowdoc: PHP must not have replaced $PHP_VERSION with "".
        $this->assertStringContainsString('"php$PHP_VERSION-fpm"', $this->script());
    }

    public function test_composer_is_only_installed_after_checking_its_signature(): void
    {
        $script = $this->script();

        $this->assertLessThan(
            strpos($script, 'php /tmp/composer-setup.php'),
            strpos($script, 'if [ "$EXPECTED" != "$ACTUAL" ]'),
        );
    }

    public function test_an_unsupported_php_version_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProvisionServer(new Server(['ssh_port' => 22]), '8.4; rm -rf /');
    }

    public function test_the_name_and_timeout(): void
    {
        $recipe = new ProvisionServer(new Server(['ssh_port' => 22]), '8.5');

        $this->assertSame('Provision server (PHP 8.5)', $recipe->name());
        $this->assertSame(1800, $recipe->timeout());
    }
}
