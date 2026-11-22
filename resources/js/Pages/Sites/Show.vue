<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import EnvEditor from '../../Components/EnvEditor.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import { confirmAction } from '../../confirm.js';
import { warnOnLeave } from '../../unsavedChanges.js';

const props = defineProps({
    server: { type: Object, required: true }, // { id, name, ip_address }
    site: { type: Object, required: true }, // SiteResource (+ task)
    nginxConfig: { type: String, required: true }, // what CreateSite writes on the server
    deployScript: { type: String, required: true }, // the script the next deploy runs
    defaultDeployScript: { type: String, required: true },
    deployments: { type: Array, required: true }, // newest first, max 10
});

// While a task runs on this site (right after "Create site" you land here), refresh it.
// Deploy, delete and "run again" open the task's live log instead.
const { start, stop } = usePoll(2000, { only: ['site', 'deployments'] }, { autoStart: false });
watch(() => props.site.is_busy, (busy) => (busy ? start() : stop()), { immediate: true });

// --- Deploying ---------------------------------------------------------------------------
const repoForm = useForm({
    repository: props.site.repository ?? '',
    branch: props.site.branch ?? 'main',
    deploy_script: props.deployScript,
});

// After a save, the saved values become the form's new "clean" state (defaults()), so
// isDirty / "Unsaved changes" compares against what's stored, not what the page loaded with.
const saveRepository = () =>
    repoForm.put(`/servers/${props.server.id}/sites/${props.site.id}/repository`, {
        preserveScroll: true,
        onSuccess: () => repoForm.defaults(),
    });

const resetScript = () => (repoForm.deploy_script = props.defaultDeployScript);

// Leaving with unsaved repository/branch/script changes asks first (see unsavedChanges.js).
warnOnLeave(() => repoForm.isDirty, { message: 'Your repository, branch or deploy script changes are not saved yet.' });

const canDeploy = computed(() => props.site.status === 'active' && props.site.repository && props.site.deploy_key);

const deploy = async () => {
    const ok = await confirmAction({
        title: `Deploy “${props.site.domain}”?`,
        message: `Fetches ${props.site.branch} from ${props.site.repository} and runs the deploy script.`,
        // Deploying uses the SAVED settings: say so if the form has changes that aren't saved.
        warning: repoForm.isDirty
            ? 'You have unsaved changes below: this deploy uses the SAVED settings. Save first to deploy with your changes.'
            : 'The site updates in place: for a few seconds it can be a mix of old and new files.',
        confirmLabel: 'Deploy',
    });

    if (ok) router.post(`/servers/${props.server.id}/sites/${props.site.id}/deployments`);
};

const copied = ref(false);
const copyKey = async () => {
    await navigator.clipboard.writeText(props.site.deploy_key);
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
};

const taskUrl = computed(() => (props.site.task ? `/servers/${props.server.id}/tasks/${props.site.task.id}` : null));

const showConfig = ref(false);

const reinstall = async () => {
    const ok = await confirmAction({
        title: `Run the setup for “${props.site.domain}” again?`,
        message: 'It rewrites the nginx config and checks the folders. Files in the site are left alone.',
        confirmLabel: 'Run again',
    });

    if (ok) router.post(`/servers/${props.server.id}/sites/${props.site.id}/install`);
};

// --- Versions (Extra 1): read composer.lock / composer.json / PHP on the server --------------
const checkingVersions = ref(false);
const checkVersions = () =>
    router.post(`/servers/${props.server.id}/sites/${props.site.id}/versions`, {}, {
        preserveScroll: true,
        onStart: () => (checkingVersions.value = true),
        onFinish: () => (checkingVersions.value = false),
    });

// --- HTTPS (part D) ------------------------------------------------------------------------
const issueCertificate = async () => {
    const renewing = props.site.ssl_enabled;
    const ok = await confirmAction({
        title: renewing ? `Issue the certificate for “${props.site.domain}” again?` : `Turn on HTTPS for “${props.site.domain}”?`,
        message: renewing
            ? 'certbot keeps the current certificate if it is still valid, and rewrites the HTTPS config.'
            : `certbot asks Let's Encrypt for a free certificate, then the site is served on https:// and http:// redirects to it.`,
        details: renewing
            ? null
            : [
                  `The domain must already point to ${props.server.ip_address} (an A record). Servio checks this first.`,
                  `By continuing, you accept the Let's Encrypt Subscriber Agreement for this certificate.`,
              ],
        confirmLabel: renewing ? 'Issue again' : 'Turn on HTTPS',
    });

    if (ok) router.post(`/servers/${props.server.id}/sites/${props.site.id}/certificate`);
};

const destroy = async () => {
    const typed = await confirmAction({
        title: `Delete “${props.site.domain}”?`,
        message: 'This removes the site from the server:',
        details: [`Its nginx config and logs`, `The whole folder ${props.site.path}, with every file in it`],
        warning: "This can't be undone. Download anything you need from the server first.",
        requireText: props.site.domain,
        confirmLabel: 'Delete site',
        tone: 'danger',
    });

    // `typed` is the text the user typed (or false). The server checks it again.
    if (typed) router.delete(`/servers/${props.server.id}/sites/${props.site.id}`, { data: { confirm_domain: typed } });
};
</script>

<template>
    <Head :title="site.domain" />

    <Link :href="`/servers/${server.id}`" class="text-sm text-zinc-400 hover:text-white">← {{ server.name }}</Link>

    <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="min-w-0 truncate text-2xl font-semibold">{{ site.domain }}</h1>
        <StatusBadge :status="site.status" />

        <div class="ml-auto flex flex-wrap gap-2">
            <button
                v-if="site.repository"
                :disabled="!canDeploy"
                :title="!site.deploy_key ? 'No deploy key yet: run the setup again' : ''"
                class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium whitespace-nowrap text-white hover:bg-green-500 disabled:opacity-50"
                @click="deploy"
            >
                {{ site.status === 'deploying' ? 'Deploying…' : 'Deploy' }}
            </button>
            <a
                v-if="site.status === 'active'"
                :href="site.url"
                target="_blank"
                rel="noopener noreferrer"
                class="rounded-md border border-zinc-700 px-4 py-2 text-sm whitespace-nowrap hover:bg-zinc-800"
            >
                Visit ↗
            </a>
            <button
                :disabled="site.is_busy"
                class="rounded-md px-4 py-2 text-sm whitespace-nowrap text-red-400 hover:bg-red-950/50 disabled:opacity-50"
                @click="destroy"
            >
                Delete
            </button>
        </div>
    </div>

    <!-- What's happening now -->
    <div v-if="site.is_busy" class="mt-6 rounded-md border border-amber-800 bg-amber-950/30 p-4 text-sm text-amber-200">
        {{
            {
                creating: 'Setting up the site on the server…',
                deleting: 'Deleting the site from the server…',
                deploying: 'Deploying…',
                securing: 'Getting an SSL certificate from Let’s Encrypt…',
            }[
                site.status
            ]
        }}
        <Link v-if="taskUrl" :href="taskUrl" class="ml-1 underline">Open the live log →</Link>
    </div>
    <div v-else-if="site.status === 'failed'" class="mt-6 rounded-md border border-red-800 bg-red-950/40 p-4 text-sm text-red-300">
        The last task failed.
        <Link v-if="taskUrl" :href="taskUrl" class="underline">Read its log</Link>
        to see which step stopped, fix the cause, then
        <button class="underline" @click="reinstall">run the setup again</button>.
    </div>
    <div v-else-if="site.status === 'active'" class="mt-6 rounded-md border border-zinc-800 bg-zinc-900/50 p-4 text-sm text-zinc-300">
        nginx serves this site<template v-if="site.ssl_enabled"> over HTTPS</template>. To reach it, point the domain's DNS (an
        <strong>A record</strong> for <code class="font-mono">{{ site.domain }}</code>) at
        <code class="font-mono">{{ server.ip_address }}</code>.
    </div>

    <!-- HTTPS (step 4, part D) -->
    <div class="mt-3 flex flex-wrap items-center gap-3 rounded-xl border border-zinc-800 p-5 text-sm">
        <div class="min-w-0 flex-1">
            <p class="font-medium">
                HTTPS
                <span v-if="site.ssl_enabled" class="ml-2 rounded-full bg-green-500/15 px-2 py-0.5 text-xs font-medium text-green-400">On</span>
                <span v-else class="ml-2 rounded-full bg-zinc-800 px-2 py-0.5 text-xs font-medium text-zinc-300">Off</span>
            </p>
            <p v-if="site.ssl_enabled" class="mt-1 text-zinc-400">
                A free Let's Encrypt certificate<template v-if="site.certificate_expires_at">, valid until {{ site.certificate_expires_at }}</template>.
                certbot on the server renews it automatically about 30 days before it expires (this date is from when Servio last issued it).
            </p>
            <p v-else-if="site.can_have_certificate" class="mt-1 text-zinc-400">
                Get a free certificate from Let's Encrypt. Point the domain at this server first: Servio checks it before asking.
            </p>
            <p v-else class="mt-1 text-zinc-400">
                <code class="font-mono">{{ site.domain }}</code> is a test or local name: Let's Encrypt only issues certificates for public domains.
            </p>
        </div>
        <button
            v-if="site.can_have_certificate"
            :disabled="site.status !== 'active'"
            class="shrink-0 rounded-md border border-zinc-700 px-3 py-1.5 text-xs whitespace-nowrap hover:bg-zinc-800 disabled:opacity-50"
            @click="issueCertificate"
        >
            {{ site.status === 'securing' ? 'Issuing…' : site.ssl_enabled ? 'Issue again' : 'Turn on HTTPS' }}
        </button>
    </div>

    <dl class="mt-8 grid gap-x-8 gap-y-4 rounded-xl border border-zinc-800 p-6 sm:grid-cols-2">
        <div>
            <dt class="text-xs tracking-wide text-zinc-500 uppercase">Site folder</dt>
            <dd class="mt-1 font-mono text-sm break-all">{{ site.path }}</dd>
        </div>
        <div>
            <dt class="text-xs tracking-wide text-zinc-500 uppercase">Web root (served by nginx)</dt>
            <dd class="mt-1 font-mono text-sm break-all">{{ site.web_root }}</dd>
        </div>
        <div>
            <dt class="text-xs tracking-wide text-zinc-500 uppercase">PHP</dt>
            <dd class="mt-1">
                {{ site.versions.php ?? site.php_version }}
                <span v-if="site.versions.php_constraint" class="text-zinc-500">· the app requires {{ site.versions.php_constraint }}</span>
            </dd>
        </div>
        <div>
            <dt class="text-xs tracking-wide text-zinc-500 uppercase">Laravel</dt>
            <dd class="mt-1 flex flex-wrap items-center gap-x-3">
                <span>{{ site.versions.laravel ?? '—' }}</span>
                <span v-if="site.versions.checked_at" class="text-xs text-zinc-500">checked {{ site.versions.checked_at }}</span>
                <button
                    :disabled="checkingVersions || site.status === 'creating' || site.status === 'deleting'"
                    class="text-xs text-zinc-400 underline hover:text-white disabled:opacity-50"
                    @click="checkVersions"
                >
                    {{ checkingVersions ? 'Checking…' : site.versions.checked_at ? 'Check again' : 'Check versions' }}
                </button>
            </dd>
        </div>
        <div>
            <dt class="text-xs tracking-wide text-zinc-500 uppercase">Last task</dt>
            <dd class="mt-1">
                <Link v-if="taskUrl" :href="taskUrl" class="text-green-400 hover:underline">{{ site.task.name }}</Link>
                <span v-else>—</span>
            </dd>
        </div>
    </dl>

    <!-- Deploys (step 4, part C) -->
    <section class="mt-10">
        <h2 class="text-lg font-semibold">Deploy from git</h2>

        <!-- 1. The deploy key: what lets THIS server read THAT repository -->
        <div class="mt-3 rounded-xl border border-zinc-800 p-5 text-sm">
            <p class="font-medium">1. Give the server read access to your repository</p>
            <template v-if="site.deploy_key">
                <p class="mt-1 text-zinc-400">
                    Add this public key to the repository as a <strong class="text-zinc-200">deploy key</strong> (GitHub: the repository →
                    Settings → Deploy keys → Add deploy key). Leave “Allow write access” <strong class="text-zinc-200">off</strong>: the
                    server only needs to read.
                </p>
                <div class="mt-3 flex items-start gap-2">
                    <code class="min-w-0 flex-1 rounded-md border border-zinc-800 bg-zinc-950 px-3 py-2 font-mono text-xs break-all text-zinc-300">{{
                        site.deploy_key
                    }}</code>
                    <button class="shrink-0 rounded-md border border-zinc-700 px-3 py-2 text-xs hover:bg-zinc-800" @click="copyKey">
                        {{ copied ? 'Copied' : 'Copy' }}
                    </button>
                </div>
                <p class="mt-2 text-xs text-zinc-500">
                    The private half was created on the server and never leaves it. A public repository needs no key (use its https://
                    URL).
                </p>
            </template>
            <p v-else class="mt-1 text-amber-300/90">
                This site has no deploy key yet (it was created before deploys existed).
                <button class="underline" :disabled="site.is_busy" @click="reinstall">Run the setup again</button> to create one.
            </p>
        </div>

        <!-- 2. Repository, branch and deploy script -->
        <form class="mt-3 space-y-4 rounded-xl border border-zinc-800 p-5 text-sm" @submit.prevent="saveRepository">
            <p class="font-medium">2. Repository and deploy script</p>
            <div class="grid gap-3 sm:grid-cols-[1fr_12rem]">
                <div>
                    <label for="repo" class="mb-1 block text-xs text-zinc-500">Repository (SSH URL)</label>
                    <input
                        id="repo"
                        v-model="repoForm.repository"
                        placeholder="git@github.com:you/your-app.git"
                        spellcheck="false"
                        autocapitalize="off"
                        class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-green-500"
                    />
                    <p v-if="repoForm.errors.repository" class="mt-1 text-red-400">{{ repoForm.errors.repository }}</p>
                </div>
                <div>
                    <label for="branch" class="mb-1 block text-xs text-zinc-500">Branch</label>
                    <input
                        id="branch"
                        v-model="repoForm.branch"
                        spellcheck="false"
                        autocapitalize="off"
                        class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-green-500"
                    />
                    <p v-if="repoForm.errors.branch" class="mt-1 text-red-400">{{ repoForm.errors.branch }}</p>
                </div>
            </div>

            <div>
                <div class="mb-1 flex items-center gap-3">
                    <label for="script" class="text-xs text-zinc-500">Deploy script (runs as servio in {{ site.path }}, after the code is updated)</label>
                    <button
                        v-if="repoForm.deploy_script !== defaultDeployScript"
                        type="button"
                        class="ml-auto text-xs text-zinc-500 underline hover:text-zinc-300"
                        @click="resetScript"
                    >
                        Reset to default
                    </button>
                </div>
                <textarea
                    id="script"
                    v-model="repoForm.deploy_script"
                    rows="10"
                    spellcheck="false"
                    class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-xs leading-relaxed outline-none focus:border-green-500"
                />
                <p v-if="repoForm.errors.deploy_script" class="mt-1 text-red-400">{{ repoForm.errors.deploy_script }}</p>
            </div>

            <div class="flex items-center gap-3">
                <button
                    type="submit"
                    :disabled="repoForm.processing || !repoForm.isDirty"
                    class="rounded-md border border-zinc-700 px-4 py-2 text-sm whitespace-nowrap hover:bg-zinc-800 disabled:opacity-50"
                >
                    Save
                </button>
                <span v-if="repoForm.isDirty" class="text-xs text-amber-300/90">Unsaved changes</span>
            </div>
        </form>

        <!-- 3. The .env file (part C2): fetched only when opened, never stored by Servio -->
        <EnvEditor class="mt-3" :url="`/servers/${server.id}/sites/${site.id}/environment`" :disabled="site.is_busy" />

        <!-- History -->
        <div class="mt-6">
            <p class="text-sm font-medium">Recent deploys</p>
            <p v-if="deployments.length === 0" class="mt-2 text-sm text-zinc-500">No deploys yet.</p>
            <ul v-else class="mt-2 divide-y divide-zinc-800 rounded-xl border border-zinc-800">
                <li v-for="deployment in deployments" :key="deployment.id">
                    <component
                        :is="deployment.task_id ? Link : 'div'"
                        :href="deployment.task_id ? `/servers/${server.id}/tasks/${deployment.task_id}` : undefined"
                        class="flex items-center gap-4 px-4 py-3 text-sm"
                        :class="deployment.task_id && 'hover:bg-zinc-900'"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="truncate">
                                <span class="font-mono">{{ deployment.commit ? deployment.commit.slice(0, 7) : '—' }}</span>
                                <span class="text-zinc-500"> on {{ deployment.branch }}</span>
                            </p>
                            <p class="text-xs text-zinc-500">
                                {{ deployment.created_at }}<template v-if="deployment.by"> · by {{ deployment.by }}</template>
                            </p>
                        </div>
                        <StatusBadge :status="deployment.status" />
                    </component>
                </li>
            </ul>
        </div>
    </section>

    <section class="mt-8">
        <div class="flex flex-wrap items-center gap-3">
            <button class="text-sm text-zinc-400 hover:text-white" @click="showConfig = !showConfig">
                {{ showConfig ? '▾' : '▸' }} nginx config
            </button>
            <span class="text-xs text-zinc-500">/etc/nginx/sites-available/{{ site.domain }}</span>
            <button
                v-if="site.status === 'active'"
                class="ml-auto text-xs text-zinc-500 underline hover:text-zinc-300"
                @click="reinstall"
            >
                Rewrite config
            </button>
        </div>
        <pre
            v-if="showConfig"
            class="mt-2 overflow-x-auto rounded-lg border border-zinc-800 bg-zinc-900 p-4 font-mono text-xs leading-relaxed text-zinc-300"
        >{{ nginxConfig }}</pre>
    </section>
</template>
