(function () {
    'use strict'

    const SVGNS = 'http://www.w3.org/2000/svg'

    function init() {
        const root = document.getElementById('nextsync-admin')
        if (!root) return

        const url = (p) => OC.generateUrl('/apps/nextsync/admin/' + p)
        const $ = (sel) => root.querySelector(sel)
        const t = (s, vars) => (window.t ? window.t('nextsync', s, vars) : s.replace(/{(\w+)}/g, (_, k) => (vars || {})[k]))
        const SOURCES = {
            background: t('Background job'),
            admin: t('“Hash now” on this page'),
            occ: t('occ nextsync:hash'),
            'occ-delta': t('occ nextsync:delta'),
            'occ-incremental': t('occ nextsync:hash (incremental)'),
            'occ-full': t('occ nextsync:full'),
            'admin-full': t('“Check everything” on this page'),
            'background-full': t('Background job (check everything)'),
            upload: t('New upload'),
        }
        let running = false
        let mapView = 'fit'
        let last = null

        // ------------------------------------------------------------ formatting
        const num = (n) => Number(n || 0).toLocaleString()
        const files = (n) => num(n) + ' ' + (Number(n) === 1 ? t('file') : t('files'))
        const pct = (n, d) => (d > 0 ? Math.round((n / d) * 100) : 0) + '%'
        function bytes(n) {
            n = Number(n || 0)
            const u = ['B', 'KB', 'MB', 'GB', 'TB']
            let i = 0
            while (n >= 1024 && i < u.length - 1) { n /= 1024; i++ }
            return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + u[i]
        }
        function ago(ts) {
            if (!ts) return t('never')
            const s = Math.max(0, Math.round(Date.now() / 1000 - ts))
            if (s < 60) return t('{n}s ago', { n: s })
            if (s < 3600) return t('{n} min ago', { n: Math.round(s / 60) })
            if (s < 86400) return t('{n} h ago', { n: Math.round(s / 3600) })
            return new Date(ts * 1000).toLocaleString()
        }
        function duration(sec) {
            sec = Math.max(0, Math.round(sec))
            if (sec < 60) return sec + 's'
            if (sec < 3600) return Math.floor(sec / 60) + 'm ' + (sec % 60) + 's'
            return Math.floor(sec / 3600) + 'h ' + Math.floor((sec % 3600) / 60) + 'm'
        }
        function el(tag, text, cls) {
            const e = document.createElement(tag)
            if (text !== undefined && text !== null) e.textContent = text
            if (cls) e.className = cls
            return e
        }
        function svg(tag, attrs) {
            const e = document.createElementNS(SVGNS, tag)
            for (const k in attrs) e.setAttribute(k, attrs[k])
            return e
        }
        function emptyRow(tbody, cols, text) {
            const tr = el('tr'); const td = el('td', text, 'ns-muted'); td.colSpan = cols; tr.appendChild(td); tbody.appendChild(tr)
        }

        async function call(path, method) {
            const res = await fetch(url(path), {
                method: method || 'GET',
                headers: { requesttoken: OC.requestToken, Accept: 'application/json' },
            })
            if (!res.ok) throw new Error('HTTP ' + res.status)
            return res.json()
        }

        // ------------------------------------------------------------ right now
        function renderNow(s) {
            const now = s.activity && s.activity.now
            const box = $('#ns-now')
            box.classList.toggle('ns-busy', !!now || running)
            box.classList.toggle('ns-done', !now && !running && s.pending === 0 && !(s.fullCheck && s.fullCheck.active))
            let title, detail
            if (now) {
                const secs = Math.max(1, now.heartbeat - now.started)
                const rate = now.done / secs
                title = t('Hashing: {src}', { src: SOURCES[now.source] || now.source })
                detail = [
                    now.current ? now.current : '',
                    t('{n} ({b}) this run', { n: files(now.done), b: bytes(now.bytes) }),
                    rate > 0 ? t('{r} files/s', { r: rate < 10 ? rate.toFixed(1) : Math.round(rate) }) : '',
                    rate > 0 && s.pending > 0 ? t('about {d} left', { d: duration(s.pending / rate) }) : '',
                ].filter(Boolean).join(', ')
            } else if (s.fullCheck && s.fullCheck.active) {
                title = t('Checking everything: {d} of {n}', { d: num(s.fullCheck.done), n: num(s.fullCheck.total) })
                detail = (s.fullCheck.corrected ? t('{n} corrected so far.', { n: num(s.fullCheck.corrected) }) + ' ' : '')
                    + (running ? '' : t('Continues with the background job, or use “Hash now” to run it here.'))
            } else if (running) {
                title = t('Starting…'); detail = ''
            } else if (s.pending === 0) {
                title = t('Idle, everything is hashed')
                detail = t('New photos and videos are hashed as they arrive.')
            } else {
                const next = s.backgroundJob.lastRun ? s.backgroundJob.lastRun + s.backgroundJob.interval : 0
                title = t('Idle, {n} waiting', { n: files(s.pending) })
                detail = next && next > Date.now() / 1000
                    ? t('The background job picks them up in about {d}, or use “Hash now”.', { d: duration(next - Date.now() / 1000) })
                    : t('The background job picks them up on its next run, or use “Hash now”.')
            }
            $('#ns-now-title').textContent = title
            $('#ns-now-detail').textContent = detail
            const fc = s.fullCheck || {}
            if (fc.active) {
                const p = fc.total ? Math.min(100, Math.floor((fc.done / fc.total) * 100)) : 0
                $('.ns-bar').style.width = p + '%'
                $('#ns-progress-text').textContent = t('{p}% checked, {d} of {n}', { p, d: num(fc.done), n: num(fc.total) })
            } else {
                // Each file counted once: "waiting" covers both hashing and the location/size read.
                const total = Math.max(s.mediaTotal || 0, s.pending)
                const done = Math.max(0, total - s.pending)
                const p = total === 0 ? 100 : Math.floor((done / total) * 100)
                $('.ns-bar').style.width = p + '%'
                $('#ns-progress-text').textContent = s.pending > 0
                    ? t('{p}% up to date, {w} of {total} waiting', { p, w: num(s.pending), total: num(total) })
                    : t('All {total} up to date', { total: num(total) })
            }
        }

        // ------------------------------------------------------------ map
        function renderMap(loc) {
            const map = $('#ns-map')
            map.textContent = ''
            const grid = (loc && loc.grid) || []
            const size = (loc && loc.gridSize) || 1
            // equirectangular: x = lon + 180, y = 90 - lat
            let vb = [0, 0, 360, 180]
            if (mapView === 'fit' && grid.length) {
                let x0 = 360, x1 = 0, y0 = 180, y1 = 0
                grid.forEach(([la, lo]) => {
                    x0 = Math.min(x0, lo + 180 - size); x1 = Math.max(x1, lo + 180 + size)
                    y0 = Math.min(y0, 90 - la - size); y1 = Math.max(y1, 90 - la + size)
                })
                // keep 2:1, pad, and never zoom past ~8 degrees wide
                let w = Math.max(x1 - x0, 8), h = Math.max(y1 - y0, 4)
                if (w / h > 2) h = w / 2; else w = h * 2
                w *= 1.3; h *= 1.3
                const cx = (x0 + x1) / 2, cy = (y0 + y1) / 2
                vb = [Math.max(0, Math.min(360 - w, cx - w / 2)), Math.max(0, Math.min(180 - h, cy - h / 2)), Math.min(w, 360), Math.min(h, 180)]
            }
            map.setAttribute('viewBox', vb.join(' '))
            map.setAttribute('preserveAspectRatio', 'xMidYMid meet')
            const scale = vb[2] / 360
            const grat = svg('path', { class: 'ns-grat', d: (() => {
                let d = ''
                for (let x = 0; x <= 360; x += 30) d += `M${x},0V180`
                for (let y = 0; y <= 180; y += 30) d += `M0,${y}H360`
                return d
            })() })
            grat.setAttribute('stroke-width', (0.12 * scale).toFixed(3))
            map.appendChild(grat)
            if (window.NextSyncWorldLand) {
                const land = svg('path', { class: 'ns-land', d: window.NextSyncWorldLand })
                land.setAttribute('stroke-width', (0.15 * scale).toFixed(3))
                map.appendChild(land)
            }
            if (!grid.length) {
                const txt = svg('text', { class: 'ns-empty-text', x: 180, y: 92 })
                txt.textContent = t('No photos with a location yet')
                map.appendChild(txt)
                $('#ns-map-caption').textContent = ''
                return
            }
            const max = Math.max(...grid.map((g) => g[2]))
            // smallest first so big clusters draw on top
            grid.slice().sort((a, b) => a[2] - b[2]).forEach(([la, lo, n]) => {
                const r = (1.1 + 3.4 * Math.sqrt(n / max)) * Math.max(scale, 0.06)
                const c = svg('circle', { class: 'ns-pt', cx: (lo + 180).toFixed(2), cy: (90 - la).toFixed(2), r: r.toFixed(3) })
                c.setAttribute('stroke-width', (0.12 * scale).toFixed(3))
                const tip = svg('title', {})
                tip.textContent = t('{n} near {lat}, {lon}', { n: files(n), lat: la.toFixed(1), lon: lo.toFixed(1) })
                c.appendChild(tip)
                map.appendChild(c)
            })
            const withGps = loc.gps.found
            $('#ns-map-caption').textContent = t('{n} with a location, in {c} areas of about {g}°', { n: files(withGps), c: num(grid.length), g: size })
        }

        // ------------------------------------------------------------ coverage
        function stack(barSel, legendSel, parts, total) {
            const bar = $(barSel); const legend = $(legendSel)
            bar.textContent = ''; legend.textContent = ''
            parts.forEach(([label, n, cls]) => {
                if (n > 0 && total > 0) {
                    const seg = el('span', null, cls)
                    seg.style.width = (n / total) * 100 + '%'
                    seg.title = label + ': ' + num(n)
                    bar.appendChild(seg)
                }
                const li = el('li')
                li.appendChild(el('i', null, cls))
                li.appendChild(el('span', label))
                li.appendChild(el('b', num(n) + ' (' + pct(n, total) + ')'))
                legend.appendChild(li)
            })
        }

        function renderWhere(s) {
            const loc = s.location
            if (!loc) return
            $('#ns-loc-age').textContent = t('Updated {ago}', { ago: ago(loc.computedAt) })
            renderMap(loc)
            stack('#ns-gps-bar', '#ns-gps-legend', [
                [t('With a location'), loc.gps.found, 'ns-sw-a'],
                [t('No location'), loc.gps.none, 'ns-sw-n'],
            ], loc.total)
            const nl = loc.noLocation
            const why = $('#ns-why')
            why.textContent = ''
            if (nl && loc.gps.none > 0) {
                ;[
                    ['notRead', t('Not read yet: the background job will read them')],
                    ['video', t('Videos with no GPS recorded')],
                    ['cameraNoGps', t('Taken with location turned off (camera date, no GPS)')],
                    ['noExif', t('No camera data at all: screenshots, saved or edited images')],
                ].forEach(([k, label]) => {
                    const n = nl.why[k] || 0
                    if (!n) return
                    const li = el('li'); li.appendChild(el('b', num(n))); li.appendChild(el('span', ' ' + label)); why.appendChild(li)
                })
            }
            $('#ns-why-box').hidden = !why.children.length
            stack('#ns-date-bar', '#ns-date-legend', [
                [t('With a date taken'), loc.date.found, 'ns-sw-a'],
                [t('File time only'), loc.date.none, 'ns-sw-n'],
            ], loc.total)

            const places = $('#ns-places')
            places.textContent = ''
            $('#ns-place-count').textContent = loc.placeCount ? t('({n} in total)', { n: num(loc.placeCount) }) : ''
            const top = loc.places.length ? loc.places[0].count : 1
            loc.places.forEach((p) => {
                const li = el('li')
                const name = el('span', p.name, 'ns-pname'); name.title = p.name
                const track = el('span', null, 'ns-ptrack'); const fill = el('span'); fill.style.width = (p.count / top) * 100 + '%'; track.appendChild(fill)
                li.appendChild(name); li.appendChild(track); li.appendChild(el('span', num(p.count), 'ns-muted'))
                places.appendChild(li)
            })
            if (!loc.places.length) places.appendChild(el('li', t('No place names yet. They appear once photos with a location are read.'), 'ns-muted'))

            const years = $('#ns-years')
            years.textContent = ''
            const ymax = Math.max(1, ...loc.years.map((y) => y.count))
            loc.years.forEach((y) => {
                const col = el('div', null, 'ns-year')
                const bar = el('span'); bar.style.height = Math.max(2, (y.count / ymax) * 100) + '%'
                col.title = t('{y}: {n}', { y: y.year, n: files(y.count) })
                col.appendChild(bar); col.appendChild(el('em', String(y.year)))
                years.appendChild(col)
            })
            if (!loc.years.length) years.appendChild(el('p', t('No dates taken yet.'), 'ns-muted'))
        }

        // ------------------------------------------------------------ users
        function meter(n, total) {
            const m = el('div', null, 'ns-meter')
            const track = el('span'); const fill = el('i'); fill.style.width = (total ? (n / total) * 100 : 0) + '%'; track.appendChild(fill)
            m.appendChild(track); m.appendChild(el('b', pct(n, total)))
            m.title = num(n) + ' / ' + num(total)
            return m
        }
        // "5 min ago" today, otherwise a short date ("Nov 26", or "Nov 26, 2025" in another year).
        function when(ts) {
            if (Date.now() / 1000 - ts < 86400) return ago(ts)
            const d = new Date(ts * 1000)
            const opts = { month: 'short', day: 'numeric' }
            if (d.getFullYear() !== new Date().getFullYear()) opts.year = 'numeric'
            return d.toLocaleDateString(undefined, opts)
        }
        function initials(name) {
            const parts = String(name || '?').trim().split(/\s+/)
            return (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase()
        }
        function avatar(u) {
            const box = el('div', null, 'ns-avatar')
            box.appendChild(el('span', initials(u.name || u.user)))
            if (u.avatar) {
                const img = el('img')
                img.alt = ''
                img.loading = 'lazy'
                img.src = u.avatar
                img.onerror = () => img.remove()
                box.appendChild(img)
            }
            return box
        }
        // ------------------------------------------------------------ user list
        // Loaded separately from the status (and cached on the server for a minute); searched,
        // filtered, sorted and paged here.
        const UL = { users: [], q: '', filter: 'all', sort: 'name', dir: 1, page: 0, sel: null, per: 25 }
        const isReady = (u) => u.indexTotal > 0 && u.indexPending === 0
        const nearQuota = (u) => u.quota > 0 && u.used / u.quota > 0.9
        const ULF = {
            all: [t('All'), () => true],
            attention: [t('Needs attention'), (u) => !!(u.waitingSince || u.unreadable || nearQuota(u) || (u.user && !u.enabled && u.indexTotal))],
            ready: [t('Ready'), isReady],
            indexing: [t('Indexing'), (u) => u.indexPending > 0],
            waiting: [t('Phone waiting'), (u) => !!u.waitingSince],
            never: [t('Never signed in'), (u) => !!u.user && u.enabled && !u.lastLogin],
            disabled: [t('Disabled'), (u) => !!u.user && !u.enabled],
        }
        const readyPct = (u) => (u.indexTotal ? (u.indexTotal - u.indexPending) / u.indexTotal : -1)
        const ULS = {
            name: (u) => (u.name || u.user || '').toLocaleLowerCase(),
            ready: readyPct,
            photos: (u) => (u.photos || 0) + (u.videos || 0),
            used: (u) => u.used || 0,
            login: (u) => u.lastLogin || 0,
        }
        function ulList() {
            const q = UL.q
            return UL.users
                .filter(ULF[UL.filter][1])
                .filter((u) => !q || [u.name, u.user, u.email, u.organisation, u.role, ...(u.groups || [])].join(' ').toLocaleLowerCase().includes(q))
                .sort((a, b) => {
                    const x = ULS[UL.sort](a), y = ULS[UL.sort](b)
                    const c = typeof x === 'string' ? x.localeCompare(y, undefined, { numeric: true }) : (x > y ? 1 : x < y ? -1 : 0)
                    return c * UL.dir || ULS.name(a).localeCompare(ULS.name(b), undefined, { numeric: true })
                })
        }
        function ulChips() {
            const box = $('#ns-ul-chips')
            box.textContent = ''
            for (const key in ULF) {
                const n = UL.users.filter(ULF[key][1]).length
                if (key !== 'all' && key !== 'attention' && n === 0) continue
                const b = el('button', null, 'ns-chip' + (UL.filter === key ? ' ns-chip-on' : '') + (key === 'attention' && n ? ' ns-chip-warn' : ''))
                b.type = 'button'
                b.setAttribute('aria-pressed', String(UL.filter === key))
                b.appendChild(el('span', ULF[key][0]))
                b.appendChild(el('b', num(n)))
                b.addEventListener('click', () => { UL.filter = key; UL.page = 0; renderUserList() })
                box.appendChild(b)
            }
        }
        function readyCell(u) {
            const td = el('td')
            if (!u.indexTotal) { td.appendChild(el('span', t('No photos'), 'ns-muted')); return td }
            const done = u.indexTotal - u.indexPending
            const bar = el('span', null, 'ns-ul-bar')
            const fill = el('i'); fill.style.width = (done / u.indexTotal) * 100 + '%'
            bar.appendChild(fill)
            td.appendChild(bar)
            const label = u.indexPending === 0 ? t('Ready') : pct(done, u.indexTotal)
            td.appendChild(el('span', label, u.indexPending === 0 ? 'ns-index-ready' : u.waitingSince ? 'ns-index-waiting' : 'ns-muted'))
            td.title = t('{done} of {total} photos and videos indexed', { done: num(done), total: num(u.indexTotal) })
            return td
        }
        function renderUserList() {
            const users = UL.users
            const enabled = users.filter((u) => u.user && u.enabled).length
            $('#ns-users-count').textContent = users.length
                ? t('{n} accounts, {e} enabled', { n: num(users.filter((u) => u.user).length), e: num(enabled) }) : ''
            ulChips()
            root.querySelectorAll('.ns-ul-table th[data-sort]').forEach((th) => {
                th.setAttribute('aria-sort', th.dataset.sort === UL.sort ? (UL.dir > 0 ? 'ascending' : 'descending') : 'none')
            })
            const list = ulList()
            const pages = Math.max(1, Math.ceil(list.length / UL.per))
            UL.page = Math.min(UL.page, pages - 1)
            const body = $('#ns-users')
            body.textContent = ''
            list.slice(UL.page * UL.per, UL.page * UL.per + UL.per).forEach((u) => {
                const tr = el('tr', null, 'ns-ul-row' + (u.user === UL.sel ? ' ns-ul-sel' : '') + (u.user && !u.enabled ? ' ns-person-off' : ''))
                tr.tabIndex = 0
                const who = el('td')
                const wrap = el('div', null, 'ns-ul-who')
                const av = avatar(u); av.classList.add('ns-avatar-sm')
                wrap.appendChild(av)
                const txt = el('div', null, 'ns-ul-txt')
                txt.appendChild(el('span', u.user ? (u.name || u.user) : t('Shared storage (no owner)'), 'ns-ul-name'))
                if (u.email || (u.name && u.name !== u.user)) txt.appendChild(el('span', u.email || u.user, 'ns-muted ns-ul-sub'))
                wrap.appendChild(txt)
                if (u.user && (u.deleted || !u.enabled)) wrap.appendChild(el('span', u.deleted ? t('Deleted') : t('Disabled'), 'ns-status ns-status-' + (u.deleted ? 'deleted' : 'off')))
                if (u.unreadable) wrap.appendChild(el('span', t('{n} unreadable', { n: num(u.unreadable) }), 'ns-status ns-status-deleted'))
                who.appendChild(wrap)
                tr.appendChild(who)
                tr.appendChild(readyCell(u))
                tr.appendChild(el('td', num((u.photos || 0) + (u.videos || 0)), 'ns-num'))
                const st = el('td', bytes(u.used || 0), 'ns-num' + (nearQuota(u) ? ' ns-danger' : ''))
                if (u.quota) st.title = t('{used} of {quota}', { used: bytes(u.used || 0), quota: bytes(u.quota) })
                tr.appendChild(st)
                tr.appendChild(el('td', u.deleted ? '–' : u.lastLogin ? when(u.lastLogin) : t('Never'), 'ns-muted'))
                const open = () => { UL.sel = u.user; renderUserList() }
                tr.addEventListener('click', open)
                tr.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open() } })
                body.appendChild(tr)
            })
            if (!list.length) {
                const tr = el('tr'); const td = el('td', UL.filter === 'attention' && !UL.q ? t('All users are fine.') : t('No users match.'), 'ns-muted')
                td.colSpan = 5; tr.appendChild(td); body.appendChild(tr)
            }
            $('#ns-ul-range').textContent = list.length
                ? t('{from}–{to} of {n}', { from: num(UL.page * UL.per + 1), to: num(Math.min(list.length, UL.page * UL.per + UL.per)), n: num(list.length) }) : ''
            $('#ns-ul-prev').disabled = UL.page === 0
            $('#ns-ul-next').disabled = UL.page >= pages - 1
            renderUserPanel(UL.users.find((u) => u.user === UL.sel) || list[0])
        }
        function panelRow(box, label, value, cls) {
            const d = el('div', null, 'ns-ul-fact')
            d.appendChild(el('dt', label))
            const dd = el('dd', null, cls || '')
            if (value instanceof Node) dd.appendChild(value); else dd.textContent = value
            d.appendChild(dd)
            box.appendChild(d)
        }
        function renderUserPanel(u) {
            const p = $('#ns-ul-panel')
            p.textContent = ''
            if (!u) { p.appendChild(el('p', t('Select a user to see their details.'), 'ns-muted')); return }
            const head = el('div', null, 'ns-person-head')
            head.appendChild(avatar(u))
            const who = el('div', null, 'ns-who')
            who.appendChild(el('strong', u.user ? (u.name || u.user) : t('Shared storage (no owner)'), 'ns-name'))
            if (u.user && u.name && u.name !== u.user) who.appendChild(el('div', u.user, 'ns-muted ns-id'))
            if (u.email) { const a = el('a', u.email, 'ns-ul-mail'); a.href = 'mailto:' + u.email; who.appendChild(a) }
            const work = [u.role, u.organisation].filter(Boolean)
            if (work.length) who.appendChild(el('div', work.length === 2 ? t('{role} at {org}', { role: u.role, org: u.organisation }) : work[0], 'ns-work'))
            head.appendChild(who)
            p.appendChild(head)
            if (u.groups && u.groups.length) {
                const g = el('ul', null, 'ns-groups'); g.setAttribute('aria-label', t('Groups'))
                u.groups.forEach((n) => g.appendChild(el('li', n)))
                p.appendChild(g)
            }
            const dl = el('dl', null, 'ns-ul-facts')
            if (u.user) panelRow(dl, t('Status'), u.deleted ? t('Deleted') : u.enabled ? t('Enabled') : t('Disabled'))
            const done = u.indexTotal - u.indexPending
            panelRow(dl, t('Backup ready'), !u.indexTotal ? t('No photos or videos yet')
                : u.indexPending === 0 ? t('Ready')
                : t('{p}, {n} left', { p: pct(done, u.indexTotal), n: num(u.indexPending) }) + (u.waitingSince ? ', ' + t('phone waiting') : ''),
                u.indexPending === 0 && u.indexTotal ? 'ns-index-ready' : u.waitingSince ? 'ns-index-waiting' : '')
            panelRow(dl, t('Photos'), num(u.photos))
            panelRow(dl, t('Videos'), num(u.videos))
            panelRow(dl, t('Media size'), bytes(u.bytes))
            if (u.withMeta) {
                panelRow(dl, t('With location'), pct(u.gps, u.withMeta))
                panelRow(dl, t('With date taken'), pct(u.date, u.withMeta))
            }
            panelRow(dl, t('Duplicates'), num(u.duplicates), u.duplicates ? 'ns-warn' : '')
            panelRow(dl, t('Unreadable files'), num(u.unreadable), u.unreadable ? 'ns-danger' : '')
            if (u.user) {
                panelRow(dl, t('Storage'), u.quota ? t('{used} of {quota}', { used: bytes(u.used), quota: bytes(u.quota) }) : t('{used}, no limit', { used: bytes(u.used) }), nearQuota(u) ? 'ns-danger' : '')
                if (!u.deleted) panelRow(dl, t('Last login'), u.lastLogin ? when(u.lastLogin) : t('Never signed in'))
                if (u.backend && u.backend !== 'Database') panelRow(dl, t('Account source'), u.backend)
            }
            p.appendChild(dl)
        }
        function csvField(v) {
            const s = String(v == null ? '' : v)
            return /[",\n\r]/.test(s) || /^[=+\-@]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s
        }
        function exportCsv() {
            const head = ['User', 'Name', 'Email', 'Organisation', 'Role', 'Groups', 'Status', 'Photos', 'Videos', 'Media bytes', 'Indexed', 'Total', 'Duplicates', 'Unreadable', 'Storage bytes', 'Quota bytes', 'Last login']
            const rows = ulList().map((u) => [u.user, u.name, u.email, u.organisation, u.role, (u.groups || []).join('; '),
                u.deleted ? 'Deleted' : u.enabled ? 'Enabled' : 'Disabled', u.photos, u.videos, u.bytes,
                u.indexTotal - u.indexPending, u.indexTotal, u.duplicates, u.unreadable, u.used, u.quota || '',
                u.lastLogin ? new Date(u.lastLogin * 1000).toISOString() : ''])
            const csv = [head, ...rows].map((r) => r.map(csvField).join(',')).join('\r\n')
            const a = document.createElement('a')
            a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }))
            a.download = 'nextsync-users-' + new Date().toISOString().slice(0, 10) + '.csv'
            document.body.appendChild(a); a.click(); a.remove()
            setTimeout(() => URL.revokeObjectURL(a.href), 1000)
        }
        async function loadUsers(refresh) {
            try {
                const res = await call('users' + (refresh ? '?refresh=1' : ''))
                UL.users = res.users || []
                renderUserList()
            } catch (e) {
                $('#ns-users').textContent = ''
                const tr = el('tr'); const td = el('td', t('Could not load users: {e}', { e: e.message }), 'ns-danger'); td.colSpan = 5
                tr.appendChild(td); $('#ns-users').appendChild(tr)
            }
        }

        // ------------------------------------------------------------ activity
        function renderActivity(s) {
            const cron = s.cron || {}
            const cronAgo = cron.lastRun ? Date.now() / 1000 - cron.lastRun : Infinity
            let cronText = cron.lastRun ? ago(cron.lastRun) : t('never')
            if (cron.mode !== 'cron') cronText += ', ' + t('mode “{m}”: switch to Cron in Basic settings', { m: cron.mode || '?' })
            else if (cronAgo > 900) cronText += ', ' + t('check the system crontab')
            $('#ns-cron').textContent = cronText
            $('#ns-cron').classList.toggle('ns-warn', cron.mode !== 'cron' || cronAgo > 900)

            const job = s.backgroundJob
            const next = job.lastRun ? job.lastRun + job.interval : 0
            $('#ns-job').textContent = (job.lastRun ? t('ran {ago}', { ago: ago(job.lastRun) }) : t('not run yet'))
                + ', ' + (!next || next <= Date.now() / 1000 ? t('next on the next cron run') : t('next in {d}', { d: duration(next - Date.now() / 1000) }))

            const lr = s.activity && s.activity.last
            $('#ns-last-run').textContent = lr
                ? t('{n} ({b}) in {d}, {ago}', { n: files(lr.done), b: bytes(lr.bytes), d: duration(lr.finished - lr.started), ago: ago(lr.finished) })
                : t('none yet')
            $('#ns-last-upload').textContent = s.activity && s.activity.lastUpload ? ago(s.activity.lastUpload) : t('none yet')
            $('#ns-rate').textContent = num(s.lastHour) + ' / ' + num(s.lastDay)
            const feed = s.feed || {}
            $('#ns-feed').textContent = t('{n} changes', { n: num(feed.entries) }) + (feed.oldest ? ', ' + t('oldest {ago}', { ago: ago(feed.oldest) }) : '')

            const hist = $('#ns-history')
            hist.textContent = ''
            ;((s.activity && s.activity.history) || []).forEach((r) => {
                const tr = el('tr')
                const when = el('td', ago(r.finished)); when.title = new Date(r.finished * 1000).toLocaleString()
                tr.appendChild(when)
                tr.appendChild(el('td', SOURCES[r.source] || r.source))
                const worked = r.done + r.failed > 0
                tr.appendChild(el('td', worked
                    ? t('Hashed {n} ({b})', { n: files(r.done), b: bytes(r.bytes) }) + (r.failed ? ', ' + t('{n} unreadable', { n: num(r.failed) }) : '')
                    : (r.note || t('Nothing to hash')), worked ? '' : 'ns-muted'))
                tr.appendChild(el('td', duration(r.finished - r.started), 'ns-num ns-muted'))
                hist.appendChild(tr)
            })
            if (!hist.children.length) emptyRow(hist, 4, t('No runs yet. The background job runs every 5 minutes, when Nextcloud cron runs.'))
        }

        // ------------------------------------------------------------ details
        function renderDetails(s) {
            const recent = $('#ns-recent')
            recent.textContent = ''
            ;(s.recent || []).forEach((r) => {
                const tr = el('tr')
                tr.appendChild(el('td', r.path, 'ns-path'))
                tr.appendChild(el('td', bytes(r.size), 'ns-num ns-muted'))
                tr.appendChild(el('td', ago(r.at), 'ns-muted'))
                const h = el('td', r.sha1.slice(0, 10) + '…', 'ns-hash'); h.title = r.sha1
                tr.appendChild(h)
                recent.appendChild(tr)
            })
            if (!recent.children.length) emptyRow(recent, 4, t('Nothing hashed yet.'))

            const dupes = $('#ns-dupes')
            dupes.textContent = ''
            ;(s.topDuplicates || []).forEach((d) => {
                const g = el('div', null, 'ns-dupe')
                g.appendChild(el('strong', t('{u}: {n} copies', { u: d.user, n: d.count })))
                const ul = el('ul')
                d.files.forEach((f) => ul.appendChild(el('li', f.path + ' (' + bytes(f.size) + ')')))
                if (d.count > d.files.length) ul.appendChild(el('li', t('and {n} more', { n: d.count - d.files.length }), 'ns-muted'))
                g.appendChild(ul)
                dupes.appendChild(g)
            })
            $('#ns-dupes-box').hidden = !(s.topDuplicates && s.topDuplicates.length)

            const failed = $('#ns-failed')
            const rows = $('#ns-failed-rows')
            rows.textContent = ''
            ;(s.failedFiles || []).forEach((f) => {
                const tr = el('tr')
                tr.appendChild(el('td', (f.user ? f.user + ': ' : '') + f.path, 'ns-path'))
                tr.appendChild(el('td', f.disk || t('not on a local disk'), f.disk ? 'ns-path ns-hash' : 'ns-muted'))
                tr.appendChild(el('td', f.reason))
                const when = el('td', ago(f.at), 'ns-muted'); when.title = new Date(f.at * 1000).toLocaleString()
                tr.appendChild(when)
                rows.appendChild(tr)
            })
            failed.hidden = !(s.failedFiles && s.failedFiles.length)
        }

        // ------------------------------------------------------------ overview: how far indexing is
        function renderStages(s) {
            const total = s.mediaTotal || (s.photos + s.videos) || 0
            const loc = s.location || {}
            const stages = [
                [t('Fingerprinted'), t('so the phones know what is backed up'), s.hashed, total],
                [t('Date and place read'), t('for the timeline, map and places'), Math.max(0, total - (s.exifPending || 0) - (s.pending || 0)), total],
                [t('With a place'), t('photos and videos that have a location'), loc.gps ? loc.gps.found : 0, loc.total || 0],
            ]
            const list = $('#ns-stages')
            list.textContent = ''
            stages.forEach(([label, sub, n, d]) => {
                const pct = d > 0 ? Math.min(100, Math.floor((n / d) * 100)) : 0
                const li = el('li', null, 'ns-stage')
                const top = el('div', null, 'ns-stage-top')
                const name = el('span', null, 'ns-stage-name')
                name.appendChild(el('strong', label))
                name.appendChild(el('small', sub, 'ns-muted'))
                top.appendChild(name)
                top.appendChild(el('span', pct + '%', 'ns-stage-pct'))
                li.appendChild(top)
                const bar = el('div', null, 'ns-progress')
                const fill = el('div', null, 'ns-bar-fill')
                fill.style.width = pct + '%'
                bar.appendChild(fill)
                li.appendChild(bar)
                li.appendChild(el('span', t('{n} of {d}', { n: num(n), d: num(d) }), 'ns-muted ns-stage-n'))
                list.appendChild(li)
            })
            const bits = []
            if (s.pending) bits.push(t('{n} waiting', { n: num(s.pending) }))
            if (s.failed) bits.push(t('{n} could not be read', { n: num(s.failed) }))
            bits.push(t('cron last ran {a}', { a: ago(s.cron && s.cron.lastRun) }))
            $('#ns-stage-note').textContent = bits.join(' · ')
        }

        // ------------------------------------------------------------ all
        function render(s) {
            last = s
            root.querySelectorAll('[data-k]').forEach((e) => {
                const v = s[e.dataset.k]
                e.textContent = e.dataset.fmt === 'bytes' ? bytes(v) : num(v)
            })
            renderNow(s)
            renderStages(s)
            renderWhere(s)
            renderActivity(s)
            renderDetails(s)
            renderPlaceList(s.placeList)
            $('#ns-run').hidden = running
            $('#ns-stop').hidden = !running
            const checking = !!(s.fullCheck && s.fullCheck.active)
            $('#ns-run').disabled = s.pending === 0 && !checking
            $('#ns-retry').disabled = running || s.failed === 0
            $('#ns-full').hidden = checking
            $('#ns-full').disabled = running
            $('#ns-full-stop').hidden = !checking
        }

        function renderPlaceList(p) {
            if (!p) return
            $('#ns-places-info').textContent = p.count
                ? t('Place list: {n} towns, from {d}.', { n: num(p.count), d: new Date(p.built * 1000).toLocaleDateString() })
                : ''
        }

        function fail(err) {
            running = false
            $('#ns-now-title').textContent = t('Could not load the status: {e}', { e: err.message })
            $('#ns-now-detail').textContent = t('Reload the page to try again.')
            $('#ns-run').hidden = false
            $('#ns-stop').hidden = true
        }

        async function refresh() {
            try { render(await call('status')) } catch (e) { fail(e) }
        }

        async function runLoop() {
            running = true
            try {
                let s = await call('status')
                render(s)
                while (running && (s.pending > 0 || (s.fullCheck && s.fullCheck.active))) {
                    s = await call('run', 'POST')
                    render(s)
                }
            } catch (e) { fail(e); return }
            running = false
            refresh()
            loadUsers(true)
        }

        $('#ns-run').addEventListener('click', runLoop)
        $('#ns-ul-q').addEventListener('input', (e) => { UL.q = e.target.value.trim().toLocaleLowerCase(); UL.page = 0; renderUserList() })
        root.querySelectorAll('.ns-ul-table th[data-sort] button').forEach((b) => b.addEventListener('click', () => {
            const key = b.closest('th').dataset.sort
            UL.dir = key === UL.sort ? -UL.dir : (key === 'name' ? 1 : -1)
            UL.sort = key
            renderUserList()
        }))
        $('#ns-ul-prev').addEventListener('click', () => { UL.page--; renderUserList() })
        $('#ns-ul-next').addEventListener('click', () => { UL.page++; renderUserList() })
        $('#ns-ul-csv').addEventListener('click', exportCsv)
        $('#ns-stop').addEventListener('click', () => {
            running = false
            $('#ns-now-title').textContent = t('Stopping after the current batch…')
        })
        $('#ns-failed-link').addEventListener('click', () => {
            const box = $('#ns-failed')
            if (box.hidden) return
            showTab('indexing')
            box.open = true
            box.scrollIntoView({ behavior: 'smooth', block: 'start' })
        })
        $('#ns-retry').addEventListener('click', async () => {
            try { render(await call('retry-failed', 'POST')) } catch (e) { fail(e) }
        })
        $('#ns-full').addEventListener('click', async () => {
            if (!window.confirm(t('Read every photo and video again and correct any wrong hash? This can take a while on a big library. Stored hashes stay in use, and it continues in the background if you leave this page.'))) return
            try { render(await call('full-check', 'POST')); runLoop() } catch (e) { fail(e) }
        })
        $('#ns-full-stop').addEventListener('click', async () => {
            running = false
            try { render(await call('full-check/stop', 'POST')) } catch (e) { fail(e) }
        })
        $('#ns-loc-refresh').addEventListener('click', async (ev) => {
            ev.target.disabled = true
            try { render(await call('location', 'POST')) } catch (e) { fail(e) }
            ev.target.disabled = false
        })
        $('#ns-places-update').addEventListener('click', async () => {
            const btn = $('#ns-places-update')
            const msg = $('#ns-places-msg')
            const label = btn.textContent
            const started = Date.now()
            const say = (text, kind) => {
                msg.hidden = false
                msg.textContent = text
                msg.dataset.kind = kind || ''
            }
            const tick = () => {
                const s = Math.round((Date.now() - started) / 1000)
                btn.textContent = t('Updating… {s} s', { s })
            }
            btn.disabled = true
            btn.classList.add('ns-working')
            tick()
            const clock = setInterval(tick, 1000)
            say(t('Downloading the GeoNames town list (about 17 MB) and rebuilding it on the server. This usually takes under a minute.'), 'busy')
            const toast = (text, ok) => {
                if (window.OC && OC.Notification && OC.Notification.showTemporary) OC.Notification.showTemporary(text, { type: ok ? 'success' : 'error' })
            }
            try {
                const res = await fetch(url('places'), {
                    method: 'POST',
                    headers: { requesttoken: OC.requestToken, Accept: 'application/json' },
                })
                const body = await res.json().catch(() => ({}))
                if (!res.ok || !body.placeList) throw new Error(body.error || t('the server answered HTTP {s}', { s: res.status }))
                renderPlaceList(body.placeList)
                say(t('List updated: {n} towns. Recounting place names…', { n: num(body.placeList.count) }), 'busy')
                render(await call('location', 'POST'))
                const done = t('Place list updated: {n} towns, {d}.', { n: num(body.placeList.count), d: new Date(body.placeList.built * 1000).toLocaleString() })
                say(done, 'ok')
                toast(done, true)
            } catch (e) {
                const err = t('Could not update the place list: {e}. The current list is still in use.', { e: e.message })
                say(err, 'error')
                toast(err, false)
            } finally {
                clearInterval(clock)
                btn.textContent = label
                btn.disabled = false
                btn.classList.remove('ns-working')
            }
        })
        root.querySelectorAll('.ns-seg').forEach((b) => b.addEventListener('click', () => {
            mapView = b.dataset.view
            root.querySelectorAll('.ns-seg').forEach((o) => o.setAttribute('aria-pressed', String(o === b)))
            if (last) renderMap(last.location)
        }))

        // ------------------------------------------------------------ web app and server
        const occ = (cmd) => 'sudo -u www-data php occ ' + cmd
        function check(list, state, title, detail, fix) {
            const li = el('li', null, 'ns-check ns-check-' + state)
            const mark = el('span', null, 'ns-check-mark')
            mark.setAttribute('aria-label', { ok: t('OK'), warn: t('Needs attention'), off: t('Off'), info: t('Info') }[state])
            li.appendChild(mark)
            const body = el('div', null, 'ns-check-body')
            body.appendChild(el('strong', title))
            if (detail) body.appendChild(el('span', detail, 'ns-muted'))
            if (fix) {
                const code = el('code', fix, 'ns-check-fix')
                code.title = t('Click to copy')
                code.addEventListener('click', () => { navigator.clipboard && navigator.clipboard.writeText(fix) })
                body.appendChild(code)
            }
            li.appendChild(body)
            list.appendChild(li)
        }
        // Grouped checks on "Server setup"; the ones that need attention also go to "Recommendations".
        function httpVersion() {
            const nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0]
            return (nav && nav.nextHopProtocol) || ''
        }
        const sizeMB = (v) => {
            const m = /^(-?\d+)\s*([KMG]?)/i.exec(String(v || ''))
            if (!m) return 0
            const n = parseInt(m[1], 10)
            return n < 0 ? Infinity : n * ({ K: 1 / 1024, M: 1, G: 1024 }[m[2].toUpperCase()] || 1 / (1024 * 1024))
        }
        function renderSetup(x) {
            const groups = []
            const recs = []
            const group = (title, intro) => {
                const g = { title, intro, items: [] }
                groups.push(g)
                return (state, head, detail, fix) => {
                    g.items.push([state, head, detail, fix])
                    if (state === 'warn') recs.push([head, detail, fix])
                }
            }

            // ---- Performance
            const perf = group(t('Speed'), t('How quickly photos and thumbnails load.'))
            perf(location.protocol === 'https:' ? 'ok' : 'warn', location.protocol === 'https:' ? t('HTTPS') : t('Not using HTTPS'),
                location.protocol === 'https:' ? null : t('Browsers turn off some speed features without HTTPS. Set up a certificate for this server.'))
            const hv = httpVersion()
            const h2 = hv === 'h2' || hv === 'h3'
            perf(h2 ? 'ok' : (hv ? 'warn' : 'info'), h2 ? t('HTTP/2') : t('HTTP/2 is off'),
                h2 ? t('{v} in use: thumbnails load in parallel.', { v: hv.toUpperCase() })
                    : t('The browser loads at most 6 thumbnails at a time over {v}. Turn on HTTP/2 in the web server (Apache: a2enmod http2, then Protocols h2 http/1.1).', { v: hv || 'HTTP/1.1' }),
                h2 ? null : 'sudo a2enmod http2 && sudo systemctl restart apache2')
            const db = x.db || {}
            if (db.type === 'sqlite') {
                perf('warn', t('Database: SQLite'), t('SQLite is slow for photo libraries. Move to MariaDB/MySQL or PostgreSQL (occ db:convert-type).'))
            } else if (db.type === 'mysql' && db.bufferPool) {
                const gb = db.bufferPool / (1024 * 1024 * 1024)
                perf(gb >= 1 ? 'ok' : 'warn', t('Database: MySQL/MariaDB'),
                    t('innodb_buffer_pool_size is {s}.', { s: bytes(db.bufferPool) }) + (gb >= 1 ? '' : ' ' + t('1 GB or more is recommended (set it in the database server\'s config, then restart it).')))
            } else if (db.type) {
                perf('ok', t('Database: {d}', { d: db.type === 'postgres' ? 'PostgreSQL' : db.type }), null)
            }
            const php = x.php || {}
            const mem = sizeMB(php.memoryLimit)
            perf(mem >= 512 ? 'ok' : 'warn', t('PHP {v} ({s})', { v: php.version, s: php.sapi === 'fpm-fcgi' ? 'PHP-FPM' : php.sapi }),
                (php.memoryLimit === '-1' ? t('No memory limit.') : t('Memory limit {m}.', { m: php.memoryLimit })) + (mem >= 512 ? '' : ' ' + t('512 MB or more is recommended for large photos.')))
            if (php.opcache) {
                const o = php.opcache
                perf(o.enabled ? (o.restarts > 0 ? 'warn' : 'ok') : 'warn', t('OPcache'),
                    o.enabled ? t('On, {h}% hit rate, {u} used, {f} free.', { h: o.hitRate, u: bytes(o.memoryUsed), f: bytes(o.memoryFree) }) + (o.restarts > 0 ? ' ' + t('It ran out of memory {n} times: raise opcache.memory_consumption.', { n: o.restarts }) : '')
                        : t('Off. Turn it on in php.ini (opcache.enable=1).'))
            }
            if (php.fpm) {
                const f = php.fpm
                perf(f.maxChildrenReached > 0 ? 'warn' : 'ok', t('PHP-FPM'),
                    f.maxChildrenReached > 0
                        ? t('Hit its process limit {n} times since it started. Raise pm.max_children (50 or more) in the pool config.', { n: num(f.maxChildrenReached) })
                        : t('{a} of {n} processes busy; never hit its limit.', { a: f.active, n: f.total }))
            }
            const m = x.memcache
            perf(m.available && m.local ? 'ok' : 'warn', t('Memory cache'),
                m.available && m.local ? t('{c} keeps each user\'s photo list in memory.', { c: m.local.replace(/^OC\\Memcache\\/, '') }) + (m.distributed ? ' ' + t('Shared cache: {c}.', { c: m.distributed.replace(/^OC\\Memcache\\/, '') }) : '')
                    : t('Each page rebuilds the user\'s photo list, which is slow for big libraries. Install APCu and set memcache.local.'),
                m.available && m.local ? null : occ('config:system:set memcache.local --value="\\OC\\Memcache\\APCu"'))
            const cron = x.cron || {}
            perf(cron.mode === 'cron' ? 'ok' : 'warn', t('Background jobs'),
                cron.mode === 'cron' ? t('Cron, last ran {a}.', { a: ago(cron.lastRun) }) : t('Set to {m}: indexing only moves when someone has a page open. Switch to Cron in Basic settings.', { m: cron.mode }))

            // ---- Thumbnails
            const p = x.previews
            const thumbs = group(t('Thumbnails'), t('Made by Nextcloud\'s previews; tested here with real files, the same way the web server makes them.'))
            if (!p.enabled) {
                thumbs('warn', t('Previews are turned off'), t('No thumbnails anywhere.'), occ('config:system:set enable_previews --value=true --type=boolean'))
            } else {
                thumbs(p.jpeg ? 'ok' : 'warn', t('Photos (JPEG, PNG, WebP)'), p.jpeg ? t('On.') : t('The JPEG preview provider is off.'))
                const test = (p.tests || {})
                const heicFix = occ('config:system:get enabledPreviewProviders')
                if (!p.heic) {
                    thumbs('warn', t('iPhone photos (HEIC)'), t('Off. Add OC\\Preview\\HEIC to enabledPreviewProviders (check the current list first).'), heicFix)
                } else if (test.heic && !test.heic.ok) {
                    thumbs('warn', t('iPhone photos (HEIC): failing'), t('{f}: {e}', { f: test.heic.file, e: test.heic.error })
                        + ' ' + t('The web server\'s PHP can\'t read this photo. Check that php-imagick for this PHP version uses ImageMagick 7 with libheif, then restart PHP.'))
                } else if (test.heic) {
                    thumbs('ok', t('iPhone photos (HEIC)'), t('Working: {f} in {ms} ms.', { f: test.heic.file, ms: num(test.heic.ms) }))
                } else {
                    thumbs(p.heicSupported ? 'ok' : 'warn', t('iPhone photos (HEIC)'), p.heicSupported ? t('On (no HEIC photo to test with yet).') : t('On, but this PHP\'s Imagick can\'t read HEIC (needs libheif).'))
                }
                if (!p.movie) {
                    thumbs('warn', t('Videos'), t('Off: videos show an icon. Add OC\\Preview\\Movie to enabledPreviewProviders (check the current list first).'), heicFix)
                } else if (test.video && !test.video.ok) {
                    thumbs('warn', t('Videos: failing'), t('{f}: {e}', { f: test.video.file, e: test.video.error }) + ' ' + t('Usually ffmpeg isn\'t found by the web server: set preview_ffmpeg_path.'), occ('config:system:set preview_ffmpeg_path --value=/usr/bin/ffmpeg'))
                } else if (test.video) {
                    thumbs('ok', t('Videos'), t('Working: {f} in {ms} ms.', { f: test.video.file, ms: num(test.video.ms) }))
                } else {
                    thumbs(p.ffmpegForPreviews ? 'ok' : 'warn', t('Videos'), p.ffmpegForPreviews ? t('On.') : t('On, but ffmpeg wasn\'t found.'))
                }
                thumbs(p.maxMemory >= 512 ? 'ok' : 'warn', t('Preview memory'), t('Up to {m} MB per thumbnail.', { m: p.maxMemory }) + (p.maxMemory >= 512 ? '' : ' ' + t('48 MP iPhone photos need more: 512 MB is recommended.')),
                    p.maxMemory >= 512 ? null : occ('config:system:set preview_max_memory --value=512 --type=integer'))
                thumbs('info', t('Largest preview'), t('{x} × {y}. 2048 saves disk space with little visible difference; 4096 is sharper when zoomed in.', { x: p.maxX, y: p.maxY }))
                thumbs(php.imagick ? 'ok' : 'warn', t('Imagick in the web server\'s PHP'), php.imagick || t('Not installed: HEIC and TIFF won\'t get thumbnails.'))
            }

            // ---- Video
            const v = x.video
            const vid = group(t('Video playback'), t('Smaller streams made with ffmpeg when a video is played. Settings are on the right.'))
            if (!v.enabled) {
                vid('off', t('Video conversion is off'), t('Videos play as the original files.'))
            } else if (!v.exec) {
                vid('warn', t('Video conversion can\'t run'), t('PHP isn\'t allowed to start programs (exec and proc_open are disabled in php.ini).'))
            } else if (!v.ffmpeg) {
                vid('warn', t('ffmpeg not found'), t('Videos play as the original files. Install ffmpeg, or enter its path on the right.'), 'sudo apt install ffmpeg')
            } else {
                vid('ok', t('Video conversion is ready'),
                    t('ffmpeg {v} at {p}', { v: v.version || '', p: v.ffmpeg }) + ' · ' + t('{n} stored, {s} of {gb} GB', { n: num(v.copies), s: bytes(v.bytes), gb: num(v.budgetGb) })
                    + (v.running ? ' · ' + t('{n} converting now', { n: v.running }) : ''))
            }

            // ---- Apps
            const a = x.apps || {}
            const r = x.recognize
            const apps = group(t('Apps'), t('Other Nextcloud apps NextSync works with.'))
            apps(a.photos && a.photos.enabled ? 'ok' : 'warn', t('Photos'), a.photos && a.photos.enabled ? t('Albums are shared with it.') : t('Not enabled: NextSync uses its own albums. Enable Photos (it ships with Nextcloud) to share albums between both.'))
            if (!r.installed || !r.enabled) {
                apps('info', t('Recognize'), t('Not installed. People and Things stay empty until it is; it runs on this server.'))
            } else {
                apps(r.faces ? 'ok' : 'warn', t('Recognize {v}', { v: r.version || '' }),
                    [r.faces ? t('faces on') : t('faces off'), r.objects ? t('objects on') : t('objects off')].join(', ') + ' · ' + t('{p} people, {d} faces found', { p: num(r.people), d: num(r.detections) }))
            }
            apps(a.previewgenerator && a.previewgenerator.enabled ? 'ok' : 'info', t('Preview Generator'),
                a.previewgenerator && a.previewgenerator.enabled ? t('Thumbnails are made ahead of time.') : t('Optional: makes thumbnails ahead of time so the first scroll through a big library is fast.'))

            // ---- draw groups
            const box = $('#ns-groups')
            box.textContent = ''
            let warnings = 0
            for (const g of groups) {
                const sec = el('section', null, 'ns-group')
                const head = el('div', null, 'ns-group-head')
                head.appendChild(el('h4', g.title))
                const bad = g.items.filter((i) => i[0] === 'warn').length
                warnings += bad
                head.appendChild(el('span', bad ? t('{n} to look at', { n: bad }) : t('All good'), 'ns-group-state ' + (bad ? 'is-warn' : 'is-ok')))
                sec.appendChild(head)
                if (g.intro) sec.appendChild(el('p', g.intro, 'ns-muted ns-group-intro'))
                const list = el('ul', null, 'ns-checks')
                g.items.forEach(([state, h, d, fix]) => check(list, state, h, d, fix))
                sec.appendChild(list)
                box.appendChild(sec)
            }
            $('#ns-setup-summary').textContent = warnings ? t('{n} things to look at', { n: warnings }) : t('Everything looks good')
            const badge = root.querySelector('#ns-tab-setup .ns-tab-badge')
            badge.hidden = !warnings
            badge.textContent = warnings

            // ---- recommendations (overview)
            const rl = $('#ns-recs')
            rl.textContent = ''
            if (!recs.length) {
                const li = el('li', null, 'ns-rec ns-rec-ok')
                li.appendChild(el('strong', t('Everything looks good')))
                li.appendChild(el('span', t('Thumbnails, speed and video playback are set up.'), 'ns-muted'))
                rl.appendChild(li)
            } else {
                recs.slice(0, 5).forEach(([h, d]) => {
                    const li = el('li', null, 'ns-rec')
                    const b = el('button', null, 'ns-rec-btn')
                    b.type = 'button'
                    b.appendChild(el('strong', h))
                    if (d) b.appendChild(el('span', d, 'ns-muted'))
                    b.addEventListener('click', () => showTab('setup', true))
                    li.appendChild(b)
                    rl.appendChild(li)
                })
                if (recs.length > 5) {
                    const li = el('li', t('and {n} more on Server setup', { n: recs.length - 5 }), 'ns-muted')
                    rl.appendChild(li)
                }
            }

            // ---- Drive tab form
            const dv = x.drive || { mode: 'off', groups: [], available: [] }
            if (!$('#ns-drive-form').dataset.dirty) {
                root.querySelectorAll('input[name="ns-drive-mode"]').forEach((r) => { r.checked = r.value === dv.mode })
                const list = $('#ns-drive-group-list')
                list.textContent = ''
                ;(dv.available || []).forEach((g) => {
                    const label = document.createElement('label')
                    label.className = 'ns-radio'
                    const box = document.createElement('input')
                    box.type = 'checkbox'
                    box.value = g.id
                    box.checked = (dv.groups || []).includes(g.id)
                    const span = document.createElement('span')
                    span.textContent = g.name
                    label.append(box, ' ', span)
                    list.appendChild(label)
                })
                if (!(dv.available || []).length) list.appendChild(el('p', t('No groups on this server yet.'), 'ns-muted'))
                $('#ns-drive-groups').hidden = dv.mode !== 'groups'
            }

            // ---- map form
            const mp = x.map || { mode: 'osm' }
            if (!$('#ns-map-form').dataset.dirty) {
                root.querySelectorAll('input[name="ns-map-mode"]').forEach((r) => { r.checked = r.value === mp.mode })
                $('#ns-map-url').value = mp.mode === 'custom' ? (mp.url || '') : ''
                $('#ns-map-attr').value = mp.mode === 'custom' ? (mp.attribution || '') : ''
                $('#ns-map-custom').hidden = mp.mode !== 'custom'
                $('#ns-map-search').checked = !!mp.addressSearch
            }

            // ---- video form and usage
            if (!$('#ns-video-form').dataset.dirty) {
                $('#ns-video-on').checked = !!v.enabled
                $('#ns-video-gb').value = v.budgetGb
                $('#ns-video-path').value = v.path || ''
                $('#ns-video-path').placeholder = v.ffmpeg && !v.path ? t('Found: {p}', { p: v.ffmpeg }) : t('Found automatically')
            }
            $('#ns-video-usage').textContent = v.copies === 1
                ? t('1 converted video uses {s}.', { s: bytes(v.bytes) })
                : t('{n} converted videos use {s}.', { n: num(v.copies), s: bytes(v.bytes) })
            $('#ns-video-clear').disabled = !v.copies
            const u = x.usage
            const dl = $('#ns-usage')
            dl.textContent = ''
            ;[
                [u.albumsFrom === 'photos' ? t('Albums (shared with Photos)') : t('Albums'), num(u.albums) + (u.albumUsers ? ' · ' + t('by {n} users', { n: num(u.albumUsers) }) : '')],
                [t('Photos in albums'), num(u.albumPhotos)],
                [t('Shared with people'), num(u.sharedAlbums)],
                [t('Public links'), num(u.publicLinks)],
                [t('Date or place corrected'), num(u.corrected)],
                [t('Archived'), num(u.archived)],
            ].forEach(([k, val]) => {
                const row = el('div')
                row.appendChild(el('dt', k))
                row.appendChild(el('dd', val))
                dl.appendChild(row)
            })
        }
        async function loadSetup(test) {
            try { renderSetup(await call('setup' + (test ? '?test=1' : ''))) } catch (e) {
                $('#ns-groups').textContent = t('Could not check: {e}', { e: e.message })
            }
        }

        // ------------------------------------------------------------ tabs
        const tabs = Array.from(root.querySelectorAll('.ns-tab'))
        function showTab(name, focus) {
            if (!tabs.some((b) => b.dataset.tab === name)) name = 'overview'
            tabs.forEach((b) => {
                const on = b.dataset.tab === name
                b.setAttribute('aria-selected', String(on))
                b.tabIndex = on ? 0 : -1
                if (on && focus) b.focus()
            })
            root.querySelectorAll('.ns-panel').forEach((p) => { p.hidden = p.id !== 'ns-panel-' + name })
            try { history.replaceState(null, '', '#' + name) } catch (e) { /* ignore */ }
            if (name === 'library' && last) renderMap(last.location)
        }
        tabs.forEach((b, i) => {
            b.addEventListener('click', () => showTab(b.dataset.tab))
            b.addEventListener('keydown', (e) => {
                const d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0
                if (!d) return
                e.preventDefault()
                showTab(tabs[(i + d + tabs.length) % tabs.length].dataset.tab, true)
            })
        })
        showTab((location.hash || '').slice(1) || 'overview')

        function videoMsg(text, kind) {
            const m = $('#ns-video-msg')
            m.hidden = !text
            m.textContent = text || ''
            m.dataset.kind = kind || ''
        }
        $('#ns-video-form').addEventListener('input', () => { $('#ns-video-form').dataset.dirty = '1' })
        $('#ns-video-form').addEventListener('submit', async (ev) => {
            ev.preventDefault()
            const btn = $('#ns-video-save')
            btn.disabled = true
            try {
                const res = await fetch(url('video'), {
                    method: 'POST',
                    headers: { requesttoken: OC.requestToken, Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ enabled: $('#ns-video-on').checked, cacheGb: parseInt($('#ns-video-gb').value, 10) || 20, ffmpeg: $('#ns-video-path').value.trim() }),
                })
                const body = await res.json().catch(() => ({}))
                if (!res.ok) throw new Error(body.error || ('HTTP ' + res.status))
                delete $('#ns-video-form').dataset.dirty
                renderSetup(body)
                videoMsg(t('Saved.'), 'ok')
            } catch (e) {
                videoMsg(t('Not saved: {e}', { e: e.message }), 'error')
            }
            btn.disabled = false
        })
        $('#ns-drive-form').addEventListener('input', () => {
            $('#ns-drive-form').dataset.dirty = '1'
            const mode = (root.querySelector('input[name="ns-drive-mode"]:checked') || {}).value
            $('#ns-drive-groups').hidden = mode !== 'groups'
        })
        $('#ns-drive-form').addEventListener('submit', async (ev) => {
            ev.preventDefault()
            const msg = $('#ns-drive-msg')
            const mode = (root.querySelector('input[name="ns-drive-mode"]:checked') || {}).value || 'off'
            const groups = Array.from(root.querySelectorAll('#ns-drive-group-list input:checked')).map((b) => b.value)
            try {
                const res = await fetch(url('drive'), {
                    method: 'POST',
                    headers: { requesttoken: OC.requestToken, Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ mode, groups }),
                })
                const body = await res.json().catch(() => ({}))
                if (!res.ok) throw new Error(body.error || ('HTTP ' + res.status))
                delete $('#ns-drive-form').dataset.dirty
                renderSetup(body)
                msg.hidden = false; msg.dataset.kind = 'ok'; msg.textContent = t('Saved. Phones pick it up the next time the app is opened.')
            } catch (e) {
                msg.hidden = false; msg.dataset.kind = 'error'; msg.textContent = t('Not saved: {e}', { e: e.message })
            }
        })
        $('#ns-map-form').addEventListener('input', () => {
            $('#ns-map-form').dataset.dirty = '1'
            const mode = (root.querySelector('input[name="ns-map-mode"]:checked') || {}).value
            $('#ns-map-custom').hidden = mode !== 'custom'
        })
        $('#ns-map-form').addEventListener('submit', async (ev) => {
            ev.preventDefault()
            const msg = $('#ns-map-msg')
            const mode = (root.querySelector('input[name="ns-map-mode"]:checked') || {}).value || 'osm'
            try {
                const res = await fetch(url('map'), {
                    method: 'POST',
                    headers: { requesttoken: OC.requestToken, Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ mode, url: $('#ns-map-url').value.trim(), attribution: $('#ns-map-attr').value.trim(), addressSearch: $('#ns-map-search').checked }),
                })
                const body = await res.json().catch(() => ({}))
                if (!res.ok) throw new Error(body.error || ('HTTP ' + res.status))
                delete $('#ns-map-form').dataset.dirty
                renderSetup(body)
                msg.hidden = false; msg.dataset.kind = 'ok'; msg.textContent = t('Saved. Reload NextSync to see the new map.')
            } catch (e) {
                msg.hidden = false; msg.dataset.kind = 'error'; msg.textContent = t('Not saved: {e}', { e: e.message })
            }
        })
        $('#ns-video-clear').addEventListener('click', async () => {
            if (!window.confirm(t('Delete all converted video copies? They are made again the next time each video is played.'))) return
            try { renderSetup(await call('video/clear', 'POST')); videoMsg(t('Converted copies deleted.'), 'ok') } catch (e) { videoMsg(e.message, 'error') }
        })
        $('#ns-setup-refresh').addEventListener('click', () => loadSetup(true))

        refresh()
        loadSetup()
        loadUsers(false)
        setInterval(() => { if (!document.hidden) loadUsers(false) }, 60000)
        // Faster refresh while something is hashing, slower when idle.
        let timer
        const schedule = () => {
            clearTimeout(timer)
            const busy = $('#ns-now').classList.contains('ns-busy')
            timer = setTimeout(async () => {
                if (!running && !document.hidden) await refresh()
                schedule()
            }, busy ? 3000 : 15000)
        }
        schedule()
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init)
    else init()
})()
