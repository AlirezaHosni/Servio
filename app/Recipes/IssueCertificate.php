<?php

namespace App\Recipes;

use App\Models\Site;
use App\Rules\Domain;
use App\Services\Sites\NginxConfig;
use InvalidArgumentException;

/**
 * Give a site HTTPS with a free Let's Encrypt certificate (step 4, part D):
 *
 *   1. install certbot (if missing) and its renewal timer
 *   2. make port 80 answer Let's Encrypt's check (/.well-known/acme-challenge/)
 *   3. SELF-CHECK: put a random file there and fetch it through the domain. If the domain
 *      doesn't reach this server, stop here, before asking Let's Encrypt (it allows only a
 *      few failed attempts per hour)
 *   4. `certbot certonly --webroot`: certbot only gets the certificate, it does NOT edit
 *      nginx. Servio owns the nginx config (NginxConfig), so the two never fight over it
 *   5. switch the nginx config to HTTPS (HTTP redirects to it), tested with `nginx -t`
 *   6. print the expiry date as SERVIO_CERTIFICATE_EXPIRES=… (the last line)
 *
 * The certificate's private key is created by certbot ON the server and stays there.
 * Renewal is certbot's job: its systemd timer runs twice a day and renews ~30 days before
 * the certificate expires, then reloads nginx (the --deploy-hook is saved with the certificate).
 * Safe to run again: with a valid certificate, certbot keeps it (--keep-until-expiring).
 */
final class IssueCertificate extends Recipe
{
    /**
     * TLDs that never get a public certificate: reserved for tests, examples and local
     * networks (RFC 2606, RFC 6762, and ".internal").
     */
    private const PRIVATE_TLDS = ['test', 'example', 'invalid', 'localhost', 'local', 'internal', 'lan', 'home', 'corp'];

    public function __construct(private readonly Site $site)
    {
        if (! preg_match(Domain::PATTERN, $site->domain)) {
            throw new InvalidArgumentException("Invalid domain [{$site->domain}].");
        }
        if (! self::isPublicDomain($site->domain)) {
            throw new InvalidArgumentException("[{$site->domain}] can't get a public certificate.");
        }
        if (! preg_match(CreateSite::WEB_DIRECTORY_PATTERN, $site->web_directory)) {
            throw new InvalidArgumentException("Invalid web directory [{$site->web_directory}].");
        }
        if (! in_array($site->php_version, ProvisionServer::PHP_VERSIONS, true)) {
            throw new InvalidArgumentException("Unsupported PHP version [{$site->php_version}].");
        }
    }

    /** Let's Encrypt only issues for domains anyone on the internet can look up. */
    public static function isPublicDomain(string $domain): bool
    {
        $tld = substr($domain, (int) strrpos($domain, '.') + 1);

        return ! in_array($tld, self::PRIVATE_TLDS, true);
    }

    public function name(): string
    {
        return "Issue SSL certificate for {$this->site->domain}";
    }

    /** apt may need to install certbot, and Let's Encrypt can be slow: a few minutes. */
    public function timeout(): int
    {
        return 900;
    }

    protected function body(): string
    {
        $http = NginxConfig::http($this->site);
        $https = NginxConfig::https($this->site);

        foreach ([$http, $https] as $config) {
            if (str_contains($config, 'SERVIO_NGINX')) {
                throw new InvalidArgumentException('The nginx config contains the heredoc delimiter.');
            }
        }

        $variables = implode("\n", [
            'DOMAIN='.self::arg($this->site->domain),
            'ACME_ROOT='.self::arg(NginxConfig::ACME_ROOT),
            'AVAILABLE="/etc/nginx/sites-available/$DOMAIN"',
            'ENABLED="/etc/nginx/sites-enabled/$DOMAIN"',
            'LIVE="/etc/letsencrypt/live/$DOMAIN"',
        ]);

        // Both configs are written to temporary files first (quoted heredocs: bash expands
        // nothing inside), then put in place one at a time by apply_config.
        return $variables."\n\n".self::FUNCTIONS."\n"
            ."cat > \"\$AVAILABLE.servio-http\" <<'SERVIO_NGINX'\n{$http}SERVIO_NGINX\n"
            ."cat > \"\$AVAILABLE.servio-https\" <<'SERVIO_NGINX'\n{$https}SERVIO_NGINX\n\n"
            .self::SCRIPT;
    }

    private const FUNCTIONS = <<<'BASH'
        step() { echo; echo "==> $*"; }

        # Whatever happens, remove the temporary files (and the self-check file).
        CHALLENGE=""
        trap 'rm -f "$AVAILABLE.servio-http" "$AVAILABLE.servio-https" ${CHALLENGE:+"$CHALLENGE"}' EXIT

        # Put a new config in place, test it, and undo it if nginx rejects it, so one site's
        # mistake never takes nginx (and every other site) down.
        apply_config() {
            cp "$AVAILABLE" "$AVAILABLE.previous"
            cp "$1" "$AVAILABLE"
            ln -sfn "$AVAILABLE" "$ENABLED"
            if ! nginx -t; then
                echo "nginx rejected the new config. Putting the previous one back." >&2
                mv "$AVAILABLE.previous" "$AVAILABLE"
                exit 1
            fi
            rm -f "$AVAILABLE.previous"
            # reload, not restart: no open connection is dropped.
            systemctl reload nginx
        }

        BASH;

    private const SCRIPT = <<<'BASH'
        step "Checking the site"
        if [ ! -f "$AVAILABLE" ]; then
            echo "The site's nginx config is missing. Run the site's setup again first." >&2
            exit 1
        fi
        echo "OK: $AVAILABLE"

        step "Installing certbot"
        if command -v certbot >/dev/null 2>&1; then
            echo "Already installed: $(certbot --version 2>&1)"
        else
            apt-get -o DPkg::Lock::Timeout=600 -y install certbot
        fi
        # The Ubuntu package renews with a systemd timer (twice a day). Make sure it's on.
        systemctl enable --now certbot.timer
        echo "Renewal timer: $(systemctl is-active certbot.timer)"

        step "Letting Let's Encrypt reach /.well-known/acme-challenge/"
        install -d -m 755 "$ACME_ROOT/.well-known/acme-challenge"
        if [ -f "$LIVE/fullchain.pem" ]; then
            # A certificate exists already: keep serving HTTPS (its port 80 block answers the check too).
            apply_config "$AVAILABLE.servio-https"
        else
            apply_config "$AVAILABLE.servio-http"
        fi
        echo "OK"

        step "Checking that http://$DOMAIN reaches this server"
        # Done BEFORE asking Let's Encrypt: it allows only 5 failed checks per domain per hour,
        # and its error ("connection refused", "unauthorized") explains less than this does.
        TOKEN="servio-check-$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
        CHALLENGE="$ACME_ROOT/.well-known/acme-challenge/$TOKEN"
        echo "$TOKEN" > "$CHALLENGE"
        GOT="$(curl -fsS --max-time 15 "http://$DOMAIN/.well-known/acme-challenge/$TOKEN" 2>&1 || true)"
        if [ "$GOT" != "$TOKEN" ]; then
            echo "http://$DOMAIN doesn't reach this server yet, so Let's Encrypt couldn't check it either." >&2
            echo "  curl said:        ${GOT:-nothing}" >&2
            echo "  $DOMAIN points to: $(getent ahosts "$DOMAIN" | awk '{print $1}' | sort -u | tr '\n' ' ')" >&2
            echo "  this server is:   $(hostname -I)" >&2
            echo "Add an A record for $DOMAIN with this server's IP, wait until DNS shows it, then try again." >&2
            exit 1
        fi
        echo "OK: the domain points here."

        step "Requesting the certificate from Let's Encrypt"
        # certonly --webroot: get the certificate only; nginx is configured by Servio, not certbot.
        # --cert-name: a fixed folder name, /etc/letsencrypt/live/<domain>/ (no "-0001" copies).
        # --deploy-hook: saved with the certificate, so every future renewal reloads nginx too.
        # --register-unsafely-without-email: Let's Encrypt stopped sending expiry emails in 2025;
        #   renewal is automatic, and no personal data leaves Servio.
        certbot certonly --webroot -w "$ACME_ROOT" \
            -d "$DOMAIN" --cert-name "$DOMAIN" \
            --non-interactive --agree-tos --register-unsafely-without-email \
            --keep-until-expiring \
            --deploy-hook "systemctl reload nginx"

        step "Switching $DOMAIN to HTTPS"
        apply_config "$AVAILABLE.servio-https"
        echo "https://$DOMAIN is served with the certificate; http:// redirects to it."

        EXPIRES="$(date -u -d "$(openssl x509 -enddate -noout -in "$LIVE/fullchain.pem" | cut -d= -f2)" +%Y-%m-%dT%H:%M:%SZ)"
        echo "Valid until $EXPIRES. certbot renews it automatically about 30 days before."
        echo "SERVIO_CERTIFICATE_EXPIRES=$EXPIRES"
        BASH;
}
