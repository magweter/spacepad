import { createApp, h } from 'vue';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { toast, toastError } from './Components/Toasts/toasts';
import { reportFunnelEvents } from './funnelEvents';
import { trackPage } from './analytics';

// A response that is not an Inertia page never opens Inertia's full-screen modal. An expired
// page (419) or session (401) reloads, which signs in again or gets a fresh token; a normal page
// (a download, a page outside the portal) is opened as a whole; anything else is a toast.
router.on('invalid', (event) => {
    event.preventDefault();
    const response = event.detail.response;
    const status = response?.status;
    if (status === 419 || status === 401) {
        toast({ title: 'This page was open for a while, so it reloads.' });
        setTimeout(() => window.location.reload(), 900);
        return;
    }
    if (status >= 200 && status < 400) {
        window.location.href = response?.request?.responseURL || window.location.href;
        return;
    }
    toastError(status >= 500 ? 'The server could not finish this. Try again in a moment.' : null);
});
router.on('exception', (event) => {
    event.preventDefault();
    toastError('There is no connection to Spacepad. Check your internet and try again.', 'Connection lost');
});
// While Vite swaps code during development, components can fail for a moment; that is not an
// error to show anyone. In development the toast names the error, so it can be traced.
let hotUpdateAt = 0;
if (import.meta.hot) {
    import.meta.hot.on('vite:beforeUpdate', () => { hotUpdateAt = Date.now(); });
    import.meta.hot.on('vite:afterUpdate', () => { hotUpdateAt = Date.now(); });
}
const duringHotUpdate = () => Date.now() - hotUpdateAt < 3000;
const detail = (error) => (import.meta.env.DEV ? error?.message || String(error) : error?.message) || null;

window.addEventListener('unhandledrejection', (event) => {
    console.error(event.reason);
    if (duringHotUpdate()) return;
    toastError(detail(event.reason));
});

// Flash messages from the server ("Switched to workspace", "Display saved") are toasts, not a bar
// at the top of the page. Only on responses from the server: going back in history replays the
// old page and must not show its message again. The sign-in page keeps its error next to the form.
function flashToasts(page) {
    const flash = page?.props?.flash || {};
    if (page?.component === 'Auth/Login') return;
    if (flash.error) toast({ title: flash.error, tone: 'danger' });
    if (flash.info) toast({ title: flash.info });
    if (flash.success) toast({ title: flash.success, tone: 'success' });
}
router.on('success', (event) => flashToasts(event.detail.page));
// Only after a visit: on the first page load the layout's scripts already sent them.
router.on('success', (event) => reportFunnelEvents(event.detail.page));
// Umami: a pageview for every page shown, history navigation included (repeats are skipped).
router.on('navigate', (event) => trackPage(event.detail.page?.props?.analytics));

createInertiaApp({
    title: (title) => (title ? `${title} - Spacepad` : 'Spacepad'),
    // Each page is its own chunk, loaded when it is first opened, so the first visit does not
    // download every screen of the portal.
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue');
        return pages[`./Pages/${name}.vue`]();
    },
    setup({ el, App, props, plugin }) {
        flashToasts(props.initialPage);
        trackPage(props.initialPage?.props?.analytics);
        const app = createApp({ render: () => h(App, props) });
        app.config.errorHandler = (error) => {
            console.error(error);
            if (duringHotUpdate()) return;
            toastError(import.meta.env.DEV ? detail(error) : null);
        };
        app.use(plugin)
            .mount(el);
    },
    progress: {
        color: '#FDA312',
    },
});
