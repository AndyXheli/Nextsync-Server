/* NextSync web app: timeline, albums, map, people, tags, folders, archive, and public album links.
 * Plain JavaScript on Nextcloud's own styles; talks to the OCS API in docs/API.md. */
(function () {
    'use strict';

    const root = document.getElementById('nextsync-app');
    if (!root) {
        return;
    }
    const cfg = JSON.parse(root.dataset.config || '{}');

    // Script errors go to Nextcloud's log (signed-in users only; the server keeps at most 20 an
    // hour per user), so problems in the browser show up next to the server's.
    let report = () => {};
    if (cfg.mode === 'user') {
        let sent = 0;
        report = (message, where, stack) => {
            // Harmless browser notices, and errors from other sites' scripts the browser hides.
            if (sent >= 5 || /ResizeObserver loop|^Script error\.?$/.test(String(message))) {
                return;
            }
            sent++;
            try {
                fetch(window.OC.linkToOCS('apps/nextsync/api/v1', 2) + 'client-error', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', requesttoken: (window.OC && window.OC.requestToken) || '' },
                    body: JSON.stringify({ message: String(message || ''), where: String(where || ''), stack: String(stack || ''), view: location.hash, version: cfg.version || '' }),
                }).catch(() => {});
            } catch (e) {
                // nothing to do
            }
        };
        window.addEventListener('error', (e) => {
            // Only our own script (not other apps' or the browser's).
            if (e.filename && !e.filename.includes('/nextsync/')) {
                return;
            }
            report(e.message, (e.filename || '') + ':' + (e.lineno || 0) + ':' + (e.colno || 0), e.error && e.error.stack);
        });
        window.addEventListener('unhandledrejection', (e) => {
            const r = e.reason;
            if (r && r.name === 'AbortError') {
                return;
            }
            const stack = r && r.stack ? String(r.stack) : '';
            if (stack && !stack.includes('/nextsync/')) {
                return;
            }
            report(r && r.message ? r.message : String(r), 'promise', stack);
        });
    }
    const PUBLIC = cfg.mode === 'public';
    const TZ = PUBLIC ? (Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC') : (cfg.tz || 'UTC');
    const PAGE = 200;

    // ------------------------------------------------------------------ helpers

    function T(s, vars) {
        if (window.t) {
            return window.t('nextsync', s, vars || {});
        }
        return s.replace(/{(\w+)}/g, (m, k) => (vars && k in vars ? vars[k] : m));
    }
    function N(one, many, n, vars) {
        if (window.n) {
            return window.n('nextsync', one, many, n, Object.assign({ n }, vars || {}));
        }
        return (n === 1 ? one : many).replace(/%n|{n}/g, n);
    }
    function el(tag, attrs, ...kids) {
        const e = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs || {})) {
            if (v === null || v === undefined || v === false) {
                continue;
            }
            if (k === 'class') {
                e.className = v;
            } else if (k === 'text') {
                e.textContent = v;
            } else if (k.startsWith('on') && typeof v === 'function') {
                e.addEventListener(k.slice(2), v);
            } else if (k === 'style' && typeof v === 'object') {
                for (const [prop, val] of Object.entries(v)) {
                    if (prop.startsWith('--')) {
                        e.style.setProperty(prop, val);
                    } else {
                        e.style[prop] = val;
                    }
                }
            } else {
                e.setAttribute(k, v === true ? '' : v);
            }
        }
        for (const kid of kids.flat()) {
            if (kid !== null && kid !== undefined && kid !== false) {
                e.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
            }
        }
        return e;
    }
    const ICONS = {
        timeline: 'M4 4h7v7H4zm2 2v3h3V6zm7-2h7v7h-7zm2 2v3h3V6zM4 13h7v7H4zm2 2v3h3v-3zm7-2h7v7h-7zm2 2v3h3v-3z',
        photos: 'M4 5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2zm2 0v9.6l3.3-3.3a1 1 0 0 1 1.4 0L14 14.6l1.3-1.3a1 1 0 0 1 1.4 0L18 14.6V5zm9 3.5a1.5 1.5 0 1 0 3 0 1.5 1.5 0 0 0-3 0z',
        album: 'M5 3h11a2 2 0 0 1 2 2v1h1a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2v-1H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm3 5v11h11V8zm-3-3v11h1V8a2 2 0 0 1 2-2h8V5z',
        map: 'M9 3 3 5.5v15.3l6-2.5 6 2.5 6-2.5V3l-6 2.5zm0 2.2 6 2.5v11.1l-6-2.5zM5 6.8l2-.8v11.1l-2 .8zm12 .2 2-.8v11.1l-2 .8z',
        people: 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm0-2a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm7 2a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM2 20c0-3.3 3-6 7-6s7 2.7 7 6h-2c0-2.2-2.2-4-5-4s-5 1.8-5 4zm14.5-5.9c3 .2 5.5 2.4 5.5 5.9h-2c0-2.3-1.6-3.7-3.6-3.9z',
        tag: 'M3 3h8l10 10-8 8L3 11zm2 2v5.2l8 8 5.2-5.2-8-8zm2.5 1a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3z',
        folder: 'M3 5a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zm2 0v14h14V7h-7.8l-2-2z',
        archive: 'M3 4h18v5h-1v11H4V9H3zm2 2v1h14V6zm1 3v9h12V9zm3 2h6v2H9z',
        video: 'M4 5h11a2 2 0 0 1 2 2v2.5l4-3v11l-4-3V17a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zm0 2v10h11V7z',
        play: 'M8 5v14l11-7z',
        restore: 'M13 3a9 9 0 0 0-9 9H1l3.9 3.9.1.1L9 12H6a7 7 0 1 1 2.05 4.95l-1.42 1.42A9 9 0 1 0 13 3zm-1 5v5l4.28 2.54.72-1.21-3.5-2.08V8z',
        live: 'M12 8a4 4 0 1 1 0 8 4 4 0 0 1 0-8zm0-6a10 10 0 1 1 0 20 10 10 0 0 1 0-20zm0 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16z',
        close: 'M6.4 5 12 10.6 17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6l5.6-5.6L5 6.4z',
        left: 'M15.4 5.4 14 4l-8 8 8 8 1.4-1.4L8.8 12z',
        right: 'M8.6 5.4 10 4l8 8-8 8-1.4-1.4 6.6-6.6z',
        info: 'M11 7h2v2h-2zm0 4h2v6h-2zm1-9a10 10 0 1 1 0 20 10 10 0 0 1 0-20zm0 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16z',
        download: 'M11 3h2v9.2l3.3-3.3 1.4 1.4-5.7 5.7-5.7-5.7 1.4-1.4 3.3 3.3zM4 18h16v2H4z',
        trash: 'M9 3h6l1 1h4v2H4V4h4zM5 7h14l-1 14H6zm2 2 .8 10h8.4L17 9z',
        calendar: 'M7 2h2v2h6V2h2v2h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2zM5 10v10h14V10zm0-2h14V6H5z',
        pin: 'M12 2a7 7 0 0 1 7 7c0 5-7 13-7 13S5 14 5 9a7 7 0 0 1 7-7zm0 4.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z',
        check: 'M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z',
        plus: 'M11 5h2v6h6v2h-6v6h-2v-6H5v-2h6z',
        share: 'M18 2a3 3 0 1 1-2.8 4.1L8.9 9.4a3 3 0 0 1 0 1.2l6.3 3.3A3 3 0 1 1 15 15.5l-6.3-3.3a3 3 0 1 1 0-4.4L15 4.5A3 3 0 0 1 18 2z',
        link: 'M10.6 13.4a1 1 0 0 1 0-1.4l3.6-3.6a1 1 0 1 1 1.4 1.4L12 13.4a1 1 0 0 1-1.4 0zM7.1 20.5a4.5 4.5 0 0 1-3.2-7.7l2.8-2.8 1.4 1.4-2.8 2.8a2.5 2.5 0 0 0 3.5 3.5l2.8-2.8 1.4 1.4-2.8 2.8a4.5 4.5 0 0 1-3.1 1.4zm10.2-6.6-1.4-1.4 2.8-2.8a2.5 2.5 0 0 0-3.5-3.5L12.4 9 11 7.6l2.8-2.8a4.5 4.5 0 0 1 6.4 6.4z',
        edit: 'M15.2 3.3a2 2 0 0 1 2.8 0l2.7 2.7a2 2 0 0 1 0 2.8L9 20.5H3.5V15zm-1.4 4.2L5.5 15.8v2.7h2.7l8.3-8.3zm1.4-1.4 2.7 2.7 1.4-1.4-2.7-2.7z',
        heart: 'M12 21s-7.4-4.6-9.5-9.2C1 8.3 3.1 4.5 6.8 4.5c2 0 3.4 1 4.2 2.3.8-1.3 2.2-2.3 4.2-2.3 3.7 0 5.8 3.8 4.3 7.3C19.4 16.4 12 21 12 21zm0-2.4c2.3-1.5 6-4.4 7.3-7.6.9-2.2-.3-4.5-2.7-4.5-1.6 0-2.8 1.1-3.5 2.6h-2.2c-.7-1.5-1.9-2.6-3.5-2.6-2.4 0-3.6 2.3-2.7 4.5C6 14.2 9.7 17.1 12 18.6z',
        heartfill: 'M12 21s-7.4-4.6-9.5-9.2C1 8.3 3.1 4.5 6.8 4.5c2 0 3.4 1 4.2 2.3.8-1.3 2.2-2.3 4.2-2.3 3.7 0 5.8 3.8 4.3 7.3C19.4 16.4 12 21 12 21z',
        phone: 'M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm0 2v16h10V4zm4 13h2v2h-2z',
        copy: 'M8 3h11a2 2 0 0 1 2 2v11h-2V5H8zM5 7h10a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2zm0 2v11h10V9z',
        star: 'M12 3l2.7 5.6 6.3.9-4.5 4.4 1 6.2L12 17.2 6.5 20.1l1-6.2L3 9.5l6.3-.9z',
        sparkle: 'M11 2l2.1 5.9L19 10l-5.9 2.1L11 18l-2.1-5.9L3 10l5.9-2.1zm8 11 1 2.6 2.6 1-2.6 1L19 20.2l-1-2.6-2.6-1 2.6-1z',
        unarchive: 'M3 4h18v5h-1v11H4V9H3zm2 2v1h14V6zm1 3v9h12V9zm6 1 3.5 3.5-1.4 1.4L13 13.8V17h-2v-3.2l-1.1 1.1-1.4-1.4z',
        files: 'M6 2h8l6 6v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm0 2v16h12V9h-5V4z',
        minus: 'M5 11h14v2H5z',
        menu: 'M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z',
        search: 'M10 3a7 7 0 0 1 5.6 11.2l5.1 5.1-1.4 1.4-5.1-5.1A7 7 0 1 1 10 3zm0 2a5 5 0 1 0 0 10 5 5 0 0 0 0-10z',
    };
    function icon(name, size) {
        const s = size || 20;
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', s);
        svg.setAttribute('height', s);
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'nsa-icon');
        const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        p.setAttribute('d', ICONS[name] || '');
        svg.append(p);
        return svg;
    }
    function button(label, iconName, onclick, opts) {
        const o = opts || {};
        const b = el('button', {
            type: 'button',
            class: 'nsa-btn' + (o.primary ? ' nsa-btn--primary' : '') + (o.iconOnly ? ' nsa-btn--icon' : '') + (o.danger ? ' nsa-btn--danger' : '') + (o.cls ? ' ' + o.cls : ''),
            title: o.iconOnly ? label : (o.title || null),
            'aria-label': o.iconOnly ? label : null,
            onclick,
        }, iconName ? icon(iconName, 18) : null, o.iconOnly ? null : el('span', { text: label }));
        if (o.disabled) {
            b.disabled = true;
        }
        return b;
    }
    function url(path) {
        return window.OC ? window.OC.generateUrl(path) : '/index.php' + path;
    }
    function token() {
        return document.head.dataset.requesttoken || (window.OC && window.OC.requestToken) || '';
    }
    async function ocs(path, method, body) {
        const base = window.OC ? window.OC.linkToOCS('apps/nextsync/api/v1', 2) : '/ocs/v2.php/apps/nextsync/api/v1/';
        const sep = path.includes('?') ? '&' : '?';
        const res = await fetch(base + path + sep + 'format=json', {
            method: method || 'GET',
            headers: { 'OCS-APIRequest': 'true', 'Accept': 'application/json', 'Content-Type': 'application/json', 'requesttoken': token() },
            body: body ? JSON.stringify(body) : undefined,
            credentials: 'same-origin',
        });
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            // not JSON
        }
        const payload = data && data.ocs ? data.ocs.data : null;
        if (!res.ok) {
            throw new Error((payload && payload.message) || T('Something went wrong ({status})', { status: res.status }));
        }
        return payload;
    }
    async function getJSON(path) {
        const res = await fetch(url(path), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const data = await res.json().catch(() => null);
        if (!res.ok) {
            throw new Error((data && data.message) || T('Something went wrong ({status})', { status: res.status }));
        }
        return data;
    }
    function toast(msg, isError) {
        let box = document.querySelector('.nsa-toasts');
        if (!box) {
            box = el('div', { class: 'nsa-toasts', role: 'status', 'aria-live': 'polite' });
            document.body.append(box);
        }
        const t = el('div', { class: 'nsa-toast' + (isError ? ' nsa-toast--error' : ''), text: msg });
        box.append(t);
        setTimeout(() => t.remove(), isError ? 7000 : 3500);
    }
    /**
     * A toast that stays while something runs: update(text, fraction) changes it, done() removes it.
     */
    function progressToast(msg) {
        let box = document.querySelector('.nsa-toasts');
        if (!box) {
            box = el('div', { class: 'nsa-toasts', role: 'status', 'aria-live': 'polite' });
            document.body.append(box);
        }
        const text = el('span', { text: msg });
        const fill = el('span', { class: 'nsa-toast__fill' });
        const t = el('div', { class: 'nsa-toast nsa-toast--progress' }, el('span', { class: 'nsa-spinner', 'aria-hidden': 'true' }), text, el('span', { class: 'nsa-toast__bar' }, fill));
        box.append(t);
        return {
            update(m, f) {
                text.textContent = m;
                fill.style.width = Math.round(Math.max(0, Math.min(1, f)) * 100) + '%';
            },
            done() {
                t.remove();
            },
        };
    }
    function fail(e) {
        console.error(e);
        // A bug in the web app (not a server answer like "not found"): log it on the server too.
        if (e instanceof TypeError || e instanceof ReferenceError || e instanceof RangeError || e instanceof SyntaxError) {
            report(e.message, 'caught', e.stack);
        }
        toast(e && e.message ? e.message : String(e), true);
    }
    function bytes(n) {
        if (n == null) {
            return '';
        }
        const u = ['B', 'KB', 'MB', 'GB', 'TB'];
        let i = 0;
        while (n >= 1024 && i < u.length - 1) {
            n /= 1024;
            i++;
        }
        return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + u[i];
    }

    // ------------------------------------------------------------------ dates (in TZ)

    const fmtCache = {};
    function fmt(opts) {
        const k = JSON.stringify(opts);
        if (!fmtCache[k]) {
            fmtCache[k] = new Intl.DateTimeFormat(undefined, Object.assign({ timeZone: TZ }, opts));
        }
        return fmtCache[k];
    }
    function dayKey(ts) {
        const p = {};
        for (const x of fmt({ year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date(ts * 1000))) {
            p[x.type] = x.value;
        }
        return p.year + '-' + p.month + '-' + p.day;
    }
    function dayDate(key) {
        const [y, m, d] = key.split('-').map(Number);
        return new Date(Date.UTC(y, m - 1, d, 12));
    }
    function dayTitle(key) {
        const today = dayKey(Date.now() / 1000);
        const yest = dayKey(Date.now() / 1000 - 86400);
        if (key === today) {
            return T('Today');
        }
        if (key === yest) {
            return T('Yesterday');
        }
        const d = dayDate(key);
        const sameYear = key.slice(0, 4) === today.slice(0, 4);
        return new Intl.DateTimeFormat(undefined, Object.assign({ timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric' }, sameYear ? {} : { year: 'numeric' })).format(d);
    }
    function monthTitle(key) {
        return new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', month: 'long', year: 'numeric' }).format(dayDate(key));
    }
    function monthShort(key) {
        return new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', month: 'short', year: 'numeric' }).format(dayDate(key));
    }
    function fullDate(ts) {
        return fmt({ weekday: 'long', year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(ts * 1000));
    }
    function rangeText(start, end) {
        if (!start || !end) {
            return '';
        }
        const a = dayKey(start);
        const b = dayKey(end);
        const f = new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', month: 'short', day: 'numeric', year: 'numeric' });
        return a === b ? f.format(dayDate(a)) : (f.formatRange ? f.formatRange(dayDate(a), dayDate(b)) : f.format(dayDate(a)) + ' – ' + f.format(dayDate(b)));
    }
    /** Wall-clock time in TZ -> epoch seconds. */
    function wallToEpoch(y, mo, d, h, mi) {
        const guess = Date.UTC(y, mo - 1, d, h, mi);
        const off = tzOffset(guess);
        let t = guess - off;
        const off2 = tzOffset(t);
        if (off2 !== off) {
            t = guess - off2;
        }
        return Math.round(t / 1000);
    }
    function tzOffset(ms) {
        const p = {};
        for (const x of fmt({ year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(ms))) {
            p[x.type] = x.value;
        }
        const asUtc = Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour % 24, +p.minute, +p.second);
        return asUtc - Math.floor(ms / 1000) * 1000;
    }
    function epochToLocalInput(ts) {
        const p = {};
        for (const x of fmt({ year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(ts * 1000))) {
            p[x.type] = x.value;
        }
        return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
    }

    // ------------------------------------------------------------------ blurhash (placeholder colours)

    const B83 = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz#$%*+,-.:;=?@[]^_{|}~';
    function b83(s) {
        let v = 0;
        for (const c of s) {
            v = v * 83 + B83.indexOf(c);
        }
        return v;
    }
    const blurCache = new Map();
    function blurhashUrl(hash) {
        if (!hash || hash.length < 6) {
            return null;
        }
        if (blurCache.has(hash)) {
            return blurCache.get(hash);
        }
        let out = null;
        try {
            const sizeFlag = b83(hash[0]);
            const nx = (sizeFlag % 9) + 1;
            const ny = Math.floor(sizeFlag / 9) + 1;
            const maxV = (b83(hash[1]) + 1) / 166;
            const lin = (c) => {
                const v = c / 255;
                return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
            };
            const srgb = (v) => {
                const x = Math.max(0, Math.min(1, v));
                return Math.round((x <= 0.0031308 ? x * 12.92 : 1.055 * Math.pow(x, 1 / 2.4) - 0.055) * 255);
            };
            const sp = (v, e) => Math.sign(v) * Math.pow(Math.abs(v), e);
            const colors = [];
            const dc = b83(hash.slice(2, 6));
            colors.push([lin(dc >> 16), lin((dc >> 8) & 255), lin(dc & 255)]);
            for (let i = 1; i < nx * ny; i++) {
                const v = b83(hash.slice(4 + i * 2, 6 + i * 2));
                const q = (x) => sp((x - 9) / 9, 2) * maxV;
                colors.push([q(Math.floor(v / 361)), q(Math.floor(v / 19) % 19), q(v % 19)]);
            }
            const W = 24;
            const H = 24;
            const c = document.createElement('canvas');
            c.width = W;
            c.height = H;
            const ctx = c.getContext('2d');
            const img = ctx.createImageData(W, H);
            for (let y = 0; y < H; y++) {
                for (let x = 0; x < W; x++) {
                    let r = 0;
                    let g = 0;
                    let b = 0;
                    for (let j = 0; j < ny; j++) {
                        for (let i = 0; i < nx; i++) {
                            const basis = Math.cos(Math.PI * x * i / W) * Math.cos(Math.PI * y * j / H);
                            const col = colors[i + j * nx];
                            r += col[0] * basis;
                            g += col[1] * basis;
                            b += col[2] * basis;
                        }
                    }
                    const o = 4 * (x + y * W);
                    img.data[o] = srgb(r);
                    img.data[o + 1] = srgb(g);
                    img.data[o + 2] = srgb(b);
                    img.data[o + 3] = 255;
                }
            }
            ctx.putImageData(img, 0, 0);
            out = c.toDataURL();
        } catch (e) {
            out = null;
        }
        blurCache.set(hash, out);
        return out;
    }

    // ------------------------------------------------------------------ media URLs

    function isVideo(item) {
        return item.mime && item.mime.startsWith('video/');
    }
    function isOwn(item) {
        return !PUBLIC && item.owner === cfg.user;
    }
    function previewUrl(item, size, crop) {
        const s = size || 256;
        if (PUBLIC) {
            return url(`/apps/nextsync/s/${cfg.token}/preview/${item.fileId}`) + `?x=${s}&y=${s}&a=${crop ? 0 : 1}&c=${item.etag}`;
        }
        if (!isOwn(item) && item._album) {
            return url(`/apps/nextsync/album/${item._album}/preview/${item.fileId}`) + `?x=${s}&y=${s}&a=${crop ? 0 : 1}&c=${item.etag}`;
        }
        return url('/core/preview') + `?fileId=${item.fileId}&x=${s}&y=${s}&a=${crop ? 0 : 1}&forceIcon=0&c=${item.etag}`;
    }
    function fileUrl(item, fileId, download) {
        const id = fileId || item.fileId;
        const q = download ? '?download=1' : '';
        if (PUBLIC) {
            return url(`/apps/nextsync/s/${cfg.token}/file/${id}`) + q;
        }
        if (!isOwn(item) && item._album) {
            return url(`/apps/nextsync/album/${item._album}/file/${id}`) + q;
        }
        return url(`/apps/nextsync/file/${id}`) + q;
    }
    function davUrl(item) {
        const enc = item.path.split('/').map(encodeURIComponent).join('/');
        return (window.OC ? window.OC.linkToRemote('dav') : '/remote.php/dav') + '/files/' + encodeURIComponent(cfg.user) + '/' + enc;
    }
    function filesAppUrl(item) {
        const dir = item.path.includes('/') ? item.path.slice(0, item.path.lastIndexOf('/')) : '';
        return url('/apps/files/') + '?dir=/' + encodeURIComponent(dir).replace(/%2F/g, '/') + '&openfile=' + item.fileId;
    }

    // ------------------------------------------------------------------ sources

    /** A view of photos: days() for the layout, page(offset) for the items. */
    function serverSource(view, extra) {
        const ctx = extra || {};
        const src = {
            key: view,
            ctx,
            /** Narrowing set by the toolbar: filter words, and a date range (Unix seconds). */
            params: { filter: '', from: 0, to: 0 },
            q() {
                const p = src.params;
                return (p.filter ? '&filter=' + encodeURIComponent(p.filter) : '') + (p.from ? '&from=' + p.from : '') + (p.to ? '&to=' + p.to : '');
            },
            async days() {
                return ocs('photos/days?view=' + encodeURIComponent(src.key) + '&tz=' + encodeURIComponent(TZ) + src.q());
            },
            async page(offset, limit) {
                const r = await ocs('photos?view=' + encodeURIComponent(src.key) + '&offset=' + offset + '&limit=' + limit + src.q());
                for (const it of r.items) {
                    it._album = ctx.album || null;
                }
                return r;
            },
        };
        return src;
    }
    function publicSource() {
        return {
            key: 'public',
            ctx: {},
            async days() {
                return getJSON(`/apps/nextsync/s/${cfg.token}/days?tz=` + encodeURIComponent(TZ));
            },
            async page(offset, limit) {
                return getJSON(`/apps/nextsync/s/${cfg.token}/photos?offset=${offset}&limit=${limit}`);
            },
        };
    }
    // ------------------------------------------------------------------ shell

    const state = {
        view: null,
        cleanup: [],
        albums: null,
    };
    const app = el('div', { class: 'nsa-shell' + (PUBLIC ? ' nsa-shell--public' : '') });
    const nav = el('nav', { class: 'nsa-nav', 'aria-label': T('NextSync') });
    const main = el('main', { class: 'nsa-main', tabindex: '-1' });
    const mainWrap = el('div', { class: 'nsa-mainwrap' }, main);
    root.append(app);
    if (!PUBLIC) {
        app.append(nav);
    }
    app.append(mainWrap);

    const NAV = [
        ['timeline', T('Timeline'), 'timeline', '#/'],
        ['favorites', T('Favorites'), 'heart', '#/favorites'],
        ['places', T('Places'), 'pin', '#/places'],
        ['albums', T('Albums'), 'album', '#/albums'],
        ['people', T('People'), 'people', '#/people'],
        ['tags', T('Things'), 'tag', '#/tags'],
        '-',
        ['map', T('Map'), 'map', '#/map'],
        ['folders', T('Folders'), 'folder', '#/folders'],
        ['videos', T('Videos'), 'video', '#/videos'],
        ['archive', T('Archive'), 'archive', '#/archive'],
        ['duplicates', T('Duplicates'), 'copy', '#/duplicates'],
        ['deleted', T('Recently deleted'), 'trash', '#/deleted'],
    ];
    const navSearch = PUBLIC ? null : searchBox();
    const navList = el('ul', { class: 'nsa-nav__list' });
    if (!PUBLIC) {
        const collapseBtn = el('button', { type: 'button', class: 'nsa-nav__collapse', onclick: () => setCollapsed(!app.classList.contains('is-collapsed')) }, icon('left', 18));
        const searchIconBtn = el('button', { type: 'button', class: 'nsa-nav__item nsa-nav__searchbtn', 'data-label': T('Search photos'), 'aria-label': T('Search photos'), onclick: () => {
            setCollapsed(false);
            navSearch.querySelector('input').focus();
        } }, icon('search', 20));
        nav.append(el('div', { class: 'nsa-nav__brand' }, el('img', { class: 'nsa-nav__logo', alt: '', src: window.OC ? window.OC.imagePath('nextsync', 'logo') : '' }), el('strong', { text: 'NextSync' }), collapseBtn), navSearch, searchIconBtn, navList);
        if (window.NextSyncPhoneApps) {
            nav.append(el('div', { class: 'nsa-nav__foot' }, el('button', { type: 'button', class: 'nsa-nav__item nsa-nav__apps', 'data-label': T('Get the phone app'), onclick: () => phoneAppsDialog() },
                icon('phone', 20), el('span', { class: 'nsa-nav__label', text: T('Get the phone app') }))));
        }
        let stored = null;
        try {
            stored = window.localStorage.getItem('nextsync.navCollapsed');
        } catch (e) {
            // storage off: start open
        }
        setCollapsed(stored === '1', true);
    }
    /** Shrink the side bar to icons (remembered in this browser). */
    function setCollapsed(on, initial) {
        app.classList.toggle('is-collapsed', on);
        const btn = nav.querySelector('.nsa-nav__collapse');
        if (btn) {
            btn.setAttribute('aria-label', on ? T('Show menu names') : T('Shrink menu'));
            btn.setAttribute('aria-expanded', on ? 'false' : 'true');
            btn.dataset.label = on ? T('Show menu names') : T('Shrink menu');
        }
        if (!initial) {
            try {
                window.localStorage.setItem('nextsync.navCollapsed', on ? '1' : '0');
            } catch (e) {
                // not remembered
            }
            // Grids and the map re-measure themselves (ResizeObserver).
        }
    }

    function renderNav(active) {
        navList.replaceChildren(...NAV.map((x) => {
            if (x === '-') {
                return el('li', { class: 'nsa-nav__sep', role: 'separator' });
            }
            const [key, label, ic, href] = x;
            if (key === 'people' && !cfg.people) {
                return null;
            }
            return el('li', {}, el('a', { href, class: 'nsa-nav__item' + (key === active ? ' is-active' : ''), 'aria-current': key === active ? 'page' : null, 'data-label': label }, icon(ic, 20), el('span', { class: 'nsa-nav__label', text: label })));
        }).filter(Boolean));
    }

    function clearView() {
        for (const fn of state.cleanup.splice(0)) {
            try {
                fn();
            } catch (e) {
                // ignore
            }
        }
        main.replaceChildren();
        main.scrollTop = 0;
    }
    function onCleanup(fn) {
        state.cleanup.push(fn);
    }

    function header(title, sub, actions) {
        return el('header', { class: 'nsa-head' },
            el('div', { class: 'nsa-head__titles' }, el('h2', { class: 'nsa-head__title', text: title }), sub ? el('p', { class: 'nsa-head__sub', text: sub }) : null),
            el('div', { class: 'nsa-head__actions' }, actions || []));
    }
    function emptyState(ic, title, text, action) {
        return el('div', { class: 'nsa-empty' }, icon(ic, 48), el('h3', { text: title }), text ? el('p', { text }) : null, action || null);
    }

    // ------------------------------------------------------------------ the photo grid

    /**
     * Virtualised day-by-day grid. Only the day sections near the screen are in the page;
     * items are fetched in pages of 200 as they come into view.
     */
    function PhotoGrid(source, opts) {
        const o = Object.assign({ select: !PUBLIC, actions: null, onEmpty: null }, opts || {});
        const wrap = el('div', { class: 'nsa-grid-wrap' });
        const canvas = el('div', { class: 'nsa-grid' });
        const scrub = el('div', { class: 'nsa-scrub', 'aria-hidden': 'true' });
        const scrubTip = el('div', { class: 'nsa-scrub__tip' });
        const scrubMark = el('div', { class: 'nsa-scrub__mark' });
        scrub.append(scrubMark, scrubTip);
        wrap.append(canvas);
        mainWrap.append(scrub);
        onCleanup(() => scrub.remove());

        const g = {
            source,
            total: 0,
            sections: [],
            pages: new Map(), // page index -> items[] | Promise
            selected: new Map(), // fileId -> item
            lastClicked: null,
            onSelection: null,
            el: wrap,
            cols: 5,
            tile: 160,
            gap: 4,
            rendered: new Map(), // section index -> element
            destroyed: false,
            // day: a section per day under month titles; month: a section per month; year: per year.
            zoom: o.zoom || 'day',
        };
        /** Smallest tile per zoom: [wide screens, phones]. */
        const TILE_MIN = { day: [168, 96], month: [112, 72], year: [64, 44] };
        const secTitle = (s) => g.zoom === 'year' ? s.day.slice(0, 4) : g.zoom === 'month' ? monthTitle(s.day) : dayTitle(s.day) + (o.dayNote && o.dayNote(s.day) ? ' · ' + o.dayNote(s.day) : '');

        const HEAD = 44;
        const MONTH = 52;
        const BOTTOM = 18;

        let lastWidth = -1;
        function layout(force, keep) {
            const width = canvas.clientWidth || main.clientWidth - 48;
            if (!force && width === lastWidth) {
                return;
            }
            // Keep the photo at the top of the screen in place when the width changes (side bar
            // shrunk or shown, window resized): the columns change, so the same scroll position
            // would show different photos.
            // (After a reload the sections are new: load() worked out the place beforehand.)
            const anchor = keep !== undefined ? keep : (lastWidth > 0 ? topAnchor() : null);
            lastWidth = width;
            const min = TILE_MIN[g.zoom][width < 600 ? 1 : 0];
            g.gap = width < 600 || g.zoom === 'year' ? 2 : 4;
            g.cols = Math.max(2, Math.floor((width + g.gap) / (min + g.gap)));
            g.tile = (width - g.gap * (g.cols - 1)) / g.cols;
            let top = 0;
            for (const s of g.sections) {
                s.top = top;
                const rows = Math.ceil(s.count / g.cols);
                s.height = (s.monthStart ? MONTH : 0) + HEAD + rows * g.tile + (rows - 1) * g.gap + BOTTOM;
                top += s.height;
            }
            canvas.style.height = top + 'px';
            if (anchor && g.sections[anchor.si]) {
                const sec = g.sections[anchor.si];
                const step = g.tile + g.gap;
                const head = (sec.monthStart ? MONTH : 0) + HEAD;
                const y = anchor.item < 0 ? sec.top + anchor.px : sec.top + head + Math.floor(anchor.item / g.cols) * step + anchor.frac * step;
                main.scrollTop = wrap.offsetTop + y;
            }
            for (const [i, node] of g.rendered) {
                node.remove();
                g.rendered.delete(i);
            }
            drawScrubber();
            update();
        }

        /** Which photo is at the top of the screen: section, item, how far into its row. */
        function topAnchor() {
            const viewTop = main.scrollTop - wrap.offsetTop;
            if (viewTop <= 0 || !g.sections.length) {
                return null;
            }
            let si = 0;
            while (si + 1 < g.sections.length && g.sections[si + 1].top <= viewTop) {
                si++;
            }
            const sec = g.sections[si];
            const head = (sec.monthStart ? MONTH : 0) + HEAD;
            const local = viewTop - sec.top - head;
            if (local < 0) {
                return { si, day: sec.day, item: -1, px: viewTop - sec.top };
            }
            const step = g.tile + g.gap;
            const row = Math.floor(local / step);
            return { si, day: sec.day, item: Math.min(sec.count - 1, row * g.cols), frac: Math.min(1, (local - row * step) / step) };
        }

        function visibleRange() {
            const viewTop = main.scrollTop - wrap.offsetTop;
            const viewBottom = viewTop + main.clientHeight;
            const margin = main.clientHeight;
            let lo = 0;
            let hi = g.sections.length - 1;
            // first section whose bottom is past viewTop - margin
            while (lo < hi) {
                const mid = (lo + hi) >> 1;
                const s = g.sections[mid];
                if (s.top + s.height < viewTop - margin) {
                    lo = mid + 1;
                } else {
                    hi = mid;
                }
            }
            const first = lo;
            let last = first;
            while (last + 1 < g.sections.length && g.sections[last + 1].top < viewBottom + margin) {
                last++;
            }
            return [first, last];
        }

        function pageOf(offset) {
            return Math.floor(offset / PAGE);
        }
        function itemAt(offset) {
            const p = g.pages.get(pageOf(offset));
            return Array.isArray(p) ? p[offset % PAGE] || null : null;
        }
        function loadPage(p) {
            if (g.pages.has(p)) {
                return g.pages.get(p);
            }
            const pr = source.page(p * PAGE, PAGE).then((r) => {
                g.pages.set(p, r.items);
                if (!g.destroyed) {
                    refreshVisible();
                }
                return r.items;
            }).catch((e) => {
                g.pages.delete(p);
                fail(e);
                return [];
            });
            g.pages.set(p, pr);
            return pr;
        }
        async function ensure(offset) {
            const p = pageOf(offset);
            const v = g.pages.get(p);
            if (Array.isArray(v)) {
                return v[offset % PAGE] || null;
            }
            await loadPage(p);
            return itemAt(offset);
        }

        function update() {
            if (g.destroyed || g.sections.length === 0) {
                return;
            }
            const [first, last] = visibleRange();
            for (const [i, node] of g.rendered) {
                if (i < first || i > last) {
                    node.remove();
                    g.rendered.delete(i);
                }
            }
            for (let i = first; i <= last; i++) {
                const s = g.sections[i];
                for (let p = pageOf(s.offset); p <= pageOf(s.offset + s.count - 1); p++) {
                    loadPage(p);
                }
                if (!g.rendered.has(i)) {
                    const node = renderSection(i);
                    g.rendered.set(i, node);
                    canvas.append(node);
                }
            }
            positionMark();
        }
        function refreshVisible() {
            for (const [i, node] of g.rendered) {
                const fresh = renderSection(i);
                node.replaceWith(fresh);
                g.rendered.set(i, fresh);
            }
        }

        function renderSection(i) {
            const s = g.sections[i];
            const sec = el('section', { class: 'nsa-day', style: { top: s.top + 'px', height: s.height + 'px' } });
            if (s.monthStart) {
                sec.append(el('h3', { class: 'nsa-month', text: monthTitle(s.day) }));
            }
            const allSel = o.select && s.count > 0 && Array.from({ length: s.count }, (_, k) => itemAt(s.offset + k)).every((it) => it && g.selected.has(it.fileId));
            const head = el('div', { class: 'nsa-day__head' },
                o.select ? el('button', {
                    type: 'button',
                    class: 'nsa-check nsa-check--day' + (allSel ? ' is-on' : ''),
                    'aria-label': T('Select all from {day}', { day: secTitle(s) }),
                    'aria-pressed': allSel ? 'true' : 'false',
                    onclick: () => selectDay(i, !allSel),
                }, icon('check', 14)) : null,
                el(g.zoom === 'day' ? 'h4' : 'h3', { class: 'nsa-day__title' + (g.zoom === 'day' ? '' : ' nsa-day__title--big'), text: secTitle(s) }),
                el('span', { class: 'nsa-day__count', text: N('%n item', '%n items', s.count) }));
            sec.append(head);
            const grid = el('div', { class: 'nsa-tiles', style: { gridTemplateColumns: `repeat(${g.cols}, ${g.tile}px)`, gap: g.gap + 'px' } });
            for (let k = 0; k < s.count; k++) {
                grid.append(tile(s.offset + k));
            }
            sec.append(grid);
            return sec;
        }

        function tile(offset) {
            const it = itemAt(offset);
            const size = g.tile * (window.devicePixelRatio || 1) > 300 ? 512 : g.tile * (window.devicePixelRatio || 1) > 140 ? 256 : 128;
            const t = el('div', { class: 'nsa-tile', style: { width: g.tile + 'px', height: g.tile + 'px' }, 'data-offset': offset });
            if (!it) {
                t.classList.add('is-loading');
                return t;
            }
            const sel = g.selected.has(it.fileId);
            const blur = blurhashUrl(it.blurhash);
            if (blur) {
                t.style.backgroundImage = `url(${blur})`;
            }
            const img = el('img', { src: previewUrl(it, size, true), alt: it.name, loading: 'lazy', decoding: 'async', draggable: 'false' });
            img.addEventListener('error', () => {
                img.remove();
                t.classList.add('is-broken');
                t.append(icon(isVideo(it) ? 'video' : 'photos', 32));
            });
            const a = el('a', {
                href: '#',
                class: 'nsa-tile__link',
                'aria-label': (isVideo(it) ? T('Video') : T('Photo')) + ', ' + fullDate(it.taken),
                onclick: (e) => {
                    e.preventDefault();
                    if (o.select && (g.selected.size > 0 || e.shiftKey || e.ctrlKey || e.metaKey)) {
                        toggle(offset, e.shiftKey);
                    } else {
                        Viewer.open(g, offset);
                    }
                },
            }, img);
            t.append(a);
            if (sel) {
                t.classList.add('is-selected');
            }
            if (isVideo(it)) {
                t.append(el('span', { class: 'nsa-badge nsa-badge--video' }, icon('play', 16)));
            } else if (it.livePhotoPeer) {
                t.append(el('span', { class: 'nsa-badge nsa-badge--live', title: T('Live Photo') }, icon('live', 14)));
            }
            if (o.select) {
                t.append(el('button', {
                    type: 'button',
                    class: 'nsa-check' + (sel ? ' is-on' : ''),
                    'aria-label': T('Select'),
                    'aria-pressed': sel ? 'true' : 'false',
                    onclick: (e) => {
                        e.stopPropagation();
                        toggle(offset, e.shiftKey);
                    },
                }, icon('check', 14)));
            }
            return t;
        }

        function toggle(offset, range) {
            const it = itemAt(offset);
            if (!it) {
                return;
            }
            if (range && g.lastClicked !== null) {
                const [a, b] = [Math.min(g.lastClicked, offset), Math.max(g.lastClicked, offset)];
                const on = !g.selected.has(it.fileId);
                for (let k = a; k <= b; k++) {
                    const x = itemAt(k);
                    if (x) {
                        if (on) {
                            g.selected.set(x.fileId, x);
                        } else {
                            g.selected.delete(x.fileId);
                        }
                    }
                }
            } else if (g.selected.has(it.fileId)) {
                g.selected.delete(it.fileId);
            } else {
                g.selected.set(it.fileId, it);
            }
            g.lastClicked = offset;
            refreshVisible();
            g.onSelection && g.onSelection();
        }
        async function selectDay(i, on) {
            const s = g.sections[i];
            for (let k = 0; k < s.count; k++) {
                const it = await ensure(s.offset + k);
                if (it) {
                    if (on) {
                        g.selected.set(it.fileId, it);
                    } else {
                        g.selected.delete(it.fileId);
                    }
                }
            }
            refreshVisible();
            g.onSelection && g.onSelection();
        }

        // ---- scrubber: years and months down the right edge

        function drawScrubber() {
            scrub.querySelectorAll('.nsa-scrub__label').forEach((n) => n.remove());
            const total = parseFloat(canvas.style.height) || 1;
            const H = scrub.clientHeight || main.clientHeight;
            if (g.off || total < main.clientHeight * 2 || g.sections.length < 2) {
                scrub.hidden = true;
                return;
            }
            scrub.hidden = false;
            let lastY = -100;
            let lastYear = null;
            for (const s of g.sections) {
                const year = s.day.slice(0, 4);
                if (year === lastYear) {
                    continue;
                }
                lastYear = year;
                const y = (s.top / total) * H;
                if (y - lastY < 18) {
                    continue;
                }
                lastY = y;
                scrub.append(el('span', { class: 'nsa-scrub__label', style: { top: y + 'px' }, text: year }));
            }
        }
        function positionMark() {
            const total = parseFloat(canvas.style.height) || 1;
            const H = scrub.clientHeight || main.clientHeight;
            const y = ((main.scrollTop - wrap.offsetTop) / Math.max(1, total - main.clientHeight)) * (H - 4);
            scrubMark.style.transform = `translateY(${Math.max(0, Math.min(H - 4, y))}px)`;
        }
        function sectionAtY(y) {
            const total = parseFloat(canvas.style.height) || 1;
            const H = scrub.clientHeight || main.clientHeight;
            const target = (y / H) * total;
            let found = g.sections[0];
            if (!found) {
                return { s: null, target: 0 };
            }
            for (const s of g.sections) {
                if (s.top <= target) {
                    found = s;
                } else {
                    break;
                }
            }
            return { s: found, target };
        }
        function scrubTo(e) {
            const r = scrub.getBoundingClientRect();
            const y = Math.max(0, Math.min(r.height, e.clientY - r.top));
            const { s, target } = sectionAtY(y);
            scrubTip.textContent = s ? monthShort(s.day) : '';
            scrubTip.style.transform = `translateY(${y}px)`;
            return { s, target };
        }
        let dragging = false;
        scrub.addEventListener('pointerenter', () => scrub.classList.add('is-hover'));
        scrub.addEventListener('pointerleave', () => {
            if (!dragging) {
                scrub.classList.remove('is-hover');
            }
        });
        scrub.addEventListener('pointermove', (e) => {
            const { target } = scrubTo(e);
            if (dragging) {
                main.scrollTop = wrap.offsetTop + Math.min(target, parseFloat(canvas.style.height) - main.clientHeight);
            }
        });
        scrub.addEventListener('pointerdown', (e) => {
            dragging = true;
            scrub.setPointerCapture(e.pointerId);
            const { target } = scrubTo(e);
            main.scrollTop = wrap.offsetTop + target;
        });
        scrub.addEventListener('pointerup', (e) => {
            dragging = false;
            scrub.releasePointerCapture(e.pointerId);
            scrub.classList.remove('is-hover');
        });

        // ---- life cycle

        let raf = 0;
        const onScroll = () => {
            if (!raf) {
                raf = requestAnimationFrame(() => {
                    raf = 0;
                    update();
                });
            }
        };
        const ro = new ResizeObserver(() => layout());
        main.addEventListener('scroll', onScroll, { passive: true });
        onCleanup(() => {
            g.destroyed = true;
            main.removeEventListener('scroll', onScroll);
            ro.disconnect();
        });

        let emptyNode = null;
        g.load = async function (place) {
            // Reloading (after a delete, archive, edit…): stay on the same day and photo. Taken
            // before anything changes on screen.
            const keep = place !== undefined ? place : (lastWidth > 0 && g.sections.length ? topAnchor() : null);
            const d = await source.days();
            g.total = d.total;
            g.sections = [];
            let offset = 0;
            let lastMonth = null;
            if (g.zoom === 'day') {
                for (const [day, count] of d.days) {
                    const month = day.slice(0, 7);
                    g.sections.push({ day, count, offset, monthStart: month !== lastMonth, top: 0, height: 0 });
                    lastMonth = month;
                    offset += count;
                }
            } else {
                // One section per month or year; its "day" is its newest day (days are newest first).
                const len = g.zoom === 'year' ? 4 : 7;
                for (const [day, count] of d.days) {
                    const last = g.sections[g.sections.length - 1];
                    if (last && last.day.slice(0, len) === day.slice(0, len)) {
                        last.count += count;
                    } else {
                        g.sections.push({ day, count, offset, monthStart: false, top: 0, height: 0 });
                    }
                    offset += count;
                }
            }
            g.pages.clear();
            if (emptyNode) {
                emptyNode.remove();
                emptyNode = null;
            }
            if (g.total === 0) {
                canvas.style.height = '0px';
                scrub.hidden = true;
                const make = g.filtered && g.filtered() ? () => emptyState('photos', T('Nothing matches'), T('Try another filter or year.')) : o.onEmpty;
                if (make) {
                    emptyNode = make();
                    wrap.append(emptyNode);
                }
                return;
            }
            ro.observe(canvas);
            if (keep) {
                // Days are newest first: the same day, or the next older one if it's gone now.
                const len = g.zoom === 'year' ? 4 : g.zoom === 'month' ? 7 : 10;
                let si = g.sections.findIndex((x) => x.day.slice(0, len) <= keep.day.slice(0, len));
                if (si < 0) {
                    si = g.sections.length - 1;
                }
                keep.si = si;
                if (g.sections[si].day !== keep.day || g.zoom !== 'day') {
                    keep.item = 0;
                    keep.frac = 0;
                } else if (keep.item >= 0) {
                    keep.item = Math.min(keep.item, g.sections[si].count - 1);
                }
            }
            layout(true, keep);
        };
        g.reload = async function (keepSelection) {
            const place = lastWidth > 0 && g.sections.length ? topAnchor() : null;
            if (!keepSelection) {
                g.selected.clear();
                g.onSelection && g.onSelection();
            }
            for (const [i, node] of g.rendered) {
                node.remove();
                g.rendered.delete(i);
            }
            await g.load(place);
        };
        g.itemAt = itemAt;
        g.ensure = ensure;
        /** Day, month or year sections; stays on the same photos. */
        g.setZoom = async function (z) {
            if (!TILE_MIN[z] || z === g.zoom) {
                return;
            }
            const place = lastWidth > 0 && g.sections.length ? topAnchor() : null;
            if (place) {
                // The photo at the top is found again by its day.
                place.item = -1;
                place.px = 0;
            }
            g.zoom = z;
            for (const [i, node] of g.rendered) {
                node.remove();
                g.rendered.delete(i);
            }
            await g.load(place);
        };
        /** Switch the grid off (hidden) or on: no scrubber, nothing drawn while off. */
        g.setOff = function (off) {
            g.off = off;
            if (off) {
                scrub.hidden = true;
                g.sections = [];
                canvas.style.height = '0px';
                for (const [i, node] of g.rendered) {
                    node.remove();
                    g.rendered.delete(i);
                }
            }
        };
        g.clearSelection = function () {
            g.selected.clear();
            refreshVisible();
            g.onSelection && g.onSelection();
        };
        g.scrollToOffset = function (offset) {
            const s = g.sections.find((x) => offset >= x.offset && offset < x.offset + x.count);
            if (!s) {
                return;
            }
            const row = Math.floor((offset - s.offset) / g.cols);
            const y = wrap.offsetTop + s.top + (s.monthStart ? MONTH : 0) + HEAD + row * (g.tile + g.gap);
            if (y < main.scrollTop || y + g.tile > main.scrollTop + main.clientHeight) {
                main.scrollTop = y - main.clientHeight / 3;
            }
        };
        return g;
    }

    // ------------------------------------------------------------------ selection bar

    function selectionBar(grid, ctx) {
        const bar = el('div', { class: 'nsa-selbar', hidden: true, role: 'toolbar', 'aria-label': T('Selected photos') });
        const count = el('strong', { class: 'nsa-selbar__count' });
        function items() {
            return Array.from(grid.selected.values());
        }
        function ids() {
            return Array.from(grid.selected.keys());
        }
        const done = async (msg) => {
            if (msg) {
                toast(msg);
            }
            await grid.reload();
        };
        const actions = [];
        if (ctx.albumObj && (ctx.albumOwner || Albums.isPhotos(ctx.albumObj()))) {
            actions.push(button(T('Remove from album'), 'minus', async () => {
                try {
                    const n = await Albums.remove(ctx.albumObj(), items());
                    await done(N('Removed %n item from the album', 'Removed %n items from the album', n));
                    ctx.onChange && ctx.onChange();
                } catch (e) {
                    fail(e);
                }
            }));
        }
        if (ctx.own !== false) {
            actions.push(
                button(T('Add to album'), 'album', () => addToAlbumDialog(items(), () => grid.clearSelection())),
                button(T('Change date'), 'calendar', () => editDateDialog(items(), () => done(T('Dates changed')))),
                button(T('Change place'), 'pin', () => editLocationDialog(items(), () => done(T('Places changed')))),
                ctx.archive
                    ? button(T('Unarchive'), 'unarchive', async () => {
                        try {
                            await ocs('photos/archive', 'POST', { fileIds: ids(), archived: false });
                            await done(T('Back in the timeline'));
                        } catch (e) {
                            fail(e);
                        }
                    })
                    : button(T('Archive'), 'archive', async () => {
                        try {
                            const n = ids().length;
                            await ocs('photos/archive', 'POST', { fileIds: ids(), archived: true });
                            await done(N('%n item archived', '%n items archived', n));
                        } catch (e) {
                            fail(e);
                        }
                    }),
            );
        }
        if (ctx.person) {
            actions.unshift(button(T('Not this person'), 'close', async () => {
                try {
                    const r = await ocs(`people/${ctx.person}/remove`, 'POST', { fileIds: ids() });
                    await done(N('Removed from %n photo', 'Removed from %n photos', r.removed));
                    ctx.onChange && ctx.onChange();
                } catch (e) {
                    fail(e);
                }
            }));
        }
        if (ctx.own !== false) {
            actions.push(ctx.favorites
                ? button(T('Remove from favorites'), 'heart', () => setFavorite(ids(), false).then((n) => done(N('%n item removed from favorites', '%n items removed from favorites', n))).catch(fail))
                : button(T('Favorite'), 'heart', () => setFavorite(ids(), true).then((n) => done(N('%n item added to favorites', '%n items added to favorites', n))).catch(fail)));
        }
        actions.push(button(T('Download'), 'download', () => downloadMany(items())));
        if (ctx.own !== false) {
            actions.push(button(T('Delete'), 'trash', () => deleteDialog(items(), () => done()), { danger: true }));
        }
        bar.append(
            button(T('Clear selection'), 'close', () => grid.clearSelection(), { iconOnly: true }),
            count,
            el('div', { class: 'nsa-selbar__actions' }, actions),
        );
        grid.onSelection = () => {
            const n = grid.selected.size;
            bar.hidden = n === 0;
            count.textContent = N('%n selected', '%n selected', n);
        };
        return bar;
    }

    function downloadMany(items) {
        if (items.length > 30 && !window.confirm(T('Download {n} files one by one?', { n: items.length }))) {
            return;
        }
        let i = 0;
        const next = () => {
            if (i >= items.length) {
                return;
            }
            const it = items[i++];
            const a = el('a', { href: fileUrl(it, null, true), download: it.name });
            document.body.append(a);
            a.click();
            a.remove();
            setTimeout(next, 400);
        };
        next();
    }

    // ------------------------------------------------------------------ dialogs

    function dialog(title, body, buttons, opts) {
        const prev = document.activeElement;
        const box = el('div', { class: 'nsa-dialog' + (opts && opts.wide ? ' nsa-dialog--wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': title });
        const close = () => {
            back.remove();
            document.removeEventListener('keydown', onKey, true);
            if (opts && opts.onClose) {
                opts.onClose();
            }
            if (prev && prev.focus) {
                prev.focus();
            }
        };
        const onKey = (e) => {
            // Escape in an open suggestion list closes the list, not the dialog.
            const find = e.target && e.target.closest ? e.target.closest('.nsa-find') : null;
            if (e.key === 'Escape' && find && find.querySelector('.nsa-findlist:not([hidden])')) {
                return;
            }
            if (e.key === 'Escape') {
                e.stopPropagation();
                close();
            }
        };
        const back = el('div', { class: 'nsa-backdrop', onclick: (e) => e.target === back && close() }, box);
        box.append(
            el('header', { class: 'nsa-dialog__head' }, el('h3', { text: title }), button(T('Close'), 'close', close, { iconOnly: true })),
            el('div', { class: 'nsa-dialog__body' }, body),
        );
        if (buttons) {
            box.append(el('footer', { class: 'nsa-dialog__foot' }, buttons(close)));
        }
        document.body.append(back);
        document.addEventListener('keydown', onKey, true);
        const f = box.querySelector('input, select, textarea, .nsa-btn--primary');
        (f || box).focus();
        return close;
    }

    // ------------------------------------------------------------------ albums
    // Albums are the Photos app's albums (id "p<n>"): read through NextSync's API, changed through
    // the Photos app's own WebDAV album API, so both apps always show the same albums. On servers
    // without the Photos app, NextSync keeps its own albums (numeric ids) and changes them itself.

    function davRoot() {
        return window.OC ? window.OC.linkToRemote('dav') : '/remote.php/dav';
    }
    async function dav(method, path, headers, body) {
        return fetch(davRoot() + path, {
            method,
            headers: Object.assign({ requesttoken: token() }, headers || {}),
            body,
            credentials: 'same-origin',
        });
    }
    const enc = (s) => encodeURIComponent(s);
    /** Full URL for a WebDAV Destination header. */
    function absDav(path) {
        return new URL(davRoot() + path, window.location.href).href;
    }
    const Albums = {
        isPhotos: (a) => a.source === 'photos',
        davPath(a) {
            return a.owner === cfg.user
                ? `/photos/${enc(cfg.user)}/albums/${enc(a.name)}`
                : `/photos/${enc(cfg.user)}/sharedalbums/${enc(a.name + ' (' + a.owner + ')')}`;
        },
        async list(force) {
            if (!state.albums || force) {
                state.albums = await ocs('albums');
            }
            return state.albums;
        },
        async create(name) {
            name = name.trim();
            if (!name) {
                throw new Error(T('Enter a name'));
            }
            if (cfg.photosAlbums) {
                if (/[/\\]/.test(name)) {
                    throw new Error(T('Album names can\'t contain / or \\'));
                }
                const r = await dav('MKCOL', `/photos/${enc(cfg.user)}/albums/${enc(name)}`);
                if (r.status === 405) {
                    throw new Error(T('You already have an album called "{album}"', { album: name }));
                }
                if (!r.ok) {
                    throw new Error(T('Could not create the album ({status})', { status: r.status }));
                }
                const list = await Albums.list(true);
                return list.own.find((x) => x.source === 'photos' && x.name === name);
            }
            const a = await ocs('albums', 'POST', { name });
            state.albums = null;
            return a;
        },
        /** Add your own photos. Returns how many are in the album now that weren't before. */
        async add(album, items) {
            const own = items.filter((i) => isOwn(i) && i.path);
            if (!Albums.isPhotos(album)) {
                const r = await ocs(`albums/${album.id}/files`, 'POST', { fileIds: own.map((i) => i.fileId) });
                return r.added;
            }
            let added = 0;
            let failed = 0;
            const base = Albums.davPath(album);
            await runLimited(own, 6, async (it) => {
                const r = await dav('COPY', `/files/${enc(cfg.user)}/` + it.path.split('/').map(enc).join('/'), {
                    Destination: absDav(base + '/' + enc(it.name)),
                });
                if (r.status === 201 || r.status === 204) {
                    added++;
                } else if (r.status !== 409) {
                    failed++;
                }
            });
            if (failed) {
                toast(N('%n item could not be added', '%n items could not be added', failed), true);
            }
            return added;
        },
        async remove(album, items) {
            if (!Albums.isPhotos(album)) {
                const r = await ocs(`albums/${album.id}/files/remove`, 'POST', { fileIds: items.map((i) => i.fileId) });
                return r.removed;
            }
            let removed = 0;
            let refused = 0;
            const base = Albums.davPath(album);
            await runLimited(items, 6, async (it) => {
                const r = await dav('DELETE', base + '/' + enc(it.fileId + '-' + it.name));
                if (r.ok || r.status === 204) {
                    removed++;
                } else {
                    refused++;
                }
            });
            if (refused) {
                toast(N('%n item could not be removed (only the album\'s owner can remove photos others added)', '%n items could not be removed (only the album\'s owner can remove photos others added)', refused), true);
            }
            return removed;
        },
        async rename(album, name) {
            name = name.trim();
            if (!Albums.isPhotos(album)) {
                return ocs('albums/' + album.id, 'PUT', { name });
            }
            const r = await dav('MOVE', Albums.davPath(album), { Destination: absDav(`/photos/${enc(cfg.user)}/albums/${enc(name)}`) });
            if (!r.ok) {
                throw new Error(r.status === 412 || r.status === 409 ? T('You already have an album called "{album}"', { album: name }) : T('Could not rename the album ({status})', { status: r.status }));
            }
            return ocs('albums/' + album.id);
        },
        /** Your album: delete it (the photos stay). Shared with you: leave it. */
        async destroy(album) {
            if (!Albums.isPhotos(album)) {
                return ocs('albums/' + album.id, 'DELETE');
            }
            const r = await dav('DELETE', Albums.davPath(album));
            if (!r.ok) {
                throw new Error(T('Could not delete the album ({status})', { status: r.status }));
            }
        },
        /** Photos albums: people/groups ({user, type}) and whether there's a public link. */
        async share(album, people, link) {
            if (!Albums.isPhotos(album)) {
                let a = await ocs(`albums/${album.id}/shares`, 'PUT', { users: people.map((p) => p.user) });
                if (link && !a.link) {
                    a = await ocs(`albums/${album.id}/link`, 'POST');
                } else if (!link && a.link) {
                    a = await ocs(`albums/${album.id}/link`, 'DELETE');
                }
                return a;
            }
            const list = people.map((p) => ({ id: p.user, type: p.type || 0 }));
            if (link) {
                list.push({ id: album.link || '', type: 3 });
            }
            const body = '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:set><d:prop><nc:collaborators>'
                + JSON.stringify(list).replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</nc:collaborators></d:prop></d:set></d:propertyupdate>';
            const r = await dav('PROPPATCH', Albums.davPath(album), { 'Content-Type': 'application/xml; charset=utf-8' }, body);
            if (!r.ok) {
                throw new Error(T('Could not change sharing ({status})', { status: r.status }));
            }
            return ocs('albums/' + album.id);
        },
    };
    async function runLimited(list, n, fn) {
        let i = 0;
        const worker = async () => {
            while (i < list.length) {
                const x = list[i++];
                try {
                    await fn(x);
                } catch (e) {
                    console.error(e);
                }
            }
        };
        await Promise.all(Array.from({ length: Math.min(n, list.length) }, worker));
    }
    function albumCover(a, size) {
        if (!a.cover) {
            return null;
        }
        return previewUrl({ fileId: a.cover, etag: '', owner: a.owner === cfg.user ? cfg.user : a.owner, _album: a.id }, size, true);
    }

    async function addToAlbumDialog(items, after) {
        let albums;
        try {
            albums = await Albums.list(true);
        } catch (e) {
            return fail(e);
        }
        items = items.filter((i) => isOwn(i));
        const name = el('input', { type: 'text', class: 'nsa-input', placeholder: T('New album name'), maxlength: '255' });
        let close;
        const add = async (album) => {
            try {
                const n = await Albums.add(album, items);
                close();
                toast(N('Added %n item to {album}', 'Added %n items to {album}', n, { album: album.name }));
                state.albums = null;
                after && after();
            } catch (e) {
                fail(e);
            }
        };
        const targets = albums.own.concat(albums.shared.filter((a) => Albums.isPhotos(a)));
        const filter = el('input', { type: 'search', class: 'nsa-input', placeholder: T('Find an album'), 'aria-label': T('Find an album') });
        const list = el('ul', { class: 'nsa-pick' });
        const draw = () => {
            const q = filter.value.trim().toLocaleLowerCase();
            list.replaceChildren(...targets.filter((a) => !q || a.name.toLocaleLowerCase().includes(q)).map((a) => el('li', {}, el('button', { type: 'button', class: 'nsa-pick__item', onclick: () => add(a) },
                el('span', { class: 'nsa-pick__cover', style: a.cover ? { backgroundImage: `url(${albumCover(a, 128)})` } : {} }),
                el('span', { class: 'nsa-pick__text' }, el('strong', { text: a.name }), el('small', { text: [N('%n item', '%n items', a.count), a.owner !== cfg.user ? T('from {name}', { name: a.ownerName }) : null].filter(Boolean).join(' · ') }))))));
        };
        filter.addEventListener('input', draw);
        draw();
        const create = el('form', { class: 'nsa-row', onsubmit: async (e) => {
            e.preventDefault();
            try {
                const a = await Albums.create(name.value);
                if (a) {
                    await Albums.add(a, items);
                }
                close();
                toast(T('Album "{album}" created', { album: name.value.trim() }));
                state.albums = null;
                after && after();
            } catch (err) {
                fail(err);
            }
        } }, name, button(T('Create'), 'plus', null, { primary: true }));
        create.querySelector('button').type = 'submit';
        close = dialog(N('Add %n item to an album', 'Add %n items to an album', items.length), [
            create,
            targets.length > 6 ? filter : null,
            targets.length ? list : el('p', { class: 'nsa-muted', text: T('You have no albums yet.') }),
            cfg.photosAlbums ? el('p', { class: 'nsa-note', text: T('Albums are shared with the Photos app: changes show up in both.') }) : null,
        ].filter(Boolean));
    }

    function editDateDialog(items, after) {
        const first = items[0];
        const one = items.length === 1;
        const mode = el('div', { class: 'nsa-seg', role: 'radiogroup' });
        let current = one ? 'set' : 'shift';
        const setInput = el('input', { type: 'datetime-local', class: 'nsa-input', value: epochToLocalInput(first.taken), step: '60' });
        const days = el('input', { type: 'number', class: 'nsa-input nsa-input--num', value: '0', 'aria-label': T('Days') });
        const hours = el('input', { type: 'number', class: 'nsa-input nsa-input--num', value: '0', 'aria-label': T('Hours') });
        const mins = el('input', { type: 'number', class: 'nsa-input nsa-input--num', value: '0', 'aria-label': T('Minutes') });
        const panes = {
            set: el('div', { class: 'nsa-pane' }, el('label', { class: 'nsa-field' }, el('span', { text: one ? T('Date and time taken') : T('Set all of them to') }), setInput)),
            shift: el('div', { class: 'nsa-pane' },
                el('p', { class: 'nsa-muted', text: T('Move each date earlier or later. Use a minus sign to go back, for example when a camera clock was off.') }),
                el('div', { class: 'nsa-row' },
                    el('label', { class: 'nsa-field' }, el('span', { text: T('Days') }), days),
                    el('label', { class: 'nsa-field' }, el('span', { text: T('Hours') }), hours),
                    el('label', { class: 'nsa-field' }, el('span', { text: T('Minutes') }), mins))),
            reset: el('div', { class: 'nsa-pane' }, el('p', { text: T('Go back to the date stored in the file.') })),
        };
        const paneBox = el('div', {});
        const pick = (m) => {
            current = m;
            for (const b of mode.children) {
                b.setAttribute('aria-checked', b.dataset.m === m ? 'true' : 'false');
            }
            paneBox.replaceChildren(panes[m]);
        };
        for (const [m, label] of [['set', T('Set')], ['shift', T('Shift')], ['reset', T('Reset')]]) {
            mode.append(el('button', { type: 'button', role: 'radio', 'data-m': m, class: 'nsa-seg__btn', onclick: () => pick(m) }, label));
        }
        pick(current);
        const note = el('p', { class: 'nsa-note', text: T('Only NextSync\'s copy of the date changes; your files stay as they are. The NextSync phone apps get the new date too.') });
        dialog(one ? T('Change date') : N('Change date of %n item', 'Change date of %n items', items.length), [mode, paneBox, note], (close) => [
            button(T('Cancel'), null, close),
            button(T('Save'), 'check', async () => {
                const body = { fileIds: items.map((i) => i.fileId) };
                if (current === 'set') {
                    const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(setInput.value);
                    if (!m) {
                        return toast(T('Enter a date and time'), true);
                    }
                    body.taken = wallToEpoch(+m[1], +m[2], +m[3], +m[4], +m[5]);
                } else if (current === 'shift') {
                    body.shift = ((parseInt(days.value, 10) || 0) * 86400) + ((parseInt(hours.value, 10) || 0) * 3600) + ((parseInt(mins.value, 10) || 0) * 60);
                    if (body.shift === 0) {
                        return close();
                    }
                } else {
                    body.resetDate = true;
                }
                try {
                    await ocs('photos/edit', 'POST', body);
                    close();
                    after && after();
                } catch (e) {
                    fail(e);
                }
            }, { primary: true }),
        ]);
    }

    function editLocationDialog(items, after) {
        const first = items.find((i) => i.lat != null) || items[0];
        const lat = el('input', { type: 'number', class: 'nsa-input', step: 'any', min: '-90', max: '90', value: first.lat != null ? first.lat : '', placeholder: '41.8781' });
        const lon = el('input', { type: 'number', class: 'nsa-input', step: 'any', min: '-180', max: '180', value: first.lon != null ? first.lon : '', placeholder: '-87.6298' });
        const onPick = (la, lo) => {
            lat.value = la.toFixed(5);
            lon.value = lo.toFixed(5);
            mini.setPin(la, lo);
        };
        const tiles = cfg.mapTiles || { mode: 'outline' };
        // The same map as the Map page: streets and place names when the admin chose a map
        // server, else the built-in outline.
        const mini = tiles.mode !== 'outline' && tiles.url ? PickMap(tiles, onPick) : WorldMap({ compact: true, onPick });
        if (first.lat != null) {
            mini.setPin(first.lat, first.lon);
            mini.focus(first.lat, first.lon, 8);
        }
        const sync = () => {
            const a = parseFloat(lat.value);
            const b = parseFloat(lon.value);
            if (!isNaN(a) && !isNaN(b)) {
                mini.setPin(a, b);
            }
        };
        lat.addEventListener('change', sync);
        lon.addEventListener('change', sync);
        // Town search: from the server's own place list, so nothing typed leaves the server.
        // Street addresses (optional, admin setting): OpenStreetMap's Nominatim, only when the user
        // asks for it (Enter on that row or the search button), never while typing.
        const canAddress = !!cfg.addressSearch;
        const findLabel = canAddress ? T('Find a town, city or address') : T('Find a town or city');
        const findInput = el('input', { type: 'search', class: 'nsa-input', placeholder: findLabel, 'aria-label': findLabel, autocomplete: 'off', spellcheck: 'false' });
        const findList = el('ul', { class: 'nsa-findlist', role: 'listbox', hidden: true });
        const region = ((navigator.language || '').split('-')[1] || '').slice(0, 2);
        let findSeq = 0;
        let findTimer = 0;
        const choose = (r) => {
            lat.value = r.lat.toFixed(5);
            lon.value = r.lon.toFixed(5);
            mini.setPin(r.lat, r.lon);
            mini.focus(r.lat, r.lon, r.address ? 16 : 8);
            findInput.value = r.address || (r.name + (r.country ? ', ' + countryName(r.country) : ''));
            findList.hidden = true;
        };
        const searchAddress = async (q) => {
            const my = ++findSeq;
            clearTimeout(findTimer);
            findList.replaceChildren(el('li', { class: 'nsa-findlist__none nsa-muted', text: T('Searching OpenStreetMap…') }));
            findList.hidden = false;
            try {
                const lang = (navigator.language || 'en').slice(0, 35);
                const res = await fetch('https://nominatim.openstreetmap.org/search?format=jsonv2&limit=6&q=' + encodeURIComponent(q) + '&accept-language=' + encodeURIComponent(lang), { credentials: 'omit', referrerPolicy: 'origin', headers: { Accept: 'application/json' } });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const rows = await res.json();
                if (my !== findSeq) {
                    return;
                }
                showResults((Array.isArray(rows) ? rows : []).map((r) => ({ address: String(r.display_name || ''), lat: parseFloat(r.lat), lon: parseFloat(r.lon) })).filter((r) => !isNaN(r.lat) && !isNaN(r.lon)), true);
            } catch (e) {
                if (my === findSeq) {
                    findList.replaceChildren(el('li', { class: 'nsa-findlist__none nsa-muted', text: T('Address search isn\'t available right now. Try a town name or click the map.') }));
                }
            }
        };
        const showResults = (results, addresses, busy) => {
            const q = findInput.value.trim();
            const items = results.map((r) => {
                const li = el('li', { role: 'option', tabindex: '-1', class: 'nsa-findlist__item' + (r.address ? ' nsa-findlist__item--address' : '') },
                    r.address ? el('span', { text: r.address })
                        : [el('span', { text: r.name }), el('span', { class: 'nsa-muted', text: (r.country ? countryName(r.country) + ' · ' : '') + r.lat.toFixed(2) + ', ' + r.lon.toFixed(2) })]);
                li.addEventListener('mousedown', (e) => e.preventDefault());
                li.addEventListener('click', () => choose(r));
                return li;
            });
            if (canAddress && !addresses && q.length >= 3) {
                const li = el('li', { role: 'option', tabindex: '-1', class: 'nsa-findlist__item nsa-findlist__more' },
                    el('span', { text: T('Search addresses for “{q}”', { q }) }),
                    el('span', { class: 'nsa-muted', text: 'OpenStreetMap' }));
                li.addEventListener('mousedown', (e) => e.preventDefault());
                li.addEventListener('click', () => searchAddress(q));
                items.push(li);
            }
            findList.replaceChildren(...items.map((li) => {
                li.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        li.click();
                    } else if (e.key === 'ArrowDown' && li.nextElementSibling) {
                        e.preventDefault();
                        li.nextElementSibling.focus();
                    } else if (e.key === 'ArrowUp') {
                        e.preventDefault();
                        (li.previousElementSibling || findInput).focus();
                    } else if (e.key === 'Escape') {
                        findList.hidden = true;
                        findInput.focus();
                    }
                });
                return li;
            }));
            if (!results.length) {
                findList.prepend(el('li', { class: 'nsa-findlist__none nsa-muted', text: busy ? T('Searching…') : addresses ? T('No address found') : T('No town or city by that name') }));
            }
            // Address results come from OpenStreetMap's search, whose rules ask for this credit next to them.
            if (addresses && results.length) {
                findList.append(el('li', { class: 'nsa-findlist__credit nsa-muted' },
                    el('a', { href: 'https://www.openstreetmap.org/copyright', target: '_blank', rel: 'noopener', text: T('© OpenStreetMap contributors') })));
            }
            findList.hidden = false;
        };
        findInput.addEventListener('input', () => {
            clearTimeout(findTimer);
            const q = findInput.value.trim();
            if (q.length < 2) {
                findList.hidden = true;
                return;
            }
            // Show the list straight away (with the address row), then fill in the towns.
            showResults([], false, true);
            findTimer = setTimeout(async () => {
                const my = ++findSeq;
                try {
                    const r = await ocs('places/search?q=' + encodeURIComponent(q) + (region ? '&region=' + encodeURIComponent(region) : ''));
                    if (my === findSeq) {
                        showResults(r.results || []);
                    }
                } catch (e) {
                    if (my === findSeq) {
                        showResults([], false);
                        findList.firstChild.textContent = T('Town search isn\'t working right now ({e})', { e: e.message });
                    }
                }
            }, 250);
        });
        findInput.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown' && !findList.hidden && findList.querySelector('[role=option]')) {
                e.preventDefault();
                findList.querySelector('[role=option]').focus();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                const firstHit = findList.querySelector('[role=option]');
                firstHit && !findList.hidden && firstHit.click();
            } else if (e.key === 'Escape' && !findList.hidden) {
                e.stopPropagation();
                findList.hidden = true;
            }
        });
        findInput.addEventListener('blur', () => setTimeout(() => {
            if (!findList.contains(document.activeElement)) {
                findList.hidden = true;
            }
        }, 150));
        const body = [
            el('p', { class: 'nsa-muted', text: canAddress ? T('Search for a town or address, click the map, or type the latitude and longitude.') : T('Search for a town, click the map, or type the latitude and longitude.') }),
            el('div', { class: 'nsa-find' }, findInput, findList),
            canAddress ? el('p', { class: 'nsa-find__credit nsa-muted' }, T('Addresses:') + ' ', el('a', { href: 'https://nominatim.openstreetmap.org', target: '_blank', rel: 'noopener', text: 'Nominatim' }), ' © ', el('a', { href: 'https://www.openstreetmap.org/copyright', target: '_blank', rel: 'noopener', text: 'OpenStreetMap' }), ' ' + T('contributors')) : null,
            mini.el,
            el('div', { class: 'nsa-row' }, el('label', { class: 'nsa-field' }, el('span', { text: T('Latitude') }), lat), el('label', { class: 'nsa-field' }, el('span', { text: T('Longitude') }), lon)),
            el('p', { class: 'nsa-note', text: T('Only NextSync\'s copy of the place changes; your files stay as they are.') }),

        ].filter(Boolean);
        const send = async (extra, close) => {
            try {
                await ocs('photos/edit', 'POST', Object.assign({ fileIds: items.map((i) => i.fileId) }, extra));
                close();
                after && after();
            } catch (e) {
                fail(e);
            }
        };
        dialog(items.length === 1 ? T('Change place') : N('Change place of %n item', 'Change place of %n items', items.length), body, (close) => [
            button(T('Use the file\'s place'), null, () => send({ resetLocation: true }, close)),
            button(T('Remove place'), null, () => send({ noLocation: true }, close)),
            button(T('Save'), 'check', () => {
                const a = parseFloat(lat.value);
                const b = parseFloat(lon.value);
                if (isNaN(a) || isNaN(b) || Math.abs(a) > 90 || Math.abs(b) > 180) {
                    return toast(T('Latitude goes from -90 to 90 and longitude from -180 to 180'), true);
                }
                send({ lat: a, lon: b }, close);
            }, { primary: true }),
        ], { wide: true });
    }

    /** Star or unstar (Nextcloud favorites). @return number of files changed */
    async function setFavorite(fileIds, on) {
        let n = 0;
        // The server takes up to EDIT_MAX at a time.
        for (let i = 0; i < fileIds.length; i += 500) {
            const r = await ocs('photos/favorite', 'POST', { fileIds: fileIds.slice(i, i + 500), favorite: on });
            n += r.changed;
        }
        return n;
    }

    /**
     * Ask, then move items to the trash, 4 at a time, with a progress toast.
     * opts.onStart(): called when deleting starts. opts.onItem(item, ok): after each one.
     * after(ok, failed): at the end.
     */
    function deleteDialog(items, after, opts = {}) {
        const own = items.filter((i) => isOwn(i) && i.path);
        dialog(N('Delete %n item?', 'Delete %n items?', own.length), el('p', { text: T('They go to the Nextcloud trash, where you can restore them for a while.') }), (close) => [
            button(T('Cancel'), null, close),
            button(T('Delete'), 'trash', async () => {
                close();
                opts.onStart && opts.onStart();
                const progress = progressToast(N('Deleting %n item…', 'Deleting %n items…', own.length));
                let ok = 0;
                let done = 0;
                // Unstar first: a starred file in the trash breaks favorites lists in Nextcloud 35.
                const starred = own.filter((i) => i.favorite).map((i) => i.fileId);
                if (starred.length) {
                    await setFavorite(starred, false).catch(() => 0);
                }
                const queue = own.slice();
                const worker = async () => {
                    while (queue.length) {
                        const it = queue.shift();
                        let good = false;
                        try {
                            const r = await fetch(davUrl(it), { method: 'DELETE', headers: { requesttoken: token() }, credentials: 'same-origin' });
                            good = r.ok || r.status === 404;
                        } catch (e) {
                            // counted below
                        }
                        ok += good ? 1 : 0;
                        done++;
                        progress.update(T('Deleting {n} of {total}…', { n: done, total: own.length }), done / own.length);
                        opts.onItem && opts.onItem(it, good);
                    }
                };
                await Promise.all([worker(), worker(), worker(), worker()]);
                progress.done();
                if (ok < own.length) {
                    toast(N('%n item deleted', '%n items deleted', ok) + ' · ' + T('{n} could not be deleted', { n: own.length - ok }), true);
                } else {
                    toast(N('%n item moved to Recently deleted', '%n items moved to Recently deleted', ok));
                }
                after && after(ok, own.length - ok);
            }, { primary: true, danger: true }),
        ]);
    }

    async function shareDialog(album, after) {
        let people = (album.shares || []).map((p) => ({ user: p.user, type: p.type || 0, name: p.name }));
        let busy = false;
        const list = el('ul', { class: 'nsa-shares' });
        const linkBox = el('div', { class: 'nsa-linkbox' });
        const search = el('input', { type: 'search', class: 'nsa-input', placeholder: Albums.isPhotos(album) ? T('Name, user ID or group') : T('Name or user ID'), autocomplete: 'off', 'aria-label': T('Share with') });
        const results = el('ul', { class: 'nsa-results', role: 'listbox' });
        const save = async (link) => {
            if (busy) {
                return;
            }
            busy = true;
            try {
                album = await Albums.share(album, people, link === undefined ? !!album.link : link);
                people = (album.shares || []).map((p) => ({ user: p.user, type: p.type || 0, name: p.name }));
                drawShares();
                drawLink();
                after && after(album);
            } catch (e) {
                fail(e);
            }
            busy = false;
        };
        const personPic = (p) => p.type === 1
            ? el('span', { class: 'nsa-avatar nsa-avatar--group' }, icon('people', 18))
            : el('span', { class: 'nsa-avatar' }, avatar(p.user, p.name, 40));
        const drawShares = () => {
            list.replaceChildren(...people.map((p) => el('li', {},
                personPic(p),
                el('span', { class: 'nsa-shares__name' }, p.name, p.type === 1 ? el('small', { class: 'nsa-muted', text: ' · ' + T('group') }) : null),
                button(T('Stop sharing with {name}', { name: p.name }), 'close', () => {
                    people = people.filter((x) => !(x.user === p.user && x.type === p.type));
                    save();
                }, { iconOnly: true }))));
            if (people.length === 0) {
                list.append(el('li', { class: 'nsa-muted', text: T('Not shared with anyone yet.') }));
            }
        };
        const drawLink = () => {
            if (album.link) {
                const href = window.location.origin + url('/apps/nextsync/s/' + album.link);
                const input = el('input', { type: 'text', class: 'nsa-input', readonly: true, value: href, 'aria-label': T('Public link') });
                linkBox.replaceChildren(
                    el('div', { class: 'nsa-row' }, input,
                        button(T('Copy'), 'link', async () => {
                            try {
                                await navigator.clipboard.writeText(href);
                                toast(T('Link copied'));
                            } catch (e) {
                                input.select();
                            }
                        }),
                        button(T('Remove link'), 'trash', () => save(false), { iconOnly: true })),
                    el('p', { class: 'nsa-note', text: T('Anyone with the link can see and download the photos in this album, without signing in. The page doesn\'t show where they were taken.') + (Albums.isPhotos(album) ? ' ' + T('The same link works in the Photos app.') : '') }));
            } else {
                linkBox.replaceChildren(button(T('Create public link'), 'link', () => save(true)));
            }
        };
        let timer = 0;
        search.addEventListener('input', () => {
            clearTimeout(timer);
            const q = search.value.trim();
            if (q.length < 1) {
                results.replaceChildren();
                return;
            }
            timer = setTimeout(async () => {
                try {
                    const base = window.OC ? window.OC.linkToOCS('core/autocomplete', 2) : '/ocs/v2.php/core/autocomplete/';
                    const types = Albums.isPhotos(album) ? '&shareTypes[]=0&shareTypes[]=1' : '&shareTypes[]=0';
                    const r = await fetch(base + 'get?format=json&search=' + encodeURIComponent(q) + '&itemType=%20&itemId=%20' + types + '&limit=8', {
                        headers: { 'OCS-APIRequest': 'true', Accept: 'application/json', requesttoken: token() }, credentials: 'same-origin',
                    });
                    const d = await r.json();
                    const found = (d.ocs.data || []).map((u) => ({ user: u.id, type: u.source === 'groups' ? 1 : 0, name: u.label }))
                        .filter((u) => !(u.type === 0 && u.user === cfg.user) && !people.some((p) => p.user === u.user && p.type === u.type));
                    results.replaceChildren(...found.map((u) => el('li', {}, el('button', { type: 'button', role: 'option', class: 'nsa-results__item', onclick: () => {
                        people.push(u);
                        results.replaceChildren();
                        search.value = '';
                        save();
                    } }, personPic(u), el('span', { text: u.name }), el('small', { class: 'nsa-muted', text: u.type === 1 ? T('group') : (u.name !== u.user ? u.user : '') })))));
                    if (found.length === 0) {
                        results.replaceChildren(el('li', { class: 'nsa-muted', text: T('No one found') }));
                    }
                } catch (e) {
                    fail(e);
                }
            }, 250);
        });
        drawShares();
        drawLink();
        dialog(T('Share "{album}"', { album: album.name }), [
            el('h4', { class: 'nsa-dialog__sub', text: T('People on this Nextcloud') }),
            el('p', { class: 'nsa-muted', text: Albums.isPhotos(album) ? T('They see it under Shared albums here and in the Photos app, and can add their own photos.') : T('They can see the album and download its photos. They can\'t change it.') }),
            search, results, list,
            el('h4', { class: 'nsa-dialog__sub', text: T('Public link') }),
            linkBox,
        ]);
    }

    function promptDialog(title, label, value, okLabel, onOk) {
        const input = el('input', { type: 'text', class: 'nsa-input', value: value || '', maxlength: '255' });
        const close = dialog(title, el('form', { onsubmit: (e) => {
            e.preventDefault();
            onOk(input.value, close);
        } }, el('label', { class: 'nsa-field' }, el('span', { text: label }), input)), (c) => [
            button(T('Cancel'), null, c),
            button(okLabel, 'check', () => onOk(input.value, c), { primary: true }),
        ]);
        input.select();
    }
    function confirmDialog(title, text, okLabel, onOk, danger) {
        dialog(title, el('p', { text }), (close) => [
            button(T('Cancel'), null, close),
            button(okLabel, danger ? 'trash' : 'check', () => {
                close();
                onOk();
            }, { primary: true, danger }),
        ]);
    }

    // ------------------------------------------------------------------ viewer

    const Viewer = (function () {
        let grid = null;
        let offset = 0;
        let item = null;
        let infoOpen = false;
        let hls = null;
        let box = null;
        let stage;
        let info;
        let counter;
        let prevFocus = null;
        let touchX = null;
        let favBtn = null;
        let zoom = null;
        let zoomed = false;
        let zoomInBtn = null;
        let zoomOutBtn = null;

        function drawZoom() {
            const photo = !!zoom;
            zoomInBtn.hidden = !photo;
            zoomOutBtn.hidden = !photo;
            if (photo) {
                zoomInBtn.disabled = zoom.scale >= 7.99;
                zoomOutBtn.disabled = zoom.scale <= 1.01;
            }
        }

        function drawFavorite() {
            const own = !!(item && item.path !== null && item.path !== undefined);
            favBtn.hidden = !own;
            const on = !!(item && item.favorite);
            favBtn.replaceChildren(icon(on ? 'heartfill' : 'heart', 20));
            favBtn.classList.toggle('is-on', on);
            favBtn.setAttribute('aria-pressed', String(on));
            const label = on ? T('Remove from favorites') : T('Favorite');
            favBtn.title = label;
            favBtn.setAttribute('aria-label', label);
        }
        async function toggleFavorite() {
            if (!item) {
                return;
            }
            const it = item;
            const on = !it.favorite;
            it.favorite = on;
            drawFavorite();
            try {
                await setFavorite([it.fileId], on);
            } catch (e) {
                it.favorite = !on;
                if (item === it) {
                    drawFavorite();
                }
                fail(e);
            }
        }

        function build() {
            stage = el('div', { class: 'nsa-viewer__stage' });
            info = el('aside', { class: 'nsa-viewer__info', 'aria-label': T('Details') });
            counter = el('span', { class: 'nsa-viewer__count' });
            const top = el('div', { class: 'nsa-viewer__top' },
                button(T('Close'), 'close', close, { iconOnly: true, cls: 'nsa-viewer__btn' }),
                counter,
                el('div', { class: 'nsa-viewer__tools' },
                    zoomOutBtn = button(T('Zoom out'), 'minus', () => zoom && zoom.out(), { iconOnly: true, cls: 'nsa-viewer__btn' }),
                    zoomInBtn = button(T('Zoom in'), 'plus', () => zoom && zoom.in(), { iconOnly: true, cls: 'nsa-viewer__btn' }),
                    favBtn = button(T('Favorite'), 'heart', toggleFavorite, { iconOnly: true, cls: 'nsa-viewer__btn nsa-viewer__fav' }),
                    button(T('Details'), 'info', () => {
                        infoOpen = !infoOpen;
                        box.classList.toggle('is-info', infoOpen);
                        if (infoOpen) {
                            renderInfo();
                        }
                    }, { iconOnly: true, cls: 'nsa-viewer__btn nsa-viewer__infobtn' }),
                    button(T('Download'), 'download', () => item && downloadMany([item]), { iconOnly: true, cls: 'nsa-viewer__btn' })));
            const prev = button(T('Previous'), 'left', () => go(-1), { iconOnly: true, cls: 'nsa-viewer__nav nsa-viewer__nav--prev' });
            const next = button(T('Next'), 'right', () => go(1), { iconOnly: true, cls: 'nsa-viewer__nav nsa-viewer__nav--next' });
            box = el('div', { class: 'nsa-viewer', role: 'dialog', 'aria-modal': 'true', 'aria-label': T('Photo viewer'), tabindex: '-1' },
                top, stage, prev, next, info);
            box.addEventListener('touchstart', (e) => {
                touchX = e.touches.length === 1 && !zoomed ? e.touches[0].clientX : null;
            }, { passive: true });
            box.addEventListener('touchend', (e) => {
                if (touchX === null || zoomed || e.touches.length > 0) {
                    touchX = null;
                    return;
                }
                const dx = e.changedTouches[0].clientX - touchX;
                if (Math.abs(dx) > 60) {
                    go(dx < 0 ? 1 : -1);
                }
                touchX = null;
            });
        }
        function onKey(e) {
            if (document.querySelector('.nsa-backdrop')) {
                return;
            }
            if (e.key === 'Escape') {
                close();
            } else if (e.key === 'ArrowLeft') {
                go(-1);
            } else if (e.key === 'ArrowRight') {
                go(1);
            } else if ((e.key === '+' || e.key === '=') && zoom) {
                zoom.in();
            } else if (e.key === '-' && zoom) {
                zoom.out();
            } else if (e.key === '0' && zoom) {
                zoom.reset();
            } else if (e.key === 'f' && favBtn && !favBtn.hidden) {
                toggleFavorite();
            } else if (e.key === 'i') {
                box.querySelector('.nsa-viewer__infobtn').click();
            } else {
                return;
            }
            e.preventDefault();
        }
        async function open(g, off) {
            if (!box) {
                build();
            }
            grid = g;
            prevFocus = document.activeElement;
            document.body.append(box);
            document.body.classList.add('nsa-noscroll');
            document.addEventListener('keydown', onKey);
            box.focus();
            await show(off);
        }
        function close() {
            stopMedia();
            if (box) {
                box.remove();
            }
            document.body.classList.remove('nsa-noscroll');
            document.removeEventListener('keydown', onKey);
            if (grid) {
                grid.scrollToOffset(offset);
            }
            if (prevFocus && prevFocus.isConnected) {
                prevFocus.focus();
            }
        }
        function stopMedia() {
            if (hls) {
                hls.destroy();
                hls = null;
            }
            stage.querySelectorAll('video').forEach((v) => {
                v.pause();
                v.removeAttribute('src');
                v.load();
            });
        }
        async function go(d) {
            const n = offset + d;
            if (n < 0 || n >= grid.total) {
                return;
            }
            await show(n);
        }
        async function show(off) {
            offset = off;
            stopMedia();
            zoom = null;
            zoomed = false;
            drawZoom();
            stage.replaceChildren(el('div', { class: 'nsa-spinner', 'aria-label': T('Loading') }));
            item = await grid.ensure(off);
            if (offset !== off || !item) {
                return;
            }
            counter.textContent = T('{i} of {n}', { i: off + 1, n: grid.total });
            drawFavorite();
            box.querySelector('.nsa-viewer__nav--prev').disabled = off === 0;
            box.querySelector('.nsa-viewer__nav--next').disabled = off >= grid.total - 1;
            if (isVideo(item)) {
                showVideo(item);
            } else {
                showPhoto(item);
            }
            // Warm the neighbours.
            for (const n of [off + 1, off - 1]) {
                if (n >= 0 && n < grid.total) {
                    grid.ensure(n).then((it) => {
                        if (it && !isVideo(it)) {
                            new Image().src = previewUrl(it, 2048, false);
                        }
                    });
                }
            }
            if (infoOpen) {
                renderInfo();
            }
        }
        /**
         * Zoom and pan for one photo: mouse wheel, click or double-click, pinch and double-tap,
         * drag to move, and the zoom buttons / + - 0 keys. Scale 1 is the whole photo.
         */
        function photoZoom(frame, img, onFirstZoom) {
            const MAX = 8;
            const z = { s: 1, x: 0, y: 0 };
            const pts = new Map();
            let pinch = null;
            let drag = null;
            let moved = false;
            let lastTap = { t: 0, x: 0, y: 0 };
            frame.style.touchAction = 'none';
            const center = (cx, cy) => {
                const r = frame.getBoundingClientRect();
                return [cx - r.left - r.width / 2, cy - r.top - r.height / 2];
            };
            function clamp() {
                const fw = frame.clientWidth;
                const fh = frame.clientHeight;
                const mx = Math.max(0, (img.offsetWidth * z.s - fw) / 2);
                const my = Math.max(0, (img.offsetHeight * z.s - fh) / 2);
                z.x = Math.min(mx, Math.max(-mx, z.x));
                z.y = Math.min(my, Math.max(-my, z.y));
            }
            function apply(animate) {
                clamp();
                img.style.transition = animate ? 'transform 0.18s ease-out' : 'none';
                img.style.transform = `translate(${z.x}px, ${z.y}px) scale(${z.s})`;
                const on = z.s > 1.01;
                frame.classList.toggle('is-zoomed', on);
                zoomed = on;
                drawZoom();
                if (on) {
                    onFirstZoom();
                }
            }
            function to(s, px = 0, py = 0, animate = true) {
                s = Math.min(MAX, Math.max(1, s));
                const k = s / z.s;
                z.x = px - (px - z.x) * k;
                z.y = py - (py - z.y) * k;
                z.s = s;
                if (s <= 1.01) {
                    z.s = 1;
                    z.x = 0;
                    z.y = 0;
                }
                apply(animate);
            }
            const toggleAt = (cx, cy) => {
                const [px, py] = center(cx, cy);
                to(z.s > 1.01 ? 1 : 2.5, px, py);
            };
            frame.addEventListener('wheel', (e) => {
                e.preventDefault();
                const [px, py] = center(e.clientX, e.clientY);
                to(z.s * Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.0025)), px, py, false);
            }, { passive: false });
            frame.addEventListener('pointerdown', (e) => {
                if (e.target.closest('button, video')) {
                    return;
                }
                frame.setPointerCapture(e.pointerId);
                pts.set(e.pointerId, [e.clientX, e.clientY]);
                moved = false;
                if (pts.size === 2) {
                    const [a, b] = [...pts.values()];
                    pinch = { d: Math.hypot(a[0] - b[0], a[1] - b[1]), s: z.s };
                    drag = null;
                } else if (pts.size === 1) {
                    drag = { x: e.clientX, y: e.clientY, zx: z.x, zy: z.y };
                }
            });
            frame.addEventListener('pointermove', (e) => {
                if (!pts.has(e.pointerId)) {
                    return;
                }
                pts.set(e.pointerId, [e.clientX, e.clientY]);
                if (pinch && pts.size >= 2) {
                    const [a, b] = [...pts.values()];
                    const d = Math.hypot(a[0] - b[0], a[1] - b[1]);
                    const [px, py] = center((a[0] + b[0]) / 2, (a[1] + b[1]) / 2);
                    to(pinch.s * d / pinch.d, px, py, false);
                    moved = true;
                } else if (drag && z.s > 1.01) {
                    const dx = e.clientX - drag.x;
                    const dy = e.clientY - drag.y;
                    if (Math.abs(dx) + Math.abs(dy) > 4) {
                        moved = true;
                    }
                    z.x = drag.zx + dx;
                    z.y = drag.zy + dy;
                    apply(false);
                } else if (drag && Math.abs(e.clientX - drag.x) + Math.abs(e.clientY - drag.y) > 10) {
                    moved = true;
                }
            });
            const up = (e) => {
                if (!pts.has(e.pointerId)) {
                    return;
                }
                pts.delete(e.pointerId);
                if (pts.size < 2) {
                    pinch = null;
                }
                if (pts.size === 1) {
                    // One finger left after a pinch: carry on moving from here.
                    const [p] = [...pts.values()];
                    drag = { x: p[0], y: p[1], zx: z.x, zy: z.y };
                    return;
                }
                drag = null;
                if (moved || e.type === 'pointercancel') {
                    return;
                }
                if (e.pointerType === 'mouse') {
                    toggleAt(e.clientX, e.clientY);
                    return;
                }
                // Touch: double-tap zooms in or back out.
                const now = Date.now();
                if (now - lastTap.t < 320 && Math.abs(e.clientX - lastTap.x) < 30 && Math.abs(e.clientY - lastTap.y) < 30) {
                    lastTap.t = 0;
                    toggleAt(e.clientX, e.clientY);
                } else {
                    lastTap = { t: now, x: e.clientX, y: e.clientY };
                }
            };
            frame.addEventListener('pointerup', up);
            frame.addEventListener('pointercancel', up);
            window.addEventListener('resize', () => apply(false));
            apply(false);
            return {
                in: () => to(z.s * 1.6),
                out: () => to(z.s / 1.6),
                reset: () => to(1),
                get scale() {
                    return z.s;
                },
            };
        }

        function showPhoto(it) {
            const low = el('img', { class: 'nsa-viewer__img is-low', src: previewUrl(it, 256, false), alt: '' });
            const full = el('img', { class: 'nsa-viewer__img', alt: it.name, src: previewUrl(it, 2048, false), draggable: 'false' });
            const blur = blurhashUrl(it.blurhash);
            const frame = el('div', { class: 'nsa-viewer__frame', style: blur ? { backgroundImage: `url(${blur})` } : {} }, low, full);
            full.addEventListener('load', () => low.remove());
            full.addEventListener('error', () => {
                frame.replaceChildren(el('div', { class: 'nsa-viewer__msg' }, icon('photos', 48), el('p', { text: T('This photo can\'t be shown here.') }), button(T('Download'), 'download', () => downloadMany([it]))));
            });
            zoom = photoZoom(frame, full, () => {
                if (!full.dataset.big) {
                    full.dataset.big = '1';
                    full.src = previewUrl(it, 4096, false);
                }
            });
            stage.replaceChildren(frame);
            drawZoom();
            if (it.livePhotoPeer) {
                const live = el('video', { class: 'nsa-viewer__live', muted: true, playsinline: true, preload: 'none' });
                live.muted = true;
                const btn = el('button', { type: 'button', class: 'nsa-live-btn', 'aria-label': T('Play Live Photo') }, icon('live', 16), el('span', { text: T('LIVE') }));
                const play = () => {
                    if (!live.src) {
                        live.src = fileUrl(it, it.livePhotoPeer, false);
                    }
                    live.currentTime = 0;
                    live.classList.add('is-on');
                    live.play().catch(() => {});
                };
                live.addEventListener('ended', () => live.classList.remove('is-on'));
                btn.addEventListener('mouseenter', play);
                btn.addEventListener('click', play);
                frame.append(live, btn);
            }
        }
        function showVideo(it) {
            const v = el('video', { class: 'nsa-viewer__video', controls: true, autoplay: true, playsinline: true, poster: previewUrl(it, 1024, false) });
            stage.replaceChildren(v);
            const original = () => {
                if (hls) {
                    hls.destroy();
                    hls = null;
                }
                v.src = fileUrl(it, null, false);
                v.play().catch(() => {});
            };
            // Play the original straight away, like Files and Photos do. The converted stream is only
            // for videos this browser can't play (e.g. HEVC in Chrome or Firefox), when it fails.
            // (canPlayType says "" for .mov even when the browser plays it, so just try.)
            const canStream = !PUBLIC && isOwn(it) && cfg.transcode;
            v.src = fileUrl(it, null, false);
            if (canStream) {
                const fallback = () => {
                    v.removeEventListener('error', fallback);
                    stream();
                };
                v.addEventListener('error', fallback);
                // Sound but no picture: the codec isn't supported here.
                v.addEventListener('loadedmetadata', () => {
                    if (v.videoWidth === 0 && v.videoHeight === 0) {
                        fallback();
                    }
                }, { once: true });
            }
            v.play().catch(() => {});
            function stream() {
                const src = url(`/apps/nextsync/video/${it.fileId}/index.m3u8`);
                if (v.canPlayType('application/vnd.apple.mpegurl')) {
                    v.src = src;
                    v.addEventListener('error', original, { once: true });
                } else {
                    loadHls().then((Hls) => {
                        if (!Hls || !Hls.isSupported()) {
                            return original();
                        }
                        hls = new Hls({ enableWorker: false, xhrSetup: (xhr) => xhr.setRequestHeader('requesttoken', token()) });
                        hls.on(Hls.Events.ERROR, (ev, data) => {
                            if (data.fatal) {
                                original();
                            }
                        });
                        hls.loadSource(src);
                        hls.attachMedia(v);
                        v.play().catch(() => {});
                    }).catch(original);
                }
            }
        }
        let hlsPromise = null;
        function loadHls() {
            if (window.Hls) {
                return Promise.resolve(window.Hls);
            }
            if (!hlsPromise) {
                hlsPromise = new Promise((resolve, reject) => {
                    const s = document.createElement('script');
                    s.src = (window.OC ? window.OC.linkTo('nextsync', 'js/vendor/hls.light.min.js') : '/apps/nextsync/js/vendor/hls.light.min.js');
                    const nonce = document.querySelector('script[nonce]');
                    if (nonce) {
                        s.nonce = nonce.nonce || nonce.getAttribute('nonce');
                    }
                    s.onload = () => resolve(window.Hls);
                    s.onerror = reject;
                    document.head.append(s);
                });
            }
            return hlsPromise;
        }

        async function renderInfo() {
            const it = item;
            if (!it) {
                return;
            }
            const rows = [];
            const row = (ic, title, sub, extra) => rows.push(el('div', { class: 'nsa-info__row' }, icon(ic, 20), el('div', {}, el('div', { class: 'nsa-info__title', text: title }), sub ? el('div', { class: 'nsa-info__sub', text: sub }) : null, extra || null)));
            const src = { edited: T('Changed in NextSync'), file: T('From the file'), modified: T('File\'s last change (no date in the file)') }[it.dateSource] || '';
            row('calendar', fullDate(it.taken), src);
            if (it.lat != null) {
                row('pin', it.place || T('Unknown place'), it.lat.toFixed(4) + ', ' + it.lon.toFixed(4));
            } else if (!PUBLIC) {
                row('pin', T('No place'), null);
            }
            const dims = it.width && it.height ? it.width + ' × ' + it.height + ' · ' : '';
            row(isVideo(it) ? 'video' : 'photos', it.name, dims + bytes(it.size));
            if (it.path) {
                row('folder', it.path.includes('/') ? it.path.slice(0, it.path.lastIndexOf('/')) : T('Home'), null,
                    el('a', { class: 'nsa-link', href: filesAppUrl(it), text: T('Show in Files') }));
            }
            if (!PUBLIC && !isOwn(it)) {
                row('people', T('Shared by {name}', { name: it.owner }), null);
            }
            const panel = [el('h3', { class: 'nsa-info__head', text: T('Details') }), ...rows];
            if (isOwn(it)) {
                const peopleBox = el('div', { class: 'nsa-chips' });
                panel.push(peopleBox);
                ocs('photos/items?ids=' + it.fileId).then((r) => {
                    const p = (r.items[0] && r.items[0].people) || [];
                    if (p.length && item === it) {
                        peopleBox.replaceChildren(...p.map((x) => el('a', { class: 'nsa-chip', href: '#/people/' + x.id, onclick: close, text: x.name || T('Unnamed person') })));
                    }
                }).catch(() => {});
                const refresh = async () => {
                    const r = await ocs('photos/items?ids=' + it.fileId);
                    if (r.items[0]) {
                        Object.assign(it, r.items[0]);
                    }
                    renderInfo();
                    grid.reload(true);
                };
                panel.push(el('div', { class: 'nsa-info__actions' },
                    button(T('Change date'), 'calendar', () => editDateDialog([it], refresh)),
                    button(T('Change place'), 'pin', () => editLocationDialog([it], refresh)),
                    button(T('Add to album'), 'album', () => addToAlbumDialog([it])),
                    grid.source.ctx.albumOwner && grid.source.ctx.albumObj && !Albums.isPhotos(grid.source.ctx.albumObj()) ? button(T('Use as album cover'), 'star', async () => {
                        try {
                            await ocs(`albums/${grid.source.ctx.album}`, 'PUT', { cover: it.fileId });
                            toast(T('Cover changed'));
                            grid.source.ctx.onChange && grid.source.ctx.onChange();
                        } catch (e) {
                            fail(e);
                        }
                    }) : null,
                    it.archived
                        ? button(T('Unarchive'), 'unarchive', async () => {
                            await ocs('photos/archive', 'POST', { fileIds: [it.fileId], archived: false }).catch(fail);
                            toast(T('Back in the timeline'));
                            refresh();
                        })
                        : button(T('Archive'), 'archive', async () => {
                            await ocs('photos/archive', 'POST', { fileIds: [it.fileId], archived: true }).catch(fail);
                            toast(T('Archived'));
                            refresh();
                        }),
                    button(T('Delete'), 'trash', () => deleteDialog([it], () => {
                        close();
                        grid.reload();
                    }), { danger: true })));
            }
            info.replaceChildren(...panel);
        }

        return {
            open,
            close() {
                if (box && box.isConnected) {
                    close();
                }
            },
        };
    })();

    /**
     * A small street map (Leaflet with the admin's map server) for picking one place.
     * Same shape as WorldMap for the place dialog: el, setPin(lat, lon), focus(lat, lon, zoom).
     */
    function PickMap(tiles, onPick) {
        const mapEl = el('div', { class: 'nsa-pickmap' });
        const box = el('div', { class: 'nsa-map nsa-map--compact nsa-map--real' }, mapEl);
        let map = null;
        let L = null;
        let marker = null;
        let pin = null;
        let view = null;
        const place = () => {
            if (!map || !pin) {
                return;
            }
            if (marker) {
                marker.setLatLng(pin);
            } else {
                const icon = L.divIcon({ className: 'nsa-pickpin', iconSize: [28, 36], iconAnchor: [14, 34], html: '<svg viewBox="-12 -20 24 22" width="28" height="36"><path d="M0 0c-6-8-10-13-10-18a10 10 0 0 1 20 0c0 5-4 10-10 18z"/></svg>' });
                marker = L.marker(pin, { icon, draggable: true, keyboard: false }).addTo(map);
                marker.on('dragend', () => {
                    const p = marker.getLatLng();
                    onPick(p.lat, ((p.lng + 540) % 360) - 180);
                });
            }
        };
        const m = {
            el: box,
            setPin(la, lo) {
                pin = [la, lo];
                place();
            },
            focus(la, lo, zoom) {
                // WorldMap's zoom 8 is about a region; show streets around it here.
                view = [[la, lo], zoom >= 8 ? 13 : 4];
                map && map.setView(view[0], view[1]);
            },
        };
        loadLeaflet().then((lib) => {
            L = lib;
            map = L.map(mapEl, { zoomControl: true, worldCopyJump: true, minZoom: 2, maxZoom: 19 });
            map.zoomControl.setPosition('bottomright');
            map.attributionControl.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>');
            L.tileLayer(tiles.url, { attribution: tiles.attribution || '', maxZoom: 19, referrerPolicy: 'origin' }).addTo(map);
            const bg = getComputedStyle(document.body).getPropertyValue('--color-main-background').trim() || getComputedStyle(document.body).backgroundColor;
            mapEl.classList.toggle('is-dark', isDarkColor(bg));
            map.setView(view ? view[0] : (pin || [25, 0]), view ? view[1] : (pin ? 13 : 2));
            map.on('click', (e) => onPick(e.latlng.lat, ((e.latlng.lng + 540) % 360) - 180));
            place();
            // The dialog may still be opening: size the map once it has its real size.
            const ro = new ResizeObserver(() => map.invalidateSize());
            ro.observe(mapEl);
        }).catch((e) => {
            mapEl.replaceChildren(el('p', { class: 'nsa-muted', text: T('The map couldn\'t be loaded. Type the latitude and longitude instead.') }));
            report(e && e.message ? e.message : String(e), 'place map', e && e.stack);
        });
        return m;
    }

    // ------------------------------------------------------------------ world map (offline)

    /**
     * Equirectangular map drawn from the land outline that ships with the app (js/world.js).
     * No map tiles or other servers are used.
     */
    function WorldMap(opts) {
        const o = opts || {};
        const NS = 'http://www.w3.org/2000/svg';
        const svgEl = document.createElementNS(NS, 'svg');
        svgEl.setAttribute('class', 'nsa-map__svg');
        svgEl.setAttribute('role', 'img');
        svgEl.setAttribute('aria-label', T('World map'));
        const sea = document.createElementNS(NS, 'rect');
        sea.setAttribute('class', 'nsa-map__sea');
        const grat = document.createElementNS(NS, 'g');
        grat.setAttribute('class', 'nsa-map__grat');
        const land = document.createElementNS(NS, 'path');
        land.setAttribute('class', 'nsa-map__land');
        land.setAttribute('d', window.NextSyncWorldLand || '');
        const world = document.createElementNS(NS, 'g');
        world.append(sea, grat, land);
        const marks = document.createElementNS(NS, 'g');
        svgEl.append(world, marks);
        sea.setAttribute('x', '-180');
        sea.setAttribute('y', '-10');
        sea.setAttribute('width', '720');
        sea.setAttribute('height', '200');
        for (let lon = -150; lon <= 180; lon += 30) {
            const l = document.createElementNS(NS, 'line');
            l.setAttribute('x1', lon + 180);
            l.setAttribute('x2', lon + 180);
            l.setAttribute('y1', 0);
            l.setAttribute('y2', 180);
            grat.append(l);
        }
        for (let lat = -60; lat <= 60; lat += 30) {
            const l = document.createElementNS(NS, 'line');
            l.setAttribute('y1', 90 - lat);
            l.setAttribute('y2', 90 - lat);
            l.setAttribute('x1', 0);
            l.setAttribute('x2', 360);
            grat.append(l);
        }
        const box = el('div', { class: 'nsa-map' + (o.compact ? ' nsa-map--compact' : '') }, svgEl);
        const zoomIn = button(T('Zoom in'), 'plus', () => zoomBy(2), { iconOnly: true, cls: 'nsa-map__zoom' });
        const zoomOut = button(T('Zoom out'), 'minus', () => zoomBy(0.5), { iconOnly: true, cls: 'nsa-map__zoom' });
        box.append(el('div', { class: 'nsa-map__zooms' }, zoomIn, zoomOut));

        // view: center (x,y in map units), scale (px per unit)
        const v = { cx: 180, cy: 80, k: 0 };
        let W = 0;
        let H = 0;
        let pin = null;
        const m = {
            el: box,
            onChange: null,
            points: [],
            setPin(lat, lon) {
                pin = [lat, lon];
                draw();
            },
            focus(lat, lon, zoom) {
                v.cx = lon + 180;
                v.cy = 90 - lat;
                v.zoom = zoom || 1;
                draw();
            },
            fit(points) {
                if (!points.length) {
                    return;
                }
                if (!W || !H) {
                    v.fit = points;
                    return;
                }
                let x0 = 360;
                let x1 = 0;
                let y0 = 180;
                let y1 = 0;
                for (const p of points) {
                    const x = p[2] + 180;
                    const y = 90 - p[1];
                    x0 = Math.min(x0, x);
                    x1 = Math.max(x1, x);
                    y0 = Math.min(y0, y);
                    y1 = Math.max(y1, y);
                }
                v.cx = (x0 + x1) / 2;
                v.cy = (y0 + y1) / 2;
                const k = Math.min(W / Math.max(2, (x1 - x0) * 1.3), H / Math.max(2, (y1 - y0) * 1.3));
                v.k = Math.max(minK(), Math.min(maxK(), k));
                draw();
            },
            redraw: () => draw(),
            view: () => ({ x0: v.cx - W / 2 / v.k, x1: v.cx + W / 2 / v.k, y0: v.cy - H / 2 / v.k, y1: v.cy + H / 2 / v.k, k: v.k }),
            project: (lat, lon) => [(lon + 180 - v.cx) * v.k + W / 2, (90 - lat - v.cy) * v.k + H / 2],
            marksLayer: marks,
        };
        function minK() {
            // Whole world fits (sea around it on wide or tall screens).
            return Math.min(W / 360, H / 180) * 0.98;
        }
        function maxK() {
            return minK() * 4096;
        }
        function clamp() {
            v.k = Math.max(minK(), Math.min(maxK(), v.k || minK()));
            const hw = W / 2 / v.k;
            const hh = H / 2 / v.k;
            v.cx = hw >= 180 ? 180 : Math.max(hw, Math.min(360 - hw, v.cx));
            v.cy = hh >= 90 ? 90 : Math.max(hh, Math.min(180 - hh, v.cy));
        }
        function draw() {
            if (!W || !H) {
                return;
            }
            if (v.zoom) {
                v.k = minK() * v.zoom;
                v.zoom = 0;
            }
            if (v.fit) {
                const f = v.fit;
                v.fit = null;
                m.fit(f);
                return;
            }
            clamp();
            world.setAttribute('transform', `translate(${W / 2} ${H / 2}) scale(${v.k}) translate(${-v.cx} ${-v.cy})`);
            land.setAttribute('stroke-width', 0.8 / v.k);
            grat.setAttribute('stroke-width', 0.6 / v.k);
            zoomIn.disabled = v.k >= maxK() * 0.99;
            zoomOut.disabled = v.k <= minK() * 1.01;
            if (pin) {
                marks.replaceChildren();
                const [x, y] = m.project(pin[0], pin[1]);
                const g = document.createElementNS(NS, 'g');
                g.setAttribute('transform', `translate(${x} ${y})`);
                const c = document.createElementNS(NS, 'path');
                c.setAttribute('d', 'M0 0c-6-8-10-13-10-18a10 10 0 0 1 20 0c0 5-4 10-10 18z');
                c.setAttribute('class', 'nsa-map__pin');
                g.append(c);
                marks.append(g);
            }
            m.onChange && m.onChange();
        }
        function zoomBy(f, px, py) {
            const ax = px === undefined ? W / 2 : px;
            const ay = py === undefined ? H / 2 : py;
            const wx = v.cx + (ax - W / 2) / v.k;
            const wy = v.cy + (ay - H / 2) / v.k;
            v.k = Math.max(minK(), Math.min(maxK(), v.k * f));
            v.cx = wx - (ax - W / 2) / v.k;
            v.cy = wy - (ay - H / 2) / v.k;
            draw();
        }
        m.zoomBy = zoomBy;
        m.atMax = () => v.k >= maxK() * 0.99;
        svgEl.addEventListener('wheel', (e) => {
            e.preventDefault();
            const r = svgEl.getBoundingClientRect();
            zoomBy(Math.exp(-e.deltaY * 0.0022), e.clientX - r.left, e.clientY - r.top);
        }, { passive: false });
        let drag = null;
        const pointers = new Map();
        svgEl.addEventListener('pointerdown', (e) => {
            pointers.set(e.pointerId, [e.clientX, e.clientY]);
            svgEl.setPointerCapture(e.pointerId);
            drag = { x: e.clientX, y: e.clientY, cx: v.cx, cy: v.cy, moved: false, dist: null };
        });
        svgEl.addEventListener('pointermove', (e) => {
            if (!drag || !pointers.has(e.pointerId)) {
                return;
            }
            pointers.set(e.pointerId, [e.clientX, e.clientY]);
            if (pointers.size === 2) {
                const [a, b] = Array.from(pointers.values());
                const d = Math.hypot(a[0] - b[0], a[1] - b[1]);
                if (drag.dist) {
                    const r = svgEl.getBoundingClientRect();
                    zoomBy(d / drag.dist, (a[0] + b[0]) / 2 - r.left, (a[1] + b[1]) / 2 - r.top);
                }
                drag.dist = d;
                drag.moved = true;
                return;
            }
            const dx = e.clientX - drag.x;
            const dy = e.clientY - drag.y;
            if (Math.abs(dx) + Math.abs(dy) > 3) {
                drag.moved = true;
            }
            v.cx = drag.cx - dx / v.k;
            v.cy = drag.cy - dy / v.k;
            draw();
        });
        const end = (e) => {
            pointers.delete(e.pointerId);
            if (drag && !drag.moved && o.onPick && e.type === 'pointerup') {
                const r = svgEl.getBoundingClientRect();
                const x = v.cx + (e.clientX - r.left - W / 2) / v.k;
                const y = v.cy + (e.clientY - r.top - H / 2) / v.k;
                o.onPick(90 - y, x - 180);
            }
            if (pointers.size === 0) {
                drag = null;
            }
        };
        svgEl.addEventListener('pointerup', end);
        svgEl.addEventListener('pointercancel', end);
        const ro = new ResizeObserver(() => {
            W = svgEl.clientWidth;
            H = svgEl.clientHeight;
            svgEl.setAttribute('viewBox', `0 0 ${W} ${H}`);
            if (!v.k) {
                v.k = minK();
            }
            draw();
        });
        ro.observe(svgEl);
        onCleanup(() => ro.disconnect());
        return m;
    }

    // ------------------------------------------------------------------ views

    /** Filter chips and a year menu for a photo grid. */
    const FILTERS = [
        ['', T('All')],
        ['photos', T('Photos')],
        ['videos', T('Videos')],
        ['live', T('Live Photos')],
        ['screenshots', T('Screenshots')],
        ['located', T('With a place')],
        ['unlocated', T('No place')],
        ['edited', T('Changed')],
    ];
    function toolbar(grid, src, opts) {
        const o = opts || {};
        const chips = el('div', { class: 'nsa-filters', role: 'radiogroup', 'aria-label': T('Show') });
        const year = el('select', { class: 'nsa-select', 'aria-label': T('Year') }, el('option', { value: '' }, T('Any year')));
        // Day / Month: how the photos are grouped (remembered in this browser).
        const zoom = el('div', { class: 'nsa-seg nsa-zoom', role: 'radiogroup', 'aria-label': T('Group by') });
        const zooms = [['day', T('Day')], ['month', T('Month')]];
        const drawZoom = () => zoom.querySelectorAll('button').forEach((b) => b.setAttribute('aria-checked', b.dataset.z === grid.zoom ? 'true' : 'false'));
        for (const [z, label] of zooms) {
            zoom.append(el('button', { type: 'button', role: 'radio', class: 'nsa-seg__btn', 'data-z': z, onclick: () => {
                try {
                    localStorage.setItem('nextsync.zoom', z);
                } catch (e) {
                    // private mode: just not remembered
                }
                grid.setZoom(z).then(drawZoom);
                drawZoom();
            } }, label));
        }
        drawZoom();
        const bar = el('div', { class: 'nsa-toolbar' }, chips, year, el('span', { class: 'nsa-toolbar__gap' }), zoom);
        const choices = FILTERS.filter(([k]) => !(o.noVideos && (k === 'videos' || k === 'photos' || k === 'live')));
        for (const [k, label] of choices) {
            chips.append(el('button', { type: 'button', role: 'radio', class: 'nsa-chip-btn', 'data-k': k, 'aria-checked': k === src.params.filter ? 'true' : 'false', onclick: () => {
                src.params.filter = k;
                chips.querySelectorAll('button').forEach((x) => x.setAttribute('aria-checked', x.dataset.k === k ? 'true' : 'false'));
                grid.reload();
            } }, label));
        }
        year.addEventListener('change', () => {
            const y = parseInt(year.value, 10);
            src.params.from = y ? wallToEpoch(y, 1, 1, 0, 0) : 0;
            src.params.to = y ? wallToEpoch(y, 12, 31, 23, 59) + 59 : 0;
            grid.reload();
        });
        grid.filtered = () => !!(src.params.filter || src.params.from);
        // Years from the first (unfiltered) load.
        bar.fillYears = () => {
            if (year.options.length > 1) {
                return;
            }
            const years = Array.from(new Set(grid.sections.map((x) => x.day.slice(0, 4))));
            for (const y of years) {
                year.append(el('option', { value: y }, y));
            }
            year.hidden = years.length < 2;
        };
        return bar;
    }

    async function gridView(view, title, sub, opts) {
        const o = opts || {};
        const src = serverSource(view, o.ctx || {});
        let zoom = 'day';
        try {
            zoom = localStorage.getItem('nextsync.zoom') === 'month' ? 'month' : 'day';
        } catch (e) {
            // not available
        }
        const grid = PhotoGrid(src, { zoom: o.noTools ? 'day' : zoom, dayNote: o.dayNote || null, onEmpty: () => emptyState(o.emptyIcon || 'photos', o.emptyTitle || T('Nothing here'), o.emptyText || null) });
        const bar = selectionBar(grid, Object.assign({ archive: view === 'archive', favorites: view === 'favorites' }, o.ctx || {}));
        if (o.params) {
            Object.assign(src.params, o.params);
        }
        const head = header(title, sub, o.actions || null);
        const tools = o.noTools ? null : toolbar(grid, src, { noVideos: view === 'videos' });
        main.append(bar, o.before || '', head, o.top || '', tools || '', grid.el);
        await grid.load();
        tools && tools.fillYears();
        if (!sub && grid.total) {
            head.querySelector('.nsa-head__titles').append(el('p', { class: 'nsa-head__sub', text: N('%n item', '%n items', grid.total) }));
        }
        return grid;
    }

    async function timelineView(view, title, emptyIcon, emptyTitle, emptyText) {
        const top = view === 'timeline' ? memoriesRow() : null;
        const actions = view === 'timeline' && !PUBLIC ? [button(T('Timeline folders'), 'folder', () => timelineFoldersDialog())] : null;
        await gridView(view, title, null, { emptyIcon, emptyTitle, emptyText, top, actions });
    }

    // ------------------------------------------------------------------ timeline folders

    /** {show: [paths], hide: [paths]}; show empty = all the user's files. */
    async function loadTimelineFolders() {
        const r = await ocs('settings/timeline');
        return { show: r.show || [], hide: r.hide || [] };
    }
    async function saveTimelineFolders(set) {
        return ocs('settings/timeline', 'PUT', { show: set.show, hide: set.hide });
    }
    const inFolder = (path, folder) => folder === '' || path === folder || path.startsWith(folder + '/');

    /**
     * Pick a folder from the user's own files (folders with photos in them). onPick(path),
     * '' = all files (only when allowAll).
     */
    function folderPicker(title, allowAll, onPick) {
        const list = el('div', { class: 'nsa-picker' });
        const crumbs = el('nav', { class: 'nsa-crumbs nsa-picker__crumbs', 'aria-label': T('Folder') });
        let current = '';
        let chooseBtn = null;
        const open = async (path) => {
            current = path;
            list.replaceChildren(el('p', { class: 'nsa-muted', text: T('Loading…') }));
            const parts = path ? path.split('/') : [];
            crumbs.replaceChildren(el('a', { href: '#', text: T('All my files'), onclick: (e) => {
                e.preventDefault();
                open('');
            } }));
            parts.forEach((p, i) => {
                const to = parts.slice(0, i + 1).join('/');
                crumbs.append(el('span', { class: 'nsa-crumbs__sep', text: '/' }), i === parts.length - 1 ? el('span', { text: p }) : el('a', { href: '#', text: p, onclick: (e) => {
                    e.preventDefault();
                    open(to);
                } }));
            });
            if (chooseBtn) {
                chooseBtn.disabled = path === '' && !allowAll;
                chooseBtn.querySelector('span:last-child').textContent = path === '' ? T('Choose all my files') : T('Choose “{name}”', { name: parts[parts.length - 1] });
            }
            try {
                const data = await ocs('folders?path=' + encodeURIComponent(path));
                if (current !== path) {
                    return;
                }
                list.replaceChildren(...(data.folders.length ? data.folders.map((f) => el('button', { type: 'button', class: 'nsa-picker__item', onclick: () => open(f.path) },
                    icon('folder', 20), el('span', { class: 'nsa-picker__name', text: f.name }), el('span', { class: 'nsa-muted', text: N('%n item', '%n items', f.count) }), icon('right', 16)))
                    : [el('p', { class: 'nsa-muted', text: T('No folders with photos in here.') })]));
            } catch (e) {
                list.replaceChildren(el('p', { class: 'nsa-muted', text: e.message }));
            }
        };
        dialog(title, [crumbs, list], (close) => {
            chooseBtn = button(T('Choose'), 'check', () => {
                close();
                onPick(current);
            }, { primary: true });
            return [button(T('Cancel'), null, close), chooseBtn];
        });
        open('');
    }

    /**
     * First visit: ask what the timeline should show. "All my files" (or closing) saves that, so
     * it isn't asked again; "Choose folders" opens the full setting.
     */
    async function askTimelineFolders() {
        let set;
        try {
            set = await ocs('settings/timeline');
        } catch (e) {
            return;
        }
        if (!set || set.chosen) {
            return;
        }
        let decided = false;
        const keepAll = async () => {
            if (decided) {
                return;
            }
            decided = true;
            try {
                await saveTimelineFolders({ show: [], hide: [] });
            } catch (e) {
                // asked again next time
            }
        };
        const body = [
            el('div', { class: 'nsa-welcome__icon' }, icon('timeline', 40)),
            el('p', { text: T('Your timeline can show every photo and video in your files, or only the folders you choose, such as Photos or Camera Roll. You can leave out folders like Screenshots too.') }),
            el('p', { class: 'nsa-muted', text: T('You can change this any time with Timeline folders at the top of the timeline.') }),
        ];
        const close = dialog(T('Welcome to NextSync'), body, (closeIt) => [
            button(T('Choose folders'), 'folder', () => {
                decided = true;
                closeIt();
                timelineFoldersDialog();
            }),
            button(T('Show all my files'), 'check', () => {
                keepAll();
                closeIt();
            }, { primary: true }),
        ], { onClose: keepAll });
        return close;
    }

    /** QR codes for the phone apps (links in js/phone-apps.js). */
    function phoneAppsDialog() {
        const apps = window.NextSyncPhoneApps;
        const card = (name, url, note) => {
            const spot = el('a', { class: 'nsa-apps__code', href: url, target: '_blank', rel: 'noopener noreferrer', 'aria-label': name });
            apps.code(url, T('QR code for the {name} app', { name })).then((svg) => spot.append(svg)).catch(() => {
                spot.append(el('span', { class: 'nsa-muted', text: T('Could not draw the code') }));
            });
            return el('div', { class: 'nsa-apps__item' }, spot, el('strong', { text: name }), note ? el('span', { class: 'nsa-muted', text: T(note) }) : null);
        };
        const body = [
            el('p', { class: 'nsa-muted', text: T('Scan with your phone’s camera.') }),
            el('div', { class: 'nsa-apps' }, apps.links.iphone ? card('iPhone', apps.links.iphone, apps.notes.iphone) : null, apps.links.android ? card('Android', apps.links.android, apps.notes.android) : null),
        ];
        dialog(T('Get the phone app'), body, (close) => [button(T('Close'), null, close, { primary: true })]);
    }

    /** Settings: which folders the timeline, Memories, places, the map and search show. */
    async function timelineFoldersDialog() {
        let set;
        try {
            set = await loadTimelineFolders();
        } catch (e) {
            fail(e);
            return;
        }
        const showList = el('ul', { class: 'nsa-tfolders' });
        const hideList = el('ul', { class: 'nsa-tfolders' });
        const row = (path, onRemove) => el('li', { class: 'nsa-tfolders__item' }, icon('folder', 18), el('span', { class: 'nsa-tfolders__path', text: '/' + path }),
            button(T('Remove'), 'close', onRemove, { iconOnly: true }));
        const draw = () => {
            showList.replaceChildren(...(set.show.length ? set.show.map((p) => row(p, () => {
                set.show = set.show.filter((x) => x !== p);
                draw();
            })) : [el('li', { class: 'nsa-tfolders__item nsa-tfolders__all' }, icon('files', 18), el('span', { text: T('All my files') }))]));
            hideList.replaceChildren(...(set.hide.length ? set.hide.map((p) => row(p, () => {
                set.hide = set.hide.filter((x) => x !== p);
                draw();
            })) : [el('li', { class: 'nsa-tfolders__none nsa-muted', text: T('Nothing left out') })]));
        };
        const add = (key) => folderPicker(key === 'show' ? T('Show this folder') : T('Leave out this folder'), key === 'show', (path) => {
            if (key === 'show') {
                // "All my files" replaces any chosen folders; a folder inside one already chosen adds nothing.
                set.show = path === '' ? [] : set.show.some((f) => inFolder(path, f)) ? set.show : set.show.filter((f) => !inFolder(f, path)).concat(path);
            } else if (!set.hide.some((f) => inFolder(path, f))) {
                set.hide = set.hide.filter((f) => !inFolder(f, path)).concat(path);
            }
            draw();
        });
        draw();
        const body = [
            el('p', { class: 'nsa-muted', text: T('The timeline, Memories, places, the map and search show photos from these folders. Favorites, albums, people and Folders still show everything. Your files aren\'t changed.') }),
            el('h4', { class: 'nsa-tfolders__title', text: T('Show photos from') }), showList,
            button(T('Add a folder'), 'plus', () => add('show')),
            el('h4', { class: 'nsa-tfolders__title', text: T('Leave out') }), hideList,
            button(T('Leave out a folder'), 'minus', () => add('hide')),
        ];
        dialog(T('Timeline folders'), body, (close) => [button(T('Cancel'), null, close), button(T('Save'), 'check', async () => {
            try {
                await saveTimelineFolders(set);
                close();
                toast(T('Timeline folders saved'));
                route();
            } catch (e) {
                toast(e.message, true);
            }
        }, { primary: true })]);
    }

    // ------------------------------------------------------------------ recently deleted

    /** Photos and videos in the user's Nextcloud trash (Files → Deleted files), newest first. */
    async function trashItems() {
        const body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns"><d:prop>'
            + '<nc:trashbin-filename/><nc:trashbin-original-location/><nc:trashbin-deletion-time/><d:getcontenttype/><oc:fileid/><d:getcontentlength/><d:resourcetype/>'
            + '</d:prop></d:propfind>';
        const r = await dav('PROPFIND', `/trashbin/${enc(cfg.user)}/trash`, { Depth: '1', 'Content-Type': 'application/xml' }, body);
        if (!r.ok) {
            throw new Error(T('Could not read the deleted files ({status})', { status: r.status }));
        }
        const doc = new DOMParser().parseFromString(await r.text(), 'application/xml');
        const D = 'DAV:';
        const NC = 'http://nextcloud.org/ns';
        const OCNS = 'http://owncloud.org/ns';
        const val = (n, ns, tag) => {
            const e = n.getElementsByTagNameNS(ns, tag)[0];
            return e ? e.textContent : '';
        };
        const media = [];
        let folders = 0;
        for (const n of doc.getElementsByTagNameNS(D, 'response')) {
            const href = val(n, D, 'href');
            if (/\/trash\/?$/.test(href)) {
                continue;
            }
            const type = val(n, D, 'getcontenttype');
            if (n.getElementsByTagNameNS(D, 'collection').length) {
                folders++;
                continue;
            }
            if (!/^(image|video)\//.test(type) || type === 'image/svg+xml') {
                continue;
            }
            media.push({
                href,
                fileId: Number(val(n, OCNS, 'fileid')),
                name: val(n, NC, 'trashbin-filename'),
                from: val(n, NC, 'trashbin-original-location'),
                deleted: Number(val(n, NC, 'trashbin-deletion-time')) || 0,
                size: Number(val(n, D, 'getcontentlength')) || 0,
                video: type.startsWith('video/'),
            });
        }
        media.sort((a, b) => b.deleted - a.deleted || b.fileId - a.fileId);
        return { media, folders };
    }

    async function deletedView() {
        const data = await trashItems();
        main.append(header(T('Recently deleted'), data.media.length ? N('%n item', '%n items', data.media.length) : null));
        const note = data.folders
            ? el('p', { class: 'nsa-note', text: N('Deleted folders aren\'t listed here (%n folder). Find them in Files → Deleted files.', 'Deleted folders aren\'t listed here (%n folders). Find them in Files → Deleted files.', data.folders) })
            : null;
        if (!data.media.length) {
            main.append(emptyState('trash', T('Nothing deleted'), T('Photos and videos you delete stay here until Nextcloud empties its trash, so you can bring them back.')), note || '');
            return;
        }
        const picked = new Map();
        const count = el('strong', { class: 'nsa-selbar__count' });
        const restoreBtn = button(T('Restore'), 'restore', () => restore(Array.from(picked.values())));
        const deleteBtn = button(T('Delete forever'), 'trash', () => forever(Array.from(picked.values())), { danger: true });
        const allBtn = button(T('Select all'), 'check', () => {
            const on = picked.size < data.media.length;
            list.querySelectorAll('.nsa-dup__item').forEach((n) => setPick(n, on));
        });
        const bar = el('div', { class: 'nsa-dupbar' },
            el('p', { class: 'nsa-dupbar__hint', text: T('Restore puts photos back in their folder and on the timeline. Nextcloud empties the trash on its own after a while.') }),
            el('div', { class: 'nsa-dupbar__actions' }, count, allBtn, restoreBtn, deleteBtn));
        const list = el('div', { class: 'nsa-dup__items nsa-trash' });
        main.append(bar, note || '', list);
        const byHref = new Map(data.media.map((m) => [m.href, m]));
        function draw() {
            count.textContent = picked.size ? N('%n selected', '%n selected', picked.size) : '';
            restoreBtn.disabled = deleteBtn.disabled = picked.size === 0;
            allBtn.querySelector('span:last-child').textContent = picked.size === data.media.length ? T('Clear') : T('Select all');
        }
        function setPick(node, on) {
            const m = byHref.get(node.dataset.href);
            node.classList.toggle('is-picked', on);
            node.querySelector('input').checked = on;
            if (on) {
                picked.set(m.href, m);
            } else {
                picked.delete(m.href);
            }
            draw();
        }
        const folderOf = (p) => {
            const i = p.lastIndexOf('/');
            return i > 0 ? p.slice(0, i) : T('Home');
        };
        for (const m of data.media) {
            const box = el('input', { type: 'checkbox', 'aria-label': T('Select {name}', { name: m.name }) });
            const thumb = el('img', { src: url('/apps/files_trashbin/preview') + '?fileId=' + m.fileId + '&x=256&y=256&a=1', alt: '', loading: 'lazy' });
            const node = el('label', { class: 'nsa-dup__item', 'data-href': m.href, title: m.from },
                el('div', { class: 'nsa-dup__thumb' }, thumb, box, m.video ? el('span', { class: 'nsa-trash__video' }, icon('play', 14)) : null),
                el('span', { class: 'nsa-dup__folder', text: m.name }),
                el('small', { text: T('From {folder}', { folder: folderOf(m.from) }) + ' · ' + T('Deleted {when}', { when: rangeText(m.deleted, m.deleted) }) }));
            box.addEventListener('change', () => setPick(node, box.checked));
            list.append(node);
        }
        draw();

        /**
         * Runs one request per item, 4 at a time, showing progress in the bar. Then reads the trash
         * again: an item counts as done when it's no longer there. (Nextcloud handles a Live
         * Photo's two files together, so the second one's request answers 404 although it went.)
         * @return {Promise<{done: number, failed: number}>}
         */
        async function runAll(items, label, send) {
            restoreBtn.disabled = deleteBtn.disabled = allBtn.disabled = true;
            let n = 0;
            const queue = items.slice();
            const worker = async () => {
                while (queue.length) {
                    const m = queue.shift();
                    await send(m).catch(() => null);
                    n++;
                    count.textContent = label(n, items.length);
                }
            };
            await Promise.all([worker(), worker(), worker(), worker()]);
            let left = 0;
            try {
                const still = new Set((await trashItems()).media.map((x) => x.href));
                left = items.filter((m) => still.has(m.href)).length;
            } catch (e) {
                left = 0;
            }
            return { done: items.length - left, failed: left };
        }

        async function restore(items) {
            const r = await runAll(items, (n, total) => T('Restoring {n} of {total}…', { n, total }), (m) => {
                const name = m.href.replace(/\/$/, '').split('/').pop();
                return fetch(m.href, {
                    method: 'MOVE',
                    headers: { requesttoken: token(), Destination: absDav(`/trashbin/${enc(cfg.user)}/restore/${name}`) },
                    credentials: 'same-origin',
                });
            });
            toast(N('%n item restored', '%n items restored', r.done) + (r.failed ? ' · ' + N('%n couldn\'t be restored', '%n couldn\'t be restored', r.failed) : ''), r.failed > 0);
            route();
        }
        function forever(items) {
            dialog(N('Delete %n item forever?', 'Delete %n items forever?', items.length),
                el('p', { text: T('They are removed from Nextcloud for good. This can\'t be undone.') }),
                (close) => [button(T('Cancel'), null, close),
                    button(T('Delete forever'), 'trash', async () => {
                        close();
                        const r = await runAll(items, (n, total) => T('Deleting {n} of {total}…', { n, total }),
                            (m) => fetch(m.href, { method: 'DELETE', headers: { requesttoken: token() }, credentials: 'same-origin' }));
                        toast(N('%n item deleted forever', '%n items deleted forever', r.done) + (r.failed ? ' · ' + N('%n couldn\'t be deleted', '%n couldn\'t be deleted', r.failed) : ''), r.failed > 0);
                        route();
                    }, { danger: true })]);
        }
    }

    // ------------------------------------------------------------------ duplicates

    async function duplicatesView() {
        const data = await ocs('duplicates');
        main.append(header(T('Duplicates'), data.extra
            ? N('%n extra copy', '%n extra copies', data.extra) + ' · ' + T('{size} you could free', { size: bytes(data.bytes) })
            : null));
        if (!data.groups.length) {
            main.append(emptyState('copy', T('No duplicates'), T('Photos and videos that are exact copies of each other show up here, so you can keep one. Files are compared once the server has fingerprinted them.')));
            return;
        }
        const picked = new Map();
        const count = el('strong', { class: 'nsa-selbar__count' });
        const headSub = () => main.querySelector('.nsa-head__sub');
        let busy = false;
        const delBtn = button(T('Delete selected'), 'trash', () => deleteDialog(Array.from(picked.values()), (ok) => {
            busy = false;
            delBtn.querySelector('span:last-child').textContent = T('Delete selected');
            // Update the totals at the top without reloading the page.
            data.extra = Math.max(0, data.extra - ok);
            const sub = headSub();
            if (sub) {
                sub.textContent = data.extra ? N('%n extra copy', '%n extra copies', data.extra) : T('No duplicates left');
            }
            draw();
        }, {
            onStart: () => {
                busy = true;
                delBtn.querySelector('span:last-child').textContent = T('Deleting…');
                list.querySelectorAll('.nsa-dup__item.is-picked').forEach((n) => n.classList.add('is-busy'));
                draw();
            },
            onItem: (it, good) => {
                const node = list.querySelector(`.nsa-dup__item[data-id="${it.fileId}"]`);
                if (!node) {
                    return;
                }
                node.classList.remove('is-busy');
                if (!good) {
                    return;
                }
                picked.delete(it.fileId);
                const group = node.closest('.nsa-dup');
                node.classList.add('is-gone');
                setTimeout(() => {
                    node.remove();
                    // One copy left: nothing to choose any more.
                    if (group && group.querySelectorAll('.nsa-dup__item').length < 2) {
                        group.classList.add('is-gone');
                        setTimeout(() => group.remove(), 250);
                    }
                }, 250);
                draw();
            },
        }), { danger: true });
        const bar = el('div', { class: 'nsa-dupbar' },
            el('p', { class: 'nsa-dupbar__hint', text: T('Each group is the same photo or video. The oldest copy is listed first.') }),
            el('div', { class: 'nsa-dupbar__actions' }, count,
                button(T('Select extra copies'), 'check', () => {
                    list.querySelectorAll('.nsa-dup').forEach((g) => {
                        g.querySelectorAll('.nsa-dup__item').forEach((n, i) => setPick(n, i > 0));
                    });
                }),
                button(T('Clear'), 'close', () => list.querySelectorAll('.nsa-dup__item').forEach((n) => setPick(n, false))),
                delBtn));
        const list = el('div', { class: 'nsa-dups' });
        const more = button(T('Show more'), 'plus', () => loadMore());
        main.append(bar, list, more);
        const byId = new Map();
        function draw() {
            count.textContent = picked.size ? N('%n selected', '%n selected', picked.size) : '';
            delBtn.disabled = busy || picked.size === 0;
        }
        function setPick(node, on) {
            const it = byId.get(Number(node.dataset.id));
            if (!it) {
                return;
            }
            node.classList.toggle('is-picked', on);
            node.querySelector('input').checked = on;
            if (on) {
                picked.set(it.fileId, it);
            } else {
                picked.delete(it.fileId);
            }
            draw();
        }
        const folder = (p) => {
            const i = p.lastIndexOf('/');
            return i > 0 ? p.slice(0, i) : T('Home');
        };
        let next = 0;
        const PAGE = 40;
        async function loadMore() {
            const groups = data.groups.slice(next, next + PAGE);
            next += groups.length;
            more.hidden = next >= data.groups.length;
            const r = await ocs('photos/items?ids=' + groups.flatMap((g) => g.ids).join(','));
            r.items.forEach((it) => byId.set(it.fileId, it));
            for (const g of groups) {
                const items = g.ids.map((id) => byId.get(id)).filter(Boolean);
                if (items.length < 2) {
                    continue;
                }
                list.append(el('section', { class: 'nsa-dup', 'aria-label': items[0].name },
                    el('header', { class: 'nsa-dup__head' }, el('strong', { text: items[0].name }),
                        el('span', { text: N('%n copy', '%n copies', items.length) + ' · ' + bytes(g.size) })),
                    el('div', { class: 'nsa-dup__items' }, items.map((it, i) => {
                        const box = el('input', { type: 'checkbox', 'aria-label': T('Select {name} in {folder}', { name: it.name, folder: folder(it.path || '') }) });
                        const node = el('label', { class: 'nsa-dup__item', 'data-id': it.fileId },
                            el('div', { class: 'nsa-dup__thumb' }, el('img', { src: previewUrl(it, 256, true), alt: '', loading: 'lazy' }), box),
                            el('span', { class: 'nsa-dup__folder', title: it.path || '', text: folder(it.path || '') }),
                            el('small', { text: (i === 0 ? T('Oldest copy') + ' · ' : '') + (it.taken ? rangeText(it.taken, it.taken) : '') }));
                        box.addEventListener('change', () => setPick(node, box.checked));
                        return node;
                    }))));
            }
        }
        draw();
        await loadMore();
    }

    // ------------------------------------------------------------------ memories

    const pad2 = (n) => String(n).padStart(2, '0');
    const daysIn = (y, m) => new Date(Date.UTC(y, m, 0)).getUTCDate();

    /** One memory from its key: "day-2025-12-12" (one day) or "month-2024-12" (a whole month). */
    function memoryOf(key) {
        const thisYear = Number(dayKey(Date.now() / 1000).slice(0, 4));
        let m = /^day-(\d{4})-(\d{2})-(\d{2})$/.exec(key);
        if (m) {
            const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
            const ago = thisYear - y;
            return {
                key,
                title: T('On this day'),
                sub: N('%n year ago', '%n years ago', ago),
                date: rangeText(wallToEpoch(y, mo, d, 12, 0), wallToEpoch(y, mo, d, 12, 0)),
                from: wallToEpoch(y, mo, d, 0, 0),
                to: wallToEpoch(y, mo, d, 23, 59) + 59,
            };
        }
        m = /^month-(\d{4})-(\d{2})$/.exec(key);
        if (m) {
            const [y, mo] = [Number(m[1]), Number(m[2])];
            const ago = thisYear - y;
            return {
                key,
                title: monthTitle(y + '-' + pad2(mo) + '-15'),
                sub: N('%n year ago', '%n years ago', ago),
                date: null,
                from: wallToEpoch(y, mo, 1, 0, 0),
                to: wallToEpoch(y, mo, daysIn(y, mo), 23, 59) + 59,
            };
        }
        return null;
    }

    /**
     * Memories from the server, kept for 10 minutes in this tab so going back to the timeline or
     * Places shows them at once instead of loading them again.
     */
    const memoriesCache = new Map();
    function memoriesGet(path) {
        const hit = memoriesCache.get(path);
        if (hit && Date.now() - hit.at < 10 * 60 * 1000) {
            return hit.p;
        }
        const p = ocs(path + (path.includes('?') ? '&' : '?') + 'tz=' + encodeURIComponent(TZ));
        memoriesCache.set(path, { at: Date.now(), p });
        p.catch(() => memoriesCache.delete(path));
        return p;
    }

    /** The words on a memory card or page header, from the server's memory (same rules as the phone apps). */
    function memoryText(m, ctx) {
        const ago = (n) => N('%n year ago', '%n years ago', n);
        if (ctx === 'shelf') {
            // On the Memories page each shelf names what it is, so cards only say which one
            switch (m.kind) {
                case 'day':
                    return { title: String(m.year), sub: ago(m.yearsAgo) };
                case 'month':
                    return { title: String(m.year), sub: N('%n photo', '%n photos', m.count) };
                case 'trip':
                    return { title: m.place, sub: monthTitle(m.start.slice(0, 7) + '-15') };
                case 'year':
                    return { title: String(m.year), sub: N('%n town', '%n towns', m.towns) };
            }
        }
        if (ctx === 'row') {
            // The small cards above the timeline: the title says it all (as in the phone apps)
            switch (m.kind) {
                case 'day':
                    return { title: T('On this day'), sub: ago(m.yearsAgo) + ' · ' + m.year };
                case 'months':
                    return { title: T('{month} through the years', { month: monthName(m.month) }), sub: '' };
                case 'trip':
                    return { title: m.place, sub: '' };
                case 'year':
                    return { title: T('{year} in places', { year: m.year }), sub: '' };
                case 'month':
                    return { title: monthTitle(m.year + '-' + pad2(m.month) + '-15'), sub: '' };
            }
        }
        switch (m.kind) {
            case 'day':
                return { title: T('On this day'), sub: ago(m.yearsAgo) };
            case 'month':
                return { title: monthTitle(m.year + '-' + pad2(m.month) + '-15'), sub: ago(m.yearsAgo) };
            case 'trip':
                return { title: m.place, sub: m.yearsAgo ? T('Trip') + ' · ' + ago(m.yearsAgo) : T('Trip') + ' · ' + rangeText(m.from, m.to) };
            case 'year':
                return { title: T('{year} in places', { year: m.year }), sub: N('%n town', '%n towns', m.towns) + ' · ' + N('%n country', '%n countries', m.countries), kicker: T('Your year') };
            case 'months':
                return { title: monthName(m.month), sub: (m.years || []).map((y) => y.year).join(' · ') };
        }
        return { title: '', sub: '' };
    }

    /** "December" (the month alone, in the user's language). */
    function monthName(month) {
        return new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', month: 'long' }).format(new Date(Date.UTC(2000, month - 1, 15)));
    }

    /** A memory card, every card the same size (as in the phone apps). */
    function memoryCard(m, ctx) {
        const txt = memoryText(m, ctx);
        const cover = memoryCover(m);
        // "December through the years": a slice of each year, top to bottom (as in the phone apps)
        const slices = m.kind === 'months' ? (m.years || []).filter((y) => y.cover).slice(0, 3) : [];
        const pics = slices.length > 1
            ? el('span', { class: 'nsa-memory__slices' }, ...slices.map((y) => el('img', { src: previewUrl(y.cover, 512, true), alt: '', loading: 'lazy' })))
            : (cover ? el('img', { src: previewUrl(cover, 512, true), alt: '', loading: 'lazy' }) : null);
        return el('a', { class: 'nsa-memory', href: '#/memories/' + m.key, title: txt.sub ? txt.title + ' · ' + txt.sub : txt.title },
            pics,
            el('span', { class: 'nsa-memory__text' }, el('strong', { text: txt.title }), txt.sub ? el('span', { text: txt.sub }) : null));
    }

    /** A card's cover; a months card without one uses its newest year's. */
    function memoryCover(m) {
        return m.cover || ((m.years || []).find((y) => y.cover) || {}).cover || null;
    }

    /** The row of memory cards above the timeline, from the server. Stays hidden when there are none. */
    function memoriesRow() {
        const row = el('div', { class: 'nsa-memories__row' });
        const box = el('section', { class: 'nsa-memories', hidden: true, 'aria-label': T('Memories') },
            el('div', { class: 'nsa-memories__head' }, el('h3', { class: 'nsa-memories__title', text: T('Memories') }),
                el('a', { class: 'nsa-memories__more', href: '#/memories' }, T('See all'), icon('right', 16))), row);
        (async () => {
            try {
                // On this day first, then the server's picks (as in the phone apps)
                const [r, page] = await Promise.all([memoriesGet('memories'), memoriesGet('memories/page').catch(() => ({}))]);
                const today = ((page.shelves || []).find((s) => s.id === 'onthisday') || {}).cards || [];
                const seen = new Set();
                const cards = today.concat(r.memories || [])
                    .filter((m) => memoryCover(m) && !seen.has(m.key) && seen.add(m.key))
                    .map((m) => memoryCard(m, 'row'));
                if (cards.length) {
                    row.append(...cards);
                    box.hidden = false;
                }
            } catch (e) {
                // no memories row
            }
        })();
        return box;
    }

    async function memoryView(key) {
        if (key.startsWith('trip-')) {
            return tripView(key.slice(5));
        }
        if (key.startsWith('year-')) {
            return yearView(Number(key.slice(5)));
        }
        if (key.startsWith('months-')) {
            return monthsView(key);
        }
        if (key === 'trips') {
            location.hash = '#/memories';
            return;
        }
        const mem = memoryOf(key);
        if (!mem) {
            location.hash = '#/photos';
            return;
        }
        await gridView('timeline', mem.title, mem.date ? mem.date + ' · ' + mem.sub : mem.sub, {
            before: el('a', { class: 'nsa-back', href: '#/photos' }, icon('left', 16), T('Timeline')),
            params: { from: mem.from, to: mem.to },
            noTools: true,
            emptyIcon: 'photos',
            emptyTitle: T('No photos from then'),
        });
    }

    /** The Memories page: the server's shelves, drawn in the order sent (same as the phone apps). */
    async function memoriesPage() {
        let shelves = [];
        try {
            shelves = (await memoriesGet('memories/page')).shelves || [];
        } catch (e) {
            // shown as empty
        }
        main.append(el('a', { class: 'nsa-back', href: '#/photos' }, icon('left', 16), T('Timeline')), header(T('Memories'), null, null));
        if (!shelves.length) {
            main.append(emptyState('photos', T('No memories yet'), T('Trips, years and photos from this time in past years show up here.')));
            return;
        }
        const dayName = (month, day) => new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', month: 'long', day: 'numeric' }).format(new Date(Date.UTC(2000, month - 1, day)));
        const titles = {
            highlights: () => [T('For you'), ''],
            trips: (s) => [T('Trips'), N('%n trip', '%n trips', s.count)],
            years: () => [T('Year in places'), ''],
            onthisday: (s) => [T('On this day'), dayName(s.month, s.day)],
            months: (s) => [T('{month} through the years', { month: monthName(s.month) }), ''],
        };
        for (const s of shelves) {
            const [title, note] = (titles[s.id] || (() => [s.id, '']))(s);
            main.append(el('section', { class: 'nsa-memories nsa-shelf' },
                el('div', { class: 'nsa-memories__head' }, el('h3', { class: 'nsa-memories__title', text: title }), note ? el('span', { class: 'nsa-muted', text: note }) : null),
                el('div', { class: 'nsa-memories__row' }, ...s.cards.map((m) => memoryCard(m, s.id === 'highlights' ? null : 'shelf')))));
        }
    }

    /** This month in past years: a card for each year, each opening that month. */
    async function monthsView(key) {
        let card = null;
        try {
            const r = await memoriesGet('memories');
            card = (r.memories || []).find((m) => m.key === key) || null;
        } catch (e) {
            // shown as empty below
        }
        const back = el('a', { class: 'nsa-back', href: '#/photos' }, icon('left', 16), T('Timeline'));
        if (!card) {
            main.append(back, emptyState('photos', T('No photos from then'), null));
            return;
        }
        const ago = (n) => N('%n year ago', '%n years ago', n);
        main.append(back, header(T('{month} through the years', { month: monthName(card.month) }), N('%n photo', '%n photos', card.count), null),
            el('div', { class: 'nsa-memories__row nsa-memories__row--wrap' }, ...card.years.map((y) => memoryCard({
                key: 'month-' + y.year + '-' + pad2(card.month), kind: 'month', year: y.year, month: card.month, yearsAgo: y.yearsAgo, cover: y.cover,
            }))));
    }

    /** A trip: its photos day by day, with the place of each day. */
    async function tripView(start) {
        let t;
        try {
            t = await memoriesGet('memories/trip/' + encodeURIComponent(start));
        } catch (e) {
            main.append(emptyState('photos', T('This trip isn\'t there any more'), null));
            return;
        }
        const notes = {};
        for (const d of t.days || []) {
            if (d.place) {
                notes[d.day] = d.place;
            }
        }
        const slides = (t.days || []).filter((d) => d.count).map((d) => ({ day: d }));
        const play = button(T('Play as a story'), 'play', async () => {
            const items = [];
            for (const s of slides) {
                try {
                    const r = await ocs('photos?view=' + encodeURIComponent('trip:' + t.start) + '&offset=0&limit=1&from=' + s.day.from + '&to=' + s.day.to);
                    if (r.items && r.items[0]) {
                        items.push({ item: r.items[0], kicker: t.place + ' · ' + T('Trip'), title: dayTitle(s.day.day), sub: s.day.place || '' });
                    }
                } catch (e) {
                    // skip that day
                }
            }
            storyPlayer(items);
        });
        await gridView('trip:' + t.start, t.place, T('Trip') + ' · ' + rangeText(t.from, t.to) + ' · ' + N('%n photo', '%n photos', t.count), {
            before: el('a', { class: 'nsa-back', href: '#/memories' }, icon('left', 16), T('Memories')),
            noTools: true,
            actions: [play],
            dayNote: (day) => notes[day] || '',
            emptyIcon: 'photos',
            emptyTitle: T('No photos from then'),
        });
    }

    /** Year in places: the year's numbers, then a card for each place in the order it was first visited. */
    async function yearView(year) {
        let y;
        try {
            y = await memoriesGet('memories/year/' + year);
        } catch (e) {
            main.append(emptyState('places', T('No places that year'), null));
            return;
        }
        const placeSub = (p) => {
            const when = p.allYear ? T('All year') : new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', month: 'long' }).format(new Date(Date.UTC(2000, p.month - 1, 15)));
            return when + ' · ' + (p.first ? T('first visit') : N('%n photo', '%n photos', p.count));
        };
        const slides = (y.places || []).filter((p) => p.cover).map((p, i, all) => ({
            item: p.cover, kicker: T('{year} in places', { year: y.year }) + ' · ' + T('{n} of {total}', { n: i + 1, total: all.length }),
            title: p.name, sub: placeSub(p),
        }));
        const stat = (n, label) => el('div', { class: 'nsa-ystat' }, el('strong', { text: n.toLocaleString() }), el('span', { text: label }));
        main.append(
            el('a', { class: 'nsa-back', href: '#/photos' }, icon('left', 16), T('Timeline')),
            header(T('{year} in places', { year: y.year }), T('Where your photos were taken this year'), slides.length ? [button(T('Play as a story'), 'play', () => storyPlayer(slides))] : null),
            el('div', { class: 'nsa-ystats' },
                stat(y.towns, N('town or city', 'towns and cities', y.towns)),
                stat(y.countries, N('country', 'countries', y.countries)),
                stat(y.trips, N('trip', 'trips', y.trips)),
                stat(y.photos, N('photo', 'photos', y.photos))),
            el('div', { class: 'nsa-cards nsa-cards--places' }, ...(y.places || []).map((p) => el('a', { class: 'nsa-card nsa-card--place', href: placeHref(p) },
                el('div', { class: 'nsa-card__cover' }, p.cover ? el('img', { src: previewUrl(p.cover, 512, true), alt: '', loading: 'lazy' }) : icon('pin', 40),
                    el('div', { class: 'nsa-card__overlay' }, el('strong', { text: p.name }), el('span', { text: placeSub(p) })))))),
            (y.tripList || []).length ? el('section', { class: 'nsa-memories' }, el('h3', { class: 'nsa-memories__title', text: T('Trips') }),
                el('div', { class: 'nsa-memories__row' }, ...y.tripList.filter((t) => t.cover).map(memoryCard))) : '');
    }

    /** Full-screen story: one photo at a time with a caption; tap or arrow keys to go on, Esc to close. */
    function storyPlayer(slides) {
        if (!slides.length) {
            toast(T('Nothing to play'));
            return;
        }
        let i = 0;
        let timer = null;
        const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
        const bars = slides.map(() => el('span', { class: 'nsa-story__bar' }, el('span')));
        const img = el('img', { class: 'nsa-story__img', alt: '' });
        const kicker = el('p', { class: 'nsa-story__kicker' });
        const title = el('h2', { class: 'nsa-story__title' });
        const sub = el('p', { class: 'nsa-story__sub' });
        const close = () => {
            clearTimeout(timer);
            document.removeEventListener('keydown', onKey, true);
            box.remove();
        };
        const show = (n) => {
            if (n < 0) {
                n = 0;
            }
            if (n >= slides.length) {
                close();
                return;
            }
            i = n;
            const s = slides[i];
            img.src = previewUrl(s.item, 1600, false);
            kicker.textContent = s.kicker || '';
            title.textContent = s.title || '';
            sub.textContent = s.sub || '';
            bars.forEach((b, k) => b.classList.toggle('is-done', k < i));
            bars.forEach((b, k) => b.classList.toggle('is-now', k === i && !still));
            clearTimeout(timer);
            if (!still) {
                timer = setTimeout(() => show(i + 1), 5000);
            }
        };
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                close();
            } else if (e.key === 'ArrowRight' || e.key === ' ') {
                e.preventDefault();
                show(i + 1);
            } else if (e.key === 'ArrowLeft') {
                e.preventDefault();
                show(i - 1);
            }
        };
        const box = el('div', { class: 'nsa-story', role: 'dialog', 'aria-modal': 'true', 'aria-label': T('Story') },
            el('div', { class: 'nsa-story__bars' }, ...bars),
            img,
            el('div', { class: 'nsa-story__text' }, kicker, title, sub),
            el('button', { type: 'button', class: 'nsa-story__prev', 'aria-label': T('Previous'), onclick: () => show(i - 1) }),
            el('button', { type: 'button', class: 'nsa-story__next', 'aria-label': T('Next'), onclick: () => show(i + 1) }),
            el('button', { type: 'button', class: 'nsa-story__close', 'aria-label': T('Close'), onclick: close }, icon('close', 22)));
        document.body.append(box);
        document.addEventListener('keydown', onKey, true);
        box.querySelector('.nsa-story__next').focus();
        show(0);
    }

    // Country names in the user's language, from the two-letter code ("US" -> "United States").
    const regionNames = (() => {
        try {
            return new Intl.DisplayNames([document.documentElement.lang || navigator.language || 'en', 'en'], { type: 'region' });
        } catch (e) {
            return null;
        }
    })();
    function countryName(cc) {
        if (!cc) {
            return '';
        }
        try {
            return (regionNames && regionNames.of(cc)) || cc;
        } catch (e) {
            return cc;
        }
    }
    const placeHref = (p) => '#/places/@' + (p.country || '--') + '/' + encodeURIComponent(p.name);
    const countryHref = (cc) => '#/countries/' + encodeURIComponent(cc);
    const coverImg = (id, ic) => id ? el('img', { src: previewUrl({ fileId: id, etag: '', owner: cfg.user }, 512, true), alt: '', loading: 'lazy' }) : icon(ic, 40);

    function placeCard(p, withCountry) {
        const where = withCountry && p.country ? countryName(p.country) + ' · ' : '';
        return el('a', { class: 'nsa-card nsa-card--place', href: placeHref(p), 'data-name': (p.name + ' ' + countryName(p.country)).toLocaleLowerCase() },
            el('div', { class: 'nsa-card__cover' }, coverImg(p.cover, 'pin'),
                el('div', { class: 'nsa-card__overlay' }, el('strong', { text: p.name }), el('span', { text: where + N('%n item', '%n items', p.count) }))));
    }
    function countryCard(c) {
        return el('a', { class: 'nsa-card nsa-card--place nsa-card--country', href: countryHref(c.code), 'data-name': (countryName(c.code) + ' ' + c.code).toLocaleLowerCase() },
            el('div', { class: 'nsa-card__cover' }, coverImg(c.cover, 'map'),
                el('div', { class: 'nsa-card__overlay' }, el('strong', { text: countryName(c.code) }),
                    el('span', { text: N('%n place', '%n places', c.places) + ' · ' + N('%n item', '%n items', c.count) }))));
    }

    async function placesView() {
        const data = await ocs('places');
        const countries = data.countries || [];
        const filter = el('input', { type: 'search', class: 'nsa-input nsa-input--search', placeholder: T('Find a place'), 'aria-label': T('Find a place') });
        const sub = data.places.length
            ? (countries.length ? N('%n country', '%n countries', countries.length) + ' · ' : '') + N('%n place', '%n places', data.places.length)
            : null;
        main.append(header(T('Places'), sub, [
            data.places.length > 8 ? filter : null,
            el('a', { class: 'nsa-btn', href: '#/map' }, icon('map', 18), el('span', { text: T('Map') })),
        ].filter(Boolean)));
        if (data.places.length === 0) {
            main.append(emptyState('pin', T('No places yet'), T('Photos with a location show up here by country and by town or city. You can add a place to photos with "Change place".')));
            return;
        }
        const groups = [];
        if (countries.length) {
            groups.push(el('h3', { class: 'nsa-section-title', text: T('Countries') }), el('div', { class: 'nsa-cards nsa-cards--places' }, countries.map(countryCard)));
            groups.push(el('h3', { class: 'nsa-section-title', text: T('Towns and cities') }));
        }
        groups.push(el('div', { class: 'nsa-cards nsa-cards--places' }, data.places.map((p) => placeCard(p, true))));
        // Town and city names come from GeoNames (CC BY 4.0), which asks to be credited where they're shown.
        groups.push(el('p', { class: 'nsa-credit nsa-muted' }, T('Place names:') + ' ',
            el('a', { href: 'https://www.geonames.org', target: '_blank', rel: 'noopener', text: 'GeoNames' }), ', ',
            el('a', { href: 'https://creativecommons.org/licenses/by/4.0/', target: '_blank', rel: 'noopener', text: 'CC BY 4.0' })));
        main.append(...groups);
        filter.addEventListener('input', () => {
            const q = filter.value.trim().toLocaleLowerCase();
            main.querySelectorAll('.nsa-card').forEach((c) => {
                c.hidden = q !== '' && !c.dataset.name.includes(q);
            });
        });
    }

    /** One town: name, and its country (two-letter code, "--" or null when unknown). */
    async function placeView(name, cc) {
        const data = await ocs('places');
        const p = data.places.find((x) => x.name === name && (cc === null || (x.country || '--') === cc));
        const view = cc === null ? 'place:' + name : 'town:' + cc + ':' + name;
        const where = p && p.country ? countryName(p.country) + ' · ' : '';
        await gridView(view, name, p ? where + N('%n item', '%n items', p.count) : null, {
            before: el('div', { class: 'nsa-crumbs' },
                el('a', { class: 'nsa-back', href: '#/places' }, icon('left', 16), T('Places')),
                p && p.country ? el('a', { class: 'nsa-back', href: countryHref(p.country), text: countryName(p.country) }) : null),
            actions: p ? [el('a', { class: 'nsa-btn', href: '#/map/@' + p.lat + ',' + p.lon }, icon('map', 18), el('span', { text: T('On the map') }))] : null,
            emptyIcon: 'pin',
        });
    }

    /** A country: its towns, then all its photos. */
    async function countryView(cc) {
        cc = String(cc).toUpperCase();
        const data = await ocs('places');
        const c = (data.countries || []).find((x) => x.code === cc);
        const towns = data.places.filter((p) => p.country === cc);
        await gridView('country:' + cc, countryName(cc), c ? N('%n place', '%n places', c.places) + ' · ' + N('%n item', '%n items', c.count) : null, {
            before: el('a', { class: 'nsa-back', href: '#/places' }, icon('left', 16), T('Places')),
            actions: c ? [el('a', { class: 'nsa-btn', href: '#/map/@' + c.lat + ',' + c.lon + ',6' }, icon('map', 18), el('span', { text: T('On the map') }))] : null,
            top: towns.length > 1 ? el('div', { class: 'nsa-memories' }, el('h3', { class: 'nsa-memories__title', text: T('Towns and cities') }),
                el('div', { class: 'nsa-cards nsa-cards--places nsa-cards--row' }, towns.map((p) => placeCard(p, false)))) : null,
            emptyIcon: 'pin',
        });
    }

    async function searchView(q) {
        const r = await ocs('search?q=' + encodeURIComponent(q));
        const links = [];
        const chip = (href, ic, label, sub) => el('a', { class: 'nsa-hit', href }, icon(ic, 16), el('span', { text: label }), sub ? el('small', { text: sub }) : null);
        (r.countries || []).forEach((c) => links.push(chip(countryHref(c.code), 'map', countryName(c.code), String(c.count))));
        r.places.forEach((p) => links.push(chip(placeHref(p), 'pin', p.country ? p.name + ', ' + countryName(p.country) : p.name, String(p.count))));
        r.people.forEach((p) => links.push(chip('#/people/' + p.id, 'people', p.name, String(p.count))));
        r.tags.forEach((t) => links.push(chip('#/tags/' + t.id, 'tag', t.name, String(t.count))));
        r.albums.forEach((a) => links.push(chip('#/albums/' + a.id, 'album', a.name, String(a.count))));
        await gridView('search:' + q, T('"{q}"', { q }), N('%n item', '%n items', r.count), {
            before: links.length ? el('div', { class: 'nsa-hits' }, links) : '',
            emptyIcon: 'photos',
            emptyTitle: T('Nothing found'),
            emptyText: T('Search looks at file and folder names, places and countries, people, things and album names.'),
        });
    }

    /** Search box at the top of the side bar, with suggestions as you type. */
    function searchBox() {
        const input = el('input', { type: 'search', class: 'nsa-search__input', placeholder: T('Search photos'), 'aria-label': T('Search photos'), autocomplete: 'off', enterkeyhint: 'search' });
        const pop = el('div', { class: 'nsa-search__pop', hidden: true, role: 'listbox' });
        const box = el('form', { class: 'nsa-search', role: 'search', onsubmit: (e) => {
            e.preventDefault();
            const q = input.value.trim();
            if (q.length >= 2) {
                pop.hidden = true;
                location.hash = '#/search/' + encodeURIComponent(q);
            }
        } }, icon('search', 18), input, pop);
        let timer = 0;
        let seq = 0;
        input.addEventListener('input', () => {
            clearTimeout(timer);
            const q = input.value.trim();
            if (q.length < 2) {
                pop.hidden = true;
                return;
            }
            timer = setTimeout(async () => {
                const mine = ++seq;
                try {
                    const r = await ocs('search?q=' + encodeURIComponent(q));
                    if (mine !== seq) {
                        return;
                    }
                    const row = (href, ic, label, sub) => el('a', { class: 'nsa-search__row', href, role: 'option', onclick: () => {
                        pop.hidden = true;
                    } }, icon(ic, 16), el('span', { text: label }), sub ? el('small', { text: sub }) : null);
                    const rows = [];
                    (r.countries || []).slice(0, 3).forEach((c) => rows.push(row(countryHref(c.code), 'map', countryName(c.code), N('%n item', '%n items', c.count))));
                    r.places.slice(0, 4).forEach((p) => rows.push(row(placeHref(p), 'pin', p.country ? p.name + ', ' + countryName(p.country) : p.name, N('%n item', '%n items', p.count))));
                    r.people.slice(0, 4).forEach((p) => rows.push(row('#/people/' + p.id, 'people', p.name, N('%n photo', '%n photos', p.count))));
                    r.tags.slice(0, 4).forEach((t) => rows.push(row('#/tags/' + t.id, 'tag', t.name, N('%n photo', '%n photos', t.count))));
                    r.albums.slice(0, 4).forEach((a) => rows.push(row('#/albums/' + a.id, 'album', a.name, N('%n item', '%n items', a.count))));
                    rows.push(row('#/search/' + encodeURIComponent(q), 'search', T('All results for "{q}"', { q }), N('%n item', '%n items', r.count)));
                    pop.replaceChildren(...rows);
                    pop.hidden = false;
                } catch (e) {
                    // typing on; the next keystroke tries again
                }
            }, 220);
        });
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                pop.hidden = true;
            }
        });
        document.addEventListener('click', (e) => {
            if (!box.contains(e.target)) {
                pop.hidden = true;
            }
        });
        return box;
    }

    async function albumsView() {
        const plainAlbum = () => promptDialog(T('New album'), T('Name'), '', T('Create'), async (name, close) => {
            try {
                const a = await Albums.create(name);
                close();
                location.hash = '#/albums/' + (a ? a.id : '');
            } catch (e) {
                fail(e);
            }
        });
        // New: a normal album, or a smart album (fills itself from the places you pick).
        const newAlbum = () => {
            let close = null;
            const choice = (iconName, title, text, action) => el('button', { type: 'button', class: 'nsa-choice', onclick: () => {
                close();
                action();
            } }, icon(iconName, 24), el('span', { class: 'nsa-choice__text' }, el('strong', { text: title }), el('span', { text })));
            close = dialog(T('New album'), el('div', { class: 'nsa-choices' },
                choice('album', T('Album'), T('Add photos to it yourself.'), plainAlbum),
                choice('sparkle', T('Smart album'), T('Fills itself with every photo taken in the countries or towns you pick, new ones included.'), smartAlbumDialog),
            ));
        };
        const data = await Albums.list(true);
        let smartIds = new Set();
        try {
            smartIds = new Set(((await ocs('smart-albums')).smartAlbums || []).map((s) => String(s.album)));
        } catch (e) {
            // older server app or no smart albums: nothing to mark
        }
        const filter = el('input', { type: 'search', class: 'nsa-input nsa-input--search', placeholder: T('Find an album'), 'aria-label': T('Find an album') });
        // Sort and group (remembered in this browser).
        const SORTS = [['newest', T('Newest photos')], ['oldest', T('Oldest photos')], ['title', T('Title')], ['count', T('Number of items')]];
        const GROUPS = [['none', T('No grouping')], ['year', T('Group by year')]];
        const stored = (k, list) => {
            try {
                const v = window.localStorage.getItem('nextsync.albums.' + k);
                return list.some(([key]) => key === v) ? v : list[0][0];
            } catch (e) {
                return list[0][0];
            }
        };
        const select = (k, list, label) => {
            const sel = el('select', { class: 'nsa-select', 'aria-label': label }, list.map(([v, text]) => el('option', { value: v }, text)));
            sel.value = stored(k, list);
            sel.addEventListener('change', () => {
                try {
                    window.localStorage.setItem('nextsync.albums.' + k, sel.value);
                } catch (e) {
                    // not remembered
                }
                draw();
            });
            return sel;
        };
        const sortSel = select('sort', SORTS, T('Sort albums by'));
        const groupSel = select('group', GROUPS, T('Group albums by'));
        main.append(header(T('Albums'), cfg.photosAlbums ? T('Shared with the Photos app') : null, [
            data.own.length + data.shared.length > 8 ? filter : null,
            data.own.length + data.shared.length > 1 ? sortSel : null,
            data.own.length + data.shared.length > 1 ? groupSel : null,
            button(T('New album'), 'plus', newAlbum, { primary: true }),
        ].filter(Boolean)));
        const card = (a, shared) => el('a', { class: 'nsa-card', href: '#/albums/' + a.id, 'data-name': a.name.toLocaleLowerCase() },
            el('div', { class: 'nsa-card__cover' }, a.cover ? el('img', { src: albumCover(a, 512), alt: '', loading: 'lazy' }) : icon('album', 40),
                !shared && ((a.shares && a.shares.length) || a.link) ? el('span', { class: 'nsa-card__flag', title: T('Shared') }, icon('share', 14)) : null,
                smartIds.has(String(a.id)) ? el('span', { class: 'nsa-card__flag nsa-card__flag--left', title: T('Smart album') }, icon('sparkle', 14)) : null),
            el('div', { class: 'nsa-card__body' },
                el('strong', { class: 'nsa-card__title', text: a.name }),
                el('span', { class: 'nsa-card__meta', text: [N('%n item', '%n items', a.count), rangeText(a.start, a.end)].filter(Boolean).join(' · ') }),
                shared ? el('span', { class: 'nsa-card__meta', text: T('From {name}', { name: a.ownerName }) }) : null,
                (a.members && a.members.length) ? el('span', { class: 'nsa-card__members', 'aria-label': T('Shared with {names}', { names: a.members.map((m) => m.name).join(', ') }), title: a.members.map((m) => m.name).join(', ') },
                    [{ id: a.owner, type: 'user', name: a.ownerName }].concat(a.members.filter((m) => m.id !== a.owner)).slice(0, 4).map((m) => el('span', { class: 'nsa-avatar nsa-avatar--small' + (m.type === 'group' ? ' nsa-avatar--group' : '') }, m.type === 'group' ? icon('people', 12) : avatar(m.id, m.name, 24)))) : null));
        if (data.own.length === 0 && data.shared.length === 0) {
            main.append(emptyState('album', T('No albums yet'), T('Make one here, or select photos in the Timeline and choose "Add to album".'), button(T('New album'), 'plus', newAlbum, { primary: true })));
            return;
        }
        const byName = (a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base', numeric: true });
        const sorted = (list) => {
            const sort = sortSel.value;
            return list.slice().sort((a, b) => {
                if (sort === 'title') {
                    return byName(a, b);
                }
                if (sort === 'count') {
                    return (b.count || 0) - (a.count || 0) || byName(a, b);
                }
                if (sort === 'oldest') {
                    return (a.start || Infinity) - (b.start || Infinity) || byName(a, b);
                }
                return (b.end || 0) - (a.end || 0) || byName(a, b);
            });
        };
        // Year headings: the newest photo's year (oldest photo's for "Oldest photos"); no photos last.
        const cards = (list, shared) => {
            const albums = sorted(list);
            if (groupSel.value !== 'year') {
                return [el('div', { class: 'nsa-cards' }, albums.map((a) => card(a, shared)))];
            }
            const oldest = sortSel.value === 'oldest';
            const years = new Map();
            for (const a of albums) {
                const t = oldest ? a.start : a.end;
                const y = t ? fmt({ year: 'numeric' }).format(new Date(t * 1000)) : '';
                if (!years.has(y)) {
                    years.set(y, []);
                }
                years.get(y).push(a);
            }
            const keys = [...years.keys()].filter((y) => y !== '').sort((x, y) => (oldest ? x - y : y - x));
            if (years.has('')) {
                keys.push('');
            }
            return keys.flatMap((y) => [
                el('h4', { class: 'nsa-album-year', text: y || T('No photos') }),
                el('div', { class: 'nsa-cards' }, years.get(y).map((a) => card(a, shared))),
            ]);
        };
        const list = el('div', { class: 'nsa-album-list' });
        function draw() {
            const sections = [];
            if (data.own.length) {
                sections.push(...cards(data.own, false));
            }
            if (data.shared.length) {
                sections.push(el('h3', { class: 'nsa-section-title', text: T('Shared with you') }), ...cards(data.shared, true));
            }
            list.replaceChildren(...sections);
            applyFilter();
        }
        function applyFilter() {
            const q = filter.value.trim().toLocaleLowerCase();
            list.querySelectorAll('.nsa-card[data-name]').forEach((c) => {
                c.hidden = q !== '' && !c.dataset.name.includes(q);
            });
        }
        main.append(list);
        draw();
        filter.addEventListener('input', applyFilter);
    }

    /**
     * New smart album: search countries and towns, add them, name it, create. The server makes the
     * album, fills it, and keeps adding photos taken there.
     */
    async function smartAlbumDialog() {
        let data;
        try {
            data = await ocs('places');
        } catch (e) {
            fail(e);
            return;
        }
        const countries = (data.countries || []).map((c) => ({ town: null, country: c.code, title: countryName(c.code), sub: T('Country'), count: c.count }));
        const towns = (data.places || []).filter((p) => p.country).map((p) => ({ town: p.name, country: p.country, title: p.name, sub: countryName(p.country), count: p.count }));
        const picked = [];
        const key = (p) => (p.town || '') + '|' + p.country;
        const search = el('input', { type: 'search', class: 'nsa-input nsa-input--search', placeholder: T('Search a country or town'), 'aria-label': T('Search a country or town') });
        const results = el('div', { class: 'nsa-smart__list', role: 'list' });
        const chosen = el('div', { class: 'nsa-smart__chosen' });
        const name = el('input', { type: 'text', class: 'nsa-input', maxlength: '255' });
        const nameField = el('label', { class: 'nsa-field' }, el('span', { text: T('Name') }), name);
        const suggested = () => {
            const names = picked.map((p) => p.title);
            return names.length <= 2 ? names.join(' & ') : names.slice(0, 2).join(', ') + ' & ' + T('more');
        };
        const row = (p, add) => el('button', { type: 'button', class: 'nsa-smart__row', role: 'listitem', onclick: add },
            icon(p.town ? 'pin' : 'map', 18),
            el('span', { class: 'nsa-smart__name' }, el('strong', { text: p.title }), el('span', { text: p.sub })),
            el('span', { class: 'nsa-smart__count', text: String(p.count) }),
            icon('plus', 18));
        function draw() {
            const q = search.value.trim().toLocaleLowerCase();
            const taken = new Set(picked.map(key));
            const coveredCountry = new Set(picked.filter((p) => !p.town).map((p) => p.country));
            const free = (p) => !taken.has(key(p)) && !coveredCountry.has(p.country);
            const hits = q === ''
                ? countries.filter(free).slice(0, 8)
                : [...countries, ...towns].filter((p) => free(p) && p.title.toLocaleLowerCase().includes(q)).sort((a, b) => b.count - a.count).slice(0, 40);
            results.replaceChildren(
                el('h4', { class: 'nsa-dialog__sub', text: q === '' ? T('Your top places') : T('Results') }),
                ...(hits.length ? hits.map((p) => row(p, () => {
                    if (!p.town) {
                        for (let i = picked.length - 1; i >= 0; i--) {
                            if (picked[i].country === p.country) {
                                picked.splice(i, 1);
                            }
                        }
                    }
                    picked.push(p);
                    search.value = '';
                    draw();
                    search.focus();
                })) : [el('p', { class: 'nsa-muted', text: countries.length ? T('Nothing matches.') : T('No places yet. They come from the locations in your photos.') })]));
            chosen.replaceChildren(...(picked.length ? [
                el('h4', { class: 'nsa-dialog__sub', text: T('In this album') }),
                el('div', { class: 'nsa-smart__chips' }, picked.map((p) => el('span', { class: 'nsa-chip' },
                    icon(p.town ? 'pin' : 'map', 14), el('span', { text: p.title }),
                    el('button', { type: 'button', class: 'nsa-chip__x', 'aria-label': T('Remove {name}', { name: p.title }), onclick: () => {
                        picked.splice(picked.indexOf(p), 1);
                        draw();
                    } }, icon('close', 14))))),
                nameField,
            ] : []));
            name.placeholder = suggested() || T('Album name');
            createBtn.disabled = picked.length === 0;
        }
        let createBtn = null;
        const close = dialog(T('New smart album'), el('div', { class: 'nsa-smart' },
            el('p', { class: 'nsa-muted', text: T('Pick countries or towns. Photos taken there go in, and new ones are added automatically.') }),
            search, chosen, results), (c) => {
            createBtn = button(T('Create'), 'check', async () => {
                const albumName = name.value.trim() || suggested();
                createBtn.disabled = true;
                try {
                    const s = await ocs('smart-albums', 'POST', { name: albumName, places: picked.map((p) => ({ town: p.town, country: p.country })) });
                    state.albums = null;
                    c();
                    location.hash = '#/albums/' + (s && s.album ? s.album : '');
                } catch (e) {
                    createBtn.disabled = false;
                    fail(e);
                }
            }, { primary: true });
            return [button(T('Cancel'), null, c), createBtn];
        }, { wide: true });
        search.addEventListener('input', draw);
        draw();
        search.focus();
        return close;
    }

    /** A user's Nextcloud profile picture. */
    function avatar(user, name, size) {
        const img = el('img', { class: 'nsa-avatar__img', alt: '', loading: 'lazy', src: url('/avatar/' + encodeURIComponent(user) + '/' + (size > 32 ? 128 : 64)) });
        return img;
    }

    /**
     * Profile pictures of who an album is shared with: the owner first, then the people and
     * groups it's shared with (at most 6, then "+N"), and a share button for the owner.
     */
    function albumMembers(album, onShare) {
        const people = [{ id: album.owner, type: 'user', name: album.ownerName || album.owner, owner: true }]
            .concat((album.members || []).filter((m) => !(m.type === 'user' && m.id === album.owner)));
        if (people.length < 2 && !album.link && !onShare) {
            return null;
        }
        const max = 6;
        const face = (m) => el('span', {
            class: 'nsa-avatar' + (m.type === 'group' ? ' nsa-avatar--group' : ''),
            title: m.owner ? T('{name} (owner)', { name: m.name }) : m.type === 'group' ? T('Group: {name}', { name: m.name }) : m.name,
            role: 'img',
            'aria-label': m.owner ? T('{name} (owner)', { name: m.name }) : m.name,
        }, m.type === 'group' ? icon('people', 20) : avatar(m.id, m.name, 40));
        const row = el('div', { class: 'nsa-members', role: 'group', 'aria-label': T('Shared with') },
            people.slice(0, max).map(face),
            people.length > max ? el('span', { class: 'nsa-avatar nsa-avatar--more', title: people.slice(max).map((m) => m.name).join(', '), text: '+' + (people.length - max) }) : null,
            album.link ? el('span', { class: 'nsa-members__link', title: T('Public link on') }, icon('link', 18)) : null,
            onShare ? button(T('Share'), 'share', onShare, { iconOnly: true, cls: 'nsa-members__share' }) : null);
        return row;
    }

    async function albumView(id) {
        let album;
        try {
            album = await ocs('albums/' + id);
        } catch (e) {
            main.append(emptyState('album', T('Album not found'), T('It may have been deleted, or it is no longer shared with you.'), el('a', { class: 'nsa-btn', href: '#/albums', text: T('All albums') })));
            return;
        }
        const own = album.owner === cfg.user;
        const ctx = { album: album.id, albumOwner: own, albumObj: () => album, own: own || Albums.isPhotos(album), onChange: () => refreshHead() };
        const src = serverSource('album:' + album.id, ctx);
        const grid = PhotoGrid(src, {
            select: true,
            onEmpty: () => emptyState('album', T('This album is empty'), T('Go to the Timeline, select photos, and choose "Add to album".')),
        });
        const headBox = el('div', {});
        const bar = selectionBar(grid, ctx);
        main.append(bar, headBox, grid.el);
        function drawHead() {
            const sub = [N('%n item', '%n items', album.count), rangeText(album.start, album.end), own ? null : T('Shared by {name}', { name: album.ownerName })].filter(Boolean).join(' · ');
            const actions = own ? [
                button(T('Rename'), 'edit', () => promptDialog(T('Rename album'), T('Name'), album.name, T('Rename'), async (name, close) => {
                    try {
                        album = await Albums.rename(album, name);
                        state.albums = null;
                        close();
                        drawHead();
                    } catch (e) {
                        fail(e);
                    }
                })),
                button(T('Delete album'), 'trash', () => confirmDialog(T('Delete "{album}"?', { album: album.name }), T('The album goes away; the photos in it stay where they are.'), T('Delete album'), async () => {
                    try {
                        await Albums.destroy(album);
                        state.albums = null;
                        location.hash = '#/albums';
                    } catch (e) {
                        fail(e);
                    }
                }, true), { iconOnly: true }),
            ] : [
                button(T('Leave album'), 'close', () => confirmDialog(T('Leave "{album}"?', { album: album.name }), T('It won\'t be shared with you anymore.'), T('Leave'), async () => {
                    try {
                        await Albums.destroy(album);
                        state.albums = null;
                        location.hash = '#/albums';
                    } catch (e) {
                        fail(e);
                    }
                })),
            ];
            const shareLine = albumMembers(album, own ? () => shareDialog(album, (a) => {
                album = a;
                drawHead();
            }) : null);
            headBox.replaceChildren(el('a', { class: 'nsa-back', href: '#/albums' }, icon('left', 16), T('Albums')), header(album.name, sub, actions), shareLine || '');
        }
        async function refreshHead() {
            try {
                album = await ocs('albums/' + album.id);
                drawHead();
            } catch (e) {
                // ignore
            }
        }
        drawHead();
        await grid.load();
    }

    async function peopleView() {
        const data = await ocs('people');
        if (!data.available) {
            main.append(header(T('People'), null), emptyState('people', T('People need the Recognize app'), T('Ask your admin to install Recognize and turn on face recognition. It runs on this server.')));
            return;
        }
        if (data.people.length === 0) {
            main.append(header(T('People'), null), emptyState('people', T('No people yet'), T('Recognize hasn\'t found faces in your photos yet. It works through them in the background.')));
            return;
        }
        let merging = false;
        const picked = new Set();
        const bar = el('div', { class: 'nsa-selbar', hidden: true, role: 'toolbar' });
        const count = el('strong', { class: 'nsa-selbar__count' });
        const mergeBtn = button(T('Merge'), 'people', () => {
            const chosen = data.people.filter((p) => picked.has(p.id));
            mergeDialog(chosen, null);
        }, { primary: true, disabled: true });
        bar.append(button(T('Cancel'), 'close', () => setMode(false), { iconOnly: true }), count, el('div', { class: 'nsa-selbar__actions' }, mergeBtn));
        const toggle = button(T('Merge people'), 'people', () => setMode(!merging));
        const head = header(T('People'), N('%n person', '%n people', data.people.length), [toggle]);
        const grid = el('div', { class: 'nsa-faces' });
        function setMode(on) {
            merging = on;
            picked.clear();
            bar.hidden = !on;
            grid.classList.toggle('is-picking', on);
            draw();
            update();
        }
        function update() {
            count.textContent = picked.size ? N('%n selected', '%n selected', picked.size) : T('Choose the people who are the same person');
            mergeBtn.disabled = picked.size < 2;
        }
        function draw() {
            grid.replaceChildren(...data.people.map((p) => {
                const on = picked.has(p.id);
                const card = el('a', { class: 'nsa-face' + (on ? ' is-picked' : ''), href: '#/people/' + p.id, 'aria-pressed': merging ? String(on) : null, onclick: (e) => {
                    if (!merging) {
                        return;
                    }
                    e.preventDefault();
                    if (picked.has(p.id)) {
                        picked.delete(p.id);
                    } else {
                        picked.add(p.id);
                    }
                    card.classList.toggle('is-picked', picked.has(p.id));
                    card.setAttribute('aria-pressed', String(picked.has(p.id)));
                    update();
                } },
                faceCrop(p.cover),
                merging ? el('span', { class: 'nsa-face__check' }, icon('check', 16)) : null,
                el('strong', { text: p.name || T('Unnamed') }),
                el('span', { class: 'nsa-muted', text: N('%n photo', '%n photos', p.count) }));
                return card;
            }));
        }
        draw();
        main.append(bar, head, grid);
    }

    /**
     * Merge people: the chosen people become one. With `keep` set (from a person's page), the
     * others go into that person; otherwise the user picks who to keep.
     */
    function mergeDialog(chosen, keep, after) {
        let main_ = keep || chosen.slice().sort((a, b) => (b.name ? 1 : 0) - (a.name ? 1 : 0) || b.count - a.count)[0];
        const list = el('div', { class: 'nsa-merge' });
        const draw = () => {
            list.replaceChildren(...chosen.map((p) => el('button', {
                type: 'button',
                class: 'nsa-merge__item' + (p.id === main_.id ? ' is-main' : ''),
                'aria-pressed': String(p.id === main_.id),
                onclick: () => {
                    if (!keep) {
                        main_ = p;
                        draw();
                    }
                },
            }, faceCrop(p.cover), el('strong', { text: p.name || T('Unnamed') }), el('small', { class: 'nsa-muted', text: N('%n photo', '%n photos', p.count) }), p.id === main_.id ? el('span', { class: 'nsa-merge__keep', text: T('Keep') }) : null)));
        };
        draw();
        const body = [
            keep ? null : el('p', { class: 'nsa-muted', text: T('Choose who to keep. The others\' photos are added to them, and their names go.') }),
            list,
            el('p', { class: 'nsa-note', text: T('This changes the people in Recognize, so the Photos app shows the same. Photos that turn out to be someone else can be taken out with "Not this person".') }),
        ].filter(Boolean);
        dialog(N('Merge %n person', 'Merge %n people', chosen.length), body, (close) => [
            button(T('Cancel'), null, close),
            button(T('Merge'), 'people', async () => {
                const others = chosen.filter((p) => p.id !== main_.id).map((p) => p.id);
                try {
                    const r = await ocs(`people/${main_.id}/merge`, 'POST', { people: others });
                    close();
                    toast(N('%n face moved to {name}', '%n faces moved to {name}', r.moved, { name: main_.name || T('Unnamed person') }));
                    if (after) {
                        after(main_);
                    } else {
                        location.hash = '#/people/' + main_.id;
                    }
                } catch (e) {
                    fail(e);
                }
            }, { primary: true }),
        ], { wide: true });
    }

    async function faceCoverDialog(person, after) {
        let faces;
        try {
            faces = (await ocs(`people/${person.id}/faces`)).faces;
        } catch (e) {
            return fail(e);
        }
        const LIMIT = 120;
        const grid = el('div', { class: 'nsa-merge nsa-merge--faces' }, faces.slice(0, LIMIT).map((f) => el('button', {
            type: 'button',
            class: 'nsa-merge__item' + (person.cover && person.cover.detectionId === f.detectionId ? ' is-main' : ''),
            'aria-label': T('Use this face'),
            onclick: async () => {
                try {
                    await ocs(`people/${person.id}/cover`, 'PUT', { detectionId: f.detectionId });
                    close();
                    toast(T('Face photo changed'));
                    after && after(f);
                } catch (e) {
                    fail(e);
                }
            },
        }, faceCrop(f))));
        const close = dialog(T('Choose a face photo'), [
            el('p', { class: 'nsa-muted', text: faces.length > LIMIT ? T('The {n} clearest faces, biggest first.', { n: LIMIT }) : T('Click the face to show for {name}.', { name: person.name || T('this person') }) }),
            grid,
        ], null, { wide: true });
    }

    function faceCrop(cover) {
        const box = el('span', { class: 'nsa-face__img' });
        if (!cover) {
            box.append(icon('people', 40));
            return box;
        }
        const img = el('img', { alt: '', loading: 'lazy', src: previewUrl({ fileId: cover.fileId, etag: '', owner: cfg.user }, 1024, false) });
        img.addEventListener('load', () => {
            const S = box.clientWidth || 140;
            const W = img.naturalWidth;
            const H = img.naturalHeight;
            const fw = cover.w * W;
            const fh = cover.h * H;
            const side = Math.max(fw, fh) * 1.7;
            const k = S / side;
            img.style.width = W * k + 'px';
            img.style.height = H * k + 'px';
            img.style.left = (S / 2 - (cover.x * W + fw / 2) * k) + 'px';
            img.style.top = (S / 2 - (cover.y * H + fh / 2) * k) + 'px';
            box.classList.add('is-ready');
        });
        box.append(img);
        return box;
    }

    async function personView(id) {
        let data = await ocs('people');
        let p = data.people.find((x) => String(x.id) === String(id));
        if (!p) {
            main.append(emptyState('people', T('Person not found'), T('They may have been merged into someone else.'), el('a', { class: 'nsa-btn', href: '#/people', text: T('All people') })));
            return;
        }
        const src = serverSource('person:' + p.id);
        const grid = PhotoGrid(src);
        const headBox = el('div', {});
        const refresh = async () => {
            data = await ocs('people');
            p = data.people.find((x) => x.id === p.id) || p;
            draw();
        };
        const draw = () => headBox.replaceChildren(
            el('a', { class: 'nsa-back', href: '#/people' }, icon('left', 16), T('People')),
            el('div', { class: 'nsa-person' },
                el('button', { type: 'button', class: 'nsa-person__face', 'aria-label': T('Choose a face photo'), title: T('Choose a face photo'), onclick: () => faceCoverDialog(p, refresh) }, faceCrop(p.cover), el('span', { class: 'nsa-person__edit' }, icon('edit', 14))),
                header(p.name || T('Unnamed person'), N('%n photo', '%n photos', p.count), [
                    button(p.name ? T('Rename') : T('Add a name'), 'edit', () => promptDialog(T('Who is this?'), T('Name'), p.name, T('Save'), async (name, close) => {
                        try {
                            await ocs('people/' + p.id, 'PUT', { name });
                            close();
                            refresh();
                        } catch (e) {
                            fail(e);
                        }
                    }), { primary: !p.name }),
                    button(T('Change face photo'), 'people', () => faceCoverDialog(p, refresh)),
                    button(T('Merge with…'), 'plus', () => pickToMerge(p)),
                ])));
        function pickToMerge(person) {
            const others = data.people.filter((x) => x.id !== person.id);
            const picked = new Set();
            const filter = el('input', { type: 'search', class: 'nsa-input', placeholder: T('Find a person'), 'aria-label': T('Find a person') });
            const list = el('div', { class: 'nsa-merge' });
            const drawList = () => {
                const q = filter.value.trim().toLocaleLowerCase();
                list.replaceChildren(...others.filter((x) => !q || (x.name || '').toLocaleLowerCase().includes(q)).map((x) => el('button', {
                    type: 'button',
                    class: 'nsa-merge__item' + (picked.has(x.id) ? ' is-main' : ''),
                    'aria-pressed': String(picked.has(x.id)),
                    onclick: () => {
                        if (picked.has(x.id)) {
                            picked.delete(x.id);
                        } else {
                            picked.add(x.id);
                        }
                        drawList();
                        go.disabled = picked.size === 0;
                    },
                }, faceCrop(x.cover), el('strong', { text: x.name || T('Unnamed') }), el('small', { class: 'nsa-muted', text: N('%n photo', '%n photos', x.count) }))));
            };
            filter.addEventListener('input', drawList);
            let go;
            const close = dialog(T('Who else is {name}?', { name: person.name || T('this person') }), [
                el('p', { class: 'nsa-muted', text: T('Pick the people who are the same person. Their photos are added to {name}.', { name: person.name || T('this person') }) }),
                others.length > 8 ? filter : null,
                list,
            ].filter(Boolean), (c) => [
                button(T('Cancel'), null, c),
                go = button(T('Merge'), 'people', () => {
                    c();
                    mergeDialog([person, ...others.filter((x) => picked.has(x.id))], person, async () => {
                        await refresh();
                        grid.reload();
                    });
                }, { primary: true, disabled: true }),
            ], { wide: true });
            drawList();
            return close;
        }
        draw();
        main.append(selectionBar(grid, { person: p.id, onChange: refresh }), headBox, grid.el);
        await grid.load();
    }

    async function tagsView() {
        main.append(header(T('Things'), T('Tags on your photos, including what the Recognize app found')));
        const data = await ocs('tags');
        if (data.tags.length === 0) {
            main.append(emptyState('tag', T('No tagged photos'), cfg.people ? T('Recognize adds tags like "Beach" or "Dog" as it goes through your photos.') : T('With the Recognize app installed, photos get tags like "Beach" or "Dog" automatically. You can also tag photos in Files.')));
            return;
        }
        main.append(el('div', { class: 'nsa-cards nsa-cards--small' }, data.tags.map((t) => el('a', { class: 'nsa-card', href: '#/tags/' + t.id },
            el('div', { class: 'nsa-card__cover' }, el('img', { src: previewUrl({ fileId: t.cover, etag: '', owner: cfg.user }, 256, true), alt: '', loading: 'lazy' })),
            el('div', { class: 'nsa-card__body' }, el('strong', { class: 'nsa-card__title', text: t.name }), el('span', { class: 'nsa-card__meta', text: N('%n photo', '%n photos', t.count) }))))));
    }
    async function tagView(id) {
        const data = await ocs('tags');
        const t = data.tags.find((x) => String(x.id) === String(id));
        const grid = PhotoGrid(serverSource('tag:' + id));
        main.append(selectionBar(grid, {}), el('a', { class: 'nsa-back', href: '#/tags' }, icon('left', 16), T('Things')), header(t ? t.name : T('Tag'), t ? N('%n photo', '%n photos', t.count) : null), grid.el);
        await grid.load();
    }

    async function foldersView(path) {
        const data = await ocs('folders?path=' + encodeURIComponent(path));
        const crumbs = el('nav', { class: 'nsa-crumbs', 'aria-label': T('Folder') });
        const parts = path ? path.split('/') : [];
        crumbs.append(el('a', { href: '#/folders', text: T('All folders') }));
        parts.forEach((p, i) => {
            crumbs.append(el('span', { class: 'nsa-crumbs__sep', text: '/' }));
            const to = parts.slice(0, i + 1).join('/');
            crumbs.append(i === parts.length - 1 ? el('span', { 'aria-current': 'page', text: p }) : el('a', { href: '#/folders/' + to.split('/').map(encodeURIComponent).join('/'), text: p }));
        });
        const head = header(path ? parts[parts.length - 1] : T('Folders'), data.count ? N('%n item in this folder', '%n items in this folder', data.count) : null);
        main.append(crumbs, head);
        if (path && !PUBLIC) {
            loadTimelineFolders().then((set) => {
                const actions = head.querySelector('.nsa-head__actions');
                const note = (text) => head.querySelector('.nsa-head__titles').append(el('p', { class: 'nsa-head__sub', text }));
                const save = async (next, msg) => {
                    try {
                        await saveTimelineFolders(next);
                        toast(msg);
                        route();
                    } catch (e) {
                        toast(e.message, true);
                    }
                };
                const byParent = set.hide.find((f) => f !== path && inFolder(path, f));
                if (byParent) {
                    note(T('Left out of the timeline with /{folder}', { folder: byParent }));
                } else if (set.hide.includes(path)) {
                    note(T('Left out of the timeline'));
                    actions.append(button(T('Show in timeline'), 'timeline', () => save({ show: set.show, hide: set.hide.filter((f) => f !== path) }, T('Shown in the timeline again'))));
                } else if (set.show.length && !set.show.some((f) => inFolder(path, f))) {
                    note(T('Not in your timeline folders'));
                    actions.append(button(T('Add to timeline'), 'plus', () => save({ show: set.show.filter((f) => !inFolder(f, path)).concat(path), hide: set.hide }, T('Added to the timeline'))));
                } else {
                    actions.append(button(T('Hide from timeline'), 'archive', () => save({ show: set.show, hide: set.hide.filter((f) => !inFolder(f, path)).concat(path) }, T('Left out of the timeline'))));
                }
            }).catch(() => {
                // the folder still shows; only the button is missing
            });
        }
        if (data.folders.length) {
            main.append(el('div', { class: 'nsa-cards nsa-cards--small' }, data.folders.map((f) => el('a', { class: 'nsa-card nsa-card--folder', href: '#/folders/' + f.path.split('/').map(encodeURIComponent).join('/') },
                el('div', { class: 'nsa-card__cover' }, f.cover ? el('img', { src: previewUrl({ fileId: f.cover, etag: '', owner: cfg.user }, 256, true), alt: '', loading: 'lazy' }) : icon('folder', 40), el('span', { class: 'nsa-card__flag' }, icon('folder', 14))),
                el('div', { class: 'nsa-card__body' }, el('strong', { class: 'nsa-card__title', text: f.name }), el('span', { class: 'nsa-card__meta', text: N('%n item', '%n items', f.count) }))))));
        }
        if (data.count > 0) {
            const grid = PhotoGrid(serverSource('folder:' + data.fileId));
            main.append(selectionBar(grid, {}), grid.el);
            await grid.load();
        } else if (!data.folders.length) {
            main.append(emptyState('folder', T('No photos here'), null));
        }
    }

    /** True for dark colours like "#171717" or "rgb(23, 23, 23)". */
    function isDarkColor(c) {
        let r;
        let g;
        let b;
        const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(c);
        if (hex) {
            const h = hex[1].length === 3 ? hex[1].split('').map((x) => x + x).join('') : hex[1];
            [r, g, b] = [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16));
        } else {
            const m = /rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)/i.exec(c);
            if (!m) {
                return window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)').matches : false;
            }
            [r, g, b] = [m[1], m[2], m[3]].map(Number);
        }
        return (0.2126 * r + 0.7152 * g + 0.0722 * b) < 128;
    }

    /** Leaflet (vendored, loaded only on the map page). */
    let leafletPromise = null;
    function loadLeaflet() {
        if (window.L && window.L.map) {
            return Promise.resolve(window.L);
        }
        if (!leafletPromise) {
            leafletPromise = new Promise((resolve, reject) => {
                const css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = window.OC ? window.OC.linkTo('nextsync', 'css/vendor/leaflet.css') : '/apps/nextsync/css/vendor/leaflet.css';
                document.head.append(css);
                const js = document.createElement('script');
                js.src = window.OC ? window.OC.linkTo('nextsync', 'js/vendor/leaflet.js') : '/apps/nextsync/js/vendor/leaflet.js';
                const nonce = document.querySelector('script[nonce]');
                if (nonce) {
                    js.nonce = nonce.nonce || nonce.getAttribute('nonce');
                }
                js.onload = () => resolve(window.L);
                js.onerror = reject;
                document.head.append(js);
            });
        }
        return leafletPromise;
    }

    /** The land outline that ships with the app, as map polygons (for "outline" mode). */
    function outlineLayer(L) {
        const rings = [];
        for (const part of (window.NextSyncWorldLand || '').split(/M/).filter(Boolean)) {
            const nums = part.replace(/Z/gi, '').trim().split(/[\s,]+/).map(Number);
            const ring = [];
            for (let i = 0; i + 1 < nums.length; i += 2) {
                ring.push([90 - nums[i + 1], nums[i] - 180]);
            }
            if (ring.length > 2) {
                rings.push(ring);
            }
        }
        return L.polygon(rings, { className: 'nsa-land', weight: 1, fillOpacity: 1, interactive: false });
    }

    /**
     * Map on the left, the photos in the area shown on the right. Pins come from this server:
     * photos grouped into squares that get smaller as you zoom in.
     */
    async function mapView(focusAt) {
        main.classList.add('nsa-main--mapsplit');
        onCleanup(() => main.classList.remove('nsa-main--mapsplit'));
        let L;
        try {
            L = await loadLeaflet();
        } catch (e) {
            main.append(emptyState('map', T('The map could not load'), null));
            return;
        }
        const mapEl = el('div', { class: 'nsa-lmap', role: 'application', 'aria-label': T('Map of your photos') });
        const mapBox = el('div', { class: 'nsa-mapsplit__map' }, mapEl);
        const src = serverSource('bounds:-90,90,-180,180');
        const grid = PhotoGrid(src, { onEmpty: () => emptyState('pin', T('No photos in this area'), T('Move the map or zoom out.')) });
        const title = el('h2', { class: 'nsa-mapsplit__title', 'aria-live': 'polite' });
        const side = el('div', { class: 'nsa-mapsplit__list' }, selectionBar(grid, {}), title, grid.el);
        const split = el('div', { class: 'nsa-mapsplit' }, mapBox, side);
        main.append(split);

        // The photo list beside the map is hidden unless the user opens it (remembered).
        let listOpen = false;
        try {
            listOpen = window.localStorage.getItem('nextsync.mapList') === '1';
        } catch (e) {
            // storage off: map only
        }
        let inView = 0;
        const listBtn = el('button', { type: 'button', class: 'nsa-map-listbtn', 'aria-controls': 'nsa-map-list', onclick: () => setList(!listOpen) });
        side.id = 'nsa-map-list';
        mapBox.append(listBtn);
        const drawListBtn = () => {
            const kids = [icon(listOpen ? 'right' : 'photos', 18), el('span', { text: listOpen ? T('Hide photos') : T('Show photos') })];
            if (!listOpen && inView > 0) {
                kids.push(el('span', { class: 'nsa-map-listbtn__n', text: inView > 9999 ? Math.round(inView / 1000) + 'k' : String(inView) }));
            }
            listBtn.replaceChildren(...kids);
            listBtn.setAttribute('aria-expanded', String(listOpen));
            listBtn.title = listOpen ? T('Hide the photos in this area') : N('Show the %n photo in this area', 'Show the %n photos in this area', inView);
        };
        function setList(on, initial) {
            listOpen = on;
            split.classList.toggle('is-full', !on);
            side.hidden = !on;
            grid.setOff(!on);
            main.scrollTop = 0;
            drawListBtn();
            if (!initial) {
                try {
                    window.localStorage.setItem('nextsync.mapList', on ? '1' : '0');
                } catch (e) {
                    // not remembered
                }
                requestAnimationFrame(() => {
                    fit();
                    if (on) {
                        grid.reload().then(() => {
                            title.textContent = grid.total ? N('%n photo in this area', '%n photos in this area', grid.total) : '';
                        });
                    }
                });
            }
        }
        setList(listOpen, true);

        const map = L.map(mapEl, { zoomControl: true, worldCopyJump: true, minZoom: 2, maxZoom: 19 });
        map.zoomControl.setPosition('bottomright');
        map.attributionControl.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>');
        const tiles = cfg.mapTiles || { mode: 'outline' };
        if (tiles.mode === 'outline' || !tiles.url) {
            mapEl.classList.add('is-outline');
            outlineLayer(L).addTo(map);
            map.attributionControl.addAttribution('Natural Earth');
            map.setMaxZoom(10);
        } else {
            // OpenStreetMap's tile policy needs to know which site is asking: send this server's
            // address only (no page path), since Nextcloud's own default sends nothing.
            L.tileLayer(tiles.url, { attribution: tiles.attribution || '', maxZoom: 19, referrerPolicy: 'origin' }).addTo(map);
        }
        // Dark map with a dark Nextcloud theme: go by the page's own background colour, so it
        // follows the user's theme setting (including "follow system").
        const syncTheme = () => {
            const bg = getComputedStyle(document.body).getPropertyValue('--color-main-background').trim() || getComputedStyle(document.body).backgroundColor;
            mapEl.classList.toggle('is-dark', isDarkColor(bg));
        };
        syncTheme();
        const media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
        const onScheme = () => setTimeout(syncTheme, 50);
        if (media && media.addEventListener) {
            media.addEventListener('change', onScheme);
            onCleanup(() => media.removeEventListener('change', onScheme));
        }
        const themeWatch = new MutationObserver(onScheme);
        themeWatch.observe(document.body, { attributes: true, attributeFilter: ['data-themes', 'class', 'data-theme-dark', 'data-theme-light', 'data-theme-default'] });
        onCleanup(() => themeWatch.disconnect());
        let seq = 0;
        let timer = 0;
        let lastSize = '';
        const fit = () => {
            const h = Math.max(240, main.clientHeight);
            if (listOpen) {
                mapBox.style.removeProperty('height');
                mapBox.style.height = h + 'px';
            } else {
                // Full page: beats the phone layout's fixed map height.
                mapBox.style.setProperty('height', h + 'px', 'important');
            }
            map.invalidateSize();
            const size = mapBox.clientWidth + 'x' + mapBox.clientHeight;
            if (lastSize && size !== lastSize && mapBox.clientHeight > 0) {
                clearTimeout(timer);
                timer = setTimeout(refresh, 250);
            }
            lastSize = size;
        };
        const ro = new ResizeObserver(fit);
        ro.observe(main);
        ro.observe(mapBox);
        onCleanup(() => {
            ro.disconnect();
            map.remove();
        });
        fit();

        if (focusAt) {
            map.setView([focusAt[0], focusAt[1]], focusAt[2] || 14);
        } else {
            let start = null;
            try {
                start = (await ocs('map/start')).start;
            } catch (e) {
                // open on the world
            }
            if (start) {
                map.setView([start.lat, start.lon], 11);
            } else {
                map.setView([25, 0], 2);
            }
        }

        const pins = L.layerGroup().addTo(map);
        const draw = (clusters) => {
            pins.clearLayers();
            for (const c of clusters) {
                const img = previewUrl({ fileId: c.preview.fileId, etag: c.preview.etag, owner: cfg.user }, 256, true);
                const label = c.count > 999 ? (Math.round(c.count / 100) / 10) + 'k' : String(c.count);
                const icon = L.divIcon({
                    className: 'nsa-pin',
                    iconSize: [56, 56],
                    iconAnchor: [28, 28],
                    html: `<img src="${img}" alt="" loading="lazy">` + (c.count > 1 ? `<span class="nsa-pin__count">${label}</span>` : ''),
                });
                const m = L.marker(c.center, { icon, keyboard: true, title: N('%n photo', '%n photos', c.count), riseOnHover: true });
                m.on('click', () => openCluster(c));
                pins.addLayer(m);
            }
        };
        async function openCluster(c) {
            if (map.getZoom() >= 12 || c.count === 1) {
                // Close in: open the photo, with the list beside the map to swipe through.
                for (let i = 0; i < grid.total; i++) {
                    const it = await grid.ensure(i);
                    if (it && it.fileId === c.preview.fileId) {
                        return Viewer.open(grid, i);
                    }
                    if (i > 2000) {
                        break;
                    }
                }
                const r = await ocs('photos/items?ids=' + c.preview.fileId);
                const items = r.items;
                return Viewer.open({ total: items.length, source: { ctx: {} }, ensure: async (i) => items[i] || null, scrollToOffset: () => {}, reload: () => {} }, 0);
            }
            map.setView(c.center, Math.min(map.getZoom() + 2, map.getMaxZoom()));
        }

        const fmt5 = (v) => v.toFixed(5);
        async function refresh() {
            const mine = ++seq;
            if (mapBox.clientHeight < 10) {
                return; // not laid out yet; the resize brings us back
            }
            map.invalidateSize();
            const b = map.getBounds();
            const z = Math.round(map.getZoom());
            const s0 = b.getSouth();
            const n0 = b.getNorth();
            const w0 = b.getWest();
            const e0 = b.getEast();
            // Ask for 25% more than is shown, so pins at the edges are there before you pan.
            const dl = (n0 - s0) * 0.25;
            const dw = (e0 - w0) * 0.25;
            const wide = [Math.max(-90, s0 - dl), Math.min(90, n0 + dl), w0 - dw, e0 + dw].map(fmt5).join(',');
            try {
                const r = await ocs('map/clusters?bounds=' + wide + '&zoom=' + z);
                if (mine !== seq) {
                    return;
                }
                draw(r.clusters);
                src.key = 'bounds:' + [Math.max(-90, s0), Math.min(90, n0), w0, e0].map(fmt5).join(',');
                if (listOpen) {
                    await grid.reload();
                } else {
                    // List hidden: just count (the viewer can still page through the area).
                    const d = await src.days();
                    grid.total = Number(d.total) || 0;
                    grid.pages.clear();
                }
                if (mine !== seq) {
                    return;
                }
                inView = Number(grid.total) || 0;
                drawListBtn();
                title.textContent = grid.total ? N('%n photo in this area', '%n photos in this area', grid.total) : '';
                const c = map.getCenter();
                try {
                    history.replaceState(null, '', '#/map/@' + fmt5(c.lat) + ',' + fmt5(c.lng) + ',' + z);
                } catch (e) {
                    // ignore
                }
            } catch (e) {
                fail(e);
            }
        }
        map.on('moveend', () => {
            clearTimeout(timer);
            timer = setTimeout(refresh, 250);
        });
        onCleanup(() => clearTimeout(timer));
        refresh();
    }

    // ------------------------------------------------------------------ public album

    async function publicView() {
        const album = cfg.album || {};
        const grid = PhotoGrid(publicSource(), { select: false, onEmpty: () => emptyState('album', T('This album is empty'), null) });
        main.append(header(album.name || T('Album'), [N('%n item', '%n items', album.count || 0), rangeText(album.start, album.end)].filter(Boolean).join(' · ')), grid.el);
        await grid.load();
    }

    // ------------------------------------------------------------------ router

    async function route() {
        Viewer.close();
        document.querySelectorAll('.nsa-backdrop').forEach((n) => n.remove());
        clearView();
        if (PUBLIC) {
            return publicView().catch(fail);
        }
        const parts = (location.hash || '#/').slice(1).split('/').filter(Boolean).map((x) => {
            try {
                return decodeURIComponent(x);
            } catch (e) {
                return x;
            }
        });
        const top = parts[0] || '';
        const active = { '': 'timeline', photos: 'timeline', memories: 'timeline', favorites: 'favorites', videos: 'videos', places: 'places', countries: 'places', albums: 'albums', people: 'people', tags: 'tags', map: 'map', folders: 'folders', archive: 'archive', duplicates: 'duplicates', deleted: 'deleted', search: '' }[top];
        renderNav(active);
        app.classList.remove('is-nav-open');
        try {
            if (top === '' || top === 'photos') {
                await timelineView('timeline', T('Timeline'), 'photos', T('No photos yet'), T('Photos and videos in your Nextcloud folder show up here, newest first. Upload some, or back up your phone with the NextSync app.'));
            } else if (top === 'memories' && parts[1]) {
                await memoryView(parts[1]);
            } else if (top === 'memories') {
                await memoriesPage();
            } else if (top === 'places' && parts[1] && /^@([A-Za-z]{2}|--)$/.test(parts[1]) && parts[2]) {
                await placeView(parts.slice(2).join('/'), parts[1].slice(1).toUpperCase());
            } else if (top === 'places' && parts[1]) {
                await placeView(parts.slice(1).join('/'), null);
            } else if (top === 'countries' && parts[1]) {
                await countryView(parts[1]);
            } else if (top === 'places') {
                await placesView();
            } else if (top === 'search' && parts[1]) {
                const q = parts.slice(1).join('/');
                if (navSearch) {
                    navSearch.querySelector('input').value = q;
                }
                await searchView(q);
            } else if (top === 'deleted') {
                await deletedView();
            } else if (top === 'duplicates') {
                await duplicatesView();
            } else if (top === 'favorites') {
                await gridView('favorites', T('Favorites'), null, { emptyIcon: 'heart', emptyTitle: T('No favorites yet'), emptyText: T('Tap the heart on a photo to add it here. Favorites are Nextcloud\'s stars, so they\'re the same in Files and in the NextSync phone apps.') });
            } else if (top === 'videos') {
                await timelineView('videos', T('Videos'), 'video', T('No videos yet'), null);
            } else if (top === 'archive') {
                await timelineView('archive', T('Archive'), 'archive', T('Nothing archived'), T('Archived photos stay in your files but are kept out of Photos. Select photos and choose "Archive".'));
            } else if (top === 'albums' && parts[1]) {
                await albumView(parts[1]);
            } else if (top === 'albums') {
                await albumsView();
            } else if (top === 'people' && parts[1]) {
                await personView(parts[1]);
            } else if (top === 'people') {
                await peopleView();
            } else if (top === 'tags' && parts[1]) {
                await tagView(parts[1]);
            } else if (top === 'tags') {
                await tagsView();
            } else if (top === 'map') {
                const at = /^@(-?[\d.]+),(-?[\d.]+)(?:,(\d+))?$/.exec(parts[1] || '');
                await mapView(at ? [parseFloat(at[1]), parseFloat(at[2]), at[3] ? parseInt(at[3], 10) : 14] : null);
            } else if (top === 'folders') {
                await foldersView(parts.slice(1).join('/'));
            } else {
                location.hash = '#/';
            }
        } catch (e) {
            fail(e);
        }
    }
    window.addEventListener('hashchange', route);
    if (!PUBLIC) {
        const toggleNav = button(T('Menu'), 'menu', () => app.classList.toggle('is-nav-open'), { iconOnly: true, cls: 'nsa-navtoggle' });
        app.prepend(toggleNav);
    }
    route();
    if (!PUBLIC) {
        askTimelineFolders();
    }
})();
