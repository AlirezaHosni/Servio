<script setup>
// Layout for pages shown to logged-out visitors (Pages/Auth/*), chosen in app.js.
</script>

<template>
    <main class="flex min-h-screen items-center justify-center px-4">
        <div class="w-full max-w-sm">
            <div class="mb-8 text-center">
                <span class="text-2xl font-semibold tracking-tight">
                    <span class="text-green-500">▲</span> Servio
                </span>
            </div>

            <div class="rounded-xl border border-zinc-800 bg-zinc-900 p-6 shadow-xl">
                <!-- The page component (e.g. Login.vue) renders here. -->
                <slot />
            </div>
        </div>
    </main>
</template>
