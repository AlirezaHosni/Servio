<?php

namespace App\Recipes;

use App\Models\Site;
use App\Rules\Domain;
use InvalidArgumentException;

/**
 * Create a site on a provisioned server:
 *   1. the site's folder and web root, owned by servio
 *   2. a placeholder page (only if the web root is empty: never overwrite a deployed site)
 *   3. the nginx config, enabled, tested with `nginx -t`, then nginx reloaded
 *   4. the site's deploy key (for `git fetch` in part C), printed as SERVIO_DEPLOY_KEY=…
 *
 * If `nginx -t` fails, the new config is removed again, so nginx keeps running with the
 * configs it had: one broken site must never take down the others. Safe to run again.
 */
final class CreateSite extends Recipe
{
    /** A relative path inside the site's folder: "public", "web", "dist/public". No "..". */
    public const WEB_DIRECTORY_PATTERN = '/^(?!.*(?:^|\/)\.\.?(?:\/|$))[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*$/';

    public function __construct(private readonly Site $site)
    {
        // The request validated these already; the recipe checks again because the values
        // go into paths, file names and a config file. Never trust "it was checked earlier".
        if (! preg_match(Domain::PATTERN, $site->domain)) {
            throw new InvalidArgumentException("Invalid domain [{$site->domain}].");
        }
        if (! preg_match(self::WEB_DIRECTORY_PATTERN, $site->web_directory)) {
            throw new InvalidArgumentException("Invalid web directory [{$site->web_directory}].");
        }
        if (! in_array($site->php_version, ProvisionServer::PHP_VERSIONS, true)) {
            throw new InvalidArgumentException("Unsupported PHP version [{$site->php_version}].");
        }
    }

    public function name(): string
    {
        return "Create site {$this->site->domain}";
    }

    /**
     * The nginx server block: Laravel's recommended config, filled in for this site.
     * Public, so the site page can show exactly what Servio writes.
     */
    public function nginxConfig(): string
    {
        $domain = $this->site->domain;
        $root = $this->site->webRoot();
        $socket = "/run/php/php{$this->site->php_version}-fpm.sock";

        return <<<NGINX
            # Managed by Servio. Changes made by hand are overwritten when the site is updated.
            server {
                listen 80;
                listen [::]:80;
                server_name {$domain};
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

                # Hidden files (.env, .git) are never served. .well-known stays reachable (SSL, part D).
                location ~ /\.(?!well-known).* {
                    deny all;
                }

                access_log /var/log/nginx/{$domain}-access.log;
                error_log  /var/log/nginx/{$domain}-error.log;
            }
            NGINX;
    }

    protected function body(): string
    {
        $config = $this->nginxConfig();

        // The config travels inside a quoted heredoc ('SERVIO_NGINX': bash expands nothing
        // in it). The delimiter can't appear in the config: the domain and paths were
        // validated to letters, digits, dots, hyphens, underscores and slashes.
        if (str_contains($config, 'SERVIO_NGINX')) {
            throw new InvalidArgumentException('The nginx config contains the heredoc delimiter.');
        }

        $variables = implode("\n", [
            'DOMAIN='.self::arg($this->site->domain),
            'SITE_DIR='.self::arg($this->site->path()),
            'WEB_ROOT='.self::arg($this->site->webRoot()),
            'SITE_USER='.self::arg(ProvisionServer::SITE_USER),
            'PHP_VERSION='.self::arg($this->site->php_version),
            'DEPLOY_KEY='.self::arg($this->site->deployKeyPath()),
            'AVAILABLE="/etc/nginx/sites-available/$DOMAIN"',
            'ENABLED="/etc/nginx/sites-enabled/$DOMAIN"',
        ]);

        return $variables."\n\n".self::CHECKS."\n".self::FOLDERS."\n"
            ."step \"Writing the nginx config\"\n"
            ."cat > \"\$AVAILABLE.new\" <<'SERVIO_NGINX'\n{$config}\nSERVIO_NGINX\n\n"
            .self::ENABLE."\n".self::DEPLOY_KEY;
    }

    /**
     * The site's deploy key: an SSH key pair made ON THE SERVER, so the private half never
     * leaves it (not in Servio's database, not in a task script, not in a log). Only the
     * public half is printed, as a marker line Servio stores and shows: you add it to the
     * repository as a read-only "deploy key", and the server can then `git fetch` it.
     *
     * One key per site, not one per server: GitHub allows a deploy key on only ONE
     * repository, and a leaked key then exposes one repo, not all of them.
     */
    private const DEPLOY_KEY = <<<'BASH'

        step "Deploy key"
        install -d -o "$SITE_USER" -g "$SITE_USER" -m 700 "$(dirname "$DEPLOY_KEY")"
        if [ -f "$DEPLOY_KEY" ]; then
            echo "Already exists."
        else
            # runuser: create it AS servio, so servio owns it (ssh refuses keys others can read).
            runuser -u "$SITE_USER" -- ssh-keygen -q -t ed25519 -N '' -C "servio-deploy@$DOMAIN" -f "$DEPLOY_KEY"
            echo "Created $DEPLOY_KEY (the private half stays on this server)."
        fi
        echo "SERVIO_DEPLOY_KEY=$(cat "$DEPLOY_KEY.pub")"
        BASH;

    private const CHECKS = <<<'BASH'
        step() { echo; echo "==> $*"; }

        step "Checking the server"
        if ! id "$SITE_USER" >/dev/null 2>&1 || ! command -v nginx >/dev/null 2>&1; then
            echo "This server isn't provisioned (no $SITE_USER user or no nginx). Provision it first." >&2
            exit 1
        fi
        if [ ! -S "/run/php/php$PHP_VERSION-fpm.sock" ]; then
            echo "PHP $PHP_VERSION-FPM isn't running on this server (no socket at /run/php/php$PHP_VERSION-fpm.sock)." >&2
            exit 1
        fi
        echo "OK: $SITE_USER, nginx and PHP $PHP_VERSION-FPM are there."

        BASH;

    private const FOLDERS = <<<'BASH'
        step "Creating $SITE_DIR"
        # -d = make directories (like mkdir -p), with owner, group and permissions in one go.
        install -d -o "$SITE_USER" -g "$SITE_USER" -m 750 "$SITE_DIR" "$WEB_ROOT"

        # A placeholder page, ONLY if the web root is empty: never overwrite a deployed site.
        if [ -z "$(ls -A "$WEB_ROOT")" ]; then
            cat > "$WEB_ROOT/index.html" <<'SERVIO_HTML'
        <!doctype html>
        <html lang="en">
        <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Coming soon</title></head>
        <body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#09090b;color:#e4e4e7;font-family:system-ui,sans-serif">
        <div style="text-align:center"><p style="font-size:2rem;margin:0">&#9650;</p><h1 style="font-weight:600">This site is set up</h1><p style="color:#a1a1aa">Created by Servio. Deploy your code to replace this page.</p></div>
        </body>
        </html>
        SERVIO_HTML
            chown "$SITE_USER:$SITE_USER" "$WEB_ROOT/index.html"
            echo "Placeholder page created."
        else
            echo "The web root isn't empty: leaving its files alone."
        fi

        BASH;

    private const ENABLE = <<<'BASH'
        step "Enabling the site and testing nginx"
        # Keep the old config (a re-run) so a broken new one can be undone.
        if [ -f "$AVAILABLE" ]; then cp "$AVAILABLE" "$AVAILABLE.previous"; fi
        mv "$AVAILABLE.new" "$AVAILABLE"
        ln -sfn "$AVAILABLE" "$ENABLED"

        if ! nginx -t; then
            echo "nginx rejected the config. Undoing it, so the other sites keep working." >&2
            if [ -f "$AVAILABLE.previous" ]; then
                mv "$AVAILABLE.previous" "$AVAILABLE"
            else
                rm -f "$ENABLED" "$AVAILABLE"
            fi
            exit 1
        fi
        rm -f "$AVAILABLE.previous"

        # reload, not restart: nginx re-reads its configs without dropping open connections.
        systemctl reload nginx

        echo "http://$DOMAIN is served from $WEB_ROOT"
        echo "Point the domain's DNS (an A record) at this server's IP to reach it."
        BASH;
}
