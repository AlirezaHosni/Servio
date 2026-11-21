<?php

namespace Tests\Feature\Sites;

use App\Models\Site;
use App\Recipes\CreateSite;
use App\Recipes\DeleteSite;
use App\Recipes\IssueCertificate;
use App\Services\Sites\NginxConfig;
use InvalidArgumentException;
use Tests\TestCase;

/** The SSL recipe and the HTTPS nginx config: text only, no database, no server. */
class CertificateRecipeTest extends TestCase
{
    private function site(array $attributes = []): Site
    {
        // $attributes FIRST: with `+`, the left array's keys win.
        $site = new Site($attributes + ['domain' => 'shop.example.com', 'web_directory' => 'public']);
        $site->php_version = '8.4';
        $site->ssl_enabled = $attributes['ssl_enabled'] ?? false;

        return $site;
    }

    public function test_the_https_config_redirects_http_but_keeps_the_acme_check_reachable(): void
    {
        $config = NginxConfig::https($this->site());

        [$port80, $port443] = explode('listen 443', $config, 2);

        // Port 80: the challenge folder, then a redirect for everything else. No PHP here.
        $this->assertStringContainsString("location ^~ /.well-known/acme-challenge/ {\n        root /var/www/letsencrypt;", $port80);
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $port80);
        $this->assertStringNotContainsString('fastcgi_pass', $port80);

        // Port 443: the certificate and the site itself.
        $this->assertStringContainsString(' ssl http2;', $port443);
        $this->assertStringContainsString('ssl_certificate     /etc/letsencrypt/live/shop.example.com/fullchain.pem;', $port443);
        $this->assertStringContainsString('ssl_certificate_key /etc/letsencrypt/live/shop.example.com/privkey.pem;', $port443);
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/php8.4-fpm.sock;', $port443);
        $this->assertStringContainsString('try_files $uri $uri/ /index.php?$query_string;', $port443);
    }

    public function test_the_http_config_also_answers_the_acme_check(): void
    {
        $config = NginxConfig::http($this->site());

        $this->assertStringContainsString('location ^~ /.well-known/acme-challenge/ {', $config);
        $this->assertStringNotContainsString('listen 443', $config);
        $this->assertStringNotContainsString('return 301', $config);
    }

    public function test_running_the_setup_again_keeps_https(): void
    {
        // The bug this prevents: "Rewrite config" writing the HTTP version over an HTTPS site.
        $this->assertStringContainsString('listen 443 ssl', (new CreateSite($this->site(['ssl_enabled' => true])))->nginxConfig());
        $this->assertStringNotContainsString('listen 443', (new CreateSite($this->site()))->nginxConfig());
    }

    public function test_the_domain_is_checked_before_lets_encrypt_is_asked(): void
    {
        $script = (new IssueCertificate($this->site()))->script();

        $check = strpos($script, 'if [ "$GOT" != "$TOKEN" ]; then');
        $certbot = strpos($script, 'certbot certonly');

        $this->assertNotFalse($check);
        $this->assertLessThan($certbot, $check);
        $this->assertStringContainsString('curl -fsS --max-time 15 "http://$DOMAIN/.well-known/acme-challenge/$TOKEN"', $script);
    }

    public function test_certbot_only_gets_the_certificate_and_renewals_reload_nginx(): void
    {
        $script = (new IssueCertificate($this->site()))->script();

        $this->assertStringContainsString('certbot certonly --webroot -w "$ACME_ROOT"', $script);
        $this->assertStringContainsString('--cert-name "$DOMAIN"', $script);
        $this->assertStringContainsString('--non-interactive', $script);
        $this->assertStringContainsString('--deploy-hook "systemctl reload nginx"', $script);
        $this->assertStringContainsString('systemctl enable --now certbot.timer', $script);
        $this->assertStringNotContainsString('--nginx', $script, 'certbot must not edit the nginx config');
    }

    public function test_https_is_switched_on_only_after_the_certificate_exists_and_a_bad_config_is_undone(): void
    {
        $script = (new IssueCertificate($this->site()))->script();

        $this->assertLessThan(strrpos($script, 'apply_config "$AVAILABLE.servio-https"'), strpos($script, 'certbot certonly'));
        $this->assertStringContainsString("if ! nginx -t; then\n", $script);
        $this->assertStringContainsString('mv "$AVAILABLE.previous" "$AVAILABLE"', $script);
    }

    public function test_the_expiry_marker_is_the_last_line(): void
    {
        $script = rtrim((new IssueCertificate($this->site()))->script());

        $this->assertStringEndsWith('echo "SERVIO_CERTIFICATE_EXPIRES=$EXPIRES"', $script);
    }

    public function test_test_and_local_domains_are_refused(): void
    {
        $this->assertFalse(IssueCertificate::isPublicDomain('shop.test'));
        $this->assertFalse(IssueCertificate::isPublicDomain('nas.local'));
        $this->assertTrue(IssueCertificate::isPublicDomain('shop.example.com'));
        $this->assertTrue(IssueCertificate::isPublicDomain('my-test.io'));

        $this->expectException(InvalidArgumentException::class);
        new IssueCertificate($this->site(['domain' => 'shop.test']));
    }

    public function test_deleting_a_site_removes_its_certificate_after_its_nginx_config(): void
    {
        $script = (new DeleteSite($this->site()))->script();

        $this->assertLessThan(
            strpos($script, 'certbot delete --non-interactive --cert-name "$DOMAIN"'),
            strpos($script, 'rm -f "/etc/nginx/sites-enabled/$DOMAIN"'),
        );
    }
}
