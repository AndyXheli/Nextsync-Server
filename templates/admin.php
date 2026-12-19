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
        <div class="ns-head-actions">
            <button id="ns-run" class="button primary"><?php p($l->t('Hash now')); ?></button>
            <button id="ns-stop" class="button" hidden><?php p($l->t('Stop')); ?></button>
        </div>
    </header>

    <nav class="ns-tabs" role="tablist" aria-label="<?php p($l->t('NextSync settings')); ?>">
        <button type="button" role="tab" class="ns-tab" id="ns-tab-overview" aria-controls="ns-panel-overview" aria-selected="false" data-tab="overview"><?php p($l->t('Overview')); ?><span class="ns-tab-badge" hidden></span></button>
        <button type="button" role="tab" class="ns-tab" id="ns-tab-indexing" aria-controls="ns-panel-indexing" aria-selected="false" data-tab="indexing"><?php p($l->t('Indexing')); ?><span class="ns-tab-badge" hidden></span></button>
        <button type="button" role="tab" class="ns-tab" id="ns-tab-library" aria-controls="ns-panel-library" aria-selected="false" data-tab="library"><?php p($l->t('Library')); ?><span class="ns-tab-badge" hidden></span></button>
        <button type="button" role="tab" class="ns-tab" id="ns-tab-users" aria-controls="ns-panel-users" aria-selected="false" data-tab="users"><?php p($l->t('Users')); ?><span class="ns-tab-badge" hidden></span></button>
        <button type="button" role="tab" class="ns-tab" id="ns-tab-setup" aria-controls="ns-panel-setup" aria-selected="false" data-tab="setup"><?php p($l->t('Server setup')); ?><span class="ns-tab-badge" hidden></span></button>
    </nav>

    <!-- ============================================================ Overview -->
    <div class="ns-panel" role="tabpanel" id="ns-panel-overview" aria-labelledby="ns-tab-overview">
    <!-- What it's doing right now -->
    <div class="ns-now" id="ns-now" role="status" aria-live="polite">
        <span class="ns-dot" aria-hidden="true"></span>
        <div class="ns-now-text">
            <strong id="ns-now-title">–</strong>
            <span id="ns-now-detail" class="ns-muted"></span>
        </div>
        <div class="ns-now-progress">
            <div class="ns-progress" aria-hidden="true"><div class="ns-bar"></div></div>
            <span id="ns-progress-text" class="ns-muted"></span>
        </div>
    </div>


        <div class="ns-overview">
            <section class="ns-card ns-progress-card" aria-labelledby="ns-prog-h">
                <h4 id="ns-prog-h"><?php p($l->t('Indexing')); ?></h4>
                <ul class="ns-stages" id="ns-stages"></ul>
                <p class="ns-muted ns-stage-note" id="ns-stage-note"></p>
            </section>
            <section class="ns-card ns-recs-card" aria-labelledby="ns-recs-h">
                <h4 id="ns-recs-h"><?php p($l->t('Recommendations')); ?></h4>
                <ul class="ns-recs" id="ns-recs"><li class="ns-muted"><?php p($l->t('Checking…')); ?></li></ul>
            </section>
        </div>
    <!-- Totals -->
    <dl class="ns-figures">
        <div><dt><?php p($l->t('Photos')); ?></dt><dd data-k="photos">–</dd></div>
        <div><dt><?php p($l->t('Videos')); ?></dt><dd data-k="videos">–</dd></div>
        <div><dt><?php p($l->t('Data hashed')); ?></dt><dd data-k="bytes" data-fmt="bytes">–</dd></div>
        <div><dt><?php p($l->t('Waiting')); ?></dt><dd data-k="pending">–</dd></div>
        <div><dt><?php p($l->t('Duplicate copies')); ?></dt><dd data-k="duplicateExtra">–</dd></div>
        <div><dt><?php p($l->t('Duplicate space')); ?></dt><dd data-k="duplicateBytes" data-fmt="bytes">–</dd></div>
        <div><dt><?php p($l->t('Could not read')); ?></dt><dd><button type="button" class="ns-link" id="ns-failed-link" data-k="failed">–</button></dd></div>
    </dl>

    </div>

    <!-- ============================================================ Indexing -->
    <div class="ns-panel" role="tabpanel" id="ns-panel-indexing" aria-labelledby="ns-tab-indexing" hidden>
    <!-- Activity -->
    <section aria-labelledby="ns-act-h">
        <h3 id="ns-act-h"><?php p($l->t('Activity')); ?></h3>
        <div class="ns-activity">
            <dl class="ns-facts">
                <div><dt><?php p($l->t('Nextcloud cron last ran')); ?></dt><dd id="ns-cron">–</dd></div>
                <div><dt><?php p($l->t('Background job')); ?></dt><dd id="ns-job">–</dd></div>
                <div><dt><?php p($l->t('Last run that hashed files')); ?></dt><dd id="ns-last-run">–</dd></div>
                <div><dt><?php p($l->t('Last new upload hashed')); ?></dt><dd id="ns-last-upload">–</dd></div>
                <div><dt><?php p($l->t('Hashed in the last hour / 24 hours')); ?></dt><dd id="ns-rate">–</dd></div>
                <div><dt><?php p($l->t('Upload files queued')); ?></dt><dd data-k="uploadQueue">–</dd></div>
                <div><dt><?php p($l->t('Library table: users ready')); ?></dt><dd data-k="libraryUsers">–</dd></div>
                <div><dt><?php p($l->t('Library table: photos and videos')); ?></dt><dd data-k="libraryRows">–</dd></div>
                <div><dt><?php p($l->t('From uploads, confirming')); ?></dt><dd data-k="unverified">–</dd></div>
                <div><dt><?php p($l->t('Waiting for a location/date read')); ?></dt><dd data-k="exifPending">–</dd></div>
                <div><dt><?php p($l->t('Media feed change log')); ?></dt><dd id="ns-feed">–</dd></div>
            </dl>
            <div class="ns-table-wrap">
                <table class="ns-table ns-history">
                    <caption><?php p($l->t('Run history')); ?></caption>
                    <thead><tr>
                        <th scope="col"><?php p($l->t('When')); ?></th>
                        <th scope="col"><?php p($l->t('Started by')); ?></th>
                        <th scope="col"><?php p($l->t('Result')); ?></th>
                        <th scope="col" class="ns-num"><?php p($l->t('Took')); ?></th>
                    </tr></thead>
                    <tbody id="ns-history"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- Details -->
    <section class="ns-details">
        <details id="ns-recent-box">
            <summary><?php p($l->t('Recently hashed')); ?></summary>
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
            <p class="ns-muted"><?php p($l->t('Fix or remove these files, then use “Retry unreadable files” below. The same list is in occ nextsync:status --failed.')); ?></p>
        </details>
    </section>

        <section class="ns-maint">
            <div>
                <h3><?php p($l->t('Maintenance')); ?></h3>
                <p class="ns-muted"><?php p($l->t('Retry files that could not be read, or check everything: every photo and video is read again and any wrong fingerprint is corrected. Stored fingerprints stay in use while it runs, and it carries on in the background if you leave this page.')); ?></p>
            </div>
            <div class="ns-maint-actions">
                <button id="ns-retry" class="button"><?php p($l->t('Retry unreadable files')); ?></button>
                <button id="ns-full" class="button"><?php p($l->t('Check everything')); ?></button>
                <button id="ns-full-stop" class="button" hidden><?php p($l->t('Stop the check')); ?></button>
            </div>
        </section>
    </div>

    <!-- ============================================================ Library -->
    <div class="ns-panel" role="tabpanel" id="ns-panel-library" aria-labelledby="ns-tab-library" hidden>
    <!-- Where and when -->
    <section class="ns-where" aria-labelledby="ns-where-h">
        <div class="ns-section-head">
            <h3 id="ns-where-h"><?php p($l->t('Where and when')); ?></h3>
            <span class="ns-muted" id="ns-loc-age"></span>
            <button id="ns-loc-refresh" class="button ns-small"><?php p($l->t('Refresh')); ?></button>
        </div>
        <div class="ns-where-grid">
            <figure class="ns-map">
                <div class="ns-map-tools" role="group" aria-label="<?php p($l->t('Map view')); ?>">
                    <button class="ns-seg" data-view="fit" aria-pressed="true"><?php p($l->t('Your photos')); ?></button>
                    <button class="ns-seg" data-view="world" aria-pressed="false"><?php p($l->t('Whole world')); ?></button>
                </div>
                <svg id="ns-map" role="img" aria-label="<?php p($l->t('Map of where photos were taken')); ?>"></svg>
                <figcaption id="ns-map-caption" class="ns-muted"></figcaption>
                <div class="ns-years">
                    <h4><?php p($l->t('Photos by year taken')); ?></h4>
                    <div class="ns-year-chart" id="ns-years"></div>
                </div>
            </figure>
            <div class="ns-coverage">
                <div class="ns-cov">
                    <h4><?php p($l->t('Location')); ?></h4>
                    <div class="ns-stack" id="ns-gps-bar"></div>
                    <ul class="ns-legend" id="ns-gps-legend"></ul>
                    <details class="ns-why" id="ns-why-box" hidden>
                        <summary><?php p($l->t('Why some have no location')); ?></summary>
                        <ul id="ns-why"></ul>
                        <p class="ns-muted"><?php p($l->t('occ nextsync:status --location lists a random sample with the commands to check each file by hand.')); ?></p>
                    </details>
                </div>
                <div class="ns-cov">
                    <h4><?php p($l->t('Date taken')); ?></h4>
                    <div class="ns-stack" id="ns-date-bar"></div>
                    <ul class="ns-legend" id="ns-date-legend"></ul>
                </div>
                <div class="ns-cov">
                    <h4><?php p($l->t('Top places')); ?> <span class="ns-muted" id="ns-place-count"></span></h4>
                    <ol class="ns-places" id="ns-places"></ol>
                </div>
            </div>
        </div>
    </section>

        <section class="ns-maint">
            <div>
                <h3><?php p($l->t('Place names')); ?></h3>
                <p class="ns-muted"><?php p($l->t('Place names are looked up on this server. “Update place list” downloads the latest public town list from GeoNames (about 17 MB); nothing about your users or their photos is sent.')); ?></p>
                <p class="ns-credit ns-muted"><?php p($l->t('Place names: GeoNames (geonames.org), CC BY 4.0.')); ?> <span id="ns-places-info"></span></p>

            </div>
            <div class="ns-maint-actions">
                <button id="ns-places-update" class="button"><?php p($l->t('Update place list')); ?></button>
                <p id="ns-places-msg" class="ns-places-msg" role="status" aria-live="polite" hidden></p>
            </div>
        </section>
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
                <form class="ns-card" id="ns-video-form">
                    <h4><?php p($l->t('Video conversion')); ?></h4>
                    <p class="ns-muted"><?php p($l->t('When a video is played in the web app or the phone apps, ffmpeg makes a smaller stream (H.264, up to 1080p) so it starts quickly and doesn\'t stutter. Copies are kept for the next play and trimmed to the space below, least recently watched first.')); ?></p>
                    <label class="ns-switch">
                        <input type="checkbox" id="ns-video-on">
                        <span><?php p($l->t('Convert videos for smooth playback')); ?></span>
                    </label>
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
                <form class="ns-card" id="ns-drive-form">
                    <h4><?php p($l->t('Drive in the phone apps')); ?></h4>
                    <p class="ns-muted"><?php p($l->t('Adds a Drive tab to the NextSync phone apps: browse files, share them and edit documents. Everyone always has Photos. This only changes what the apps show; users can already reach their own files through WebDAV and the web interface.')); ?></p>
                    <label class="ns-radio"><input type="radio" name="ns-drive-mode" value="off"> <span><strong><?php p($l->t('Photos only')); ?></strong><br><small class="ns-muted"><?php p($l->t('Nobody sees the Drive tab.')); ?></small></span></label>
                    <label class="ns-radio"><input type="radio" name="ns-drive-mode" value="all"> <span><strong><?php p($l->t('Everyone')); ?></strong><br><small class="ns-muted"><?php p($l->t('Every user gets Photos and Drive.')); ?></small></span></label>
                    <label class="ns-radio"><input type="radio" name="ns-drive-mode" value="groups"> <span><strong><?php p($l->t('Only these groups')); ?></strong><br><small class="ns-muted"><?php p($l->t('Members of the groups you pick get Drive; everyone else has Photos only.')); ?></small></span></label>
                    <fieldset class="ns-drive-groups" id="ns-drive-groups" hidden>
                        <legend class="ns-muted"><?php p($l->t('Groups')); ?></legend>
                        <div id="ns-drive-group-list"></div>
                    </fieldset>
                    <p class="ns-muted"><small><?php p($l->t('Phones pick up a change the next time the app is opened.')); ?></small></p>
                    <div class="ns-card-actions"><button type="submit" class="button primary"><?php p($l->t('Save')); ?></button></div>
                    <p class="ns-form-msg" id="ns-drive-msg" role="status" aria-live="polite" hidden></p>
                </form>
                <form class="ns-card" id="ns-map-form">
                    <h4><?php p($l->t('Map')); ?></h4>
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
                </form>
                <div class="ns-card">
                    <h4><?php p($l->t('Web app use')); ?></h4>
                    <dl class="ns-usage" id="ns-usage"></dl>
                </div>
            </div>
        </div>
    </div>
</div>
