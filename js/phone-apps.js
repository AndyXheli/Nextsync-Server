/**
 * The NextSync phone apps: where to get them, and QR codes for those links. Used by the web app
 * ("Get the phone app" in the menu) and the admin page (Overview).
 *
 * The QR codes show only for apps that have a link here. While the apps are in beta the links go to
 * TestFlight and Google Play testing, with a note under each code. When the apps are released,
 * swap in the store links and clear the notes.
 */
(function () {
    'use strict';

    const LINKS = {
        iphone: 'https://testflight.apple.com/join/8kBuxPwm', // later: the App Store link
        android: 'https://play.google.com/apps/testing/com.andyxheli.nextsync', // later: https://play.google.com/store/apps/details?id=com.andyxheli.nextsync
    };
    // Shown under each code while the app is in beta; set to '' once it's in the store.
    const NOTES = {
        iphone: 'Beta, via TestFlight',
        android: 'Beta, via Google Play',
    };
    const ready = Object.keys(LINKS).filter((k) => LINKS[k]);

    let loading = null;
    /** The QR library (js/vendor/qrcode.js), loaded the first time a code is drawn. */
    function load() {
        if (window.qrcode) {
            return Promise.resolve(window.qrcode);
        }
        if (!loading) {
            loading = new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = window.OC ? window.OC.linkTo('nextsync', 'js/vendor/qrcode.js') : '/apps/nextsync/js/vendor/qrcode.js';
                const nonce = document.querySelector('script[nonce]');
                if (nonce) {
                    s.nonce = nonce.nonce || nonce.getAttribute('nonce');
                }
                s.onload = () => resolve(window.qrcode);
                s.onerror = () => {
                    loading = null;
                    reject(new Error('QR library did not load'));
                };
                document.head.append(s);
            });
        }
        return loading;
    }

    /**
     * An <svg> QR code for url. Always black on white with a quiet border, so phone cameras read it
     * in dark mode too. Drawn in the browser; the link isn't sent anywhere.
     */
    async function code(url, label) {
        const lib = await load();
        const qr = lib(0, 'M');
        qr.addData(url);
        qr.make();
        const n = qr.getModuleCount();
        const quiet = 4;
        const size = n + quiet * 2;
        let d = '';
        for (let r = 0; r < n; r++) {
            for (let c = 0; c < n; c++) {
                if (qr.isDark(r, c)) {
                    d += 'M' + (c + quiet) + ' ' + (r + quiet) + 'h1v1h-1z';
                }
            }
        }
        const NS = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
        svg.setAttribute('class', 'ns-qr');
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', label);
        svg.setAttribute('shape-rendering', 'crispEdges');
        const bg = document.createElementNS(NS, 'rect');
        bg.setAttribute('width', size);
        bg.setAttribute('height', size);
        bg.setAttribute('fill', '#fff');
        const p = document.createElementNS(NS, 'path');
        p.setAttribute('d', d);
        p.setAttribute('fill', '#000');
        svg.append(bg, p);
        return svg;
    }

    // Nothing to show until at least one app has a link.
    window.NextSyncPhoneApps = ready.length ? { links: LINKS, notes: NOTES, code } : null;
})();
