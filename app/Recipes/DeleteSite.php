<?php

namespace App\Recipes;

use App\Models\Site;
use App\Rules\Domain;
use InvalidArgumentException;

/**
 * Delete a site from its server: nginx config, logs, and the site's whole folder.
 *
 * DESTRUCTIVE: `rm -rf` on the site's folder can't be undone. So:
 *   - the domain is validated again here (it builds the path)
 *   - the script re-checks the path in bash before deleting: it must be exactly
 *     /home/servio/<something>, never /home/servio itself, never empty
 *   - nginx stops serving the site first, so no request hits half-deleted files
 * Safe to run again: every step works when its target is already gone.
 */
final class DeleteSite extends Recipe
{
    public function __construct(private readonly Site $site)
    {
        if (! preg_match(Domain::PATTERN, $site->domain)) {
            throw new InvalidArgumentException("Invalid domain [{$site->domain}].");
        }
    }

    public function name(): string
    {
        return "Delete site {$this->site->domain}";
    }

    protected function body(): string
    {
        $variables = implode("\n", [
            'DOMAIN='.self::arg($this->site->domain),
            'SITE_DIR='.self::arg($this->site->path()),
            'SITES_HOME='.self::arg('/home/'.ProvisionServer::SITE_USER),
            'DEPLOY_KEY='.self::arg($this->site->deployKeyPath()),
        ]);

        return $variables."\n\n".self::SCRIPT;
    }

    private const SCRIPT = <<<'BASH'
        step() { echo; echo "==> $*"; }

        step "Removing the nginx config for $DOMAIN"
        rm -f "/etc/nginx/sites-enabled/$DOMAIN" "/etc/nginx/sites-available/$DOMAIN" "/etc/nginx/sites-available/$DOMAIN.previous"
        if nginx -t; then
            systemctl reload nginx
        else
            # Not caused by removing a file: another config is broken. Don't reload into it.
            echo "nginx -t fails because of ANOTHER config. Not reloading; fix that config first." >&2
            exit 1
        fi

        # After the nginx config is gone: nginx must not point at certificate files we delete.
        step "Removing the SSL certificate"
        if command -v certbot >/dev/null 2>&1 && [ -d "/etc/letsencrypt/live/$DOMAIN" ]; then
            certbot delete --non-interactive --cert-name "$DOMAIN"
        else
            echo "None."
        fi

        step "Removing the logs and the deploy key"
        rm -f "/var/log/nginx/$DOMAIN-access.log"* "/var/log/nginx/$DOMAIN-error.log"*
        rm -f "$DEPLOY_KEY" "$DEPLOY_KEY.pub"
        echo "Also remove the deploy key from the repository's settings (GitHub → Settings → Deploy keys)."

        step "Deleting $SITE_DIR"
        # Last line of defence before rm -rf: the path must be one folder directly inside
        # $SITES_HOME. Never empty, never $SITES_HOME itself, never anything else.
        case "$SITE_DIR" in
            "$SITES_HOME"/*/*|"$SITES_HOME"/|"$SITES_HOME") echo "Refusing to delete '$SITE_DIR'." >&2; exit 1 ;;
            "$SITES_HOME"/?*) ;;
            *) echo "Refusing to delete '$SITE_DIR'." >&2; exit 1 ;;
        esac
        rm -rf -- "$SITE_DIR"

        step "Done"
        echo "$DOMAIN is gone from this server."
        BASH;
}
