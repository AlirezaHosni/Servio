<?php

namespace App\Recipes;

use App\Models\Server;
use InvalidArgumentException;

/**
 * Turn a fresh Ubuntu server into one that can host PHP sites:
 * nginx, PHP-FPM (one version, from the ondrej PPA), Composer, git, a firewall, and the
 * `servio` user that will own every site (decided 2026-11-20: one user, one PHP version).
 *
 * Safe to run again: every step checks first or is harmless when repeated. If it fails
 * halfway (network, apt lock…), fix the cause and press "Run again".
 */
final class ProvisionServer extends Recipe
{
    /** What we offer. All are supported by Laravel 13 (PHP >= 8.3) and the ondrej PPA. */
    public const PHP_VERSIONS = ['8.3', '8.4', '8.5'];

    public const DEFAULT_PHP_VERSION = '8.4';

    /**
     * Ubuntu releases this script is known to work on. Checked in the FIRST step, so an
     * unsupported server stops with a clear message instead of failing halfway in apt.
     *
     * Not 26.04 yet: the ondrej Launchpad PPA doesn't carry it (its packages moved to
     * packages.sury.org, which needs a different setup). Add it here when the recipe
     * switches to that repository.
     */
    public const UBUNTU_VERSIONS = ['22.04', '24.04'];

    /** The Linux user that owns sites and runs PHP-FPM. */
    public const SITE_USER = 'servio';

    public function __construct(
        private readonly Server $server,
        private readonly string $phpVersion = self::DEFAULT_PHP_VERSION,
    ) {
        // An allow-list, not "looks like a version": this string ends up in package names.
        if (! in_array($phpVersion, self::PHP_VERSIONS, true)) {
            throw new InvalidArgumentException("Unsupported PHP version [{$phpVersion}].");
        }
    }

    /**
     * Why this server can't be provisioned, from what the last connection test saw, or
     * null if it can. Checked BEFORE anything runs (button disabled, request refused).
     *
     * The script still checks /etc/os-release itself in its first step: the server may
     * have been reinstalled with another OS since the last test.
     */
    public static function unsupportedReason(Server $server): ?string
    {
        $supported = 'Servio provisions Ubuntu '.implode(' or ', self::UBUNTU_VERSIONS).' LTS.';

        if ($server->os_id === null) {
            // Never tested, tested before Servio stored the OS id, or an unusual system.
            return "Servio doesn't know this server's OS yet: test the connection again. {$supported}";
        }

        if ($server->os_id !== 'ubuntu' || ! in_array($server->os_version, self::UBUNTU_VERSIONS, true)) {
            $os = $server->os_name ?? "{$server->os_id} {$server->os_version}";

            return "{$os} isn't supported for provisioning. {$supported}";
        }

        return null;
    }

    public function name(): string
    {
        return "Provision server (PHP {$this->phpVersion})";
    }

    /** apt downloads + installs: a few minutes on a fast server, more on a slow one. */
    public function timeout(): int
    {
        return 1800;
    }

    protected function body(): string
    {
        // Inputs first, as bash variables (escaped). The rest is a fixed script that only
        // uses "$VARIABLES": a nowdoc ('BASH'), so PHP doesn't touch any $ inside it.
        $variables = implode("\n", [
            'PHP_VERSION='.self::arg($this->phpVersion),
            'SSH_PORT='.self::arg($this->server->ssh_port), // the firewall MUST keep this port open
            'SITE_USER='.self::arg(self::SITE_USER),
            'UBUNTU_VERSIONS='.self::arg(implode(' ', self::UBUNTU_VERSIONS)), // "22.04 24.04"
        ]);

        return $variables."\n\n".self::SCRIPT;
    }

    private const SCRIPT = <<<'BASH'
        step() { echo; echo "==> $*"; }

        # apt waits up to 10 minutes for the dpkg lock instead of failing at once: a fresh
        # cloud server often runs unattended-upgrades in its first minutes.
        apt_get() { apt-get -o DPkg::Lock::Timeout=600 -y "$@"; }

        step "Checking the server"
        if [ "$(id -u)" -ne 0 ]; then
            echo "Provisioning installs packages, so it must run as root (connected as: $(whoami))." >&2
            exit 1
        fi
        . /etc/os-release
        if [ "${ID:-}" != "ubuntu" ]; then
            echo "Only Ubuntu is supported (this is: ${PRETTY_NAME:-unknown})." >&2
            exit 1
        fi
        # Is VERSION_ID one of the words in $UBUNTU_VERSIONS? The spaces around both sides
        # make "24.04" match only the whole word (and an empty VERSION_ID match nothing).
        case " $UBUNTU_VERSIONS " in
            *" ${VERSION_ID:-} "*) ;;
            *)
                echo "Ubuntu ${VERSION_ID:-unknown} isn't supported yet. Use one of: $UBUNTU_VERSIONS (LTS)." >&2
                exit 1
                ;;
        esac
        echo "$PRETTY_NAME"

        step "Installing base packages"
        apt_get update
        apt_get install software-properties-common ca-certificates curl git unzip ufw

        step "Adding the ondrej/php package source"
        if ! grep -rqs "ondrej/php" /etc/apt/sources.list.d/; then
            add-apt-repository -y ppa:ondrej/php
        else
            echo "Already added."
        fi
        apt_get update

        step "Installing nginx and PHP $PHP_VERSION"
        apt_get install nginx \
            "php$PHP_VERSION-fpm" "php$PHP_VERSION-cli" "php$PHP_VERSION-mysql" "php$PHP_VERSION-sqlite3" \
            "php$PHP_VERSION-mbstring" "php$PHP_VERSION-xml" "php$PHP_VERSION-curl" "php$PHP_VERSION-zip" \
            "php$PHP_VERSION-bcmath" "php$PHP_VERSION-intl" "php$PHP_VERSION-gd"
        # `php` on the command line = this version (the PPA may have installed others).
        update-alternatives --set php "/usr/bin/php$PHP_VERSION"

        step "Installing Composer"
        if command -v composer >/dev/null 2>&1; then
            echo "Already installed."
        else
            # Download the installer and check its SHA-384 against the one Composer publishes,
            # so a tampered download is never executed as root.
            EXPECTED="$(curl -fsSL https://composer.github.io/installer.sig)"
            curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
            ACTUAL="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
            if [ "$EXPECTED" != "$ACTUAL" ]; then
                rm -f /tmp/composer-setup.php
                echo "The Composer installer's checksum doesn't match. Not installing." >&2
                exit 1
            fi
            php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
            rm -f /tmp/composer-setup.php
        fi

        step "Creating the $SITE_USER user (owns all sites)"
        if id "$SITE_USER" >/dev/null 2>&1; then
            echo "Already exists."
        else
            useradd --create-home --shell /bin/bash "$SITE_USER"
        fi
        # nginx runs as www-data and must read the sites' static files in /home/servio
        # (a 750 folder): putting it in the servio group gives it read access, nothing more.
        usermod -aG "$SITE_USER" www-data

        step "Running PHP-FPM as $SITE_USER"
        # PHP then owns the same files as the user who deploys them (no permission fights).
        # listen.owner stays www-data, so nginx can still talk to the PHP-FPM socket.
        POOL="/etc/php/$PHP_VERSION/fpm/pool.d/www.conf"
        sed -i -E "s/^user = .*/user = $SITE_USER/; s/^group = .*/group = $SITE_USER/" "$POOL"
        systemctl enable "php$PHP_VERSION-fpm"
        systemctl restart "php$PHP_VERSION-fpm"

        step "Starting nginx"
        nginx -t
        systemctl enable nginx
        systemctl restart nginx

        step "Firewall: allow SSH (port $SSH_PORT), HTTP and HTTPS, block the rest"
        # SSH FIRST. Enabling UFW without it would lock everyone out, Servio included.
        ufw allow "$SSH_PORT/tcp"
        ufw allow 80/tcp
        ufw allow 443/tcp
        ufw --force enable
        ufw status verbose

        step "Done"
        nginx -v 2>&1
        php -v | head -n 1
        COMPOSER_ALLOW_SUPERUSER=1 composer --version
        BASH;
}
