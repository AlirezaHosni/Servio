<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import Modal from '../../Components/Modal.vue';
import SelectMenu from '../../Components/SelectMenu.vue';
import StatusBadge from '../../Components/StatusBadge.vue';

const props = defineProps({
    servers: { type: Array, required: true },
    keys: { type: Array, required: true }, // [{ id, name, fingerprint }] for the dropdown
});

const showAddServer = ref(false);

// The key's name, with its fingerprint underneath, so two similar names can't be confused.
const keyOptions = computed(() => props.keys.map((key) => ({ value: key.id, label: key.name, hint: key.fingerprint })));

const form = useForm({
    name: '',
    ip_address: '',
    ssh_port: 22,
    ssh_user: 'root',
    ssh_key_id: props.keys[0]?.id ?? null,
});

// Success redirects to /servers/{id} (another page component), so the modal simply
// goes away with this page. On a validation error Laravel redirects back here, and
// router.post() preserves state: the modal stays open with the errors shown inside.
const submit = () => form.post('/servers');

const onModalClose = () => {
    form.reset();
    form.clearErrors();
};

const fields = 'w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 outline-none focus:border-green-500';
</script>

<template>
    <Head title="Servers" />

    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-semibold">Servers</h1>
        <button class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500" @click="showAddServer = true">
            Add server
        </button>
    </div>

    <div v-if="servers.length === 0" class="mt-8 rounded-xl border border-dashed border-zinc-700 p-10 text-center text-zinc-500">
        No servers yet.
    </div>

    <ul v-else class="mt-8 divide-y divide-zinc-800 rounded-xl border border-zinc-800">
        <li v-for="server in servers" :key="server.id">
            <!-- prefetch: Inertia loads the page on hover, so the click feels instant -->
            <Link :href="`/servers/${server.id}`" prefetch class="flex items-center gap-4 p-4 hover:bg-zinc-900">
                <div class="min-w-0 flex-1">
                    <p class="font-medium">{{ server.name }}</p>
                    <p class="font-mono text-xs text-zinc-400">
                        {{ server.ssh_user }}@{{ server.ip_address }}:{{ server.ssh_port }}
                        <span v-if="server.os_name" class="font-sans text-zinc-500"> · {{ server.os_name }}</span>
                    </p>
                </div>
                <StatusBadge :status="server.status" />
            </Link>
        </li>
    </ul>

    <Modal v-model:open="showAddServer" title="Add server" @close="onModalClose">
        <div v-if="keys.length === 0" class="rounded-md border border-amber-800 bg-amber-950/40 p-4 text-sm text-amber-200">
            You need an SSH key first.
            <Link href="/ssh-keys" class="underline">Add one</Link>, then come back.
        </div>

        <form v-else class="space-y-4" @submit.prevent="submit">
            <p class="text-sm text-zinc-400">An existing server you can already SSH into. Servio tests the connection right away.</p>

            <div>
                <label class="mb-1 block text-sm text-zinc-400" for="name">Name</label>
                <input id="name" v-model="form.name" placeholder="production-1" autofocus :class="fields" />
                <p v-if="form.errors.name" class="mt-1 text-sm text-red-400">{{ form.errors.name }}</p>
            </div>

            <div class="grid grid-cols-[1fr_110px] gap-3">
                <div>
                    <label class="mb-1 block text-sm text-zinc-400" for="ip">IP address or hostname</label>
                    <input id="ip" v-model="form.ip_address" placeholder="203.0.113.10" :class="fields" class="font-mono" />
                    <p v-if="form.errors.ip_address" class="mt-1 text-sm text-red-400">{{ form.errors.ip_address }}</p>
                </div>
                <div>
                    <label class="mb-1 block text-sm text-zinc-400" for="port">SSH port</label>
                    <input id="port" v-model.number="form.ssh_port" type="number" :class="fields" />
                    <p v-if="form.errors.ssh_port" class="mt-1 text-sm text-red-400">{{ form.errors.ssh_port }}</p>
                </div>
            </div>

            <div>
                <label class="mb-1 block text-sm text-zinc-400" for="user">SSH user</label>
                <input id="user" v-model="form.ssh_user" :class="fields" class="font-mono" />
                <p v-if="form.errors.ssh_user" class="mt-1 text-sm text-red-400">{{ form.errors.ssh_user }}</p>
            </div>

            <div>
                <label id="key-label" class="mb-1 block text-sm text-zinc-400" for="key">SSH key</label>
                <SelectMenu id="key" v-model="form.ssh_key_id" :options="keyOptions" labelledby="key-label" mono />
                <p v-if="form.errors.ssh_key_id" class="mt-1 text-sm text-red-400">{{ form.errors.ssh_key_id }}</p>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" class="rounded-md px-4 py-2 text-sm text-zinc-300 hover:bg-zinc-800" @click="showAddServer = false">
                    Cancel
                </button>
                <button type="submit" :disabled="form.processing" class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50">
                    Add server
                </button>
            </div>
        </form>
    </Modal>
</template>
