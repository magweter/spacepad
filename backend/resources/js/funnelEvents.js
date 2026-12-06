// Google Tag Manager events (sign_up, calendar_connected, purchase...) that land on a visit
// inside the portal. A full page load gets them from the layout's GTM snippet; a visit swaps the
// page without reloading, so they arrive as the `funnel` prop instead. See
// App\Services\FunnelTracking. Umami is separate: see analytics.js.

export function reportFunnelEvents(page) {
    const funnel = page?.props?.funnel;
    if (!funnel?.dataLayer?.length) return;

    window.dataLayer = window.dataLayer || [];
    funnel.dataLayer.forEach((item) => window.dataLayer.push(item));
}
