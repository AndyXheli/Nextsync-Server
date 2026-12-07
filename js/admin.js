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
        function fact(label, value, cls) {
            const d = el('div', null, 'ns-count' + (cls ? ' ' + cls : ''))
            d.appendChild(el('dt', label))
            const dd = el('dd')
            if (value instanceof Node) dd.appendChild(value); else dd.textContent = value
            d.appendChild(dd)
            return d
        }

        function renderUsers(s) {
            const box = $('#ns-users')
            box.textContent = ''
            const loc = {}
            ;((s.location && s.location.users) || []).forEach((u) => { loc[u.user] = u })
            const users = s.users || []
            const enabled = users.filter((u) => u.user && u.enabled).length
            $('#ns-users-count').textContent = users.length
                ? t('{n} accounts, {e} enabled', { n: num(users.filter((u) => u.user).length), e: num(enabled) })
                : ''
            users.forEach((u) => {
                const l = loc[u.user] || { total: 0, gps: 0, date: 0 }
                const card = el('article', null, 'ns-person' + (u.user && !u.enabled ? ' ns-person-off' : ''))

                // Who: avatar, name, user id, email, role and organisation, groups.
                const head = el('header', null, 'ns-person-head')
                head.appendChild(avatar(u))
                const who = el('div', null, 'ns-who')
                const nameRow = el('div', null, 'ns-name-row')
                nameRow.appendChild(el('strong', u.user ? (u.name || u.user) : t('Shared storage (no owner)'), 'ns-name'))
                if (u.user) {
                    const st = u.deleted ? t('Deleted') : u.enabled ? t('Enabled') : t('Disabled')
                    nameRow.appendChild(el('span', st, 'ns-status ns-status-' + (u.deleted ? 'deleted' : u.enabled ? 'on' : 'off')))
                }
                who.appendChild(nameRow)
                if (u.user) {
                    const id = el('div', null, 'ns-id ns-muted')
                    if (u.name && u.name !== u.user) id.appendChild(el('span', u.user))
                    if (u.email) {
                        const a = el('a', u.email)
                        a.title = t('Email {name}', { name: u.name || u.user })
                        a.href = 'mailto:' + u.email
                        id.appendChild(a)
                    }
                    if (id.children.length) who.appendChild(id)
                }
                const work = [u.role, u.organisation].filter(Boolean)
                if (work.length) who.appendChild(el('div', work.length === 2 ? t('{role} at {org}', { role: u.role, org: u.organisation }) : work[0], 'ns-work'))
                if (u.groups && u.groups.length) {
                    const g = el('ul', null, 'ns-groups')
                    g.setAttribute('aria-label', t('Groups'))
                    u.groups.forEach((name) => g.appendChild(el('li', name)))
                    who.appendChild(g)
                }
                head.appendChild(who)
                card.appendChild(head)

                // Backup readiness.
                const ix = el('div', null, 'ns-ready')
                const tot = u.indexTotal || 0
                const pend = u.indexPending || 0
                ix.appendChild(el('span', t('Indexed for backup'), 'ns-label'))
                if (tot) {
                    ix.appendChild(meter(tot - pend, tot))
                    const note = pend === 0 ? t('Ready')
                        : (u.waitingSince ? t('{n} left, phone waiting, going first', { n: num(pend) }) : t('{n} left', { n: num(pend) }))
                    ix.appendChild(el('small', note, 'ns-index-note' + (pend === 0 ? ' ns-index-ready' : u.waitingSince ? ' ns-index-waiting' : '')))
                } else {
                    ix.appendChild(el('small', t('No photos or videos yet'), 'ns-index-note ns-muted'))
                }
                card.appendChild(ix)

                // Numbers.
                const facts = el('dl', null, 'ns-counts')
                facts.appendChild(fact(t('Photos'), num(u.photos)))
                facts.appendChild(fact(t('Videos'), num(u.videos)))
                facts.appendChild(fact(t('Media size'), bytes(u.bytes)))
                facts.appendChild(fact(t('Duplicates'), num(u.duplicates), u.duplicates ? 'ns-count-warn' : ''))
                card.appendChild(facts)

                if (l.total) {
                    const bars = el('div', null, 'ns-bars')
                    const row = (label, n) => { const r = el('div', null, 'ns-bar-row'); r.appendChild(el('span', label, 'ns-label')); r.appendChild(meter(n, l.total)); return r }
                    bars.appendChild(row(t('Location'), l.gps))
                    bars.appendChild(row(t('Date taken'), l.date))
                    card.appendChild(bars)
                }

                // Account: storage and last login, as on Nextcloud's Users page.
                if (u.user) {
                    const foot = el('footer', null, 'ns-person-foot')
                    const used = u.used || 0
                    const storage = el('div', null, 'ns-storage')
                    if (u.quota) {
                        const bar = el('span', null, 'ns-quota')
                        const fill = el('i'); fill.style.width = Math.min(100, (used / u.quota) * 100) + '%'
                        if (used / u.quota > 0.9) bar.classList.add('ns-quota-full')
                        bar.appendChild(fill); storage.appendChild(bar)
                        storage.appendChild(el('span', t('{used} of {quota}', { used: bytes(used), quota: bytes(u.quota) })))
                    } else {
                        storage.appendChild(el('span', t('{used} used, no limit', { used: bytes(used) })))
                    }
                    foot.appendChild(storage)
                    const seen = u.deleted ? '' : u.lastLogin ? t('Last login {when}', { when: when(u.lastLogin) }) : t('Never signed in')
                    const meta = el('div', seen, 'ns-muted')
                    if (u.backend && u.backend !== 'Database') meta.textContent += (seen ? ', ' : '') + u.backend
                    foot.appendChild(meta)
                    card.appendChild(foot)
                }
                box.appendChild(card)
            })
            if (!box.children.length) box.appendChild(el('p', t('No users.'), 'ns-muted'))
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

        // ------------------------------------------------------------ all
        function render(s) {
            last = s
            root.querySelectorAll('[data-k]').forEach((e) => {
                const v = s[e.dataset.k]
                e.textContent = e.dataset.fmt === 'bytes' ? bytes(v) : num(v)
            })
            renderNow(s)
            renderWhere(s)
            renderUsers(s)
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
        }

        $('#ns-run').addEventListener('click', runLoop)
        $('#ns-stop').addEventListener('click', () => {
            running = false
            $('#ns-now-title').textContent = t('Stopping after the current batch…')
        })
        $('#ns-failed-link').addEventListener('click', () => {
            const box = $('#ns-failed')
            if (box.hidden) return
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

        refresh()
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
