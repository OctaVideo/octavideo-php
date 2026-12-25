# octavideo/octavideo-php

[![Packagist](https://img.shields.io/packagist/v/octavideo/octavideo-php)](https://packagist.org/packages/octavideo/octavideo-php)
[![PHP](https://img.shields.io/packagist/dependency-v/octavideo/octavideo-php/php)](https://www.php.net)
[![Docs](https://img.shields.io/badge/docs-docs.octavideo.tech-blue)](https://docs.octavideo.tech/developers/sdks)

The official PHP SDK for [OctaVideo](https://octavideo.tech). Play your videos securely on your own site with one-time playback passwords (OTPs), upload videos to your library from your server, and read their status. No dependencies beyond PHP's cURL and JSON extensions.

```sh
composer require octavideo/octavideo-php
```

**Contents:** [Requirements](#requirements) · [Quick start](#quick-start) · [API at a glance](#api-at-a-glance) · [Creating an OTP](#creating-an-otp) · [Uploading a video](#uploading-a-video) · [Your videos](#your-videos) · [Errors](#errors) · [Options](#options) · [Documentation](#documentation) · [Support](#support) · [License](#license)

## Requirements

- **PHP 8.1 or later,** with the curl and json extensions (both are in almost every PHP build).
- **On your server.** The API key must never reach a page or an app.
- **Your library's ID and API key:** in the [OctaVideo console](https://console.octavideo.tech), under API & embeds.

## Quick start

```php
use OctaVideo\OctaVideo;

$octa = new OctaVideo(
    (string) getenv('OCTAVIDEO_LIBRARY_ID'), // console → API & embeds
    (string) getenv('OCTAVIDEO_API_KEY'),    // ovk_…, from the same page
);

// Each time you serve the page, for the viewer who asked:
$otp = $octa->createOtp($videoId, watermark: $viewer->email);
$src = $octa->embedUrl($otp);
```

```php
<iframe src="<?= htmlspecialchars($src) ?>" style="border:0;width:100%;aspect-ratio:16/9"
  allow="encrypted-media; fullscreen" allowfullscreen></iframe>
```

> **Before you ship**
>
> - **Check the viewer first.** Your app decides who may watch what. Create the OTP only after that check.
> - **A fresh OTP every time.** Create one each time you serve the page, and don't cache that page.
> - **The key stays on your server.** Load it from the environment or a secret store, never from your repository.

The [PHP SDK guide](https://docs.octavideo.tech/developers/sdks/php) goes further, and the [tutorial](https://docs.octavideo.tech/developers/tutorial) builds a watch page and an upload script step by step.

## API at a glance

| Method | What it does |
| --- | --- |
| **Playback** | |
| createOtp($videoId, …) | Creates a playback OTP for one video and one viewer. |
| embedUrl($otp) | The player's address, with the OTP, for an iframe. |
| **Uploads** | |
| uploadFile($file, $title, …) | Uploads a file (a path or a stream) from start to finish: parts, retries, complete. |
| resumeUpload($videoId, $file) | Finishes a stopped upload: sends only the parts storage doesn't have yet. |
| createUpload($title, $sizeBytes) | Starts an upload: a new video, UPLOADING. |
| getPartUrls($videoId, $from, $to) | Signed addresses for up to 100 parts at a time. |
| getUploadProgress($videoId) | The parts storage has, and the ones it's missing. |
| completeUpload($videoId, $parts) | Hands the upload to OctaVideo, which encodes it. |
| abortUpload($videoId) | Cancels an upload. |
| startUpload($title, $sizeBytes) | For a browser upload: starts it, with every part's address. |
| continueUpload($videoId) | For a browser upload: fresh addresses for the parts still missing. |
| **Videos** | |
| getVideo($videoId) | One video, with its status (READY when it plays). |
| listVideos(…) | The library's videos, filtered and paged. |

Every parameter after the first ones is optional: pass it by name, as in `createOtp($videoId, ttl: 600)`. The answers are read-only objects (`PlaybackOtp`, `Video`, `VideoDetails`, `VideoList`, `Upload`, `UploadStart`…) that `json_encode` writes in camelCase, as the Node.js SDK does.

## Creating an OTP

```php
$otp = $octa->createOtp(
    $videoId,                    // a READY video in this library
    ttl: 600,                    // 30 to 3600 seconds (default 300); reusable until it expires
    watermark: $viewer->email,   // text drawn over the video for this viewer, up to 255 characters
    // ip binds playback to one viewer IP: not available yet (the API answers ip_binding_unavailable)
);

// $otp->otp, $otp->videoId, $otp->expiresAt (a DateTimeImmutable)

$src = $octa->embedUrl($otp);               // https://player.octavideo.tech/embed/{videoId}?otp={otp}
$same = $octa->embedUrl($videoId, $otp->otp); // the same URL, from the two strings
```

The API checks the values, not the package. A ttl of 10, or an ip that isn't an IP address, comes back as a validation error that names the field.

## Uploading a video

```php
use OctaVideo\Upload;
use OctaVideo\UploadProgressEvent;

$video = $octa->uploadFile(
    '/videos/lesson-1.mp4',
    'Lesson 1',                                         // 1 to 255 characters
    description: 'Optional, up to 5000 characters.',
    collectionId: $collectionId,                        // optional: a collection of this library
    onCreated: fn (Upload $upload) => saveVideoId($upload->id), // before any part: keep it, to resume or cancel later
    onProgress: fn (UploadProgressEvent $p) => print("{$p->uploadedBytes} of {$p->totalBytes} bytes\n"),
);

// $video->status is QUEUED: OctaVideo encodes it next. getVideo($video->id) says when it's READY.
```

uploadFile takes a path on disk or a seekable stream (`fopen($path, 'rb')`, which it leaves open), up to 5 GB. It starts the upload, sends the file in parts of 16 MiB, four at once over cURL, each retried, and then completes the upload. Each part is read from the file as it's sent, so memory stays small. The parts go straight to storage, at addresses the API signs: they carry the file's bytes and nothing else, never the key.

**Run uploads from the command line or a queue worker,** not in a web request: an upload takes as long as the file needs, and a web server stops a request after `max_execution_time` (often 30 seconds). The command line has no such limit.

### When an upload stops

If a part keeps failing, uploadFile throws an `UploadException`. It carries the video's ID, and `getPrevious()` says what went wrong. The parts already sent stay, so resumeUpload sends only the rest, from the same file:

```php
use OctaVideo\Exception\UploadException;

try {
    $octa->uploadFile($path, $title);
} catch (UploadException $e) {
    $octa->resumeUpload($e->videoId, $path); // or $octa->abortUpload($e->videoId)
}
```

To stop an upload yourself, throw from onProgress: uploadFile then throws an `UploadException` with your exception as its previous one, and the parts sent stay. resumeUpload continues it later, in another process too. It checks that the file has the size the upload declared. An upload that is already complete returns its video, and a cancelled one is a `ConflictException` with the code upload_closed.

| Upload option | Default | |
| --- | --- | --- |
| concurrency | 4 | Parts sent at once, 1 to 16. |
| partTimeout | 1800.0 (30 min) | Seconds one part may take, at most 3240 (54 minutes), since its address works for an hour. With the defaults, the uplink must carry 4 parts of 16 MiB in 30 minutes, about 0.3 Mbit/s: on a slower one, lower concurrency. |
| onProgress | | Called after each part storage accepted, with videoId, uploadedBytes, totalBytes, uploadedParts and totalParts. If it throws, the upload stops with an UploadException. Keep it quick: the parts in flight don't move while it runs. |
| onCreated | | uploadFile only: called once the video exists, before any part is sent. If it throws, uploadFile throws an UploadException with the video's ID. |

### Step by step

The same steps, one call each, for an uploader of your own:

```php
$upload = $octa->createUpload('Lesson 1', filesize($path));
// $upload->id, $upload->partSizeBytes, $upload->partCount: every part but the last is partSizeBytes long

for ($from = 1; $from <= $upload->partCount; $from += 100) {
    $to = min($from + 99, $upload->partCount); // at most 100 at once
    $urls = $octa->getPartUrls($upload->id, $from, $to);
    // PUT each part's bytes to its url, with no other header, and keep the ETag header storage answers with.
    // Each url works for one hour: ask for them just before you send.
}

$progress = $octa->getUploadProgress($upload->id); // what storage has, and $progress->missingParts
$video = $octa->completeUpload($upload->id, $parts); // [new CompletedPart($n, $etag), …], every one of them
// or: $octa->abortUpload($upload->id);
```

createUpload is retried only after a 429: each call creates a video, so after a timeout the video may exist already (listVideos with the status UPLOADING finds it). completeUpload and abortUpload are safe to repeat.

### Uploads from a browser

With [@octavideo/uploader](https://www.npmjs.com/package/@octavideo/uploader) in the page, your server needs two routes. The first starts the upload and answers with every part's URL; the page sends the parts straight to storage, then calls the second, which completes the upload:

```php
// POST /api/uploads: { title, sizeBytes }, or { videoId } for fresh URLs
$answer = isset($body['videoId'])
    ? $octa->continueUpload($body['videoId']) // check first that the video is this user's
    : $octa->startUpload($body['title'], $body['sizeBytes']);
echo json_encode($answer); // videoId, status, declaredSizeBytes, partSizeBytes, partCount, partUrls, uploadedParts

// POST /api/uploads/{videoId}/complete: { parts }, as the page sends them
$video = $octa->completeUpload($videoId, $body['parts']);
echo json_encode($video);
```

startUpload creates the upload and gets a URL for each of its parts (100 a call). Anyone who has one of these URLs can write that part, so don't log them: var_dump and print_r show them without their signature, but `url`, json_encode and var_export give them whole. continueUpload gives fresh URLs for the parts storage doesn't have yet, with the parts it has: the uploader asks for them when its URLs near their hour, and to resume an upload. Each URL works for one hour. Once the video exists, startUpload returns it even if some URLs can't be fetched (the API failing after the create): those are left out, and the uploader asks for them with continueUpload. That way the page always learns the video's ID. The [uploader's README](https://www.npmjs.com/package/@octavideo/uploader) shows the error answers it expects from your server.

## Your videos

```php
use OctaVideo\VideoStatus;

$video = $octa->getVideo($videoId);
// $video->status: UPLOADING, QUEUED, PROCESSING, READY or FAILED ($video->error says why)
// $video->durationSeconds, $video->renditions, $video->chapters
// $video->posterUrl: its cover, for your own pages (from 0.2.0)

$cursor = null;
do {
    $page = $octa->listVideos(status: VideoStatus::READY, perPage: 100, cursor: $cursor);
    foreach ($page->videos as $video) {
        echo "{$video->id} {$video->title}\n";
    }
    $cursor = $page->nextCursor; // null after the last page
} while ($cursor !== null);
```

listVideos also filters by q (part of the title, or a whole video ID), ids (up to 100) and collectionId ('none' for the videos in no collection), and pages by page or cursor. Each page has total and counts, the number of videos for each status. Cancelled uploads aren't listed, but getVideo still finds them, FAILED with the error CANCELLED.

posterUrl, on both calls, is the address of the video's cover: a JPEG that anyone with the address can open, with no OTP. It's null until the video is READY, and for a video with no cover. The address can change, so read it again rather than storing it.

## Errors

Every exception the SDK throws implements `OctaVideo\Exception\OctaVideoException`. An answer from the API is an `ApiException`, with:

- **status**: the HTTP status (also `getCode()`);
- **errorCode**: the API's own code (check it rather than the message);
- **fields**: the refused fields, for validation_failed;
- **body**: the answer as sent.

```php
use OctaVideo\Exception\ConflictException;

try {
    $otp = $octa->createOtp($videoId);
} catch (ConflictException $e) {
    if ($e->errorCode !== 'video_not_ready') {
        throw $e;
    }
    // show "still being prepared"
}
```

| Exception | Status | Codes you'll see |
| --- | --- | --- |
| BadRequestException | 400 | validation_failed, bad_body, ip_binding_unavailable, invalid_parts, upload_incomplete |
| AuthenticationException | 401 | invalid_api_key (a wrong key, or no such library), missing_token |
| PermissionDeniedException | 403 | |
| NotFoundException | 404 | video_not_found, collection_not_found |
| ConflictException | 409 | video_not_ready: still uploading or encoding; upload_closed: the upload is cancelled, failed or complete |
| RateLimitException | 429 | after the retries |
| InternalServerException | 5xx | after the retries for 502, 503 and 504 |
| ConnectionException, TimeoutException | none | no answer, after the retries |
| InvalidArgumentException | none | a value the SDK refused before sending anything |

An answer that isn't the API's JSON (a proxy's error page, say) has the code unexpected_response. Other statuses are a plain ApiException, such as 413 file_too_large when storage holds more than the upload declared.

Uploads add two:

- **StorageException**: storage refused a part, with its status, its errorCode (such as AccessDenied) and the partNumber.
- **UploadException**: an upload stopped, with its videoId; `getPrevious()` is the StorageException, ConnectionException or ApiException behind it.

Neither ever shows a part's address: it holds a signature.

## Options

```php
$octa = new OctaVideo($libraryId, $apiKey, timeout: 20.0, maxRetries: 3);
```

| Option | Default | |
| --- | --- | --- |
| libraryId | required | |
| apiKey | required | Never shown by var_dump, print_r, var_export or json_encode, nor in the SDK's exceptions. The client can't be serialized, since the key would go with it. |
| apiUrl | <https://api.octavideo.tech> | Plain http only for localhost, 127.0.0.1 or [::1] (a local stack); elsewhere the key would travel unencrypted. |
| playerUrl | <https://player.octavideo.tech> | Where embedUrl points. |
| timeout | 10.0 | Per attempt, the answer included, in seconds. |
| maxRetries | 2 | Retries after a network failure, a timeout, or a 429, 502, 503 or 504. Waits 0.5 s, then 1 s, and so on, or the answer's Retry-After (at most 30 s). Other errors aren't retried. |

Make one client and reuse it: it keeps its connection to the API open between calls. In a framework, register it as a shared service. A retried request can leave an extra unused OTP behind. It expires on its own.

On PHP 8.2 and later, the key is also hidden from the arguments a stack trace shows (`#[\SensitiveParameter]`). On PHP 8.1, the SDK's own exceptions don't show it either, but a `TypeError` for an argument of the wrong type (a string timeout, say) comes before the SDK's code runs, and its trace can. Keep `zend.exception_ignore_args` on in production, as php.ini-production sets it.

## Documentation

- [PHP SDK guide](https://docs.octavideo.tech/developers/sdks/php) and its [reference](https://docs.octavideo.tech/developers/sdks/php/reference)
- [Secure playback](https://docs.octavideo.tech/developers/secure-playback) and [Upload from your server](https://docs.octavideo.tech/developers/uploads)
- [Errors](https://docs.octavideo.tech/developers/errors): every code the API answers with
- [API reference](https://docs.octavideo.tech/api-reference)
- [Build it step by step](https://docs.octavideo.tech/developers/tutorial): a page that plays a protected video, and a script that uploads new ones

## Support

- Product and integration help: [support@octavideo.tech](mailto:support@octavideo.tech)
- Everything else: [help@octavideo.tech](mailto:help@octavideo.tech)
- Security issues: please report them privately, to [support@octavideo.tech](mailto:support@octavideo.tech) with "Security" in the subject.

Never send your API key, an OTP or an upload part's address in a message or an issue.

## License

Copyright © 2026 OctaVideo. All rights reserved. Use of this package is governed by the OctaVideo SDK License Agreement in its LICENSE file.
