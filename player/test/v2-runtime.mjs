import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';

// Installed before the test page imports hls.js. No private controller access.
function install(mode) {
  const video = () => document.querySelector('video');
  window.calls = [];
  window.__testConfig = { abrEwmaDefaultEstimate: mode === 'abr' ? 1200000 : 12000000 };
  if (mode === 'legacy-signal') delete AbortSignal.prototype.throwIfAborted;
  if (mode === 'timeout') {
    window.__testConfig.fragLoadPolicy = { default: {
      maxTimeToFirstByteMs: 500, maxLoadTimeMs: 5000,
      timeoutRetry: { maxNumRetry: 1, retryDelayMs: 0, maxRetryDelayMs: 0 }, errorRetry: null,
    } };
  }
  if (mode === 'worker') window.Worker = class { constructor() { throw new Error('blocked'); } };
  if (mode.endsWith('cut')) window.Worker = class extends Worker {
    constructor(url, options) {
      super(url, options);
      let records = 0;
      this.addEventListener('message', ({ data }) => {
        if (data.result?.clear && ++records % 2 === 0) window.recordsReady();
      });
    }
  };
  if (mode.startsWith('size') || mode.startsWith('fps')) {
    Object.assign(window.__testConfig, { capLevelToPlayerSize: true, capLevelOnFPSDrop: mode.startsWith('fps'),
      fpsDroppedMonitoringPeriod: 500, fpsDroppedMonitoringThreshold: 0.2 });
    if (mode.startsWith('fps')) HTMLVideoElement.prototype.getVideoPlaybackQuality = function () {
      const totalVideoFrames = Math.floor(this.currentTime * 25);
      return { totalVideoFrames, droppedVideoFrames: Math.floor(Math.min(mode === 'fps-short' ? 38 : Infinity, totalVideoFrames) * 0.4) };
    };
  }
  if (mode === 'override') Object.assign(window.__testConfig, { maxBufferLength: 6 });
  if (mode === 'legacy') Object.assign(window.__testConfig, { maxBufferLength: 30, maxMaxBufferLength: 600, maxBufferSize: 60000000, backBufferLength: Infinity });
  if (mode === 'gate-seek') window.__testConfig.startPosition = 4.2;
  if (mode === 'avc-only' || mode === 'hevc-only') {
    const supports = MediaSource.isTypeSupported.bind(MediaSource);
    const excluded = mode === 'avc-only' ? /hvc1|hev1/i : /avc1/i;
    MediaSource.isTypeSupported = type => !excluded.test(type) && supports(type);
  }
  const create = URL.createObjectURL.bind(URL);
  URL.createObjectURL = value => {
    if (value instanceof MediaSource) window.ms = value;
    return create(value);
  };
  if (mode === 'absent') Object.defineProperty(navigator, 'mediaCapabilities', { value: undefined });
  else {
    const original = navigator.mediaCapabilities.decodingInfo.bind(navigator.mediaCapabilities);
    navigator.mediaCapabilities.decodingInfo = async config => {
      const v = config.video;
      if (!v || !/hvc1/i.test(v.contentType)) return original(config);
      window.calls.push(v.height);
      if (mode === 'reject') throw new Error('simulated capability rejection');
      if (mode === 'delayed') await new Promise(r => setTimeout(r, 300));
      return { supported: mode !== 'unsupported', smooth: mode !== 'slow' && !(mode === 'slow1080' && v.height === 1080),
        powerEfficient: mode !== 'power', keySystemAccess: null };
    };
  }
  document.addEventListener('DOMContentLoaded', () => {
    const v = video();
    const hls = window.__player.hls;
    hls.on('hlsLevelsUpdated', (_, data) => window.__events.push({ type: 'levels-updated', time: v.currentTime,
      level: hls.currentLevel, load: hls.loadLevel, count: data.levels.length }));
    hls.on('hlsFpsDropLevelCapping', (_, data) => window.__events.push({ type: 'fps-cap', ...data }));
    hls.on('hlsFpsDrop', (_, data) => window.__events.push({ type: 'fps', ...data, cap: hls.autoLevelCapping,
      codec: window.__getActiveLevel()?.videoCodec, height: window.frame?.height, time: v.currentTime }));
    v.style.cssText = mode.startsWith('size') ? 'width:320px;height:180px' : 'width:1920px;height:1080px';
    const frame = (_, m) => {
      window.frame = { height: m.height, time: m.mediaTime, at: performance.now(), codec: __getActiveLevel()?.videoCodec };
      window.firstFrame ??= window.frame;
      v.requestVideoFrameCallback(frame);
    };
    v.requestVideoFrameCallback(frame);
  });
}

async function inject(page) {
  await page.waitForFunction(() => ms.readyState === 'open' && [...ms.sourceBuffers].every(b => !b.updating));
  await page.evaluate(() => ms.endOfStream('decode'));
}

async function recovery(page, mode) {
  const before = await page.evaluate(() => frame.time);
  if (mode === 'native-pause') await page.evaluate(() => {
    const video = document.querySelector('video');
    video.addEventListener('error', () => {
      video.pause();
      window.hostPaused = video.paused;
    }, { once: true });
  });
  if (['pause', 'reload', 'destroy'].includes(mode)) await page.evaluate(() => __player.pause());
  await inject(page);
  await page.waitForFunction(() => __player.getMetrics().recoveryAttempts === 1);
  if (mode === 'destroy') {
    await page.evaluate(() => __player.destroy());
    return;
  }
  if (mode === 'reload') {
    await page.evaluate(async () => { await __player.load(__info); await __player.play(); });
    await page.waitForFunction(() => __player.getLevels().length === 5 && document.querySelector('video').currentTime > 0.5);
    return;
  }
  const paused = mode === 'pause' || mode === 'native-pause';
  if (paused) {
    if (mode === 'native-pause') assert.equal(await page.evaluate(() => window.hostPaused), true);
    await page.evaluate(() => __player.seek(4.2));
    await page.waitForFunction(() => document.querySelector('video').readyState >= 2);
    assert.ok(await page.evaluate(() => document.querySelector('video').paused));
    await page.evaluate(() => __player.play());
  }
  await page.waitForFunction(t => __player.getMetrics().recoveries === 1 && frame.time > t + 0.2, paused ? 4.2 : before);
  if (mode === 'reset' || paused) return;
  await inject(page);
  if (!mode.endsWith('-only')) {
    await page.waitForFunction(() => __player.getMetrics().recoveries === 2 && __getActiveLevel()?.videoCodec.startsWith('avc1'));
    assert.ok(await page.evaluate(() => __player.getLevels().every(l => l.videoCodec.startsWith('avc1'))));
    if (mode === 'fallback') return;
    await inject(page);
  }
  await page.waitForFunction(() => __player.getMetrics().fatalErrors === 1);
  assert.equal(await page.evaluate(() => __events.filter(e => e.fatal && e.code === 'PLAYER_MEDIA_DECODE').length), 1);
}

export async function runRuntime({ browser, baseUrl, requests, isSingleFile, scenarioResults, faults }) {
  const recoveryModes = ['reset', 'fallback', 'exhaust', 'avc-only', 'hevc-only', 'pause', 'native-pause', 'reload', 'destroy'];
  const prediction = ['normal', 'slow1080', 'slow', 'power', 'unsupported', 'absent', 'reject', 'delayed'];
  const all = [...recoveryModes, ...prediction, 'gate', 'gate-avc', 'gate-auto', 'gate-seek', 'override', 'legacy', 'size1', 'size2', 'fps', 'fps-short', 'cut', 'outage', 'abr', 'worker', 'legacy-signal', 'timeout', ...(isSingleFile ? ['bad-init'] : [])];
  for (const mode of process.env.V2_RUNTIME === 'all' ? all : process.env.V2_RUNTIME.split(',')) {
    assert.ok([...all, 'memory', 'memory-legacy', 'seeks', 'seeks-legacy'].includes(mode) || process.env.V2_RUNTIME === 'large-cut', mode);
    requests.length = 0;
    const page = await browser.newPage({ viewport: { width: 1920, height: 1080 }, deviceScaleFactor: mode === 'size2' ? 2 : 1 });
    page.setDefaultTimeout(15000);
    const errors = [];
    let failed = false;
    const samples = [];
    page.on('pageerror', e => errors.push(e.message));
    const gate = mode.startsWith('gate');
    const auto = prediction.includes(mode) || mode.startsWith('size') || mode.startsWith('fps');
    let release;
    const hold = new Promise(r => { release = r; });
    try {
      await page.addInitScript(install, mode.endsWith('-legacy') ? 'legacy' : mode);
      if (mode === 'timeout') await page.route('**/media/**', async route => {
        await hold;
        await route.abort().catch(() => {});
      }, { times: 1 });
      if (mode === 'bad-init') await page.route('**/media/**', async route => {
        if (!route.request().headers().range?.startsWith('bytes=0-')) return route.continue();
        const response = await route.fetch();
        const body = await response.body();
        body[body.length - 1] ^= 1;
        await route.fulfill({ response, body });
      });
      if (gate) {
        let media = 0;
        await page.route('**/media/**', async route => {
          if (!route.request().headers().range?.startsWith('bytes=0-') && ++media > 1) await hold;
          await route.continue().catch(() => {});
        });
      }
      faults.cuts = mode.endsWith('cut') ? 2 : 0;
      if (faults.cuts) {
        const checkpoints = [Promise.withResolvers(), Promise.withResolvers()];
        let acknowledged = 0;
        await page.exposeFunction('recordsReady', () => checkpoints[acknowledged++]?.resolve());
        faults.beforeTruncate = () => Promise.race([checkpoints[1 - faults.cuts].promise, page.waitForTimeout(5000)]);
      }
      const cdp = await page.context().newCDPSession(page);
      const shape = (mbps, offline = false) => cdp.send('Network.emulateNetworkConditions', {
        offline, latency: 60, downloadThroughput: mbps * 125000, uploadThroughput: 1000000,
      });
      if (['abr', 'outage'].includes(mode)) {
        await cdp.send('Network.enable');
        await shape(12);
      }
      const avc = ['gate-avc', 'avc-only', 'cut', 'large-cut', 'outage'].includes(mode) || mode.startsWith('size');
      const measure = /^(memory|seeks)/.test(mode);
      const query = ['gate-auto', 'abr'].includes(mode) ? '' : `?codec=${avc || measure ? 'h264' : 'hevc'}&edge=${measure || gate || ['cut', 'outage'].includes(mode) ? 720 : 1080}&auto=${Number(auto)}`;
      await page.goto(baseUrl + '/' + query);
      if (mode === 'worker' || mode === 'bad-init') {
        await page.waitForFunction(code => __events.some(e => e.code === code),
          mode === 'worker' ? 'PLAYER_RUNTIME_UNSUPPORTED' : 'PLAYER_RECORD_AUTH_FAILED');
        const metrics = await page.evaluate(() => __player.getMetrics());
        assert.equal(metrics.recoveryAttempts, 0);
        assert.equal(metrics.bufferedSegments, 0);
        assert.equal(await page.evaluate(() => !!window.frame), false);
        if (mode === 'worker') assert.equal(metrics.fatalErrors, 1);
        continue;
      }
      await page.waitForFunction(() => window.frame?.time > 0.4 && !document.querySelector('video').paused);
      if (mode === 'legacy-signal') assert.equal(await page.evaluate(() => typeof AbortSignal.prototype.throwIfAborted), 'undefined');
      if (mode === 'timeout') {
        const errors = await page.evaluate(() => __events.filter(e => e.details === 'fragLoadTimeOut'));
        assert.equal(errors.length, 1);
        assert.equal(errors[0].source, 'segment');
        assert.equal(errors[0].code, 'PLAYER_SEGMENT_NETWORK_FAILED');
        assert.equal(errors[0].error, 'Timeout after 500ms');
        assert.equal(errors[0].fatal, false);
      }
      const config = await page.evaluate(() => {
        const c = __player.hls.config;
        return [c.maxBufferLength, c.maxMaxBufferLength, c.maxBufferSize, c.backBufferLength];
      });
      assert.deepEqual(config, mode.endsWith('legacy') ? [30, 600, 60000000, Infinity] : [mode === 'override' ? 6 : 16, 24, 4000000, 30]);
      if (measure) {
        const system = await browser.newBrowserCDPSession();
        const sample = async label => {
          const { processInfo } = await system.send('SystemInfo.getProcessInfo');
          const pids = processInfo.filter(p => p.type === 'renderer' && p.id > 0).map(p => p.id);
          const rss = execFileSync('ps', ['-o', 'rss=', '-p', pids.join(',')], { encoding: 'utf8' })
            .trim().split(/\s+/).reduce((sum, kb) => sum + Number(kb) * 1024, 0);
          const heap = await cdp.send('Runtime.getHeapUsage');
          const state = await page.evaluate(() => {
            const v = document.querySelector('video');
            return { time: v.currentTime, back: v.buffered.length ? v.currentTime - v.buffered.start(0) : 0,
              dropped: v.getVideoPlaybackQuality().droppedVideoFrames, metrics: __player.getMetrics() };
          });
          samples.push({ label, rss, heap, ...state, bytes: requests.reduce((n, r) => n + (r.bytesRead || 0), 0) });
        };
        await sample('start');
        if (mode.startsWith('memory')) {
          const duration = await page.evaluate(() => document.querySelector('video').duration);
          for (let t = 30; t < duration - 1; t += 30) {
            await page.waitForFunction(t => frame.time >= t, t, { timeout: 75000, polling: 500 });
            await sample(t);
          }
          await page.waitForFunction(() => __player.getMetrics().completed, null, { timeout: 75000 });
          await sample('end');
        } else {
          await page.waitForFunction(() => frame.time > 5);
          await page.evaluate(() => __player.pause());
          for (const t of [5, 900, 60, 1500]) {
            await page.evaluate(t => __player.seek(t), t);
            await page.waitForFunction(t => Math.abs(frame.time - t) < 0.2 && document.querySelector('video').paused, t);
            await page.waitForTimeout(3000);
            await sample(t);
          }
        }
        await page.evaluate(() => __player.destroy());
        await cdp.send('HeapProfiler.collectGarbage');
        await sample('destroyed');
        await system.detach();
      }
      if (recoveryModes.includes(mode)) await recovery(page, mode);
      const advance = t => page.waitForFunction(t => frame.time >= t, t, { timeout: 55000 });
      if (mode.endsWith('cut')) {
        await advance(9);
        const resumed = requests.filter(r => r.truncated || r.ifRange);
        assert.equal(resumed.length, 3, JSON.stringify(resumed));
        assert.ok(resumed[1].ifRange && resumed[1].ifRange === resumed[2].ifRange);
        assert.ok(resumed.slice(1).every(r => r.status === 206 && r.pathname === resumed[0].pathname));
        const start = isSingleFile ? Number(resumed[0].range.match(/\d+/)[0]) : 0;
        const end = isSingleFile ? resumed[0].range.split('-')[1] : '';
        for (const i of [1, 2]) assert.equal(resumed[i].range, `bytes=${start + 40 + 2 * i * (65536 + 56)}-${end}`);
        if (mode === 'large-cut') {
          assert.ok(start > 4 * 1024 ** 3);
          const duration = await page.evaluate(() => document.querySelector('video').duration);
          await page.evaluate(t => __player.seek(t), duration - 3);
          await advance(duration - 1);
          await page.waitForFunction(() => __player.getMetrics().completed);
        }
      }
      if (mode === 'outage') {
        await page.waitForFunction(() => __player.hls.mainForwardBufferInfo?.len >= 14);
        await shape(0, true);
        assert.equal(await page.evaluate(() => navigator.onLine), false);
        const start = await page.evaluate(() => frame.time);
        await page.waitForTimeout(12000);
        await shape(12);
        await advance(start + 25);
        assert.equal(await page.evaluate(() => __player.getMetrics().rebufferCount), 0);
      }
      if (mode === 'abr') {
        await advance(10);
        await shape(1.1);
        await advance(45);
        await shape(12);
        await page.waitForFunction(() => frame.time > 45 && frame.height > 360 && __getActiveLevel()?.height === frame.height, null, { timeout: 85000 });
        const heights = await page.evaluate(() => __events.filter(e => e.type === 'level-switched').map(e => e.height));
        assert.ok(heights.some((h, i) => heights.slice(0, i).some(x => x > h) && heights.slice(i + 1).some(x => x > h)), heights.join(','));
      }
      if (gate) {
        const first = await page.evaluate(() => firstFrame);
        const codec = mode === 'gate-avc' ? 'h264' : 'hevc';
        const height = mode === 'gate-auto' ? 1080 : 720;
        assert.equal(first.height, height);
        assert.match(first.codec, codec === 'hevc' ? /^hvc1/ : /^avc1/);
        assert.ok(mode === 'gate-seek' ? first.time >= 4 && first.time < 4.5 : first.time >= 0 && first.time < 0.5);
        assert.ok(first.at > 0 && first.at < 15000);
        assert.equal(await page.evaluate(() => __player.hls.autoLevelEnabled), mode === 'gate-auto');
        const received = requests.filter(r => /^\/(media|init)\//.test(r.pathname));
        assert.equal(received.length, 2, JSON.stringify(received));
        assert.ok(received.every(r => !r.cancelled && r.pathname.includes(`/${codec}/${height}/`)));
        if (isSingleFile) {
          assert.ok(received.every(r => r.status === 206 && /^bytes=\d+-\d+$/.test(r.range)));
          assert.equal(received[0].pathname, received[1].pathname);
          assert.match(received[0].range, /^bytes=0-/);
          const afterInit = Number(received[0].range.split('-')[1]) + 1;
          const start = Number(received[1].range.match(/\d+/)[0]);
          assert.ok(mode === 'gate-seek' ? start > afterInit : start === afterInit);
        } else {
          assert.ok(received.every(r => r.status === 200 && !r.range));
          assert.match(received[0].pathname, /^\/init\//);
          assert.match(received[1].pathname, mode === 'gate-seek' ? /-00001\.m4s$/ : /-00000\.m4s$/);
        }
      }
      if (prediction.includes(mode)) {
        if (mode === 'normal') {
          const missed = await page.evaluate(() => {
            const missing = [];
            for (const name of ['isSecureContext', 'crypto', 'Worker', 'BigInt', 'fetch', 'AbortController', 'ReadableStream', 'Response']) {
              const descriptor = Object.getOwnPropertyDescriptor(window, name);
              try {
                Object.defineProperty(window, name, { configurable: true, value: undefined });
                if (__player.constructor.isSupported()) missing.push(name);
              } finally {
                if (descriptor) Object.defineProperty(window, name, descriptor);
                else delete window[name];
              }
            }
            return missing;
          });
          assert.deepEqual(missed, []);
        }
        if (mode !== 'absent') await page.waitForFunction(() => calls.length > 0);
        await page.waitForFunction(mode => {
          const l = __getActiveLevel();
          if (!l || frame.time < 5 || frame.height !== l.height) return false;
          if (['slow', 'unsupported'].includes(mode)) return l.videoCodec.startsWith('avc1');
          if (mode === 'slow1080') return l.height === 720 && l.videoCodec.startsWith('hvc1');
          if (mode === 'power' || mode === 'normal') return l.height === 1080 && l.videoCodec.startsWith('hvc1');
          return true;
        }, mode);
        assert.ok(await page.evaluate(() => __player.hls.autoLevelEnabled));
      }
      if (mode.startsWith('fps')) {
        await page.waitForFunction(() => __events.some(e => e.type === 'fps-cap') && frame.time > 9);
        if (mode === 'fps') {
          await page.waitForFunction(() => __events.filter(e => e.type === 'fps-cap').length >= 2);
          await page.evaluate(() => __player.seek(60));
          await page.waitForFunction(() => frame.time > 61 && frame.height <= 720 && frame.height === __getActiveLevel()?.height);
        }
        const { caps, switches, samples, actual } = await page.evaluate(() => ({
          caps: __events.filter(e => e.type === 'fps-cap'), switches: __events.filter(e => e.type === 'level-switched'),
          samples: __events.filter(e => e.type === 'fps'), actual: frame,
        }));
        assert.ok(samples.some(e => e.currentDecoded > 0 && e.currentDropped / e.currentDecoded > 0.2));
        assert.ok(caps.every((e, i) => e.level < e.droppedLevel && (!i || e.level < caps[i - 1].level)));
        assert.ok(switches.length >= 2 && switches.every((e, i) => e.automatic && (!i || e.level <= switches[i - 1].level)));
        assert.match(switches[0].codec, /^hvc1/);
        assert.equal(switches.at(-1).height, actual.height);
        assert.equal(switches.at(-1).codec, actual.codec);
        const path = `/${actual.codec.startsWith('avc1') ? 'h264' : 'hevc'}/${actual.height}/`;
        assert.ok(requests.some(r => r.pathname.startsWith('/media/') && r.pathname.includes(path) && !r.cancelled));
        const cap = await page.evaluate(() => __player.hls.autoLevelCapping);
        assert.ok(cap >= 0 && cap < await page.evaluate(() => __player.getLevels().length - 1));
        if (mode === 'fps-short') {
          assert.ok(samples.some(e => e.time > 5 && e.currentDecoded > 0 && e.currentDropped === 0));
          assert.match(actual.codec, /^avc1/);
          // Probe once after a clean interval, keeping the automatic ceiling intact.
          await page.evaluate(() => {
            const target = __player.getLevels().find(l => l.height === 1080 && l.videoCodec.startsWith('hvc1'));
            __player.setLevel(target.index);
            __player.seek(100);
          });
          await page.waitForFunction(() => frame.time > 101 && frame.height === 1080 && frame.codec?.startsWith('hvc1') && !__player.hls.autoLevelEnabled);
          assert.equal(await page.evaluate(() => __player.hls.autoLevelCapping), cap);
          await page.evaluate(() => { __player.setLevel(-1); __player.seek(200); });
          await page.waitForFunction(cap => frame.time > 201 && __player.hls.autoLevelEnabled && __player.hls.currentLevel <= cap, cap);
          assert.equal(await page.evaluate(() => __player.hls.autoLevelCapping), cap);
        }
      }
      if (mode.startsWith('size')) {
        const display = async (height, time, manual = false) => {
          if (!manual) await page.waitForFunction(h => __player.getLevels()[__player.hls.autoLevelCapping]?.height === h, height);
          const from = requests.length;
          await page.evaluate(time => __player.seek(time), time);
          await page.waitForFunction(([h, t]) => frame.time > t + 0.2 && frame.height === h && __getActiveLevel()?.height === h, [height, time]);
          assert.ok(requests.slice(from).some(r => r.pathname.startsWith('/media/') && r.pathname.includes(`/${height}/`)));
        };
        await display(360, 100);
        await page.evaluate(() => { document.querySelector('video').style.cssText = 'width:854px;height:480px'; });
        await display(mode === 'size2' ? 1080 : 720, 200);
        await page.evaluate(() => document.querySelector('video').requestFullscreen());
        await display(1080, 300);
        await page.evaluate(async () => { await document.exitFullscreen(); document.querySelector('video').style.cssText = 'width:320px;height:180px'; });
        await page.setViewportSize({ width: 390, height: 844 });
        await display(360, 400);
        await page.evaluate(() => __player.setLevel(__player.getLevels().find(l => l.height === 1080 && l.videoCodec.startsWith('avc1')).index));
        await display(1080, 500, true);
        await page.evaluate(() => __player.setLevel(-1));
        await display(360, 600);
        assert.ok(await page.evaluate(() => __player.hls.autoLevelEnabled));
      }
      assert.deepEqual(errors, []);
      assert.equal(await page.evaluate(() => __player.getMetrics().fatalErrors), Number(mode === 'exhaust' || mode.endsWith('-only')));
    } catch (e) {
      failed = true;
      console.error(mode, e.message, await page.evaluate(() => {
        const v = document.querySelector('video');
        return [window.frame, v.currentTime, v.paused, v.readyState, Array.from({ length: v.buffered.length }, (_, i) => [v.buffered.start(i), v.buffered.end(i)]),
          window.__events?.filter(e => !e.type?.startsWith('segment-')).slice(-8)];
      }));
    } finally {
      const state = await page.evaluate(() => ({ calls, first: window.firstFrame, last: window.frame, metrics: window.__player?.getMetrics(),
        events: window.__events?.filter(e => e.type !== 'segment-authenticated' && e.type !== 'segment-buffered') }));
      scenarioResults.push({ mode, failed, chrome: browser.version(), hls: await page.evaluate(() => window.__player?.hls?.constructor.version),
        ...state, samples, requests: requests.filter(r => /^\/(media|init)\//.test(r.pathname)) });
      await page.close();
      release();
    }
  }
}
