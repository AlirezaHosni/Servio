<script setup>
import { Head, useForm } from '@inertiajs/vue3';

// useForm = reactive form state + helpers:
//   form.post(url)   → Inertia visit (XHR) to Laravel
//   form.errors      → filled automatically from Laravel validation errors
//   form.processing  → true while the request is in flight
const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post('/login', {
        // Never keep the password in memory longer than needed (success OR failure).
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Log in" />

    <h1 class="mb-6 text-lg font-semibold">Log in to your panel</h1>

    <form class="space-y-4" @submit.prevent="submit">
        <div>
            <label for="email" class="mb-1 block text-sm text-zinc-400">Email</label>
            <input
                id="email"
                v-model="form.email"
                type="email"
                autocomplete="username"
                required
                autofocus
                class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 outline-none focus:border-green-500"
            />
            <!-- Comes from LoginRequest: validation rules or ValidationException::withMessages() -->
            <p v-if="form.errors.email" class="mt-1 text-sm text-red-400">{{ form.errors.email }}</p>
        </div>

        <div>
            <label for="password" class="mb-1 block text-sm text-zinc-400">Password</label>
            <input
                id="password"
                v-model="form.password"
                type="password"
                autocomplete="current-password"
                required
                class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 outline-none focus:border-green-500"
            />
            <p v-if="form.errors.password" class="mt-1 text-sm text-red-400">{{ form.errors.password }}</p>
        </div>

        <label class="flex items-center gap-2 text-sm text-zinc-400">
            <input v-model="form.remember" type="checkbox" class="accent-green-500" />
            Remember me
        </label>

        <button
            type="submit"
            :disabled="form.processing"
            class="w-full rounded-md bg-green-600 px-4 py-2 font-medium text-white hover:bg-green-500 disabled:opacity-50"
        >
            {{ form.processing ? 'Logging in…' : 'Log in' }}
        </button>
    </form>
</template>
