<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import StatusBadge from '../../Components/StatusBadge.vue';
import { confirmAction } from '../../confirm.js';

const props = defineProps({
    server: { type: Object, required: true }, // { id, name, ip_address }
    site: { type: Object, required: true }, // SiteResource (+ task)
    nginxConfig: { type: String, required: true }, // what CreateSite writes on the server
});

// While the create task runs (right after "Create site" you land here), refresh the site.
// Delete and "run again" open the task's live log instead, so this page doesn't poll a site
// that is about to disappear.
const { start, stop } = usePoll(2000, { only: ['site'] }, { autoStart: false });
watch(() => props.site.is_busy, (busy) => (busy ? start() : stop()), { immediate: true });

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

        <div class="ml-auto flex gap-2">
            <a
                v-if="site.status === 'active'"
                :href="`http://${site.domain}`"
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
    <div
        v-if="site.status === 'creating' || site.status === 'deleting'"
        class="mt-6 rounded-md border border-amber-800 bg-amber-950/30 p-4 text-sm text-amber-200"
    >
        {{ site.status === 'creating' ? 'Setting up the site on the server…' : 'Deleting the site from the server…' }}
        <Link v-if="taskUrl" :href="taskUrl" class="ml-1 underline">Open the live log →</Link>
    </div>
    <div v-else-if="site.status === 'failed'" class="mt-6 rounded-md border border-red-800 bg-red-950/40 p-4 text-sm text-red-300">
        The last task failed.
        <Link v-if="taskUrl" :href="taskUrl" class="underline">Read its log</Link>
        to see which step stopped, fix the cause, then
        <button class="underline" @click="reinstall">run the setup again</button>.
    </div>
    <div v-else-if="site.status === 'active'" class="mt-6 rounded-md border border-zinc-800 bg-zinc-900/50 p-4 text-sm text-zinc-300">
        nginx serves this site. To reach it, point the domain's DNS (an <strong>A record</strong> for
        <code class="font-mono">{{ site.domain }}</code>) at <code class="font-mono">{{ server.ip_address }}</code>.
        HTTPS comes in a later step.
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
            <dd class="mt-1">{{ site.php_version }}</dd>
        </div>
        <div>
            <dt class="text-xs tracking-wide text-zinc-500 uppercase">Last task</dt>
            <dd class="mt-1">
                <Link v-if="taskUrl" :href="taskUrl" class="text-green-400 hover:underline">{{ site.task.name }}</Link>
                <span v-else>—</span>
            </dd>
        </div>
    </dl>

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
