// Umami in the browser: pageviews with clean paths, the account pseudonym, web vitals and
// JavaScript errors, and a few interactions that only happen here. Milestones (signup,
// calendar connected, payment...) are sent by the server. The server decides everything in
// `config` (App\Services\Analytics\Umami::clientConfig): which site a page belongs to, its path
// with ids taken out, or null when nothing may be tracked.

let current = null;
let loading = null;
let lastPath = null;

function load(config) {
    if (window.umami) return Promise.resolve(window.umami);
    if (loading) return loading;

    loading = new Promise((resolve) => {
        const script = document.createElement('script');
        script.defer = true;
        script.src = config.scriptUrl;
        // The page's own site for vitals and errors; pageviews and events name their site.
        script.dataset.websiteId = config.sites[config.page?.site] || config.sites.funnel;
        script.dataset.autoTrack = 'false';
        script.dataset.performance = 'true';
        script.dataset.errors = 'true';
        if (config.environment) script.dataset.environment = config.environment;
        // No data-distinct-id: the tracker would identify on load, and trackPage identifies
        // again with the plan, which Umami counts twice.
        script.addEventListener('load', () => resolve(window.umami || null), { once: true });
        script.addEventListener('error', () => resolve(null), { once: true });
        document.head.appendChild(script);
    });

    return loading;
}

function withUmami(callback) {
    if (!current) return;
    load(current).then((umami) => umami && callback(umami));
}

/**
 * Called with the server's config on every page: the first load and each Inertia visit.
 */
export function trackPage(config) {
    if (!config) return;
    const identityChanged = config.identity?.id && config.identity.id !== current?.identity?.id;
    current = config;

    if (identityChanged) withUmami((umami) => umami.identify(config.identity.id, config.identity.data || {}));

    const page = config.page;
    if (!page?.site || page.path === lastPath) return;
    lastPath = page.path;

    const website = config.sites[page.site];
    withUmami((umami) => umami.track((props) => ({ ...props, website, url: page.path, title: document.title })));
}

/**
 * An interaction in the browser, sent to the funnel site.
 */
export function trackEvent(name, data = {}) {
    withUmami((umami) => umami.track((props) => ({ ...props, website: current.sites.funnel, url: current.page?.path || lastPath || '/', name, data })));
}

// The upgrade dialog opens from many places (a limit, a Pro badge, the menu); which one is the
// interesting part.
window.addEventListener('open-upgrade', (event) => trackEvent('upgrade_dialog_opened', { feature: event.detail?.feature || 'unknown' }));
