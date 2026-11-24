(function () {
    'use strict'

    function init() {
        const root = document.getElementById('nextsync-admin')
        if (!root) return

        const url = (p) => OC.generateUrl('/apps/nextsync/admin/' + p)
        const $ = (sel) => root.querySelector(sel)
        const t = (s, vars) => (window.t ? window.t('nextsync', s, vars) : s.replace(/{(\w+)}/g, (_, k) => (vars || {})[k]))
        const SOURCES = {
            background: t('Background job'),
            admin: t('“Hash now” from this page'),
            occ: t('occ nextsync:hash'),
            upload: t('New upload'),
        }
        let running = false

        const num = (n) => Number(n || 0).toLocaleString()
        const files = (n) => num(n) + ' ' + (Number(n) === 1 ? t('file') : t('files'))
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
            if (text !== undefined) e.textContent = text
            if (cls) e.className = cls
            return e
        }

        async function call(path, method) {
            const res = await fetch(url(path), {
                method: method || 'GET',
                headers: { requesttoken: OC.requestToken, Accept: 'application/json' },
            })
            if (!res.ok) throw new Error('HTTP ' + res.status)
            return res.json()
        }

        function renderNow(s) {
            const now = s.activity && s.activity.now
            const box = $('#ns-now')
            box.classList.toggle('ns-busy', !!now || running)
            box.classList.toggle('ns-done', !now && !running && s.pending === 0)
            if (now) {
                const secs = Math.max(1, now.heartbeat - now.started)
                const rate = now.done / secs
                $('#ns-now-title').textContent = t('Hashing — {src}', { src: SOURCES[now.source] || now.source })
                const parts = [
                    now.current ? t('Current: {f}', { f: now.current }) : '',
                    t('{n} ({b}) this run', { n: files(now.done), b: bytes(now.bytes) }),
                    rate > 0 ? t('{r} files/s', { r: rate < 10 ? rate.toFixed(1) : Math.round(rate) }) : '',
                    rate > 0 && s.pending > 0 ? t('about {d} left', { d: duration(s.pending / rate) }) : '',
                    now.failed ? t('{n} unreadable', { n: num(now.failed) }) : '',
                ].filter(Boolean)
                $('#ns-now-detail').textContent = parts.join(' · ')
            } else if (running) {
                $('#ns-now-title').textContent = t('Starting…')
                $('#ns-now-detail').textContent = ''
            } else if (s.pending === 0) {
                $('#ns-now-title').textContent = t('Idle — everything is hashed')
                $('#ns-now-detail').textContent = t('New photos and videos are hashed automatically as they arrive.')
            } else {
                const next = s.backgroundJob.lastRun ? s.backgroundJob.lastRun + s.backgroundJob.interval : 0
                $('#ns-now-title').textContent = t('Idle — {n} waiting', { n: files(s.pending) })
                $('#ns-now-detail').textContent = next && next > Date.now() / 1000
                    ? t('The background job picks them up in about {d}, or click “Hash now”.', { d: duration(next - Date.now() / 1000) })
                    : t('The background job picks them up on its next run, or click “Hash now”.')
            }
        }

        function render(s) {
            root.querySelectorAll('[data-k]').forEach((e) => {
                const v = s[e.dataset.k]
                e.textContent = e.dataset.fmt === 'bytes' ? bytes(v) : num(v)
            })
            const total = s.hashed + s.pending
            const pct = total === 0 ? 100 : Math.floor((s.hashed / total) * 100)
            $('.ns-bar').style.width = pct + '%'
            $('#ns-progress-text').textContent = t('{pct}% — {h} of {total} photos and videos hashed', { pct, h: num(s.hashed), total: num(total) })
            renderNow(s)

            const job = s.backgroundJob
            $('#ns-job-last').textContent = job.lastRun ? ago(job.lastRun) + (job.lastDuration ? t(' (took {d})', { d: duration(job.lastDuration) }) : '') : t('not yet')
            const next = job.lastRun ? job.lastRun + job.interval : 0
            $('#ns-job-next').textContent = !next ? t('on the next cron run')
                : next <= Date.now() / 1000 ? t('due now (on the next cron run)')
                : t('in {d}', { d: duration(next - Date.now() / 1000) })

            const cron = s.cron || {}
            const cronAgo = cron.lastRun ? Date.now() / 1000 - cron.lastRun : Infinity
            $('#ns-cron').textContent = (cron.lastRun ? ago(cron.lastRun) : t('never'))
                + ' · ' + t('mode: {m}', { m: cron.mode || '?' })
                + (cron.mode !== 'cron' ? ' — ' + t('use “Cron” in Basic settings so jobs run reliably') : '')
                + (cron.mode === 'cron' && cronAgo > 900 ? ' — ' + t('cron has not run for a while, check the system crontab') : '')
            $('#ns-cron').classList.toggle('ns-warn', cron.mode !== 'cron' || cronAgo > 900)
            const feed = s.feed || {}
            $('#ns-feed').textContent = t('{n} changes kept', { n: num(feed.entries) })
                + (feed.oldest ? ' · ' + t('oldest {ago}', { ago: ago(feed.oldest) }) : '') + ' · ' + t('30-day retention')
            $('#ns-last-upload').textContent = s.activity && s.activity.lastUpload ? ago(s.activity.lastUpload) : t('none yet')

            const hist = $('#ns-history')
            hist.textContent = ''
            ;((s.activity && s.activity.history) || []).forEach((r) => {
                const tr = el('tr')
                const when = el('td', ago(r.finished)); when.title = new Date(r.finished * 1000).toLocaleString()
                tr.appendChild(when)
                tr.appendChild(el('td', SOURCES[r.source] || r.source))
                const worked = r.done + r.failed > 0
                tr.appendChild(el('td', worked
                    ? t('Hashed {n} ({b})', { n: files(r.done), b: bytes(r.bytes) }) + (r.failed ? t(', {n} unreadable', { n: num(r.failed) }) : '')
                    : (r.note || t('Nothing to hash')), worked ? '' : 'ns-muted'))
                tr.appendChild(el('td', duration(r.finished - r.started), 'ns-muted'))
                hist.appendChild(tr)
            })
            if (!hist.children.length) {
                const tr = el('tr'); tr.appendChild(el('td', t('No runs yet. The background job runs every 5 minutes when Nextcloud cron runs.'), 'ns-muted')); hist.appendChild(tr)
            }

            const last = s.activity && s.activity.last
            $('#ns-last-run').textContent = last
                ? t('{src}: {n} ({b}) in {d}, finished {ago}', {
                    src: SOURCES[last.source] || last.source, n: files(last.done), b: bytes(last.bytes),
                    d: duration(last.finished - last.started), ago: ago(last.finished),
                }) + (last.failed ? t(', {n} unreadable', { n: num(last.failed) }) : '')
                : t('none yet')

            const recent = $('#ns-recent')
            recent.textContent = ''
            ;(s.recent || []).forEach((r) => {
                const tr = el('tr')
                tr.appendChild(el('td', r.path, 'ns-path'))
                tr.appendChild(el('td', bytes(r.size), 'ns-muted'))
                tr.appendChild(el('td', ago(r.at), 'ns-muted'))
                const h = el('td', r.sha1.slice(0, 10) + '…', 'ns-hash')
                h.title = r.sha1
                tr.appendChild(h)
                recent.appendChild(tr)
            })
            if (!s.recent || !s.recent.length) {
                const tr = el('tr'); tr.appendChild(el('td', t('Nothing hashed yet.'), 'ns-muted')); recent.appendChild(tr)
            }

            const users = $('#ns-users')
            users.textContent = ''
            ;(s.users || []).forEach((u) => {
                const tr = el('tr')
                tr.appendChild(el('td', u.user || t('(shared storage, no owner)'), u.user ? '' : 'ns-muted'))
                tr.appendChild(el('td', num(u.photos)))
                tr.appendChild(el('td', num(u.videos)))
                tr.appendChild(el('td', bytes(u.bytes)))
                tr.appendChild(el('td', num(u.duplicates)))
                users.appendChild(tr)
            })
            if (!s.users || !s.users.length) {
                const tr = el('tr'); tr.appendChild(el('td', t('Nothing hashed yet.'), 'ns-muted')); users.appendChild(tr)
            }

            const dupes = $('#ns-dupes')
            dupes.textContent = ''
            ;(s.topDuplicates || []).forEach((d) => {
                const g = el('div', undefined, 'ns-dupe')
                const head = el('div', d.user + ' — ' + t('{n} copies', { n: d.count }) + ' · ', 'ns-dupe-head')
                const h = el('span', d.sha1.slice(0, 10) + '…', 'ns-hash'); h.title = d.sha1
                head.appendChild(h)
                g.appendChild(head)
                const ul = el('ul')
                d.files.forEach((f) => ul.appendChild(el('li', f.path + ' (' + bytes(f.size) + ')')))
                if (d.count > d.files.length) ul.appendChild(el('li', t('…and {n} more', { n: d.count - d.files.length }), 'ns-muted'))
                g.appendChild(ul)
                dupes.appendChild(g)
            })
            $('#ns-dupes-box').hidden = !(s.topDuplicates && s.topDuplicates.length)

            const failed = $('#ns-failed')
            const list = failed.querySelector('ul')
            list.textContent = ''
            ;(s.failedFiles || []).forEach((f) => list.appendChild(el('li', f.path)))
            failed.hidden = !(s.failedFiles && s.failedFiles.length)

            $('#ns-run').hidden = running
            $('#ns-stop').hidden = !running
            $('#ns-run').disabled = s.pending === 0
            $('#ns-retry').disabled = running || s.failed === 0
            $('#ns-reset').disabled = running
        }

        function fail(err) {
            running = false
            $('#ns-now-title').textContent = t('Something went wrong: {e}', { e: err.message })
            $('#ns-now-detail').textContent = ''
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
                while (running && s.pending > 0) {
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
        $('#ns-retry').addEventListener('click', async () => {
            try { render(await call('retry-failed', 'POST')) } catch (e) { fail(e) }
        })
        $('#ns-reset').addEventListener('click', async () => {
            if (!window.confirm(t('Forget all stored hashes and hash every photo and video again? This can take a long time on a big library.'))) return
            try { render(await call('reset', 'POST')) } catch (e) { fail(e) }
        })

        refresh()
        // Faster refresh while something is hashing in the background, slower when idle.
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
