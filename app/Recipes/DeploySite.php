<?php

namespace App\Recipes;

use App\Models\Site;
use App\Rules\Domain;
use InvalidArgumentException;

/**
 * Deploy a site from git (step 4, part C):
 *
 *   1. as root: check the site folder and its deploy key exist
 *   2. as servio: fetch the branch with the site's deploy key, check it out
 *   3. as servio: run the site's deploy script (composer, migrations…) in the site folder
 *   4. as root: reload PHP-FPM (clears OPcache, so PHP runs the NEW code)
 *   5. print SERVIO_COMMIT=<hash>, the commit that is now live
 *
 * Why steps 2 and 3 run as servio, not root: the files must belong to the user PHP-FPM runs
 * as (see "Web Server Users and File Permissions"), and the deploy script is code the user
 * wrote, so it gets the least power that works.
 *
 * In-place deploy: the site is briefly a mix of old and new files while it updates.
 * Zero-downtime deploys (release folders + a symlink switch) are step 7.
 */
final class DeploySite extends Recipe
{
    /** git@github.com:owner/repo.git  or  https://github.com/owner/repo(.git) */
    public const REPOSITORY_PATTERN = '#^(?:git@[a-z0-9.-]+:|https://[a-z0-9.-]+(?::[0-9]{1,5})?/)(?!-)[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#';

    /** A git branch name: no spaces, no "..", can't start with "-" (it would read as an option). */
    public const BRANCH_PATTERN = '#^(?![-/.])(?!.*\.\.)(?!.*//)(?!.*\.lock$)[A-Za-z0-9._/-]{1,100}(?<![/.])$#';

    /**
     * The default deploy script for a Laravel app. It runs as servio, inside the site folder,
     * after the code is updated. The user can change it per site.
     */
    public const DEFAULT_SCRIPT = <<<'BASH'
        # Runs as the servio user, inside the site's folder, after the new code is checked out.
        # Any command that fails stops the deploy (the task is marked failed).

        composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

        if [ -f artisan ] && [ -f .env ]; then
            php artisan migrate --force
            php artisan optimize
        elif [ -f artisan ]; then
            echo "No .env file yet: skipped migrations and caching. Add .env to the site folder, then deploy again."
        fi
        BASH;

    private readonly string $delimiter;

    public function __construct(private readonly Site $site, private readonly string $deployScript)
    {
        if (! preg_match(Domain::PATTERN, $site->domain)) {
            throw new InvalidArgumentException("Invalid domain [{$site->domain}].");
        }
        if (! is_string($site->repository) || ! preg_match(self::REPOSITORY_PATTERN, $site->repository)) {
            throw new InvalidArgumentException('Invalid or missing repository.');
        }
        if (! preg_match(self::BRANCH_PATTERN, $site->branch)) {
            throw new InvalidArgumentException("Invalid branch [{$site->branch}].");
        }

        // The user's script travels in a quoted heredoc. A random end marker per deploy
        // means the script can't contain it (it would end the heredoc early and the rest
        // would run as root). Checked anyway: "can't" should be "can't", not "unlikely".
        $this->delimiter = 'SERVIO_DEPLOY_'.strtoupper(bin2hex(random_bytes(8)));
        if (str_contains($deployScript, $this->delimiter)) {
            throw new InvalidArgumentException('The deploy script contains the heredoc delimiter.');
        }
    }

    public function name(): string
    {
        return "Deploy {$this->site->domain} ({$this->site->branch})";
    }

    /** composer install on a slow server can take a while. */
    public function timeout(): int
    {
        return 1800;
    }

    protected function body(): string
    {
        $variables = implode("\n", [
            'DOMAIN='.self::arg($this->site->domain),
            'SITE_DIR='.self::arg($this->site->path()),
            'SITE_USER='.self::arg(ProvisionServer::SITE_USER),
            'DEPLOY_KEY='.self::arg($this->site->deployKeyPath()),
            'REPOSITORY='.self::arg($this->site->repository),
            'BRANCH='.self::arg($this->site->branch),
            'PHP_VERSION='.self::arg($this->site->php_version),
        ]);

        $script = rtrim(str_replace(["\r\n", "\r"], "\n", $this->deployScript));

        return $variables."\n\n".self::PREPARE
            ."step \"Saving the deploy script\"\n"
            ."cat > \"\$SCRIPT_FILE\" <<'{$this->delimiter}'\n{$script}\n{$this->delimiter}\n"
            .'chown "$SITE_USER:$SITE_USER" "$SCRIPT_FILE"'."\n\n"
            .self::DEPLOY;
    }

    private const PREPARE = <<<'BASH'
        step() { echo; echo "==> $*"; }

        step "Checking the site"
        if [ ! -d "$SITE_DIR" ]; then
            echo "$SITE_DIR doesn't exist. Run the site's setup again first." >&2
            exit 1
        fi
        if [ ! -f "$DEPLOY_KEY" ]; then
            echo "The deploy key $DEPLOY_KEY is missing. Run the site's setup again to create it." >&2
            exit 1
        fi
        echo "OK"

        # The user's script is saved to a temporary file owned by servio, run from there,
        # and deleted when this script ends (trap … EXIT runs even after a failure).
        SCRIPT_FILE="$(mktemp /tmp/servio-deploy.XXXXXX)"
        trap 'rm -f "$SCRIPT_FILE"' EXIT


        BASH;

    private const DEPLOY = <<<'BASH'
        step "Fetching $BRANCH from $REPOSITORY"
        # Everything git does runs AS servio (runuser -u), with the site's own deploy key.
        #   IdentitiesOnly: use only this key.  accept-new: trust the git host's key the first
        #   time and pin it in ~/.ssh/known_hosts (the same Trust On First Use as Servio's SSH).
        export GIT_SSH_COMMAND="ssh -i $DEPLOY_KEY -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"
        # The git part runs in a NEW bash (as servio): plain variables don't reach a child
        # process, exported ones do. runuser keeps the environment (it only sets HOME, USER…).
        export SITE_DIR REPOSITORY BRANCH
        cd "$SITE_DIR"
        runuser -u "$SITE_USER" -- bash -euo pipefail <<'SERVIO_GIT'
        if [ ! -d .git ]; then
            git init -q
            git remote add origin "$REPOSITORY"
            echo "New git checkout in $SITE_DIR."
        fi
        git remote set-url origin "$REPOSITORY"
        git fetch --depth=1 origin "$BRANCH"

        # The placeholder page CreateSite made is not part of the repository: remove it.
        if grep -qs "Created by Servio" public/index.html; then rm -f public/index.html; fi

        # Point the branch at what we fetched and make the files match it exactly.
        # Files git doesn't track (.env, storage/, uploads) are left alone.
        git checkout -q -f -B "$BRANCH" FETCH_HEAD
        git log -1 --format='Now at %h: %s (%an, %ar)'
        SERVIO_GIT

        step "Running the deploy script"
        runuser -u "$SITE_USER" -- bash -euo pipefail "$SCRIPT_FILE"

        step "Reloading PHP $PHP_VERSION-FPM"
        # OPcache keeps compiled PHP in memory: without this, PHP could keep running old code.
        systemctl reload "php$PHP_VERSION-fpm"

        step "Done"
        # Last line on purpose: Servio reads the LAST SERVIO_COMMIT, after anything the deploy
        # script printed.
        echo "SERVIO_COMMIT=$(runuser -u "$SITE_USER" -- git -C "$SITE_DIR" rev-parse HEAD)"
        BASH;
}
