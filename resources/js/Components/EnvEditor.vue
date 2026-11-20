<script setup>
import { computed, ref } from 'vue';
import { requestJson } from '../http.js';
import { warnOnLeave } from '../unsavedChanges.js';

/**
 * The .env editor for one site (step 4, part C2).
 *
 * The file is fetched ONLY when the user opens the editor (requestJson, not Inertia props),
 * kept in this component's memory, and forgotten when it's closed or the page is left.
 * Servio stores no copy: the server is the source of truth.
 */
const props = defineProps({
    url: { type: String, required: true }, // /servers/{server}/sites/{site}/environment
    disabled: { type: Boolean, default: false }, // e.g. while a task runs on the site
});

const open = ref(false);
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const notice = ref('');

const content = ref(''); // what's in the textarea
const loaded = ref(''); // what the server had when we loaded it
const hash = ref('none'); // its sha256 (or "none"), sent back so a concurrent change is detected
const exists = ref(true);
const suggested = ref(null); // .env.example with a fresh APP_KEY, when there's no .env yet

const dirty = computed(() => open.value && content.value !== loaded.value);

warnOnLeave(() => dirty.value, { message: 'Your .env changes are not saved yet.' });

const load = async () => {
    loading.value = true;
    error.value = '';
    notice.value = '';

    const { ok, data } = await requestJson(props.url);
    loading.value = false;

    if (!ok) {
        error.value = data.message ?? 'Could not load the .env file.';
        return;
    }

    content.value = loaded.value = data.content;
    hash.value = data.hash;
    exists.value = data.exists;
    suggested.value = data.suggested;
    open.value = true;
};

const useSuggestion = () => (content.value = suggested.value);

const save = async () => {
    saving.value = true;
    error.value = '';
    notice.value = '';

    const { ok, status, data } = await requestJson(props.url, {
        method: 'PUT',
        body: { env_content: content.value, expected_hash: hash.value },
    });
    saving.value = false;

    if (!ok) {
        error.value = data.message ?? (status === 422 ? Object.values(data.errors ?? {}).flat()[0] : null) ?? 'Saving failed.';
        return;
    }

    // What we just saved is now the server's version.
    loaded.value = content.value.replace(/\r\n?/g, '\n');
    content.value = loaded.value;
    hash.value = data.hash;
    exists.value = true;
    suggested.value = null;
    notice.value = data.message;
};

// Forget the secrets: clear them from memory, not just hide them.
const close = () => {
    if (dirty.value && !window.confirm('Close the editor and lose your unsaved .env changes?')) return;

    open.value = false;
    content.value = loaded.value = '';
    hash.value = 'none';
    suggested.value = null;
    notice.value = '';
};
</script>

<template>
    <div class="rounded-xl border border-zinc-800 p-5 text-sm">
        <div class="flex flex-wrap items-center gap-3">
            <p class="font-medium">3. Environment (.env)</p>
            <button
                v-if="!open"
                :disabled="loading || disabled"
                class="ml-auto rounded-md border border-zinc-700 px-3 py-1.5 text-xs whitespace-nowrap hover:bg-zinc-800 disabled:opacity-50"
                @click="load"
            >
                {{ loading ? 'Loading…' : 'Edit .env' }}
            </button>
            <button v-else class="ml-auto text-xs text-zinc-500 underline hover:text-zinc-300" @click="close">Close and forget</button>
        </div>

        <p class="mt-1 text-zinc-400">
            The site's secrets (database password, APP_KEY, API keys). Loaded from the server only when you open it. Servio keeps no copy,
            never writes it to a task log, and never shows it to the assistant.
        </p>

        <p v-if="error" class="mt-3 rounded-md border border-red-900/70 bg-red-950/40 px-3 py-2 text-red-300">{{ error }}</p>

        <template v-if="open">
            <div v-if="!exists" class="mt-3 rounded-md border border-amber-900/70 bg-amber-950/30 px-3 py-2 text-amber-200">
                There's no .env on the server yet.
                <button v-if="suggested" class="underline" @click="useSuggestion">Start from .env.example with a new APP_KEY</button>
            </div>

            <textarea
                v-model="content"
                rows="16"
                spellcheck="false"
                autocomplete="off"
                autocapitalize="off"
                aria-label=".env file contents"
                class="mt-3 w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 font-mono text-xs leading-relaxed outline-none focus:border-green-500"
                placeholder="APP_NAME=…"
            />

            <div class="mt-3 flex flex-wrap items-center gap-3">
                <button
                    :disabled="saving || !dirty || disabled"
                    class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium whitespace-nowrap text-white hover:bg-green-500 disabled:opacity-50"
                    @click="save"
                >
                    {{ saving ? 'Saving…' : 'Save .env' }}
                </button>
                <span v-if="dirty" class="text-xs text-amber-300/90">Unsaved changes</span>
                <span v-else-if="notice" class="text-xs text-green-400">{{ notice }}</span>
            </div>
            <p class="mt-2 text-xs text-zinc-500">
                Saving replaces the file, rebuilds Laravel's config cache (if the site uses one) and reloads PHP-FPM.
            </p>
        </template>
    </div>
</template>
