# CTR/HMAC HLS Player

[实验性 V2 本地观测](LOCAL-QOE.md)默认关闭。须独立构建并部署匹配的播放器和 Worker。Composer 升级不更新浏览器资源。
[Experimental local V2 observations](LOCAL-QOE.md) default to off. Build and deploy matching player and Worker assets separately. A Composer upgrade does not refresh browser assets.

The maintained player implements the repository's custom `phpffmpeg-ctr-hmac-v2` object profile. V1 is intentionally unsupported because it requires per-segment JSON sidecars. V2 is not RFC 8216 AES-128, SAMPLE-AES, or DRM; playback requires this player.

## Motion previews

Keep a static cover in a focusable host and overlay a dedicated empty `<video hidden>` with `pointer-events: none`. Leave the video hidden until playback succeeds. Bind only when [F07](../README.md#motion-previews-unreleased) returned a clip.

```js
import { attachMotionPreview } from '@php-ffmpeg/hls-ctr-player';

const dispose = attachMotionPreview(host, video, async signal => {
  const response = await fetch(authorizedPreviewUrl, { signal, credentials: 'same-origin', cache: 'no-store' });
  if (!response.ok) throw new Error('Preview unavailable');
  return response.blob();
});
```

Authorize the bounded MP4 separately on every request. Hover or keyboard focus starts a muted loop. Touch and reduced motion retain the still. Denied loads and playback errors dispatch `motionpreviewerror` on the host. Call `dispose()` on authorization expiry, source changes and unmount. Run `npm run build` then `npm run test:motion` with Chrome and PHP dependencies installed.

## Seek previews

Use the JSON index from [Storyboard](../README.md#seek-previews-unreleased) with an existing horizontal seek bar and a dedicated preview canvas. Position the canvas in your controls with `pointer-events: none` and set `touch-action: pan-y` on a custom seek bar for horizontal dragging. The helper only renders previews; the host retains seeking and keyboard behavior.

```js
import { attachStoryboard } from '@php-ffmpeg/hls-ctr-player';

async function attachPreview(bar, canvas, versionId) {
  const base = `/private/previews/${encodeURIComponent(versionId)}/`;
  async function load(name, signal) {
    const response = await fetch(base + name, { signal, cache: 'no-store', credentials: 'same-origin' });
    if (!response.ok) throw Error('Preview unavailable');
    return response;
  }
  const index = await (await load('index.json')).json();
  return attachStoryboard(bar, canvas, index, async (name, signal) => (await load(name, signal)).blob(), 2);
}
```

Enforce access on the server for every request. Each binding caches two decoded sheets by default (1–8 configurable). Call the returned disposer on expiry, logout, source change or unmount to cancel loading and release cached images. Failed requests hide the canvas and dispatch `storyboarderror` on the bar. Requires Pointer Events and `createImageBitmap`. Run `npm run build` then `npm run test:storyboard` with Chrome, PHP dependencies and FFmpeg installed.

## Build

Use Node 24 in Docker from the repository root:

```sh
docker run --rm -v "$PWD/player:/app" -w /app node:24-bookworm-slim sh -lc 'npm ci && npm run build'
```

Serve `dist/index.js` and `dist/v2-record-worker.js` together as JavaScript from the application's HTTPS origin, for example under `/player/`. Allow the module Worker in your Content Security Policy. The npm package is private; the example imports the built module directly. For a local package installation, import from `@php-ffmpeg/hls-ctr-player` and ensure your bundler also publishes the Worker.

## External subtitles

Bind the authorized [F11 track metadata](../README.md#external-subtitles-unreleased) to the video. The host provides the language menu and decides whether the selected audio calls for a forced track. `sdh` tracks use the browser's `captions` kind. Start with subtitles off.

```js
import { attachSubtitles } from '@php-ffmpeg/hls-ctr-player';

const subtitles = attachSubtitles(video, tracks, async (id, signal) => {
  const response = await fetch(authorizedUrls.get(id), { signal, credentials: 'same-origin', cache: 'no-store' });
  if (!response.ok) throw new Error('Subtitle unavailable');
  return response.text();
});
await subtitles.select('zh');
// On switching off:
await subtitles.select(null);
// On logout, version change or unmount:
subtitles.dispose();
```

Serve only the converter's WebVTT for that ID and version. Allow `blob:` in `media-src`. Selecting a new track immediately clears this binding's previous track. A denied load or cue count mismatch rejects the selection and leaves video playback intact. Cancelled selections resolve without displaying stale text. Run `npm run build` and `npm run test:subtitles` with PHP, FFmpeg and Chrome installed.

## Experimental VOD playback

Run `npm pack` in `player/` after `npm ci`. Install the resulting local archive in the consumer with `npm install ./php-ffmpeg-hls-ctr-player-0.1.0.tgz hls.js@1.7.3`. The private package keeps V2 at the root. The experimental profile awaits independent review and has no production compatibility guarantee.

```js
import Hls from 'hls.js';
import { createUmpPlayback } from '@php-ffmpeg/hls-ctr-player/experimental';

const player = createUmpPlayback(Hls, video, {
  allowedOrigins: [location.origin],
  authorize: ({ releaseId, renewal, signal }) => fetchTrustedGrant(releaseId, renewal, signal),
  onError: handlePlaybackError,
});
await player.replace(releaseId);
await video.play();
```

Supply a fresh authenticated `UmpGrant` (see `dist/experimental.d.ts`) for each request. Include every trusted media, key, descriptor and playlist origin. `replace()` attaches a source; wait for playback before selecting from `player.selection`. Use `selectAudio(index)` and `selectLevel(index)` with zero-based indices, or `selectLevel(-1)` for ABR. `await player.renew()` rebuilds playback with the same selection, position and play intent; expect a possible pause. `replace()` resets preferences. Call `revoke()` to stop and `dispose()` on teardown to release the element.

Serve `experimental.js` and `ump-record-worker.js` together as HTTPS JavaScript on the page origin with CSP permitting module Workers. `umpWorkerUrl()` resolves relative to the module. When bundling, emit the `@php-ffmpeg/hls-ctr-player/experimental/worker` asset separately and pass its trusted URL as `workerUrl` if relocated. The lower-level `createUmpPlugin` takes `workerUrl` in its grant and leaves hls.js teardown to the caller. Run `npm run test:ump-package` with local PHP, FFmpeg and Chrome to exercise the installed archive offline.

After `npm run build`, run `tsc -p test/tsconfig.ump.json` from `player/` with TypeScript 5.9.3 to check both public entry points. The compiler is an optional development tool. `npm run test:ump-protection` covers the PHP/JS vectors, Loader budgets and session cleanup. The experimental Loader rejects declared init ranges above 1 MiB and media ranges above 64 MiB before loading. These limits do not bound total browser memory.

Keep keys, grants and signed URLs out of diagnostics. Key response chunks are cleared after copying; the 32-byte buffer transfers to the Worker or is cleared on failure. Dispose the player when finished. Worker termination cannot guarantee erasure of browser or OS copies.

Installed-package checks from `player/` (run sequentially because `prepack` rebuilds `dist/`):

```sh
npm run test:ump-package -- --cycles
npm run test:ump-package -- --cycles --full
npm run test:ump-package -- --network
npm run test:ump-package -- --stress
npm run test:ump-package -- --jitter
npm run test:ump-package -- --endurance
npm run test:ump-package -- --endurance --full
```

These cover two simultaneous controllers across 50 or 630 generations, 14 loopback HTTP failures, expiry during initialization, offline seeking, renewal cancellation, jitter during ABR and 26.36 or 7202.36 seconds of normal-speed playback through the plugin. Heap samples cover the page only. Device timestamps cannot establish physical speaker-to-screen synchronization.

Run `node test/vod-benchmark.mjs` for a local 1080p and 2160p FFmpeg comparison on POSIX with `ps`. It compares shared decoding, highest-rendition isolation with file or memory staging, and independent processes. It checks track indexes and receipts, times first delivery per track, samples concurrent child RSS and measures logical sink reads and writes. `memoryEligibleBytes` is calculated from unit lengths, not physical disk counters. See the [SDK settings and measurements](../doc/specs/SDD-20261222-vod-sdk-review.md).

Run `node test/vod-benchmark.mjs --copy` to compare strict stream copy and re-encoding of the same H.264 and mono AAC input at 1080p and 2160p for 60.36 s. Add `--long` for a low-motion 180p input of 7202.36 s instead. `--copy --full` uses that duration at both high resolutions; allow several hours and at least 20 GiB of temporary disk. These modes verify per-track presentation durations and delivery receipts. Encoded bytes can differ.

Run `node test/vod-benchmark.mjs --copy --hd-long` for copy alone at 1080p and 2160p over 7202.36 s. It loops a single 80-frame H.264 GOP with a continuous AAC track. Allow 20 GiB of temporary disk. The `--copy` and `--copy-hevc` browser fixtures use measured master playlist rates and overlap strict packet preflight with protected FFmpeg startup.

Run `npm run test:vod-long` for a 32.36 s smoke test or `npm run test:vod-long -- --full` for 7202.36 s of synthetic input. This accelerated four-track transcode requires PHP with `exec`, FFmpeg with ALAC and libx264, FFprobe, `ps` and local temporary disk space. It checks backpressure, receipts, playlist durations, JS authentication and full FFmpeg decoding. It uses no browser or object store. The installed browser endurance run above is separate.

Add `--recover` to interrupt after 3 and 8 sealed media objects (3 and 4000 with `--full`), reject a wrong key and finish in a new PHP process without overwriting confirmed objects. The [recovery journal](../src/FFMpeg/Format/Hls/Vod/RecoveryJournal.php) requires trusted records and an independently committed count. FFmpeg replays the prefix from the beginning. Run `npm run test:vod-transcode -- --recover` for headless Chrome playback after killing the fixture's FFmpeg child and restarting with a fresh sink. This requires POSIX PHP, `exec`, `ps`, software encoding and HEVC MSE.

Replace `--recover` with `--resume` in either test for `resumeEncoding: true`. This skips most prefix encoding after frame-rate conversion and audio resampling. Source decoding and checkpoint readback still start at the beginning. New bytes can differ after restart. Run `npm run test:ump-rustfs -- --resume` with the optional RustFS test dependencies for a browser-free interruption between upload and journal commit.

`npm run test:vod-long -- --seek` enables both `resumeEncoding` and `seekVideo` for the isolated highest rendition. Add `--full` for the two-hour source and `--compare` to run a control from the same checkpoint without input seeking first. Use only trusted, accurately seekable sources. Shared audio and copy processes still decode or replay from the beginning. On supported Macs run `npm run test:vod-transcode -- --resume --videotoolbox-pipeline` for hardware restart.

RustFS `--resume` also tests [MultipartSink::resume](../examples/vod/MultipartSink.php) with an exclusively reattached upload and identical staged bytes. `npm run test:ump-rustfs -- --hd-resume` adds uploader termination after the first 16 MiB part to `--hd-play`; add `--full` for both two-hour inputs. The coordinator and transcoder stay alive. A fresh encryption run cannot reproduce that upload's ciphertext.

Run `node test/vod-benchmark.mjs --overlap` alone for a 60.36 s mixed job at each HD resolution. It copies H.264 and AAC and encodes 360p. Each input runs serial, overlapped, overlapped, serial with identical track indexes and receipts required across all four runs.

The optional RustFS test modes `--large`, `--hd` and `--faults` run without browsers. Reserve over 5 GiB locally and sufficient Docker disk space for a separate 4 GiB object and multipart staging before using `--large`.

With the [test-only AWS dependencies](../doc/specs/SDD-20261222-vod-sdk-review.md) available via `NODE_PATH`, run `npm run test:ump-rustfs -- --hd` for 32.36 s or add `--full` for 7202.36 s at both resolutions. Allow 20 GiB locally and additional Docker space for a 15.5 GB object and multipart staging. The isolated test uses 16 MiB parts, reads back SHA-256 receipts, then streams both tracks again to authenticate and decrypt every unit. The full run also compares independent HTTP ranges crossing multiples of 4 GiB. Delivery timing excludes source generation and the second pass.

Run `npm run test:ump-rustfs -- --hd-play` with the same dependencies and storage, plus space for a 360p encode. Add `--full` for 7202.36 s sources. Headless Chrome reads signed RustFS ranges directly, seeks to the opening, crossing fragments, six seeded positions and the tail, then plays to the end. The raw plugin pass waits for a buffered fragment after switching. A separate `createUmpPlayback` pass switches and seeks together while paused, then renews at each crossing (once on short sources). Renewal changes the key URL and reuses valid signed media URLs. Both passes sample playback.

`npm run test:ump-package -- --stress` includes ten bursts of ten seeks, changing audio and video selections during each burst. It checks the final rendered height, frame timestamp and selected tracks per burst.

Additional isolated RustFS modes use the same `NODE_PATH` and disk setup. Use one mode per run; add `--hevc` for HEVC instead of H.264. They use synthetic repeated closed GOPs and a continuous mono AAC track.

- `npm run test:ump-rustfs -- --hd-abr` exercises native hls.js adaptation across 360p, 720p, 1080p and 2160p under Chrome network shaping, then locks 1080p and restores automatic selection.
- `npm run test:ump-rustfs -- --hd-drop` drops from 30 to 1 Mbps, checks emergency cancellation, seeks offline and restores connectivity after a failed media request.
- `npm run test:ump-rustfs -- --soak` plays 2160p at normal speed for 32.36 s. Add `--full` for 7202.36 s plus generation, upload and verification. Chrome samples page and Worker heaps, backing storage, process RSS and CPU, and buffered spans every five seconds.
- `npm run test:ump-rustfs -- --safari-hd` checks the four-level ladder on macOS Safari. `--safari-seek` runs the two-resolution seek and renewal checks; add `--full` for large offsets. These modes use `open -g` and require background muted playback to be allowed. They leave the test tabs open.

### Experimental HTTP delivery checklist

Use this checklist for `./experimental` with hls.js 1.7.3. The [V2 delivery options](#http-delivery) belong to the root entry point.

- Publish only after checking all media and descriptor receipts. Keep `MediaIndex`, the descriptor revision and the delivery metadata for the same immutable release together. Issue **each** playlist, key, descriptor and media URL explicitly. Use HTTPS outside loopback and avoid redirects. Bind each playlist's final UTF-8 text to its absolute URL with a base64 SHA-256 digest in the trusted grant. Recompute digests when URLs in the text change.
- Serve the 32-byte binary key and the encrypted descriptor (42 bytes to 4 MiB) with `200`. Keep keys out of shared caches. The Worker verifies the declared release and revision. Do not substitute a different release on renewal.
- Preserve ciphertext, offsets, total size and a strong quoted ETag. For offset `s` and length `n`, return `206` with `Content-Range: bytes s-(s+n-1)/total` and exactly `n` bytes. For example, `[4096,5120)` requires `bytes 4096-5119/8192` on an 8192-byte object. Only an unbounded whole-object load mapped to the entire object accepts `200` without `Content-Range`. Disable media transformations; send the correct `Content-Length` when known.
- Allow GET from the application origin. Handle preflight when needed. Expose `ETag`, `Content-Range`, `Content-Length` and `Content-Encoding` through CORS, including on error responses. Authorize before every cache lookup. Isolate tenants, origins, versions, object selectors and slices. Ignore transient query credentials in cache keys only after validation; the player still matches the full URL.
- Renew before the earliest grant or URL expiry. Save position outside the controller. After fatal teardown, obtain approval before starting another generation. Keep rollback assets available through the caller's retention window. See the [local tests](#local-cdn-experiment) for reproducible checks and their limits.

### Local CDN experiment

Run `npm run test:ump-cdn` here with Chrome, Docker and local `nginx:stable-alpine` (Slice and auth_request) and `node:22-alpine` images. No pulls or external accounts are needed. Set `UMP_SLICE_BYTES` to `16384`, `65536` (default) or `262144`. The [fixture](test/ump-cdn.mjs) starts a disposable proxy and origin, checks signed URLs before serving cached ciphertext, then exercises renewal, replacement and rollback through the public playback controller. Key, descriptor and playlist requests stay on the application origin.

`Startup and tail` counts media payload bytes for six fixed ranges and excludes authorization traffic. The second pass rotates signatures and requires zero additional media reads. The fixture uses object-scoped test signatures and one private cache namespace. Production tenants, signing services and cache policies require separate validation.

`npm run test:ump-cdn-lifecycle` adds media URL expiry during playback, temporary origin failure, cache expiry and retirement of a retained version. Use `renew()` while the controller is active. After fatal teardown the caller needs a fresh grant and `replace(releaseId, savedPosition)`. Keep a position checkpoint outside the player. The application owns URL issuance, version retention, cache policy and storage cleanup. The test retires an in-memory origin mapping inside the disposable fixture.

With the optional RustFS dependencies above, run `npm run test:ump-rustfs -- --hd-play --cdn` for 1080p and 2160p. Add `--full` for sampled seeks across 4 GiB boundaries on two-hour inputs. Use `npm run test:ump-rustfs -- --hd-abr --cdn` for a 218.36 s four-rendition Chrome run. Both modes accept `--hevc`. Reserve an additional 2 GiB of Docker cache space plus temporary files. These commands use headless Chrome only.

The [RustFS experiment](test/ump-store-cdn.mjs) runs Chrome at 1 MiB, then replays authorized ranges serially with fresh cache namespaces at 1 MiB, 256 KiB and 4 MiB. `client` counts full requested bytes including repeated or subsequently cancelled requests; `unique` counts distinct indexed units. `origin` counts successful RustFS payload bytes. `warm` must be zero on a second signed pass. Compare `origin` to `unique` for slice overhead. This measures transfer costs for a fixed trace; it does not predict ABR choices at other slice sizes.

## Separate AAC-LC for fMP4 VOD

Run `npm run build` and `npm run test:vod-eos` with Chrome, PHP and Composer dependencies, FFmpeg and FFprobe installed. The test generates local media and checks the final decoded tone, the last two video frames, natural end of playback, and a missing audio fragment. Pass `-- single`, `-- copy`, `-- mixed`, `-- audio`, `-- video` or `-- missing` to the test command to isolate a case.

`npm run test:vod-eos-long` generates long 48 and 44.1 kHz audio playlists and checks both starting near the end and seeking there after playback begins. It decodes markers at the start, seek destination and final packet. Allow several minutes and temporary disk space for encoding. Only the playlist comparison accounts for cumulative nine-decimal EXTINF rounding. Actual buffered coverage and packet timing retain their original checks. On nonzero audio-only starts the adapter checks the hls.js initialization mapping before applying AAC priming, so it is applied once.

With hls.js 1.7.3 the timing adapter reconciles short final fragments with the playlist and the actual buffered range after AAC priming or video composition delay. Rebuild and deploy the private player bundle with the application. To roll back, restore the previous player bundle and matching worker assets together. The stored media and playlists are unchanged.

Run `npm run test:vod-transcode -- --copy` for headless Chrome playback of copied H.264 and re-encoded HEVC with two copied AAC tracks, clear and protected. Use `--copy-hevc` in place of `--copy` for copied HEVC and re-encoded H.264; this requires HEVC MSE. The final AAC fragment may use a default packet size in `tfhd` or individual sizes in `trun`. The loader checks payload length before trimming the playback copy. See [probe, ladder and stream-copy requirements](../doc/specs/SDD-20261222-vod-sdk-review.md#k1k3-probing-rendition-selection-and-stream-copy).

On macOS with FFmpeg VideoToolbox and Chrome HEVC MSE, `npm run test:vod-transcode -- --videotoolbox` exercises hardware H.264 and HEVC. Add `--copy-hevc` to copy HEVC and AAC while encoding H.264. `node test/vod-benchmark.mjs --videotoolbox` compares software and hardware H.264 at 1080p and 2160p; add `--hevc` for HEVC. Each run verifies its own objects and compares timelines because hardware output sizes can vary.

Use `npm run test:vod-transcode -- --videotoolbox-pipeline` to include VideoToolbox decode and `scale_vt`. The input must be progressive 8-bit SDR H.264 or HEVC. The real-input trial uses FFmpeg's `framecrc` muxer. The optional pipeline significantly reduced 4K-to-720p quality on a synthetic test; evaluate representative content before choosing it. `videoBackend: 'videotoolbox'` retains software scaling.

Use `npm run test:vod-transcode -- --videotoolbox-lanczos` for hardware decode, software Lanczos scaling and hardware encoding. This backend requires the same input and trial support as `videotoolbox-pipeline`, plus NV12 download. Shared video branches download once before splitting. The SDK default remains `software`.

For `node test/vod-benchmark.mjs --videotoolbox`, add `--ladder` to compare the three hardware paths on concurrent 360p/720p/1080p outputs plus 2160p for 4K inputs. Use `--quality` instead for single-output VMAF, luma PSNR and floating-point SSIM across software and all three hardware paths. Add `--scaled` to `--quality` for a 720p output against a Lanczos reference. This reference favors matching filters. Quality runs require FFmpeg with `libvmaf`, include temporary video capture in delivery time and exclude metric computation. Add `--hevc` to change the output codec.

`node test/vod-benchmark.mjs --videotoolbox --ladder --concurrent` runs two separate PHP jobs with `videotoolbox-lanczos` on one 60.36 s looping 4K source. Add `--extended` for 302.36 s or `--hevc` for HEVC output. Each job requests four video encoders and one AAC encoder. The test checks delivery and matching timelines; the per-job cap does not reserve device-wide capacity.

Replace `--concurrent` with `--sweep` to run batches of 1, 2, 3 and 4 jobs on the same source. This requests up to 16 hardware encoders. `throughput` is total source seconds divided by batch wall time. `peakKiB` samples PHP plus direct children together every 100 ms; `childPeakKiB` excludes PHP. Shared pages can be counted repeatedly. `maxStagingBytes` is the largest individual job peak. See [TranscodeBudget](../src/FFMpeg/Format/Hls/Vod/TranscodeBudget.php) and the [scheduler example](../doc/specs/SDD-20261222-vod-sdk-review.md) for caller-managed admission.

Run `php test/vod-scheduler.php` for a two-worker [TranscodeScheduler](../src/FFMpeg/Format/Hls/Vod/TranscodeScheduler.php) exercise with software H.264 and AAC. It checks queued and running cancellation, a worker failure, synthetic overload and recovery, delivery and capacity release. Add `--extended` for 200 successful jobs plus fault cases. The caller owns worker launch, utilization sampling and cross-process cancellation.

`vodAacConfig` is an opt-in hls.js 1.7.3 configuration helper. Supply trusted timing from the exact published `MediaIndex`, in the order of a single stable `EXT-X-MEDIA` audio group. For audio-only playback use `audioOnly: true` and hls.js level order. All renditions must have the same effective duration. The older `clearVodAacConfig` remains available for shared timing without tail rewriting.

```js
import { vodAacConfig } from '/player/index.js';

// The server sends PlaylistRenderer::aacTiming($index, $selection) for this master.
const { timing, masterUrl } = authorizedPlayback;
const config = { startLevel: 0 };
const hls = new Hls(timing === null ? config : vodAacConfig(Hls, timing, config));
hls.attachMedia(video);
hls.loadSource(masterUrl);
```

Pass any existing `fLoader` inside the third argument. The helper needs a complete clear `ArrayBuffer` on success, after authentication for protected media. Do not override the returned `fLoader`, `bufferController` or `progressive: false`. Padded tails require one `moof` and `mdat`, optionally preceded by `styp` and `sidx`, a single `traf`, `tfhd` flags `0x20038` with 1024 samples, `tfdt` v1 and a size-only `trun` with data offset. Unsupported padded tails fail loading. Only the playback copy changes. This helper does not change the V2 player or its protocol.

When FFmpeg writes a shortened final AAC duration into `trun`, the pipe index reports `paddingSamples: 0`. The helper accepts the non-aligned duration and passes the tail through unchanged. Keep the measured priming value.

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
