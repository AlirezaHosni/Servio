<?php

namespace App\Services\Actions;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Recipes\CreateSite;
use App\Recipes\DeleteSite;
use App\Recipes\DeploySite;
use App\Recipes\IssueCertificate;
use App\Recipes\ProvisionServer;
use App\Recipes\Recipe;
use App\Services\Tasks\TaskRunner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Every action that starts a task on a server, written ONCE and used by two callers:
 *
 *   a button   (controllers)        → start the task now
 *   the assistant (part E tools)   → start it after a human approved
 *
 * Each method checks the preconditions, CLAIMS the row with a conditional UPDATE, creates the
 * task and LINKS it, all in one transaction, and returns the task NOT started: the caller
 * starts it after the commit (see "Link Before You Start").
 *
 * Who may do it (policies) is NOT checked here: the controller (Gate) and the tools (only the
 * user's own servers) check it before calling. Refusals throw ActionRefused with a message.
 */
class ServerActions
{
    public function __construct(private readonly TaskRunner $runner) {}

    /** @throws ActionRefused */
    public function provision(Server $server, string $phpVersion, User $user): Task
    {
        // Never tested = host key not pinned yet, and we don't know if SSH works at all.
        if ($server->status !== ServerStatus::Connected) {
            throw new ActionRefused('Test the connection first: provisioning needs a working, trusted SSH connection.');
        }

        // Wrong or unknown OS: say so now, instead of failing in step 1 on the server.
        if ($reason = ProvisionServer::unsupportedReason($server)) {
            throw new ActionRefused($reason);
        }

        $recipe = new ProvisionServer($server, $phpVersion);

        $task = DB::transaction(function () use ($server, $recipe, $phpVersion, $user) {
            // Conditional UPDATE: only one request can move it to "provisioning".
            $claimed = Server::whereKey($server->id)
                ->where(fn ($query) => $query
                    ->whereNull('provision_status')
                    ->orWhere('provision_status', '!=', ProvisionStatus::Provisioning->value))
                ->update([
                    'provision_status' => ProvisionStatus::Provisioning->value,
                    'php_version' => $phpVersion,
                ]);

            if ($claimed === 0) {
                return null;
            }

            $task = $this->runner->createFromRecipe($server, $recipe, $user);
            $server->forceFill(['provision_task_id' => $task->id])->save();

            return $task;
        });

        return $task ?? throw new ActionRefused('This server is already being provisioned.');
    }

    /**
     * $domain and $webDirectory must be validated already (StoreSiteRequest, CreateSiteTool);
     * the recipe checks them again.
     *
     * @return Site with its task loaded (not started)
     *
     * @throws ActionRefused
     */
    public function createSite(Server $server, string $domain, string $webDirectory, User $user): Site
    {
        if ($server->provision_status !== ProvisionStatus::Provisioned) {
            throw new ActionRefused('Provision this server first: sites need nginx and PHP.');
        }

        try {
            return DB::transaction(function () use ($server, $domain, $webDirectory, $user) {
                $site = new Site(['domain' => $domain, 'web_directory' => $webDirectory]);
                $site->server()->associate($server);
                $site->php_version = $server->php_version;
                $site->save();

                $this->link($site, new CreateSite($site), $user);

                return $site;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Check-then-act race (TOCTOU): validation's SELECT said "free", then another
            // request inserted the same domain before our INSERT, and the unique index stopped
            // us. That's the expected case, but CHECK it instead of assuming it: any other
            // unique index failing here is a real bug, and must not be shown as "duplicate".
            // (The transaction rolled back, so this query sees the other request's row.)
            if (! $server->sites()->where('domain', $domain)->exists()) {
                throw $e;
            }

            throw new ActionRefused('This server already has a site with this domain.');
        }
    }

    /** Run CreateSite again: after a failure, or to rewrite the nginx config. */
    public function reinstallSite(Site $site, User $user): Task
    {
        return $this->claimAndLink($site, [SiteStatus::Active, SiteStatus::Failed], SiteStatus::Creating, new CreateSite($site), $user);
    }

    /** The caller checks the typed confirmation (the form, or the approval card). */
    public function deleteSite(Site $site, User $user): Task
    {
        return $this->claimAndLink($site, [SiteStatus::Active, SiteStatus::Failed], SiteStatus::Deleting, new DeleteSite($site), $user);
    }

    /** @throws ActionRefused */
    public function deploySite(Site $site, User $user): Task
    {
        // Explain what's missing instead of failing on the server.
        if ($site->repository === null) {
            throw new ActionRefused('Connect a repository first.');
        }
        if ($site->deploy_key === null) {
            throw new ActionRefused('This site has no deploy key yet: run its setup again to create one.');
        }

        $recipe = new DeploySite($site, $site->deploy_script ?? DeploySite::DEFAULT_SCRIPT);

        $task = DB::transaction(function () use ($site, $recipe, $user) {
            if (! $this->claim($site, [SiteStatus::Active], SiteStatus::Deploying)) {
                return null;
            }

            $task = $this->link($site, $recipe, $user);

            $deployment = new Deployment;
            $deployment->forceFill(['branch' => $site->branch, 'status' => 'running']);
            $deployment->site()->associate($site);
            $deployment->task()->associate($task);
            $deployment->user()->associate($user);
            $deployment->save();

            return $task;
        });

        // The status we loaded was "active", so someone else claimed it a moment ago.
        return $task ?? throw new ActionRefused($site->status === SiteStatus::Active
            ? 'A task is already running for this site. Wait for it to finish.'
            : 'Only an active site can be deployed. Wait for the running task, or run the setup again.');
    }

    /** @throws ActionRefused */
    public function issueCertificate(Site $site, User $user): Task
    {
        // Explain it here instead of failing on the server (or at Let's Encrypt).
        if (! IssueCertificate::isPublicDomain($site->domain)) {
            throw new ActionRefused("Let's Encrypt only issues certificates for public domains. {$site->domain} is a test or local name.");
        }

        $recipe = new IssueCertificate($site);

        $task = DB::transaction(fn () => $this->claim($site, [SiteStatus::Active], SiteStatus::Securing)
            ? $this->link($site, $recipe, $user)
            : null);

        return $task ?? throw new ActionRefused($site->status === SiteStatus::Active || $site->status->isBusy()
            ? 'A task is already running for this site. Wait for it to finish.'
            : 'Only an active site can get a certificate. Run the setup again first.');
    }

    /**
     * @param  list<SiteStatus>  $from
     *
     * @throws ActionRefused
     */
    private function claimAndLink(Site $site, array $from, SiteStatus $to, Recipe $recipe, User $user): Task
    {
        $task = DB::transaction(fn () => $this->claim($site, $from, $to) ? $this->link($site, $recipe, $user) : null);

        return $task ?? throw new ActionRefused('A task is already running for this site. Wait for it to finish.');
    }

    /**
     * UPDATE sites SET status = $to WHERE id = ? AND status IN ($from): two clicks, two tabs,
     * or a click and an approval at once can't start two tasks. Did WE change the row?
     *
     * @param  list<SiteStatus>  $from
     */
    private function claim(Site $site, array $from, SiteStatus $to): bool
    {
        $claimed = Site::whereKey($site->id)
            ->whereIn('status', array_map(fn (SiteStatus $status) => $status->value, $from))
            ->update(['status' => $to->value]) === 1;

        if ($claimed) {
            $site->status = $to;
            $site->syncOriginalAttribute('status');
        }

        return $claimed;
    }

    private function link(Site $site, Recipe $recipe, User $user): Task
    {
        $task = $this->runner->createFromRecipe($site->server, $recipe, $user);
        $site->forceFill(['task_id' => $task->id])->save();
        $site->setRelation('task', $task);

        return $task;
    }
}
