<?php
/** @var \OCP\IL10N $l */
?>
<div id="nextsync-admin" class="section">
    <h2><?php p($l->t('NextSync photo hashes')); ?></h2>
    <p class="settings-hint">
        <?php p($l->t('Every photo and video gets a SHA-1 hash on the server, so the NextSync apps can tell what is already backed up without re-uploading. Hashes are kept per user: a user is only ever matched against their own files, never another user\'s or files shared with them. New files are hashed automatically; existing files are caught up by a background job every 5 minutes.')); ?>
    </p>

    <!-- Right now -->
    <div class="ns-now" id="ns-now">
        <span class="ns-dot"></span>
        <div class="ns-now-text">
            <strong id="ns-now-title">–</strong>
            <span id="ns-now-detail" class="ns-muted"></span>
        </div>
    </div>

    <div class="ns-progress" aria-hidden="true"><div class="ns-bar"></div></div>
    <p class="ns-line ns-muted" id="ns-progress-text"></p>

    <div class="ns-buttons">
        <button id="ns-run" class="button primary"><?php p($l->t('Hash now')); ?></button>
        <button id="ns-stop" class="button" hidden><?php p($l->t('Stop')); ?></button>
        <button id="ns-retry" class="button"><?php p($l->t('Retry unreadable files')); ?></button>
        <button id="ns-reset" class="button ns-danger"><?php p($l->t('Rehash everything')); ?></button>
    </div>

    <!-- Statistics -->
    <h3><?php p($l->t('Statistics')); ?></h3>
    <div class="ns-stats">
        <div class="ns-stat"><span class="ns-num" data-k="photos">–</span><span class="ns-label"><?php p($l->t('Photos hashed')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="videos">–</span><span class="ns-label"><?php p($l->t('Videos hashed')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="bytes" data-fmt="bytes">–</span><span class="ns-label"><?php p($l->t('Data hashed')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="pending">–</span><span class="ns-label"><?php p($l->t('Waiting')); ?></span></div>
        <div class="ns-stat" title="<?php p($l->t('Fingerprint sent by the NextSync app with the upload. Usable right away; the server confirms it on the next background run.')); ?>"><span class="ns-num" data-k="unverified">–</span><span class="ns-label"><?php p($l->t('From uploads, confirming')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="uploadQueue">–</span><span class="ns-label"><?php p($l->t('Upload jobs queued')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="failed">–</span><span class="ns-label"><?php p($l->t('Could not read')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="duplicateExtra">–</span><span class="ns-label"><?php p($l->t('Duplicate copies (within each user)')); ?></span></div>
        <div class="ns-stat"><span class="ns-num" data-k="duplicateBytes" data-fmt="bytes">–</span><span class="ns-label"><?php p($l->t('Space used by duplicates')); ?></span></div>
    </div>

    <table class="ns-table">
        <tr><th><?php p($l->t('Hashed in the last hour')); ?></th><td data-k="lastHour">–</td></tr>
        <tr><th><?php p($l->t('Hashed in the last 24 hours')); ?></th><td data-k="lastDay">–</td></tr>
        <tr><th><?php p($l->t('Nextcloud cron last ran')); ?></th><td id="ns-cron">–</td></tr>
        <tr><th><?php p($l->t('Background job last ran')); ?></th><td id="ns-job-last">–</td></tr>
        <tr><th><?php p($l->t('Background job next run')); ?></th><td id="ns-job-next">–</td></tr>
        <tr><th><?php p($l->t('Last run that hashed files')); ?></th><td id="ns-last-run">–</td></tr>
        <tr><th><?php p($l->t('Last new upload hashed')); ?></th><td id="ns-last-upload">–</td></tr>
        <tr><th><?php p($l->t('Media feed change log')); ?></th><td id="ns-feed">–</td></tr>
    </table>

    <h3><?php p($l->t('Run history')); ?></h3>
    <table class="ns-users ns-history">
        <thead><tr>
            <th><?php p($l->t('When')); ?></th>
            <th><?php p($l->t('Started by')); ?></th>
            <th><?php p($l->t('Result')); ?></th>
            <th><?php p($l->t('Took')); ?></th>
        </tr></thead>
        <tbody id="ns-history"></tbody>
    </table>

    <h3><?php p($l->t('Per user')); ?></h3>
    <table class="ns-users">
        <thead><tr>
            <th><?php p($l->t('User')); ?></th>
            <th><?php p($l->t('Photos')); ?></th>
            <th><?php p($l->t('Videos')); ?></th>
            <th><?php p($l->t('Data')); ?></th>
            <th><?php p($l->t('Duplicate copies')); ?></th>
        </tr></thead>
        <tbody id="ns-users"></tbody>
    </table>

    <details id="ns-recent-box" open>
        <summary><?php p($l->t('Recently hashed')); ?></summary>
        <table class="ns-list"><tbody id="ns-recent"></tbody></table>
    </details>

    <details id="ns-dupes-box" hidden>
        <summary><?php p($l->t('Most duplicated files')); ?></summary>
        <div id="ns-dupes"></div>
    </details>

    <details id="ns-failed" hidden>
        <summary><?php p($l->t('Files that could not be read')); ?></summary>
        <ul></ul>
    </details>
</div>
