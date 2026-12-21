# CTR/HMAC HLS Player

The maintained player implements the repository's custom `phpffmpeg-ctr-hmac-v2` object profile. V1 is intentionally unsupported because it requires per-segment JSON sidecars. V2 is not RFC 8216 AES-128, SAMPLE-AES, or DRM; playback requires this player.

## Build

Use Node 24 in Docker from the repository root:

```sh
docker run --rm -v "$PWD/player:/app" -w /app node:24-bookworm-slim sh -lc 'npm ci && npm run build'
```

Serve `dist/index.js` and `dist/v2-record-worker.js` together as JavaScript from the application's HTTPS origin, for example under `/player/`. Allow the module Worker in your Content Security Policy. The npm package is private; the example imports the built module directly. For a local package installation, import from `@php-ffmpeg/hls-ctr-player` and ensure your bundler also publishes the Worker.

## Browser integration

Use `<video controls playsinline></video>` without a `src`. Run this example in a module after the video element exists. Replace the endpoint paths with your application's authorized URLs. The same code plays either layout from the [PHP example](../README.md#package-encrypted-vod).

```js
import {
  HlsCtrPlayer,
  PlaybackProfile,
} from '/player/index.js';

if (!HlsCtrPlayer.isSupported()) throw new Error('V2 playback is unavailable');
const player = new HlsCtrPlayer(document.querySelector('video'), {
  // Omit initialVariant for automatic startup. Set manual: true to lock the level.
  initialVariant: { codec: 'h264', height: 720, manual: false },
  requestOptions({ url }) {
    return { credentials: new URL(url, location.href).origin === location.origin ? 'same-origin' : 'omit' };
  },
  onError({ source, code, fatal }) { console.warn(source, code, fatal); },
  onEvent(event) {
    if (event.type === 'level-switched') console.info(event.codec, event.height);
  },
});

await player.load({
  profile: PlaybackProfile.CTR_HMAC_V2,
  assetId: '42', // canonical decimal string; supports the full unsigned 64-bit range
  keyId: 7,
  keyUri: new URL('/api/video-key/42/7', location.origin).href,
  masterPlaylistUri: new URL('/vod/release-1/master.m3u8', location.origin).href,
  versionId: 'release-1',
});
// Use the native controls to start, or call await player.play() from a user gesture.
```

After the manifest loads, `player.getLevels()` returns the playable levels. Use `player.setLevel(index)` for a manual selection, `player.setLevel(-1)` for ABR and `player.seek(90)` to seek to 90 seconds. Read `player.getMetrics()` for buffering, recovery and failure counters. Call `player.destroy()` when unmounting the video. Handle rejected `load()` and `play()` promises separately from later `onError` events.

`load()` validates `PlaybackInfo`, fetches the key once, and only then asks hls.js for the master playlist. A key endpoint returns either exactly 32 raw bytes with `Content-Type: application/octet-stream`, or `application/json` containing `{"key":"<64 lowercase hex characters>"}`. The numeric `keyId` comes from `PlaybackInfo`; it need not be echoed by the key endpoint.

The player stores key bytes only in the player session, copies them to a Worker for object-scoped derivation, and clears the session reference on reload or destruction. Do not put key bytes in URLs, playlists, logs, or object paths. Signed segment query parameters are passed through as received and are not logged by the player.

`keyUri` and `masterPlaylistUri` must use HTTPS. Set `allowInsecureHttp: true` only for local development. The host application owns key authorization, playlist generation/signing, CDN authorization policy, CORS, and secret storage.

## HTTP delivery

- Authorize each URL: a signed master query is not inherited by child playlists, init or media. `requestOptions` receives `purpose` (`key`, `hls` or `segment`) and must return options synchronously. Restrict credentials and authorization headers to trusted origins.
- Keep media bytes unchanged. A single-file request for `Range: bytes=0-3993` must return `206`, `Content-Range: bytes 0-3993/TOTAL`, `Content-Length: 3994` and a strong quoted `ETag`. Replace `TOTAL` with the full object size. A full `200` response cannot satisfy a bounded range. Keep the ETag and total length stable across requests; disable compression for media.
- For cross-origin delivery, allow the application origin and GET requests. Handle OPTIONS for `Range`, `If-Range` and any custom headers. Expose `ETag`, `Content-Range`, `Content-Length` and `Content-Encoding`. Credentialed requests require an explicit allowed origin and `Access-Control-Allow-Credentials: true`.
- By default the player identifies an immutable object by origin and path, ignoring rotating signatures. If a query parameter selects a different object, supply `resolveMediaObjectId(url)` returning a stable nonempty string that includes that selector and excludes temporary credentials.

## PHP packaging

Pass the caller-owned asset ID, key ID, and 32-byte master key once as V2 `KeyMaterial`. Package the completed local VOD media playlists with one call so all renditions use the same asset key material:

```php
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\KeyMaterial;
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\MediaPlaylistPackager;

$keyMaterial = new KeyMaterial('42', 7, $applicationKeyService->get32ByteMasterKey(42));
$package = (new MediaPlaylistPackager())->packageRenditions([
    ['playlist' => '/work/clear/360p/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 360],
    ['playlist' => '/work/clear/720p/index.m3u8', 'videoCodec' => 'hevc', 'shortEdgePixels' => 720],
], '/work/published/video-release-1', 'release-1', $keyMaterial);
```

`packageRenditions()` retains multi-file output with a clear `EXT-X-MAP`. For one encrypted `stream.m4s` per rendition, call `packageSingleFileRenditions()` with the same arguments on 64-bit PHP. The first range holds the encrypted init (sequence 65535); media sequences are 0 through 65534. Both layouts use `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/` and require `hvc1` for HEVC. Build the master from `playlists[videoCodec][shortEdgePixels]` and sign URLs at delivery. Publish new immutable versions; existing output paths are rejected.

Run PHP inside the repository's Docker PHP service and mount source/output paths into that container. Never bake a master key into an image, command line, playlist, or report.

## Playback behavior and current limits

Call `HlsCtrPlayer.isSupported()` in a secure context. It checks MSE (including ManagedMediaSource), Web Crypto, Worker, BigInt, streaming Fetch and AbortController. Actual module Worker creation, script delivery and codec support are checked during loading. The ES2022 build targets modern browsers. Worker construction failure reports `PLAYER_RUNTIME_UNSUPPORTED`; script download errors use bounded network retries.

The Worker verifies each complete HMAC before decrypting. To avoid hls.js 1.7.3 multi-moof demux issues, `progressive: false` delivers a verified segment as a whole. The incomplete plaintext remainder after draining complete units is limited by `maxIncompleteMediaUnitBytes` (16 MiB, maximum 32 MiB). Whole-segment buffering has an independent `maxBufferedSegmentBytes` (64 MiB, maximum 128 MiB). Encrypted init has a separate 16 MiB limit. Overflow reports `PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED`. These are per-request budgets, not process memory limits.

`initialVariant: { codec: 'hevc', height: 720, manual: true }` selects a playable level before the first media load. Omit `manual` for ABR after startup. A missing match emits `initial-variant-unavailable` and leaves selection to hls.js. Call `setLevel(-1)` to return to automatic selection. `hlsConfig.startPosition` is in seconds. Size and FPS caps remain opt-in. hls.js can consult MediaCapabilities asynchronously, so an unsupported prediction can arrive after a request.

Both layouts default to `maxBufferLength: 16` seconds, `maxMaxBufferLength: 24` seconds, `maxBufferSize: 4_000_000` bytes and `backBufferLength: 30` seconds. These are targets subject to bitrate, segment boundaries and eviction. Override fields individually via `hlsConfig`, or restore the previous settings with `hlsConfig: { maxBufferLength: 30, maxMaxBufferLength: 600, maxBufferSize: 60_000_000, backBufferLength: Infinity }`.

Native errors report `PLAYER_MEDIA_ABORTED` (nonfatal), `PLAYER_MEDIA_NETWORK`, `PLAYER_MEDIA_DECODE` or `PLAYER_MEDIA_SOURCE_UNSUPPORTED`. Each `load()` allows one decode reset and, for HEVC, one fallback to available AVC levels. Each playing attempt has a 10-second deadline; pausing suspends it. Fallback releases a manual lock and reindexes levels: refresh `getLevels()` on `media-recovery` with `action: 'avc'`. Events include the original `manual`, codec, level and position. `media-recovered` requires progress and a new video frame where supported, with `timeupdate` as fallback. Player-lifetime counters include `nativeErrors`, `recoveryAttempts`, `recoveries` and `fatalErrors`. A terminal error is reported once per load.

The fragment loader applies `hlsConfig.fragLoadPolicy.default.maxTimeToFirstByteMs` until the first nonempty body chunk and `maxLoadTimeMs` across the entire load, including Range resumptions. Timeout signals `onTimeout` to hls.js; cancellation signals `onAbort`. Neither can be followed by success. Multi-file clear init must fit 16 MiB, match any declared length and contain complete `ftyp` and `moov` boxes. Media fragments require V2 in both layouts.

Cancellation only requires `AbortSignal.aborted`. A fragment timeout reports `source: 'segment'`, `code: 'PLAYER_SEGMENT_NETWORK_FAILED'` and `details: 'fragLoadTimeOut'` with the deadline that fired. A native `video.pause()` during decode-error handling keeps playback paused until explicitly resumed.

## Reproducing acceptance

From `player/`, use Node 24+, installed dependencies and HEVC-capable Chrome. Generate five clear renditions with `../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh INPUT LADDER`, then run `php ../experiments/hls-ctr-v2-acceptance/package-fixtures.php LADDER RELEASE single` or `multi` using separate fresh outputs. Use a short clip for natural completion and a 30-minute fixture for the runtime matrix. Use absolute release and report paths.

```sh
npm run build
npm run test:v2-recovery
V2_LARGE=1 npm run test:v2-loader
V2_LARGE=1 npm run test:v2-range
V2_MIXED_ROOT="$SHORT_RELEASE" npm run test:v2-mixed
V2_MIXED_ROOT="$RELEASE" V2_RUNTIME=all V2_MIXED_REPORT="$REPORT" npm run test:v2-mixed
```

`V2_RUNTIME` also accepts comma-separated cases. Run `seeks,seeks-legacy` or `memory,memory-legacy` separately on macOS/Linux with `ps` for renderer RSS, JS heap and post-destroy samples. The memory pair takes two full playthroughs. Reports contain request paths without signed query strings. Browser capability and FPS overrides are simulations.

For a real offset beyond 4 GiB, set `LADDER` to the same 30-minute clear ladder used for the single-file `RELEASE`, and `LARGE` to a fresh output path. Allow room for one temporary AVC rendition and the repeated encrypted output. The browser plays only the last repetition, with its original timestamps and adjusted media sequence.

```sh
V2_LARGE=1 php ../experiments/hls-ctr-v2-acceptance/package-fixtures.php "$LADDER" "$LARGE" large-cut
V2_RUNTIME=large-cut V2_LARGE_ROOT="$LARGE" V2_MIXED_ROOT="$RELEASE" V2_MIXED_REPORT="$REPORT" npm run test:v2-mixed
```

V2 worker and loader tests run with Node 24 in Docker. The loader resumes an interrupted encrypted object from the byte offset after the last fully authenticated record, using the original signed URI plus `Range` and `If-Range`; it validates a strong ETag, `Content-Range`, total object length, response length, and identity encoding, and allows at most three resume attempts. Docker Chromium acceptance has passed for real H.264 MSE playback, three-rendition switching, seeking, an injected short read with signed-URI Range resumption, and automatic ABR up/down switching under a shaped link. A V2 encrypted 720p HEVC sample also played to completion in Mac Chrome MCP, with all four segment objects authenticated; the Linux Chromium capability rejection is not representative of macOS Chrome. RustFS/CDN and physical Safari/iOS or Android device acceptance remain separate. The format does not provide DRM: an authorized browser can access decrypted media.
