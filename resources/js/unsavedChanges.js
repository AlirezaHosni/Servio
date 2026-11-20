import { onBeforeUnmount, onMounted, toValue } from 'vue';
import { router } from '@inertiajs/vue3';
import { confirmAction } from './confirm.js';

/**
 * Warn before leaving a page that has unsaved changes.
 *
 *     warnOnLeave(() => form.isDirty);
 *
 * Two kinds of "leaving" need two different guards:
 *
 *   1. Inertia visits (clicking a <Link>, the nav bar, router.visit): nothing reloads, so
 *      we can stop the visit (router.on('before') + preventDefault), show our own themed
 *      dialog, and continue the visit if the user says so.
 *
 *   2. Leaving the app itself (closing the tab, reloading, typing another URL): the page is
 *      really unloading. Only the browser's `beforeunload` event can stop that, and the
 *      browser shows ITS OWN generic dialog ("Leave site? Changes you made may not be
 *      saved."). Custom text was removed from browsers years ago, because scam sites abused it.
 *
 * Not guarded: the browser's Back/Forward buttons inside the app. Inertia restores the
 * previous page from history (popstate) without a visit that could be cancelled.
 */
export function warnOnLeave(isDirty, { message = 'Your changes on this page are not saved yet.' } = {}) {
    let leaving = false; // set once the user confirmed, so the repeated visit isn't stopped again
    let removeBeforeListener = null;

    const onBeforeUnload = (event) => {
        if (!toValue(isDirty)) return;
        event.preventDefault();
        event.returnValue = ''; // older browsers need this as well
    };

    onMounted(() => {
        window.addEventListener('beforeunload', onBeforeUnload);

        removeBeforeListener = router.on('before', (event) => {
            const visit = event.detail.visit;

            const ignore =
                leaving ||
                !toValue(isDirty) ||
                visit.method !== 'get' || // saving, deploying, deleting… are actions, not leaving
                visit.only.length > 0 || // partial reloads, e.g. usePoll refreshing this page
                visit.url.pathname === window.location.pathname; // same page

            if (ignore) return;

            event.preventDefault(); // stop the visit now; continue it below if the user agrees

            confirmAction({
                title: 'Leave without saving?',
                message,
                confirmLabel: 'Leave without saving',
                cancelLabel: 'Stay on this page',
                tone: 'danger', // focus starts on "Stay": a reflexive Enter keeps the changes
            }).then((ok) => {
                if (!ok) return;
                leaving = true;
                router.visit(visit.url.href);
            });
        });
    });

    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', onBeforeUnload);
        removeBeforeListener?.();
    });
}
