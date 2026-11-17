import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import AppLayout from './Layouts/AppLayout.vue';
import GuestLayout from './Layouts/GuestLayout.vue';

createInertiaApp({
    // Browser tab title. A page sets its part with <Head title="Servers" />.
    title: (title) => (title ? `${title} · Servio` : 'Servio'),

    // The server says `Inertia::render('Auth/Login')` → we load resources/js/Pages/Auth/Login.vue.
    // import.meta.glob (not eager) = each page becomes its own JS chunk, downloaded on first visit.
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue');
        const page = pages[`./Pages/${name}.vue`];

        if (!page) {
            throw new Error(`Inertia page not found: ./Pages/${name}.vue`);
        }

        return page();
    },

    // Default layout per page. Layouts are "persistent": navigating between two pages
    // with the same layout keeps the layout instance alive (no flicker, state kept).
    layout: (name) => (name.startsWith('Auth/') ? GuestLayout : AppLayout),

    // Mount Vue: `App` is Inertia's root component, `plugin` adds <Link>, router, etc.
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },

    // The thin loading bar at the top during visits (only shown if a visit takes > 250ms).
    progress: {
        color: '#22c55e',
    },
});
