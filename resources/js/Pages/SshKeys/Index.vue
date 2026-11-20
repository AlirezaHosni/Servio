<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import Modal from '../../Components/Modal.vue';
import { confirmAction } from '../../confirm.js';

defineProps({
    keys: { type: Array, required: true }, // from SshKeyResource: no private keys in here
});

const showAddKey = ref(false);

const form = useForm({
    name: '',
    private_key: '',
    passphrase: '',
});

const submit = () => {
    form.post('/ssh-keys', {
        // Clear the secret fields whatever happens; keep the name on error so it can be fixed.
        onFinish: () => form.reset('private_key', 'passphrase'),
        // Success redirects to this SAME page, and router.post() preserves component state
        // by default, so the modal would stay open: close it ourselves.
        onSuccess: () => (showAddKey.value = false),
    });
};

// Closing (✕, Esc, backdrop, or after success) throws away what was typed: never keep a
// half-typed private key around in memory.
const onModalClose = () => {
    form.reset();
    form.clearErrors();
};

const destroy = async (key) => {
    const ok = await confirmAction({
        title: `Delete the key “${key.name}” from Servio?`,
        message: 'Nothing changes on your servers.',
        confirmLabel: 'Delete key',
        tone: 'danger',
    });

    if (ok) router.delete(`/ssh-keys/${key.id}`, { preserveScroll: true });
};

const copy = (text) => navigator.clipboard.writeText(text);

const fields = 'w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 outline-none focus:border-green-500';
</script>

<template>
    <Head title="SSH Keys" />

    <div class="flex items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">SSH Keys</h1>
            <p class="mt-1 text-zinc-400">
                Private keys Servio uses to log in to your servers. Stored encrypted; they never leave the server side.
            </p>
        </div>
        <button class="shrink-0 rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500" @click="showAddKey = true">
            Add key
        </button>
    </div>

    <div v-if="keys.length === 0" class="mt-8 rounded-xl border border-dashed border-zinc-700 p-10 text-center text-zinc-500">
        No keys yet. Add the key you already use to SSH into your servers.
    </div>

    <ul v-else class="mt-8 divide-y divide-zinc-800 rounded-xl border border-zinc-800">
        <li v-for="key in keys" :key="key.id" class="flex items-start gap-4 p-4">
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ key.name }}</p>
                <p class="mt-1 font-mono text-xs text-zinc-400">{{ key.fingerprint }}</p>
                <p class="mt-1 text-xs text-zinc-500">
                    Used by {{ key.servers_count }} server(s) · added {{ key.created_at }}
                </p>
            </div>
            <button class="text-sm text-zinc-400 hover:text-white" @click="copy(key.public_key)">Copy public key</button>
            <button class="text-sm text-red-400 hover:text-red-300" @click="destroy(key)">Delete</button>
        </li>
    </ul>

    <Modal v-model:open="showAddKey" title="Add SSH key" @close="onModalClose">
        <form class="space-y-4" @submit.prevent="submit">
            <div>
                <label class="mb-1 block text-sm text-zinc-400" for="name">Name</label>
                <input id="name" v-model="form.name" placeholder="my-laptop" autofocus :class="fields" />
                <p v-if="form.errors.name" class="mt-1 text-sm text-red-400">{{ form.errors.name }}</p>
            </div>

            <div>
                <label class="mb-1 block text-sm text-zinc-400" for="private_key">Private key</label>
                <textarea
                    id="private_key"
                    v-model="form.private_key"
                    rows="8"
                    spellcheck="false"
                    autocomplete="off"
                    placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"
                    :class="fields"
                    class="font-mono text-xs"
                />
                <p v-if="form.errors.private_key" class="mt-1 text-sm text-red-400">{{ form.errors.private_key }}</p>
                <p class="mt-1 text-xs text-zinc-500">
                    The file WITHOUT .pub, e.g. <code>~/.ssh/id_ed25519</code>
                </p>
            </div>

            <div>
                <label class="mb-1 block text-sm text-zinc-400" for="passphrase">Passphrase (if the key has one)</label>
                <input id="passphrase" v-model="form.passphrase" type="password" autocomplete="off" :class="fields" />
                <p v-if="form.errors.passphrase" class="mt-1 text-sm text-red-400">{{ form.errors.passphrase }}</p>
                <p class="mt-1 text-xs text-zinc-500">Used once to unlock the key, never stored.</p>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" class="rounded-md px-4 py-2 text-sm text-zinc-300 hover:bg-zinc-800" @click="showAddKey = false">
                    Cancel
                </button>
                <button type="submit" :disabled="form.processing" class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50">
                    {{ form.processing ? 'Checking key…' : 'Add key' }}
                </button>
            </div>
        </form>
    </Modal>
</template>
