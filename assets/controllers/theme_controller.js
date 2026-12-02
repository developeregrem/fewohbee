import { Controller } from '@hotwired/stimulus';

const COOKIE = 'feb_scheme';

/*
 * Colour scheme of the page (on <html>). base.html.twig renders theme and scheme already
 * (App\Twig\ThemeExtension), so nothing flashes while the page loads. This controller
 * - remembers the device's scheme in a cookie: the server renders it for "automatic" on the
 *   next page load (also on the login page, where no user and so no choice is known),
 * - follows the device for "automatic", also when it switches while the page is open,
 * - colours the browser's bar (and the status bar of the installed app) like the top bar.
 */
export default class extends Controller {
    connect() {
        this.root = document.documentElement;
        this.followsDevice = (this.root.dataset.themePreference || 'auto') === 'auto';
        this.mediaQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
        this.onDeviceChange = () => this.update();
        this.mediaQuery?.addEventListener('change', this.onDeviceChange);
        this.update();
    }

    disconnect() {
        this.mediaQuery?.removeEventListener('change', this.onDeviceChange);
    }

    update() {
        if (this.mediaQuery) {
            const deviceScheme = this.mediaQuery.matches ? 'dark' : 'light';
            const path = this.root.dataset.basePath || '/';
            document.cookie = `${COOKIE}=${deviceScheme}; path=${path}; max-age=31536000; samesite=lax`;
            if (this.followsDevice && this.root.dataset.bsTheme !== deviceScheme) {
                this.root.dataset.bsTheme = deviceScheme;
            }
        }
        this.applyBarColour();
    }

    /* The browser's bar takes the colour of the top bar (the theme's surface) */
    applyBarColour() {
        const colour = getComputedStyle(this.root).getPropertyValue('--feb-surface').trim();
        if (colour === '') {
            return;
        }
        let meta = document.head.querySelector('meta[name="theme-color"]');
        if (!meta) {
            meta = document.createElement('meta');
            meta.name = 'theme-color';
            document.head.append(meta);
        }
        meta.content = colour;
    }
}
