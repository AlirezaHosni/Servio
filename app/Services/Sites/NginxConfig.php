<?php

namespace App\Services\Sites;

use App\Models\Site;

/**
 * The nginx config Servio writes for a site, in one place.
 *
 * Two recipes write it: CreateSite (setup, "Rewrite config") and IssueCertificate (SSL).
 * If each had its own copy, running the setup again after SSL would write the HTTP-only
 * version and silently switch the site back to plain HTTP.
 *
 *   http   one server block on port 80 that serves the site
 *   https  port 80 only answers Let's Encrypt's checks and redirects everything else,
 *          port 443 serves the site with the certificate
 *
 * In BOTH, port 80 keeps /.well-known/acme-challenge/ reachable: Let's Encrypt checks over
 * plain HTTP when the certificate is first issued AND at every renewal.
 */
final class NginxConfig
{
    /** Where certbot puts its challenge files (`certbot --webroot -w`). Shared by all sites. */
    public const ACME_ROOT = '/var/www/letsencrypt';

    public static function http(Site $site): string
    {
        $domain = $site->domain;

        return self::header()."server {\n"
            ."    listen 80;\n"
            ."    listen [::]:80;\n"
            ."    server_name {$domain};\n"
            .self::acmeChallenge()
            .self::site($site)
            ."}\n";
    }

    public static function https(Site $site): string
    {
        $domain = $site->domain;
        $live = "/etc/letsencrypt/live/{$domain}";

        return self::header()
            ."# Port 80: Let's Encrypt's checks (first issue and renewals), and a redirect to HTTPS.\n"
            ."server {\n"
            ."    listen 80;\n"
            ."    listen [::]:80;\n"
            ."    server_name {$domain};\n"
            .self::acmeChallenge()
            ."\n"
            ."    location / {\n"
            ."        return 301 https://\$host\$request_uri;\n"
            ."    }\n"
            ."}\n\n"
            ."server {\n"
            // `listen … ssl http2`: the syntax Ubuntu's nginx understands (1.18 on 22.04, 1.24
            // on 24.04). nginx 1.25.1+ prefers a separate `http2 on;` but still accepts this.
            ."    listen 443 ssl http2;\n"
            ."    listen [::]:443 ssl http2;\n"
            ."    server_name {$domain};\n\n"
            ."    # Made by certbot. The private key never leaves this server.\n"
            ."    ssl_certificate     {$live}/fullchain.pem;\n"
            ."    ssl_certificate_key {$live}/privkey.pem;\n"
            ."    ssl_protocols TLSv1.2 TLSv1.3;\n"
            .self::site($site)
            ."}\n";
    }

    /** The version that matches what's stored: what "Rewrite config" writes and the page shows. */
    public static function current(Site $site): string
    {
        return $site->ssl_enabled ? self::https($site) : self::http($site);
    }

    private static function header(): string
    {
        return "# Managed by Servio. Changes made by hand are overwritten when the site is updated.\n";
    }

    private static function acmeChallenge(): string
    {
        $root = self::ACME_ROOT;

        // ^~ : a prefix match that wins over the regex locations below (like the hidden-files rule).
        return <<<NGINX

                # Let's Encrypt fetches http://<domain>/.well-known/acme-challenge/<token> to check
                # that this server controls the domain.
                location ^~ /.well-known/acme-challenge/ {
                    root {$root};
                    default_type text/plain;
                }

            NGINX;
    }

    /** What both versions serve: Laravel's recommended config, filled in for this site. */
    private static function site(Site $site): string
    {
        $domain = $site->domain;
        $root = $site->webRoot();
        $socket = "/run/php/php{$site->php_version}-fpm.sock";

        return <<<NGINX

                root {$root};

                index index.php index.html;
                charset utf-8;
                client_max_body_size 64m;

                # Real files are served directly; everything else goes to Laravel's front controller.
                location / {
                    try_files \$uri \$uri/ /index.php?\$query_string;
                }

                location = /favicon.ico { access_log off; log_not_found off; }
                location = /robots.txt  { access_log off; log_not_found off; }

                error_page 404 /index.php;

                # Only index.php is ever executed, never another .php file someone uploads.
                location ~ ^/index\.php(/|$) {
                    fastcgi_pass unix:{$socket};
                    fastcgi_split_path_info ^(.+\.php)(/.*)$;
                    include fastcgi_params;
                    # \$realpath_root: the real folder behind a symlink (zero-downtime deploys, step 7).
                    fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
                    fastcgi_param DOCUMENT_ROOT \$realpath_root;
                    fastcgi_hide_header X-Powered-By;
                }

                # Hidden files (.env, .git) are never served. .well-known stays reachable.
                location ~ /\.(?!well-known).* {
                    deny all;
                }

                access_log /var/log/nginx/{$domain}-access.log;
                error_log  /var/log/nginx/{$domain}-error.log;

            NGINX;
    }
}
