// Funnel milestones (sign_up, calendar_connected, purchase...) that land on a visit inside the
// portal. A full page load gets them from the layout's scripts; a visit swaps the page without
// reloading, so they arrive as the `funnel` prop instead. See App\Services\FunnelTracking.

function withUmami(config, callback) {
    if (window.umami) {
        callback(window.umami);
        return;
    }
    // Opened on a page without analytics (the dashboard): load Umami for this milestone.
    let script = document.querySelector(`script[data-website-id="${config.websiteId}"]`);
    if (!script) {
        script = document.createElement('script');
        script.defer = true;
        script.src = config.scriptUrl;
        script.dataset.websiteId = config.websiteId;
        document.head.appendChild(script);
    }
    script.addEventListener('load', () => window.umami && callback(window.umami), { once: true });
}

export function reportFunnelEvents(page) {
    const funnel = page?.props?.funnel;
    if (!funnel) return;

    if (funnel.dataLayer?.length) {
        window.dataLayer = window.dataLayer || [];
        funnel.dataLayer.forEach((item) => window.dataLayer.push(item));
    }

    if (funnel.umami?.events?.length) {
        withUmami(funnel.umami, (umami) => funnel.umami.events.forEach((event) => umami.track(event)));
    }
}
