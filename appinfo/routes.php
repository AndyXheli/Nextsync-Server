<?php

declare(strict_types=1);

$id = ['id' => '\d+'];
$albumId = ['id' => 'p?\d+'];
$file = ['id' => 'p?\d+', 'fileId' => '\d+'];
$token = ['token' => '[A-Za-z0-9]{16,64}'];
$tokenFile = $token + ['fileId' => '\d+'];

return [
    'routes' => [
        // The web app (navigation entry) and public album links
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        ['name' => 'page#publicAlbum', 'url' => '/s/{token}', 'verb' => 'GET', 'requirements' => $token],

        // Admin settings page (admin-only: these controller methods have no #[NoAdminRequired])
        ['name' => 'admin#status', 'url' => '/admin/status', 'verb' => 'GET'],
        ['name' => 'admin#users', 'url' => '/admin/users', 'verb' => 'GET'],
        ['name' => 'admin#run', 'url' => '/admin/run', 'verb' => 'POST'],
        ['name' => 'admin#retryFailed', 'url' => '/admin/retry-failed', 'verb' => 'POST'],
        ['name' => 'admin#startFullCheck', 'url' => '/admin/full-check', 'verb' => 'POST'],
        ['name' => 'admin#stopFullCheck', 'url' => '/admin/full-check/stop', 'verb' => 'POST'],
        ['name' => 'admin#refreshLocation', 'url' => '/admin/location', 'verb' => 'POST'],
        ['name' => 'admin#updatePlaces', 'url' => '/admin/places', 'verb' => 'POST'],
        ['name' => 'admin#placesAuto', 'url' => '/admin/places/auto', 'verb' => 'POST'],
        ['name' => 'admin#setup', 'url' => '/admin/setup', 'verb' => 'GET'],
        ['name' => 'admin#saveVideo', 'url' => '/admin/video', 'verb' => 'POST'],
        ['name' => 'admin#clearVideo', 'url' => '/admin/video/clear', 'verb' => 'POST'],
        ['name' => 'admin#saveMap', 'url' => '/admin/map', 'verb' => 'POST'],

        // Smaller HLS copies of the user's own videos (web app and phones)
        ['name' => 'video#playlist', 'url' => '/video/{fileId}/index.m3u8', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+']],
        ['name' => 'video#segment', 'url' => '/video/{fileId}/{name}', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+', 'name' => 's\d{5}\.ts']],

        // Your own photos and videos by file id (Range supported)
        ['name' => 'media#ownFile', 'url' => '/file/{fileId}', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+']],
        // Photos in albums shared with you, and in public album links
        ['name' => 'media#albumPreview', 'url' => '/album/{id}/preview/{fileId}', 'verb' => 'GET', 'requirements' => $file],
        ['name' => 'media#albumFile', 'url' => '/album/{id}/file/{fileId}', 'verb' => 'GET', 'requirements' => $file],
        ['name' => 'media#publicAlbum', 'url' => '/s/{token}/album', 'verb' => 'GET', 'requirements' => $token],
        ['name' => 'media#publicDays', 'url' => '/s/{token}/days', 'verb' => 'GET', 'requirements' => $token],
        ['name' => 'media#publicPhotos', 'url' => '/s/{token}/photos', 'verb' => 'GET', 'requirements' => $token],
        ['name' => 'media#publicPreview', 'url' => '/s/{token}/preview/{fileId}', 'verb' => 'GET', 'requirements' => $tokenFile],
        ['name' => 'media#publicFile', 'url' => '/s/{token}/file/{fileId}', 'verb' => 'GET', 'requirements' => $tokenFile],
    ],
    // OCS routes: /ocs/v2.php/apps/nextsync/api/v1/...
    'ocs' => [
        ['name' => 'hash#status', 'url' => '/api/v1/status', 'verb' => 'GET'],
        ['name' => 'hash#check', 'url' => '/api/v1/check', 'verb' => 'POST'],
        ['name' => 'hash#index', 'url' => '/api/v1/index', 'verb' => 'GET'],
        ['name' => 'feed#media', 'url' => '/api/v1/media', 'verb' => 'GET'],

        // Library (web app; phones can use it too)
        ['name' => 'photos#days', 'url' => '/api/v1/photos/days', 'verb' => 'GET'],
        ['name' => 'photos#list', 'url' => '/api/v1/photos', 'verb' => 'GET'],
        ['name' => 'photos#items', 'url' => '/api/v1/photos/items', 'verb' => 'GET'],
        ['name' => 'photos#edit', 'url' => '/api/v1/photos/edit', 'verb' => 'POST'],
        ['name' => 'photos#favorite', 'url' => '/api/v1/photos/favorite', 'verb' => 'POST'],
        ['name' => 'photos#duplicates', 'url' => '/api/v1/duplicates', 'verb' => 'GET'],
        ['name' => 'client_log#report', 'url' => '/api/v1/client-error', 'verb' => 'POST'],
        ['name' => 'photos#archive', 'url' => '/api/v1/photos/archive', 'verb' => 'POST'],
        ['name' => 'photos#map', 'url' => '/api/v1/map', 'verb' => 'GET'],
        ['name' => 'photos#mapClusters', 'url' => '/api/v1/map/clusters', 'verb' => 'GET'],
        ['name' => 'photos#mapStart', 'url' => '/api/v1/map/start', 'verb' => 'GET'],
        ['name' => 'photos#folders', 'url' => '/api/v1/folders', 'verb' => 'GET'],
        ['name' => 'photos#people', 'url' => '/api/v1/people', 'verb' => 'GET'],
        ['name' => 'photos#renamePerson', 'url' => '/api/v1/people/{id}', 'verb' => 'PUT', 'requirements' => $id],
        ['name' => 'photos#personFaces', 'url' => '/api/v1/people/{id}/faces', 'verb' => 'GET', 'requirements' => $id],
        ['name' => 'photos#personCover', 'url' => '/api/v1/people/{id}/cover', 'verb' => 'PUT', 'requirements' => $id],
        ['name' => 'photos#personMerge', 'url' => '/api/v1/people/{id}/merge', 'verb' => 'POST', 'requirements' => $id],
        ['name' => 'photos#personRemove', 'url' => '/api/v1/people/{id}/remove', 'verb' => 'POST', 'requirements' => $id],
        ['name' => 'photos#tags', 'url' => '/api/v1/tags', 'verb' => 'GET'],
        ['name' => 'photos#places', 'url' => '/api/v1/places', 'verb' => 'GET'],
        ['name' => 'photos#placeSearch', 'url' => '/api/v1/places/search', 'verb' => 'GET'],
        // Memories: On this day, months, trips, Year in places (worked out on the server for all apps)
        ['name' => 'memories#current', 'url' => '/api/v1/memories', 'verb' => 'GET'],
        ['name' => 'memories#page', 'url' => '/api/v1/memories/page', 'verb' => 'GET'],
        ['name' => 'memories#years', 'url' => '/api/v1/memories/years', 'verb' => 'GET'],
        ['name' => 'memories#trips', 'url' => '/api/v1/memories/trips', 'verb' => 'GET'],
        ['name' => 'memories#trip', 'url' => '/api/v1/memories/trip/{start}', 'verb' => 'GET', 'requirements' => ['start' => '\\d{4}-\\d{2}-\\d{2}']],
        ['name' => 'memories#year', 'url' => '/api/v1/memories/year/{year}', 'verb' => 'GET', 'requirements' => ['year' => '\\d{4}']],
        ['name' => 'photos#search', 'url' => '/api/v1/search', 'verb' => 'GET'],
        ['name' => 'photos#timelineFolders', 'url' => '/api/v1/settings/timeline', 'verb' => 'GET'],
        ['name' => 'photos#setTimelineFolders', 'url' => '/api/v1/settings/timeline', 'verb' => 'PUT'],

        // Albums
        ['name' => 'album#index', 'url' => '/api/v1/albums', 'verb' => 'GET'],
        ['name' => 'album#create', 'url' => '/api/v1/albums', 'verb' => 'POST'],
        ['name' => 'album#items', 'url' => '/api/v1/albums/items', 'verb' => 'GET'],
        ['name' => 'album#show', 'url' => '/api/v1/albums/{id}', 'verb' => 'GET', 'requirements' => $albumId],
        ['name' => 'album#update', 'url' => '/api/v1/albums/{id}', 'verb' => 'PUT', 'requirements' => $id],
        ['name' => 'album#destroy', 'url' => '/api/v1/albums/{id}', 'verb' => 'DELETE', 'requirements' => $id],
        ['name' => 'album#addFiles', 'url' => '/api/v1/albums/{id}/files', 'verb' => 'POST', 'requirements' => $id],
        ['name' => 'album#removeFiles', 'url' => '/api/v1/albums/{id}/files/remove', 'verb' => 'POST', 'requirements' => $id],
        ['name' => 'album#setShares', 'url' => '/api/v1/albums/{id}/shares', 'verb' => 'PUT', 'requirements' => $id],
        ['name' => 'album#createLink', 'url' => '/api/v1/albums/{id}/link', 'verb' => 'POST', 'requirements' => $id],
        ['name' => 'album#deleteLink', 'url' => '/api/v1/albums/{id}/link', 'verb' => 'DELETE', 'requirements' => $id],

        // Smart albums: albums the server keeps filled with photos taken at chosen places
        ['name' => 'smart_album#index', 'url' => '/api/v1/smart-albums', 'verb' => 'GET'],
        ['name' => 'smart_album#create', 'url' => '/api/v1/smart-albums', 'verb' => 'POST'],
        ['name' => 'smart_album#destroy', 'url' => '/api/v1/smart-albums/{id}', 'verb' => 'DELETE', 'requirements' => $id],
    ],
];
