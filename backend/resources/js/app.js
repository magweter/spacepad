import Alpine from 'alpinejs';
import { trackPage } from './analytics';

window.Alpine = Alpine;
Alpine.start();

// Umami on the Blade pages: the layout puts the server's config on window.
trackPage(window.spacepadAnalytics);
