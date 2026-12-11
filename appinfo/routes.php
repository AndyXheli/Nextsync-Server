<?php

declare(strict_types=1);

// OCS routes: /ocs/v2.php/apps/nextsync/api/v1/...
return [
    // Admin settings page (admin-only: these controller methods have no #[NoAdminRequired]), and video streams
    'routes' => [
        ['name' => 'admin#status', 'url' => '/admin/status', 'verb' => 'GET'],
        ['name' => 'admin#users', 'url' => '/admin/users', 'verb' => 'GET'],
        ['name' => 'admin#run', 'url' => '/admin/run', 'verb' => 'POST'],
        ['name' => 'admin#retryFailed', 'url' => '/admin/retry-failed', 'verb' => 'POST'],
        ['name' => 'admin#startFullCheck', 'url' => '/admin/full-check', 'verb' => 'POST'],
        ['name' => 'admin#stopFullCheck', 'url' => '/admin/full-check/stop', 'verb' => 'POST'],
        ['name' => 'admin#refreshLocation', 'url' => '/admin/location', 'verb' => 'POST'],
        ['name' => 'admin#updatePlaces', 'url' => '/admin/places', 'verb' => 'POST'],
        // Phones: smaller HLS copies of the user's own videos (app password auth).
        ['name' => 'video#playlist', 'url' => '/video/{fileId}/index.m3u8', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+']],
        ['name' => 'video#segment', 'url' => '/video/{fileId}/{name}', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+', 'name' => 's\d{5}\.ts']],
    ],
    'ocs' => [
        ['name' => 'hash#status', 'url' => '/api/v1/status', 'verb' => 'GET'],
        ['name' => 'hash#check', 'url' => '/api/v1/check', 'verb' => 'POST'],
        ['name' => 'hash#index', 'url' => '/api/v1/index', 'verb' => 'GET'],
        ['name' => 'feed#media', 'url' => '/api/v1/media', 'verb' => 'GET'],
    ],
];
