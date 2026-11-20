<script setup>
import { computed, watch } from 'vue';
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import SelectMenu from '../../Components/SelectMenu.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import { confirmAction } from '../../confirm.js';

const props = defineProps({
    server: { type: Object, required: true },
    tasks: { type: Array, required: true }, // the 10 latest (TaskResource: no script/output)
    sites: { type: Array, required: true }, // SiteResource
    phpVersions: { type: Array, required: true }, // ProvisionServer::PHP_VERSIONS
    defaultPhpVersion: { type: String, required: true },
    ubuntuVersions: { type: Array, required: true }, // ProvisionServer::UBUNTU_VERSIONS
});

// Poll every 2s, but ONLY while something is in progress (a connection test, a task, a
// provisioning run or a site being created/deleted), and ask only for what can change.
const { start, stop } = usePoll(2000, { only: ['server', 'tasks', 'sites'] }, { autoStart: false });

const provision = computed(() => props.server.provision);

const somethingRunning = computed(
    () =>
        props.server.is_busy ||
        provision.value.status === 'provisioning' ||
        props.tasks.some((t) => t.is_active) ||
        props.sites.some((s) => s.is_busy),
);

// --- Sites -------------------------------------------------------------------------------
const siteForm = useForm({ domain: '', web_directory: 'public' });

// Success redirects to the new site's page.
const addSite = () => siteForm.post(`/servers/${props.server.id}/sites`, { preserveScroll: true });

// --- Provisioning ------------------------------------------------------------------------
// Re-running is safe (the recipe checks before it changes anything), so it keeps the version
// already installed: switching versions on a provisioned server is step 6's job.
const provisionForm = useForm({ php_version: provision.value.php_version ?? props.defaultPhpVersion });

// Provisioning installs packages (so it needs root) and only knows some Ubuntu versions
// (unsupported_reason comes from ProvisionServer::unsupportedReason, from the last test).
const canProvision = computed(
    () =>
        props.server.status === 'connected' &&
        props.server.ssh_user === 'root' &&
        !provision.value.unsupported_reason &&
        provision.value.status !== 'provisioning',
);

// Options for the PHP picker; the default version is marked as the recommended one.
const phpOptions = computed(() =>
    props.phpVersions.map((version) => ({
        value: version,
        label: `PHP ${version}`,
        hint: version === props.defaultPhpVersion ? 'Recommended' : undefined,
    })),
);

const provisionServer = async () => {
    const again = provision.value.status !== null;

    const ok = again
        ? await confirmAction({
              title: `Run provisioning again on “${props.server.name}”?`,
              message: "It's safe: steps that are already done are skipped, and the rest is fixed or finished.",
              confirmLabel: 'Run again',
          })
        : await confirmAction({
              title: `Provision “${props.server.name}” with PHP ${provisionForm.php_version}?`,
              message: 'Servio will install and set up:',
              details: [
                  `nginx and PHP ${provisionForm.php_version} (PHP-FPM and the command line)`,
                  'Composer and git',
                  'The servio user, which will own your sites',
                  `A firewall: only SSH (port ${props.server.ssh_port}), 80 and 443 stay open`,
              ],
              warning: 'Use a fresh Ubuntu server: anything else listening on other ports will be blocked.',
              confirmLabel: 'Provision server',
          });

    // Success redirects to the task page, where the live log is.
    if (ok) provisionForm.post(`/servers/${props.server.id}/provision`);
};

const provisionLogUrl = computed(() =>
    provision.value.task_id ? `/servers/${props.server.id}/tasks/${provision.value.task_id}` : null,
);

watch(somethingRunning, (busy) => (busy ? start() : stop()), { immediate: true });

// "Run command": the server redirects to the new task's page, where the live log is.
const command = useForm({ command: '' });
const runCommand = () => command.post(`/servers/${props.server.id}/tasks`);

const testConnection = () => {
    router.post(`/servers/${props.server.id}/connection-test`, {}, { preserveScroll: true });
};

// The job's error message for a mismatch starts with this (HostKeyMismatchException::for).
const hostKeyChanged = computed(() => props.server.last_error?.startsWith('Host key changed') ?? false);

const forgetHostKey = async () => {
    const ok = await confirmAction({
        title: 'Forget the pinned host key?',
        message:
            'Only do this if you KNOW the server changed (for example, you reinstalled it). ' +
            "If you didn't, someone may be intercepting the connection.",
        warning: 'Servio will reconnect and trust whatever key it sees next. Compare the new fingerprint with the server afterwards.',
        confirmLabel: 'Forget host key',
        tone: 'danger',
    });

    if (ok) {
        router.delete(`/servers/${props.server.id}/host-key`, { preserveScroll: true });
    }
};

const destroy = async () => {
    const ok = await confirmAction({
        title: `Remove “${props.server.name}” from Servio?`,
        message: 'Nothing is changed on the server itself.',
        confirmLabel: 'Remove server',
        tone: 'danger',
    });

    if (ok) router.delete(`/servers/${props.server.id}`);
};
</script>

<template>
    <Head :title="server.name" />

    <div class="flex flex-wrap items-center gap-4">
        <h1 class="text-2xl font-semibold">{{ server.name }}</h1>
        <StatusBadge :status="server.status" />

        <div class="ml-auto flex gap-2">
            <button
                :disabled="server.is_busy"
                class="rounded-md border border-zinc-700 px-4 py-2 text-sm hover:bg-zinc-800 disabled:opacity-50"
                @click="testConnection"
            >
                {{ server.is_busy ? 'Testing…' : 'Test connection' }}
            </button>
            <button class="rounded-md px-4 py-2 text-sm text-red-400 hover:bg-red-950/50" @click="destroy">Remove</button>
        </div>
    </div>

    <p class="mt-1 font-mono text-sm text-zinc-400">{{ server.ssh_user }}@{{ server.ip_address }}:{{ server.ssh_port }}</p>

    <div v-if="server.status === 'failed' && server.last_error" class="mt-6 rounded-md border border-red-800 bg-red-950/40 p-4 text-sm text-red-300">
        <p class="font-medium">Connection failed</p>
        <p class="mt-1 break-words">{{ server.last_error }}</p>
        <button
            v-if="hostKeyChanged"
            class="mt-3 rounded-md border border-red-700 px-3 py-1.5 text-xs font-medium text-red-200 hover:bg-red-900/50"
            @click="forgetHostKey"
        >
            I reinstalled this server: forget the old host key
        </button>
    </div>

    <div v-if="server.is_busy" class="mt-6 rounded-md border border-amber-800 bg-amber-950/30 p-4 text-sm text-amber-200">
        Connecting… This runs in a background job. If it stays here, make sure a queue worker is running:
        <code class="ml-1 rounded bg-black/40 px-1.5 py-0.5">php artisan queue:work</code>
    </div>

    <dl class="mt-8 grid gap-x-8 gap-y-4 rounded-xl border border-zinc-800 p-6 sm:grid-cols-2">
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">Operating system</dt>
            <dd class="mt-1">{{ server.os_name ?? '—' }}</dd>
        </div>
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">Last connected</dt>
            <dd class="mt-1">{{ server.last_connected_at ?? 'never' }}</dd>
        </div>
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">SSH key</dt>
            <dd class="mt-1">{{ server.ssh_key?.name }}</dd>
        </div>
        <div>
            <dt class="text-xs uppercase tracking-wide text-zinc-500">Host key (trusted on first use)</dt>
            <dd class="mt-1 break-all font-mono text-xs">
                <template v-if="server.host_key_fingerprint">{{ server.host_key_type }} {{ server.host_key_fingerprint }}</template>
                <template v-else>not pinned yet</template>
            </dd>
            <button
                v-if="server.host_key_fingerprint && !server.is_busy"
                class="mt-2 text-xs text-zinc-500 underline hover:text-zinc-300"
                @click="forgetHostKey"
            >
                Forget host key
            </button>
        </div>
    </dl>

    <!-- Provisioning: install what sites need (step 4, part A) -->
    <section class="mt-10">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="text-lg font-semibold">Provisioning</h2>
            <StatusBadge v-if="provision.status" :status="provision.status" />
        </div>

        <div class="mt-3 rounded-xl border border-zinc-800 p-5 text-sm">
            <p v-if="provision.status === 'provisioned'" class="text-zinc-300">
                Ready for sites: nginx, PHP {{ provision.php_version }}, Composer and git, provisioned {{ provision.provisioned_at }}.
            </p>
            <p v-else-if="provision.status === 'provisioning'" class="text-amber-200">
                Installing PHP {{ provision.php_version }} and the rest… This takes a few minutes.
            </p>
            <p v-else-if="provision.status === 'failed'" class="text-red-300">
                The last run failed. Read the log to see which step stopped, fix the cause, and run it again.
            </p>
            <p v-else class="text-zinc-400">
                Installs nginx, PHP-FPM, Composer and git, creates the <code class="font-mono">servio</code> user that will own your
                sites, and turns on the firewall (SSH port {{ server.ssh_port }}, 80 and 443 stay open). For a fresh Ubuntu
                {{ ubuntuVersions.join(' or ') }} LTS server.
            </p>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <!-- The version is chosen once; re-runs keep it (changing PHP comes in step 6). -->
                <SelectMenu
                    v-if="provision.status === null"
                    v-model="provisionForm.php_version"
                    :options="phpOptions"
                    aria-label="PHP version"
                    class="w-52"
                />

                <button
                    :disabled="!canProvision || provisionForm.processing"
                    class="shrink-0 rounded-md px-4 py-2 text-sm font-medium whitespace-nowrap disabled:opacity-50"
                    :class="provision.status === null ? 'bg-green-600 text-white hover:bg-green-500' : 'border border-zinc-700 hover:bg-zinc-800'"
                    @click="provisionServer"
                >
                    {{ provision.status === null ? 'Provision server' : provision.status === 'provisioning' ? 'Provisioning…' : 'Run again' }}
                </button>

                <Link v-if="provisionLogUrl" :href="provisionLogUrl" class="text-green-400 hover:underline">
                    {{ provision.status === 'provisioning' ? 'Open the live log →' : 'Last log →' }}
                </Link>
            </div>

            <p v-if="provisionForm.errors.php_version" class="mt-2 text-red-400">{{ provisionForm.errors.php_version }}</p>
            <p v-if="server.status !== 'connected'" class="mt-3 text-xs text-zinc-500">
                Test the connection first: provisioning needs a working, trusted SSH connection.
            </p>
            <p v-else-if="provision.unsupported_reason" class="mt-3 text-xs text-amber-300/90">
                {{ provision.unsupported_reason }}
            </p>
            <p v-else-if="server.ssh_user !== 'root'" class="mt-3 text-xs text-amber-300/90">
                Provisioning installs packages, so it must connect as <code class="font-mono">root</code> (this server uses
                <code class="font-mono">{{ server.ssh_user }}</code>).
            </p>
        </div>
    </section>

    <!-- Sites (step 4, part B) -->
    <section class="mt-10">
        <h2 class="text-lg font-semibold">Sites</h2>

        <ul v-if="sites.length" class="mt-3 divide-y divide-zinc-800 rounded-xl border border-zinc-800">
            <li v-for="site in sites" :key="site.id">
                <Link :href="`/servers/${server.id}/sites/${site.id}`" class="flex items-center gap-4 px-4 py-3 hover:bg-zinc-900">
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-medium">{{ site.domain }}</p>
                        <p class="truncate text-xs text-zinc-500">PHP {{ site.php_version }} · {{ site.web_root }}</p>
                    </div>
                    <StatusBadge :status="site.status" />
                </Link>
            </li>
        </ul>

        <form
            v-if="provision.status === 'provisioned'"
            class="mt-3 rounded-xl border border-zinc-800 p-5"
            @submit.prevent="addSite"
        >
            <p class="text-sm font-medium">Add a site</p>
            <div class="mt-3 grid gap-3 sm:grid-cols-[1fr_12rem_auto] sm:items-start">
                <div>
                    <label for="site-domain" class="mb-1 block text-xs text-zinc-500">Domain</label>
                    <input
                        id="site-domain"
                        v-model="siteForm.domain"
                        placeholder="example.com"
                        autocapitalize="off"
                        spellcheck="false"
                        class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-green-500"
                    />
                    <p v-if="siteForm.errors.domain" class="mt-1 text-sm text-red-400">{{ siteForm.errors.domain }}</p>
                </div>
                <div>
                    <label for="site-web-dir" class="mb-1 block text-xs text-zinc-500">Web directory</label>
                    <input
                        id="site-web-dir"
                        v-model="siteForm.web_directory"
                        spellcheck="false"
                        class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-green-500"
                    />
                    <p v-if="siteForm.errors.web_directory" class="mt-1 text-sm text-red-400">{{ siteForm.errors.web_directory }}</p>
                </div>
                <button
                    type="submit"
                    :disabled="siteForm.processing || !siteForm.domain.trim()"
                    class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium whitespace-nowrap text-white hover:bg-green-500 disabled:opacity-50 sm:mt-5"
                >
                    Create site
                </button>
            </div>
            <p class="mt-3 text-xs text-zinc-500">
                Creates <code class="font-mono">/home/servio/&lt;domain&gt;</code> with a placeholder page and an nginx config serving the web
                directory (Laravel: <code class="font-mono">public</code>) with PHP {{ provision.php_version }}.
            </p>
        </form>

        <p v-else class="mt-3 text-sm text-zinc-500">Provision this server first: sites need nginx and PHP.</p>
    </section>

    <!-- Run command -->
    <section class="mt-10">
        <h2 class="text-lg font-semibold">Run command</h2>
        <p class="mt-1 text-sm text-amber-300/90">
            ⚠ Runs as <code class="font-mono">{{ server.ssh_user }}</code> on this server, with no undo. Every run is recorded below.
        </p>

        <form class="mt-3 space-y-3" @submit.prevent="runCommand">
            <textarea
                v-model="command.command"
                rows="4"
                spellcheck="false"
                placeholder="uptime && df -h /"
                class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-sm outline-none focus:border-green-500"
                @keydown.ctrl.enter="runCommand"
            />
            <p v-if="command.errors.command" class="text-sm text-red-400">{{ command.errors.command }}</p>
            <div class="flex items-center gap-3">
                <button
                    type="submit"
                    :disabled="command.processing || !command.command.trim()"
                    class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50"
                >
                    Run
                </button>
                <span class="text-xs text-zinc-500">Ctrl+Enter</span>
            </div>
        </form>
    </section>

    <!-- Recent tasks -->
    <section class="mt-10">
        <h2 class="text-lg font-semibold">Recent tasks</h2>

        <p v-if="tasks.length === 0" class="mt-3 text-sm text-zinc-500">Nothing has run on this server yet.</p>

        <ul v-else class="mt-3 divide-y divide-zinc-800 rounded-xl border border-zinc-800">
            <li v-for="task in tasks" :key="task.id">
                <Link :href="`/servers/${server.id}/tasks/${task.id}`" class="flex items-center gap-4 px-4 py-3 hover:bg-zinc-900">
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-mono text-sm">{{ task.name }}</p>
                        <p class="text-xs text-zinc-500">
                            {{ task.created_at }}
                            <template v-if="task.started_by"> · by {{ task.started_by }}</template>
                            <template v-if="task.duration"> · {{ task.duration }}</template>
                            <template v-if="task.exit_code !== null"> · exit {{ task.exit_code }}</template>
                        </p>
                    </div>
                    <StatusBadge :status="task.status" />
                </Link>
            </li>
        </ul>
    </section>
</template>
