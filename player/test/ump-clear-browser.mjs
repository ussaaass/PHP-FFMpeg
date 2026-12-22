import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright-core';
import { parseSingleByteRange } from './streaming-range-server.mjs';
import { buildFixtures } from './ump-clear-fixtures.mjs';
import { installTiming, measurePresentation } from './ump-aac-browser.mjs';

// Clear round trip only. The digest compares the fixture bytes, not media authenticity.
function echoWorker() {
  self.onmessage = async ({ data: { bytes, id } }) => {
    const hash = await crypto.subtle.digest('SHA-256', bytes);
    const digest = Array.from(new Uint8Array(hash), b => b.toString(16).padStart(2, '0')).join('');
    self.postMessage({ bytes, digest, id }, [bytes]);
  };
}

function start({ path, index, mode }) {
  const media = document.createElement(path.includes('master') ? 'video' : 'audio');
  media.muted = true;
  document.body.append(media);
  const worker = new Worker('/echo.js');
  const state = { delivered: [], errors: [], rejected: [], late: 0, progress: 0, switches: [], seeks: [] };
  const pending = new Map();
  let next = 0;
  worker.onmessage = ({ data }) => {
    const finish = pending.get(data.id);
    pending.delete(data.id);
    finish(data);
  };
  class Observer extends Hls.DefaultConfig.loader {
    destroy() { this.closed = true; super.destroy(); }
    abort() { this.closed = true; super.abort(); }
    load(context, config, callbacks) {
      super.load(context, config, {
        ...callbacks,
        onProgress: () => { state.progress++; },
        onSuccess: (response, stats, ctx, xhr) => {
          const { rangeStart: start, rangeEnd: end } = ctx;
          const url = new URL(ctx.url).pathname;
          const key = `${url}:${end ? `bytes=${start}-${end - 1}` : ''}`;
          const expected = index[key];
          if (!expected || expected.sn !== ctx.frag.sn) {
            state.errors.push(`missing mapping: ${key}`);
            return;
          }
          if (response.data.byteLength !== expected.lengthBytes || (end && (response.code !== 206 ||
            xhr.getResponseHeader('Content-Range') !== `bytes ${start}-${end - 1}/${expected.total}`))) {
            state.rejected.push(response.code);
            callbacks.onError({ code: response.code, text: 'Unexpected fixture range' }, ctx, xhr, stats);
            return;
          }
          const id = ++next;
          pending.set(id, ({ bytes, digest }) => {
            if (this.closed) { state.late++; return; }
            if (digest !== expected.digest) { state.errors.push('byte mismatch'); return; }
            state.delivered.push([expected.id, expected.sn]);
            callbacks.onSuccess({ ...response, data: bytes }, stats, ctx, xhr);
          });
          worker.postMessage({ bytes: response.data, id }, [response.data]);
          if (mode === 'cancel') hls.destroy();
        },
      });
    }
  }
  const hls = new (window.ProbeHls ?? Hls)({ fLoader: Observer, progressive: false, startLevel: 0, maxBufferLength: 3, maxMaxBufferLength: 4 });
  if (path === '/bytes/master.m3u8') hls.on(Hls.Events.MANIFEST_PARSED, () => { hls.currentLevel = 0; });
  hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) state.errors.push(e.details); });
  hls.on(Hls.Events.AUDIO_TRACK_SWITCHED, (_, e) => state.switches.push(e.id));
  media.onseeked = () => state.seeks.push(media.currentTime);
  media.onerror = () => state.errors.push(media.error.message);
  window.test = { media, hls, state };
  hls.attachMedia(media);
  hls.loadSource(path);
  if (mode === 'play') media.play().catch(e => state.errors.push(e.message));
}

async function scenario(browser, origin, index, path, mode = 'play', track) {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const until = fn => page.waitForFunction(fn, undefined, { timeout: 15000 });
  try {
    await page.goto(origin);
    if (track) await page.evaluate(installTiming, { rate: track.sampleRate, count: track.durationTicks, delay: track.primingSamples });
    await page.evaluate(start, { path, index, mode });
    if (mode === 'cancel') await until(() => test.state.late > 0);
    else if (mode !== 'play') await until(() => test.state.rejected.length > 0);
    else {
      await until(() => test.media.currentTime > 0.2);
      if (path.includes('master')) {
        await page.evaluate(() => { test.hls.audioTrack = 1; });
        await until(() => test.state.switches.includes(1));
        if (path === '/bytes/master.m3u8') {
          await until(() => test.media.videoHeight === 180);
          await page.evaluate(() => { test.hls.currentLevel = 1; });
          await until(() => test.media.videoHeight === 360 && test.hls.currentLevel === 1 && test.hls.audioTrack === 1);
        }
      }
      for (const target of [7.5, 1.2, 8.5]) {
        await page.evaluate(t => { test.state.seeks.length = 0; test.media.currentTime = t; }, target);
        await page.waitForFunction(t => test.state.seeks.some(s => Math.abs(s - t) < 0.3)
          && test.media.currentTime > t + 0.2, target, { timeout: 10000 });
      }
      await until(() => test.media.ended);
    }
    const result = await page.evaluate(() => ({ ...test.state, end: test.media.currentTime }));
    assert.deepEqual(errors, []);
    if (mode === 'play') {
      assert.deepEqual(result.errors, []);
      assert.deepEqual(result.rejected, []);
      assert.ok(Math.abs(result.end - 10.36) < 0.1);
      if (track) {
        assert.ok(Math.abs(result.end * track.timescale - track.durationTicks) <= 1);
        assert.ok(result.delivered.every(([id]) => id === track.trackId));
        assert.ok(result.delivered.some(([, sn]) => sn === track.segments.at(-1).sequence));
      }
      const has = (track, seq) => result.delivered.some(([id, sn]) => id === track && sn === seq);
      if (path.includes('master')) {
        const initial = path.includes('hevc') ? 'hevc' : 'video';
        const final = path === '/bytes/master.m3u8' ? 'high' : initial;
        assert.ok(has('zh', 0) && has('en', 2) && has(initial, 0) && has(final, 2));
      } else assert.ok(result.delivered.some(([, sn]) => sn === 0));
    } else {
      assert.deepEqual(result.delivered, []);
      if (mode !== 'cancel') assert.equal(result.rejected[0], mode === 'whole' ? 200 : 206);
    }
    console.log(mode, path, 'end', result.end, 'delivered', result.delivered.length,
      'progress', result.progress, 'late', result.late, 'rejected', result.rejected);
  } catch (error) {
    console.error(path, mode, errors, await page.evaluate(() => window.test?.state));
    throw error;
  } finally { await page.close(); }
}

const root = mkdtempSync(join(tmpdir(), 'ump-clear-'));
let browser, server;
async function run() {
  const switching = process.argv.includes('--switching') || process.argv.includes('--jitter');
  const network = process.argv.includes('--network') ? await import('./ump-network.mjs') : null;
  const endurance = process.argv.includes('--endurance');
  const stress = process.argv.includes('--stress');
  const sync = process.argv.includes('--sync') || switching || endurance || stress;
  const { files, index, pulses, indexes } = sync ? { files: new Map() } : buildFixtures(root);
  const installed = process.argv.includes('--installed') && process.argv[process.argv.indexOf('--installed') + 1];
  const lib = readFileSync(installed ? join(installed, '../../../hls.js/dist/hls.min.js')
    : new URL('../node_modules/hls.js/dist/hls.min.js', import.meta.url));
  const gate = {};
  server = createServer(async (req, res) => {
    const { pathname: url, searchParams } = new URL(req.url, 'http://localhost');
    const fault = searchParams.get('fault');
    if (gate.page && gate.page(url, searchParams, res)) return;
    if (installed && ['/pkg/index.js', '/pkg/experimental.js', '/pkg/ump-record-worker.js'].includes(url)) {
      return res.writeHead(200, { 'Content-Type': 'text/javascript' }).end(readFileSync(join(installed, url.slice(5))));
    }
    if (url === '/') return res.writeHead(200, { 'Content-Type': 'text/html' }).end('<script src="/hls.js"></script>');
    if (url === '/hls.js' || url === '/echo.js') return res.writeHead(200, { 'Content-Type': 'text/javascript' })
      .end(url === '/hls.js' ? lib : `(${echoWorker})();`);
    const body = files.get(url);
    if (!body) return res.writeHead(404).end();
    if (url.endsWith('.bin')) return res.writeHead(200, { 'Content-Type': 'application/octet-stream',
      'Content-Length': body.length, 'Cache-Control': 'no-store' }).end(body);
    if (typeof body === 'string') return res.writeHead(200, { 'Content-Type': 'application/vnd.apple.mpegurl', 'Cache-Control': 'no-store' }).end(body);
    const range = fault === 'whole' ? null : parseSingleByteRange(req.headers.range, body.length);
    if (range?.invalid) return res.writeHead(416).end();
    const data = range ? body.subarray(range.start, range.end + 1) : body;
    if (gate.jitter && await gate.jitter(req, res, data)) return;
    if (network?.intercept(req, res, body, data)) return;
    if (gate.hold && gate.paths.has(url)) await gate.hold();
    const shift = fault === 'shift' ? 1 : 0;
    if (range) res.setHeader('Content-Range', `bytes ${range.start + shift}-${range.end + shift}/${body.length}`);
    res.writeHead(range ? 206 : 200, { 'Content-Length': data.length, 'Content-Type': 'video/iso.segment',
      ETag: `"${url}"`, 'Cache-Control': 'no-store' }).end(data);
  });
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  const origin = `http://127.0.0.1:${server.address().port}`;
  const executablePath = [process.env.CHROME_PATH, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome', '/usr/bin/chromium'].find(path => path && existsSync(path));
  browser = await chromium.launch({ executablePath, args: ['--autoplay-policy=no-user-gesture-required'] });
  console.log('Chrome', browser.version());
  if (stress) {
    const { checkStress } = await import('./ump-stress.mjs');
    return checkStress(browser, origin, root, files);
  }
  if (endurance) {
    const { checkEndurance } = await import('./ump-endurance.mjs');
    return checkEndurance(browser, origin, root, files);
  }
  if (network) return network.checkNetwork(browser, origin, root, files, indexes.get('single'));
  if (process.argv.includes('--grants')) {
    const { checkGrants } = await import('./ump-grants.mjs');
    return checkGrants(browser, origin, root, files, indexes.get('single'));
  }
  if (switching) {
    const { protectedSwitching } = await import('./ump-switching.mjs');
    return protectedSwitching(browser, origin, root, files, gate);
  }
  if (process.argv.includes('--protected')) {
    const { protectedPlayback } = await import('./ump-protected.mjs');
    return protectedPlayback(browser, origin, root, files, indexes.get('single'));
  }
  if (sync) {
    const { measureSync, measurePlayback } = await import('./ump-av-sync.mjs');
    if (process.argv.includes('--playback')) return measurePlayback(browser, origin, root, files);
    return measureSync(browser, origin, root, files);
  }
  if (process.argv.includes('--parallel')) {
    const { compareStartup } = await import('./ump-parallel-startup.mjs');
    return compareStartup(browser, origin, files);
  }
  if (process.argv.includes('--binding')) {
    const { checkBindings } = await import('./ump-playlist-binding.mjs');
    return checkBindings(browser, origin, files, indexes.get('bytes'));
  }
  if (process.argv.includes('--startup')) {
    const { measureStartup } = await import('./ump-meta-startup.mjs');
    return measureStartup(browser, origin, files, indexes.get('grouped'));
  }
  await measurePresentation(browser, origin, pulses);
  await scenario(browser, origin, index, '/grouped/master.m3u8');
  await scenario(browser, origin, index, '/bytes/master.m3u8');
  const probe = await browser.newPage();
  const hevc = await probe.evaluate(() => MediaSource.isTypeSupported('video/mp4; codecs="hvc1.1.6.L93.90"'));
  await probe.close();
  if (hevc) await scenario(browser, origin, index, '/bytes/master-hevc.m3u8');
  else console.log('SKIP HEVC playback: unsupported MSE codec');
  await scenario(browser, origin, index, '/single/zh.m3u8');
  await scenario(browser, origin, index, '/separate/control.m3u8');
  for (const track of indexes.get('bytes').tracks.filter(t => ['zh', 'control'].includes(t.trackId))) {
    await scenario(browser, origin, index, `/exact/${track.trackId}.m3u8`, 'play', track);
  }
  await scenario(browser, origin, index, '/single/zh.m3u8', 'cancel');
  for (const fault of ['whole', 'shift']) {
    files.set('/fault.m3u8', files.get('/single/zh.m3u8').replaceAll('.m4s', `.m4s?fault=${fault}`));
    await scenario(browser, origin, index, '/fault.m3u8', fault);
  }
}

try {
  await run();
} finally {
  await browser?.close();
  server?.close();
  rmSync(root, { recursive: true, force: true });
}
