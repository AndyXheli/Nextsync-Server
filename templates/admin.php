<?php
/** @var \OCP\IL10N $l */
?>
<div id="nextsync-admin" class="section ns">
    <header class="ns-head">
        <div class="ns-brand">
            <img class="ns-logo" src="<?php p(image_path('nextsync', 'logo.svg')); ?>" alt="" width="48" height="48">
            <div>
            <h2><?php p($l->t('NextSync')); ?></h2>
            <p class="ns-lede"><?php p($l->t('Photos by date, albums, places and people for every user, and fingerprints so the NextSync phone apps know what is already backed up. Only each user\'s own folder; nothing leaves this server.')); ?></p>
            </div>
        </div>
    </header>

    <nav class="ns-tabs" role="tablist" aria-label="<?php p($l->t('NextSync settings')); ?>">
        <button type="button" role="tab" class="ns-tab" id="ns-tab-overview" aria-controls="ns-panel-overview" aria-selected="false" data-tab="overview"><?php p($l->t('Overview')); ?><span class="ns-tab-badge" hidden></span></button>
        <button type="button" role="tab" class="ns-tab" id="ns-tab-users" aria-controls="ns-panel-users" aria-selected="false" data-tab="users"><?php p($l->t('Users')); ?><span class="ns-tab-badge" hidden></span></button>
        <button type="button" role="tab" class="ns-tab" id="ns-tab-setup" aria-controls="ns-panel-setup" aria-selected="false" data-tab="setup"><?php p($l->t('Server setup')); ?><span class="ns-tab-badge" hidden></span></button>
    </nav>

    <!-- ============================================================ Overview -->
    <div class="ns-panel" role="tabpanel" id="ns-panel-overview" aria-labelledby="ns-tab-overview">
    <!-- Status, with every action in one menu -->
    <div class="ns-now" id="ns-now" role="status" aria-live="polite">
        <span class="ns-dot" aria-hidden="true"></span>
        <div class="ns-now-text">
            <strong id="ns-now-title">–</strong>
            <span id="ns-now-detail" class="ns-muted"></span>
            <div class="ns-now-progress">
                <div class="ns-progress" aria-hidden="true"><div class="ns-bar"></div></div>
                <span id="ns-progress-text" class="ns-muted"></span>
            </div>
        </div>
        <div class="ns-actions">
            <button type="button" class="button" id="ns-stop" hidden><?php p($l->t('Stop')); ?></button>
            <button type="button" class="button" id="ns-full-stop" hidden><?php p($l->t('Stop the check')); ?></button>
            <details class="ns-menu" id="ns-menu">
                <summary class="button"><?php p($l->t('Actions')); ?></summary>
                <div class="ns-menu-list" role="menu">
                    <button type="button" role="menuitem" id="ns-run"><strong><?php p($l->t('Fingerprint now')); ?></strong><small><?php p($l->t('Don\'t wait for the background job')); ?></small></button>
                    <button type="button" role="menuitem" id="ns-retry"><strong><?php p($l->t('Retry unreadable files')); ?> <span id="ns-retry-n"></span></strong><small><?php p($l->t('Try the files that could not be read again')); ?></small></button>
                    <button type="button" role="menuitem" id="ns-full"><strong><?php p($l->t('Check everything')); ?></strong><small><?php p($l->t('Read every photo and video again; takes a while')); ?></small></button>
                </div>
            </details>
        </div>
    </div>

        <div class="ns-overview">
            <section class="ns-card ns-recs-card" aria-labelledby="ns-recs-h">
                <h4 id="ns-recs-h"><?php p($l->t('Recommendations')); ?></h4>
                <ul class="ns-recs" id="ns-recs"><li class="ns-muted"><?php p($l->t('Checking…')); ?></li></ul>
            </section>
            <section class="ns-card" aria-labelledby="ns-lib-h">
                <h4 id="ns-lib-h"><?php p($l->t('Library')); ?></h4>
                <dl class="ns-figures">
                    <div><dt><?php p($l->t('Photos')); ?></dt><dd data-k="photos">–</dd></div>
                    <div><dt><?php p($l->t('Videos')); ?></dt><dd data-k="videos">–</dd></div>
                    <div><dt><?php p($l->t('Fingerprinted')); ?></dt><dd data-k="bytes" data-fmt="bytes">–</dd></div>
                    <div><dt><?php p($l->t('Duplicate copies')); ?></dt><dd data-k="duplicateExtra">–</dd></div>
                    <div><dt><?php p($l->t('Duplicate space')); ?></dt><dd data-k="duplicateBytes" data-fmt="bytes">–</dd></div>
                    <div><dt><?php p($l->t('Could not read')); ?></dt><dd><button type="button" class="ns-link" id="ns-failed-link" data-k="failed">–</button></dd></div>
                </dl>
            </section>
        </div>

        <section class="ns-card ns-apps-card" id="ns-apps" aria-labelledby="ns-apps-h">
            <div class="ns-apps-head">
                <div>
                    <h4 id="ns-apps-h"><?php p($l->t('Phone apps')); ?></h4>
                    <p class="ns-muted"><?php p($l->t('Show or print these for people setting up their phone. Scan with the phone’s camera.')); ?></p>
                </div>
                <button type="button" class="button" id="ns-apps-print"><?php p($l->t('Print')); ?></button>
            </div>
            <div class="ns-apps">
                <figure><a class="ns-apps-code" data-app="iphone" target="_blank" rel="noopener noreferrer"></a><figcaption>iPhone</figcaption></figure>
                <figure><a class="ns-apps-code" data-app="android" target="_blank" rel="noopener noreferrer"></a><figcaption>Android</figcaption></figure>
            </div>
        </section>

    <!-- Diagnostics: everything technical, closed by default -->
    <details class="ns-diag" id="ns-diag">
        <summary><strong><?php p($l->t('Diagnostics')); ?></strong> <span class="ns-muted"><?php p($l->t('For when something looks wrong')); ?></span></summary>
        <div class="ns-diag-body">
            <ul class="ns-stages" id="ns-stages"></ul>
            <p class="ns-muted ns-stage-note" id="ns-stage-note"></p>
            <dl class="ns-facts">
                <div><dt><?php p($l->t('Nextcloud cron last ran')); ?></dt><dd id="ns-cron">–</dd></div>
                <div><dt><?php p($l->t('Background job')); ?></dt><dd id="ns-job">–</dd></div>
                <div><dt><?php p($l->t('Last run that fingerprinted files')); ?></dt><dd id="ns-last-run">–</dd></div>
                <div><dt><?php p($l->t('Last new upload fingerprinted')); ?></dt><dd id="ns-last-upload">–</dd></div>
                <div><dt><?php p($l->t('Fingerprinted in the last hour / 24 hours')); ?></dt><dd id="ns-rate">–</dd></div>
                <div><dt><?php p($l->t('Waiting')); ?></dt><dd data-k="pending">–</dd></div>
                <div><dt><?php p($l->t('Upload files queued')); ?></dt><dd data-k="uploadQueue">–</dd></div>
                <div><dt><?php p($l->t('Library table: users ready')); ?></dt><dd data-k="libraryUsers">–</dd></div>
                <div><dt><?php p($l->t('Library table: photos and videos')); ?></dt><dd data-k="libraryRows">–</dd></div>
                <div><dt><?php p($l->t('From uploads, confirming')); ?></dt><dd data-k="unverified">–</dd></div>
                <div><dt><?php p($l->t('Waiting for a location/date read')); ?></dt><dd data-k="exifPending">–</dd></div>
                <div><dt><?php p($l->t('Phone change log')); ?></dt><dd id="ns-feed">–</dd></div>
            </dl>
            <details>
                <summary><?php p($l->t('Run history')); ?></summary>
                <div class="ns-table-wrap">
                    <table class="ns-table ns-history">
                        <thead><tr>
                            <th scope="col"><?php p($l->t('When')); ?></th>
                            <th scope="col"><?php p($l->t('Started by')); ?></th>
                            <th scope="col"><?php p($l->t('Result')); ?></th>
                            <th scope="col" class="ns-num"><?php p($l->t('Took')); ?></th>
                        </tr></thead>
                        <tbody id="ns-history"></tbody>
                    </table>
                </div>
            </details>
            <details id="ns-recent-box">
                <summary><?php p($l->t('Recently fingerprinted')); ?></summary>
                <div class="ns-table-wrap"><table class="ns-table"><tbody id="ns-recent"></tbody></table></div>
            </details>
            <details id="ns-dupes-box" hidden>
                <summary><?php p($l->t('Most duplicated files')); ?></summary>
                <div id="ns-dupes"></div>
            </details>
            <details id="ns-failed" hidden>
                <summary><?php p($l->t('Files that could not be read')); ?></summary>
                <div class="ns-table-wrap">
                    <table class="ns-table">
                        <thead><tr>
                            <th scope="col"><?php p($l->t('File')); ?></th>
                            <th scope="col"><?php p($l->t('On the server')); ?></th>
                            <th scope="col"><?php p($l->t('Why')); ?></th>
                            <th scope="col"><?php p($l->t('When')); ?></th>
                        </tr></thead>
                        <tbody id="ns-failed-rows"></tbody>
                    </table>
                </div>
                <p class="ns-muted"><?php p($l->t('Fix or remove these files, then use Actions → Retry unreadable files. The same list is in occ nextsync:status --failed.')); ?></p>
            </details>
        </div>
    </details>
    </div>

    <!-- ============================================================ Users -->
    <div class="ns-panel" role="tabpanel" id="ns-panel-users" aria-labelledby="ns-tab-users" hidden>
    <!-- Users -->
    <section aria-labelledby="ns-users-h">
        <div class="ns-section-head">
            <h3 id="ns-users-h"><?php p($l->t('Users')); ?></h3>
            <span class="ns-muted" id="ns-users-count"></span>
        </div>
        <div class="ns-ul-tools">
            <label class="ns-ul-search">
                <span class="hidden-visually"><?php p($l->t('Search users')); ?></span>
                <input type="search" id="ns-ul-q" placeholder="<?php p($l->t('Search name, email, group or organisation')); ?>" autocomplete="off">
            </label>
            <button type="button" class="button" id="ns-ul-csv"><?php p($l->t('Export CSV')); ?></button>
        </div>
        <div class="ns-chips" id="ns-ul-chips" role="group" aria-label="<?php p($l->t('Filter users')); ?>"></div>
        <div class="ns-ul">
            <div class="ns-ul-main">
                <div class="ns-table-wrap">
                    <table class="ns-table ns-ul-table">
                        <thead><tr>
                            <th scope="col" data-sort="name" aria-sort="ascending"><button type="button"><?php p($l->t('User')); ?></button></th>
                            <th scope="col" data-sort="ready"><button type="button"><?php p($l->t('Backup ready')); ?></button></th>
                            <th scope="col" data-sort="photos" class="ns-num"><button type="button"><?php p($l->t('Photos')); ?></button></th>
                            <th scope="col" data-sort="used" class="ns-num"><button type="button"><?php p($l->t('Storage')); ?></button></th>
                            <th scope="col" data-sort="login"><button type="button"><?php p($l->t('Last login')); ?></button></th>
                        </tr></thead>
                        <tbody id="ns-users"></tbody>
                    </table>
                </div>
                <div class="ns-ul-pager">
                    <span class="ns-muted" id="ns-ul-range"></span>
                    <span>
                        <button type="button" class="button ns-small" id="ns-ul-prev" aria-label="<?php p($l->t('Previous page')); ?>">‹</button>
                        <button type="button" class="button ns-small" id="ns-ul-next" aria-label="<?php p($l->t('Next page')); ?>">›</button>
                    </span>
                </div>
            </div>
            <aside class="ns-ul-panel" id="ns-ul-panel" aria-live="polite"></aside>
        </div>
    </section>

    </div>

    <!-- ============================================================ Server setup -->
    <div class="ns-panel" role="tabpanel" id="ns-panel-setup" aria-labelledby="ns-tab-setup" hidden>
        <div class="ns-section-head">
            <h3><?php p($l->t('Server setup')); ?></h3>
            <span class="ns-muted" id="ns-setup-summary"></span>
            <button id="ns-setup-refresh" class="button ns-small"><?php p($l->t('Check again')); ?></button>
        </div>
        <p class="ns-muted ns-setup-lede"><?php p($l->t('What NextSync uses on this server and how to make it faster. Items marked ! come with what to do; click a command to copy it.')); ?></p>
        <div class="ns-setup-grid">
            <div class="ns-groups" id="ns-groups"><p class="ns-muted"><?php p($l->t('Checking…')); ?></p></div>
            <div class="ns-setup-side">
                <div class="ns-groups" id="ns-groups-side"></div>
                <form class="ns-card" id="ns-video-form">
                    <h4><?php p($l->t('Video playback')); ?> <span class="ns-muted">· <?php p($l->t('Experimental')); ?></span></h4>
                    <p class="ns-muted"><?php p($l->t('When a video is played in the web app or the phone apps, ffmpeg makes a smaller stream (H.264, up to 1080p) so it starts quickly and doesn\'t stutter. Copies are kept for the next play and trimmed to the space below, least recently watched first.')); ?></p>
                    <p class="ns-muted"><?php p($l->t('Experimental, off by default. Converting 4K or HDR video uses a lot of CPU and can take longer than playing the original. When it\'s off, videos play as the original files.')); ?></p>
                    <label class="ns-switch">
                        <input type="checkbox" id="ns-video-on">
                        <span><?php p($l->t('Convert videos for smooth playback (experimental)')); ?></span>
                    </label>
                    <label class="ns-switch">
                        <input type="checkbox" id="ns-video-prepare">
                        <span><?php p($l->t('Get 4K videos ready in the background')); ?></span>
                    </label>
                    <p class="ns-muted"><?php p($l->t('4K videos then start right away the first time too. Keeps the processor busy for a while: the first round can take days on a big library.')); ?></p>
                    <label class="ns-field">
                        <span><?php p($l->t('Space for converted copies (GB)')); ?></span>
                        <input type="number" id="ns-video-gb" min="1" max="10000" step="1">
                    </label>
                    <label class="ns-field">
                        <span><?php p($l->t('ffmpeg program')); ?></span>
                        <input type="text" id="ns-video-path" placeholder="<?php p($l->t('Found automatically')); ?>" autocomplete="off" spellcheck="false">
                    </label>
                    <p class="ns-muted ns-video-usage" id="ns-video-usage"></p>
                    <div class="ns-card-actions">
                        <button type="submit" class="button primary" id="ns-video-save"><?php p($l->t('Save')); ?></button>
                        <button type="button" class="button" id="ns-video-clear"><?php p($l->t('Delete converted copies')); ?></button>
                    </div>
                    <p class="ns-form-msg" id="ns-video-msg" role="status" aria-live="polite" hidden></p>
                </form>
                <form class="ns-card" id="ns-map-form">
                    <h4><?php p($l->t('Map and places')); ?></h4>
                    <p class="ns-muted"><?php p($l->t('Where the Map page and the Change place window get their streets. Photo pins, photos and town search always come from this server.')); ?></p>
                    <label class="ns-radio"><input type="radio" name="ns-map-mode" value="osm"> <span><strong><?php p($l->t('OpenStreetMap')); ?></strong><br><small class="ns-muted"><?php p($l->t('Each browser loads the map pictures from openstreetmap.org, which sees the browser\'s address, the area shown and this server\'s name, never the photos. Their free server is meant for light use; for many users, use your own or a paid map server.')); ?></small></span></label>
                    <label class="ns-radio"><input type="radio" name="ns-map-mode" value="custom"> <span><strong><?php p($l->t('Your own map server')); ?></strong><br><small class="ns-muted"><?php p($l->t('A tile server address with {z}, {x} and {y}.')); ?></small></span></label>
                    <div class="ns-map-custom" id="ns-map-custom" hidden>
                        <label class="ns-field"><span><?php p($l->t('Address')); ?></span><input type="text" id="ns-map-url" placeholder="https://tiles.example.com/{z}/{x}/{y}.png" spellcheck="false" autocomplete="off"></label>
                        <label class="ns-field"><span><?php p($l->t('Credit shown on the map')); ?></span><input type="text" id="ns-map-attr" placeholder="© OpenStreetMap contributors" autocomplete="off"></label>
                    </div>
                    <label class="ns-radio"><input type="radio" name="ns-map-mode" value="outline"> <span><strong><?php p($l->t('Outline only')); ?></strong><br><small class="ns-muted"><?php p($l->t('Land outlines that ship with NextSync, no streets. Nothing is loaded from elsewhere.')); ?></small></span></label>
                    <label class="ns-radio"><input type="checkbox" id="ns-map-search"> <span><strong><?php p($l->t('Address search')); ?></strong><br><small class="ns-muted"><?php p($l->t('Lets Change place look up street addresses with OpenStreetMap (Nominatim). Only when someone presses search: OpenStreetMap gets what they typed and their browser\'s address. Town search always stays on this server.')); ?></small></span></label>
                    <div class="ns-card-actions"><button type="submit" class="button primary"><?php p($l->t('Save')); ?></button></div>
                    <p class="ns-form-msg" id="ns-map-msg" role="status" aria-live="polite" hidden></p>
                    <div class="ns-townlist">
                        <div>
                            <strong><?php p($l->t('Town list')); ?></strong>
                            <p class="ns-muted"><?php p($l->t('Place names are looked up on this server. Updating downloads the latest public town list from GeoNames (about 10 MB); nothing about your users or their photos is sent.')); ?></p>
                            <p class="ns-credit ns-muted"><?php p($l->t('Place names: GeoNames (geonames.org), CC BY 4.0.')); ?> <span id="ns-places-info"></span></p>
                        </div>
                        <button type="button" id="ns-places-update" class="button"><?php p($l->t('Update place list')); ?></button>
                        <p id="ns-places-stale" class="ns-places-msg" data-kind="warn" role="status" hidden></p>
                        <label class="ns-radio ns-places-auto"><input type="checkbox" id="ns-places-auto"> <span><strong><?php p($l->t('Update the place list automatically')); ?></strong><br><small class="ns-muted"><?php p($l->t('When the list is more than 6 months old, the server downloads the latest one from GeoNames by itself (once a day check, in the background).')); ?></small></span></label>
                        <p id="ns-places-msg" class="ns-places-msg" role="status" aria-live="polite" hidden></p>
                    </div>
                </form>
                <div class="ns-card">
                    <h4><?php p($l->t('How people use it')); ?></h4>
                    <dl class="ns-usage" id="ns-usage"></dl>
                </div>
            </div>
        </div>
    </div>
</div>
