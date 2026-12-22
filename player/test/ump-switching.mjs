import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { fixtures, play } from './ump-av-sync.mjs';
import { pluginScript } from './ump-protected.mjs';
import { clearVodAacConfig } from '../src/vod-aac.js';

async function setup({ worker, playlists, units, abr, defaults }) {
  const workerUrl = worker && URL.createObjectURL(new Blob([worker], { type: 'text/javascript' }));
  const expiresAt = Date.now() + 180000;
  const fail = error => window.rejectPlayback?.(error);
  const delivered = window.delivered = [];
  const plugin = window.Ump.createUmpPlugin(Hls, { workerUrl, keyUrl: '/key.bin', metaUrl: '/meta.bin', releaseId: 'release',
    revision: 2, generation: 1, expiresAt, playlists, units }, {
    onError: fail,
    prepareMedia(row, clear) {
      if (row.sequence !== null) delivered.push(row.object);
      return clear;
    },
  });
  window.cleanup = plugin.dispose;
  await plugin.ready;
  if (workerUrl) URL.revokeObjectURL(workerUrl);
  window.protectedConfig = { ...plugin.config };
  if (abr && !defaults) Object.assign(window.protectedConfig, { abrEwmaFastVoD: 1, abrEwmaSlowVoD: 2 });
  if (defaults) return [Hls.DefaultConfig.abrEwmaFastVoD, Hls.DefaultConfig.abrEwmaSlowVoD];
}

async function naturalEnd({ protectedUrl, encrypted, timings, mixed }, progress) {
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = video.playsInline = true;
  const hls = new Hls(window.Aac.vodAacConfig(Hls, timings, { ...window.protectedConfig,
    startLevel: 0, maxBufferLength: 3, maxMaxBufferLength: 4 }));
  const offsets = new Set();
  hls.on(Hls.Events.BUFFER_APPENDING, (_, data) => {
    if (data.type === 'audio' && Number.isFinite(data.offset)) offsets.add(data.offset);
  });
  if (mixed) video.ontimeupdate = () => {
    if (video.currentTime > 1.5) { video.ontimeupdate = null; hls.audioTrack = 1; }
  };
  let buffers;
  const status = event => progress({ event, time: video.currentTime, ready: video.readyState,
    paused: video.paused, visibility: document.visibilityState, track: hls.audioTrack,
    buffered: video.buffered.length ? video.buffered.end(video.buffered.length - 1) : 0 });
  const heartbeat = setInterval(() => status('playing-check'), 2000);
  try {
    await new Promise((resolve, reject) => {
      window.rejectPlayback = reject;
      video.onended = resolve;
      video.onerror = () => reject(Error('media'));
      hls.on(Hls.Events.BUFFER_CREATED, (_, event) => { buffers = event.tracks; });
      hls.on(Hls.Events.ERROR, (_, e) => { status(e.details); if (e.fatal) reject(Error(e.details)); });
      hls.attachMedia(video);
      hls.loadSource(protectedUrl);
      video.play().catch(reject);
    });
    const end = type => {
      const ranges = buffers[type].buffer.buffered;
      return ranges.end(ranges.length - 1);
    };
    return { time: video.currentTime, audio: end('audio'), video: end('video'), width: video.videoWidth,
      offsets: JSON.stringify([...offsets]), selected: hls.audioTrack, delivered: encrypted ? window.delivered.length : 0 };
  } finally { clearInterval(heartbeat); hls.destroy(); window.cleanup?.(); }
}

async function devices(browser, origin, gate, options) {
  const aac = await build({ entryPoints: [fileURLToPath(new URL('../src/vod-aac.js', import.meta.url))],
    bundle: true, write: false, format: 'iife', globalName: 'Aac' });
  const bundle = `${aac.outputFiles[0].text}\n${await pluginScript()}`;
  for (const safari of process.argv.includes('--chrome-only') ? [false] : [false, true]) {
    const nonce = randomUUID();
    const script = `${bundle}
      const opts = ${JSON.stringify(options)};
      const report = data => fetch('/done/${nonce}?' + new URLSearchParams(data));
      const progress = data => fetch('/progress/${nonce}?' + new URLSearchParams(data)).catch(() => {});
      progress({ event: 'setup' });
      (async () => { if (opts.encrypted) await (${setup})(opts); return (${naturalEnd})(opts, progress); })()
        .then(report, error => report({ error: error.name, detail: error.message }));`;
    const label = `${safari ? 'Safari' : 'Chrome'} ${options.mode} ${options.encrypted ? 'protected' : 'clear'}`;
    const trace = [];
    let timer, page, finish;
    const done = new Promise((resolve, reject) => {
      finish = resolve;
      timer = setTimeout(() => reject(Error(`${label} playback timeout: ${JSON.stringify(trace)}`)), 30000);
    });
    gate.page = (url, params, res) => {
      if (url === `/progress/${nonce}`) {
        trace.push(Object.fromEntries(params));
        if (trace.length > 8) trace.shift();
        res.writeHead(204).end();
      } else if (url === `/${nonce}`) res.writeHead(200, { 'Content-Type': 'text/html' }).end(
        `<body><script src="/hls.js"></script><script src="/${nonce}.js"></script>`);
      else if (url === `/${nonce}.js`) res.writeHead(200, { 'Content-Type': 'text/javascript' }).end(script);
      else if (url === `/done/${nonce}`) { finish(Object.fromEntries(params)); res.writeHead(204).end(); }
      else return false;
      if (url === `/${nonce}` || url === `/${nonce}.js`) trace.push(url.endsWith('.js') ? 'script' : 'page');
      return true;
    };
    try {
      if (safari) execFileSync('open', ['-g', '-a', 'Safari', `${origin}/${nonce}`]);
      else { page = await browser.newPage(); await page.goto(`${origin}/${nonce}`); }
      const data = await done;
      console.log(label, data);
      assert.equal(data.error, undefined);
      assert.equal(+data.selected, options.mixed ? 1 : 0);
      for (const t of options.timings.tracks.slice(0, options.mixed ? 2 : 1)) {
        assert.ok(JSON.parse(data.offsets).some(value => Math.abs(value + t.primingSamples / t.sampleRate) < 1e-6));
      }
      for (const key of ['time', 'audio', 'video']) assert.ok(Math.abs(+data[key] * options.control.rate - options.control.count) <= 1);
      assert.ok(+data.width > 0 && (!options.encrypted || +data.delivered > 0));
    } finally { clearTimeout(timer); delete gate.page; await page?.close(); }
  }
}

export async function protectedSwitching(browser, origin, root, files, gate) {
  const jitter = process.argv.includes('--jitter');
  const recovery = process.argv.includes('--recovery');
  const defaults = process.argv.includes('--default-ewma');
  assert.ok(!(defaults && recovery));
  const reorder = process.argv.includes('--bframes');
  const checkDevices = process.argv.includes('--devices');
  const mixed = process.argv.includes('--mixed-aac');
  const transcode = process.argv.includes('--transcode');
  const backends = ['videotoolbox', 'videotoolbox-pipeline', 'videotoolbox-lanczos'].filter(b => process.argv.includes(`--${b}`));
  if (backends.length > 1) throw Error('Choose one video backend');
  const hardware = transcode && backends.length === 1;
  const resume = transcode && process.argv.includes('--resume');
  const hevcCopy = transcode && process.argv.includes('--copy-hevc');
  const copy = hevcCopy || (transcode && process.argv.includes('--copy'));
  const { index: facts, control } = transcode ? { index: {}, control: { rate: 48000, count: 362880 } }
    : fixtures(root, files, checkDevices ? 756 : recovery || defaults ? 12236 : 4236, reorder, mixed);
  if (reorder) facts.nativeTiming = true;
  const path = name => fileURLToPath(new URL(name, import.meta.url));
  const encode = mode => JSON.parse(execFileSync('php', transcode ? [path('./vod-transcode.php'), mode, hevcCopy ? 'copy-hevc' : copy ? 'copy' : 'encode',
    backends[0] ?? 'software', resume ? 'resume' : process.argv.includes('--recover') ? 'recover' : '']
    : [path('./vod-sdk.php'), 'grouped', '1', 'stream', mode, '2', 'switching'],
  { input: JSON.stringify(facts), cwd: root, maxBuffer: 64 * 1024 * 1024 }));
  if (transcode) execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', `testsrc2=size=${copy ? '640x360' : '1280x720'}:rate=25`,
    '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-f', 'lavfi', '-i', 'sine=frequency=880:sample_rate=44100',
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-t', '7.56', '-preset', 'veryfast',
    ...(hevcCopy ? ['-c:v', 'libx265', '-tag:v', 'hvc1', '-g', '80', '-x265-params',
      'pools=none:frame-threads=1:open-gop=0:scenecut=0:log-level=error']
      : ['-c:v', 'libx264', ...(copy ? ['-g', '80', '-sc_threshold', '0'] : [])]), '-c:a', 'aac', 'source.mp4'], { cwd: root });
  const release = encode('lab');
  const { index } = release;
  const clear = checkDevices && encode('clear');
  if (transcode) {
    const independent = encode('independent');
    if (hardware || resume) {
      // Hardware rate control can vary between runs. Verify each layout against its own bytes.
      const timeline = ({ index, objects, receipts }) => {
        for (const [key, size] of Object.entries(index.objects)) {
          const bytes = Buffer.from(objects[key], 'base64');
          assert.equal(bytes.length, size);
          assert.equal(createHash('sha256').update(bytes).digest('hex'), receipts[key].sha256);
        }
        return JSON.parse(JSON.stringify(index.tracks, (k, v) => ['lengthBytes', 'offsetBytes'].includes(k) ? undefined : v));
      };
      assert.deepEqual(timeline(independent), timeline(clear));
      assert.deepEqual(timeline(release), timeline(clear));
    } else {
      assert.deepEqual(independent.index, clear.index);
      assert.deepEqual(independent.receipts, clear.receipts);
    }
    console.log('Independent vs shared (clear)', independent.stats, clear.stats);
  }
  if (clear && !hardware && !resume) assert.deepEqual({ ...clear.index, profile: index.profile }, index);
  files.clear();
  for (const name of ['key', 'meta']) files.set(`/${name}.bin`, Buffer.from(release[name], 'base64'));
  for (const [key, bytes] of Object.entries(release.objects)) files.set(`/object/${key}`, Buffer.from(bytes, 'base64'));
  const worker = jitter ? undefined : (await build({ entryPoints: [path('../src/ump-record-worker.js')],
    bundle: true, write: false, format: 'esm' })).outputFiles[0].text;
  const digest = text => createHash('sha256').update(text).digest('base64');
  const protectedUrl = `${origin}/protected.m3u8`;
  for (const mode of jitter || recovery || defaults ? ['abr'] : reorder ? ['avc', 'hevc'] : ['avc', 'hevc', 'abr']) {
    const page = await browser.newPage();
    try {
      await page.goto(origin);
      if (mode === 'hevc' && !await page.evaluate(() => MediaSource.isTypeSupported('video/mp4; codecs="hvc1.1.6.L93.90"'))) {
        if (hevcCopy || hardware || resume) throw Error('HEVC playback requires HEVC MSE');
        console.log('SKIP HEVC: MSE unavailable');
        continue;
      }
      const { master, media } = release[mode === 'hevc' ? 'hevc' : 'video'];
      const playlists = { [protectedUrl]: digest(master) };
      files.set('/protected.m3u8', master);
      for (const [id, list] of Object.entries(media)) {
        files.set(`/playlist/${id}`, list);
        playlists[`${origin}/playlist/${id}?epoch=2`] = digest(list);
      }
      const units = Object.keys(media).flatMap(track => {
        const t = index.tracks[track];
        return [t.init, ...t.segments].map(u => ({ track, sequence: u.sequence ?? null, object: u.objectId,
          url: `${origin}/object/${u.objectId}?epoch=2`, etag: `"/object/${u.objectId}"`, offset: u.offsetBytes,
          length: u.lengthBytes, total: index.objects[u.objectId] }));
      });
      const requests = [];
      if (checkDevices) {
        if (!hardware && !resume) assert.deepEqual(clear[mode === 'hevc' ? 'hevc' : 'video'], { master, media });
        for (const encrypted of [false, true]) {
          const variant = (encrypted ? release : clear)[mode === 'hevc' ? 'hevc' : 'video'];
          files.set('/protected.m3u8', variant.master);
          for (const [id, list] of Object.entries(variant.media)) files.set(`/playlist/${id}`, list);
          for (const [key, bytes] of Object.entries((encrypted ? release : clear).objects)) files.set(`/object/${key}`, Buffer.from(bytes, 'base64'));
          const timings = (encrypted ? release : clear).timing;
          assert.deepEqual(timings, release.timing);
          await devices(browser, origin, gate, { worker, playlists, units, control, protectedUrl, encrypted, mode, mixed, timings });
        }
        continue;
      }
      page.on('request', req => requests.push(req.url()));
      let seed = 73, drops = 0;
      if (jitter) {
        await page.evaluate(async () => {
          window.Ump = await import('/pkg/experimental.js');
          window.clearVodAacConfig = (await import('/pkg/index.js')).clearVodAacConfig;
        });
        gate.jitter = async (req, res, data) => {
          seed = seed * 16807 % 2147483647;
          await new Promise(resolve => setTimeout(resolve, seed % 60));
          if (res.destroyed) return true;
          if (drops < 2 && req.url.includes('/zh/') && data.length > 1024 && seed % 3 === 0) {
            drops++;
            res.writeHead(206, { 'Content-Length': data.length });
            res.write(data.subarray(0, 512), () => res.destroy());
            return true;
          }
          return false;
        };
      } else await page.addScriptTag({ content: `window.clearVodAacConfig = ${clearVodAacConfig}; ${await pluginScript()}` });
      const abr = mode === 'abr';
      const ewma = await page.evaluate(setup, { worker, playlists, units, abr, defaults });
      if (defaults) {
        console.log('Default EWMA', ewma);
        assert.deepEqual(ewma, [3, 9]);
      }
      const rates = [];
      const changes = defaults ? ['high/2', 'video/6'] : recovery ? ['high/1', 'video/3', 'high/6', 'video/8'] : ['high/1', 'video/3'];
      let stalled = false, released = false;
      const stallGroup = 16, stallTime = stallGroup * 2 * 3.2;
      if (recovery) {
        let release;
        gate.paths = new Set(['high', 'video'].map(track => `/object/release/${track}/${stallGroup}.m4s`));
        await page.exposeFunction('onBufferWait', time => { if (Math.abs(time - stallTime) < 0.2) release?.(); });
        gate.hold = () => new Promise(resolve => {
          stalled = true;
          delete gate.hold;
          const timer = setTimeout(resolve, 8500);
          release = () => { released = true; clearTimeout(timer); resolve(); };
        });
      }
      let networkFailure;
      if (abr) {
        const cdp = await page.context().newCDPSession(page);
        await cdp.send('Network.enable');
        const rate = async mbps => {
          await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 15,
            downloadThroughput: mbps * 125000, uploadThroughput: -1 });
          rates.push(mbps);
        };
        await rate(6);
        let phase = 0;
        page.on('request', req => {
          if (phase >= changes.length || !req.url().includes(`/${changes[phase]}.m4s?`)) return;
          rate(++phase % 2 ? 1 : 6).catch(error => { networkFailure = error; });
        });
      }
      const result = await page.evaluate(play, { codec: mode, mode, control, interactive: !abr, protectedUrl }).catch(async error => {
        console.error(mode, rates, 'last deliveries', await page.evaluate(() => window.delivered.slice(-8)));
        throw error;
      });
      const delivered = await page.evaluate(() => window.delivered);
      const widths = result.flashes.filter(f => !recovery || f.time < stallTime).map(f => f.width).filter((w, i, a) => !i || w !== a[i - 1]);
      const tracks = [...new Set(delivered.map(id => id.split('/')[1]))];
      console.log(mode, { widths, tracks, rates, switches: result.switches, seeks: result.seeks, waits: result.waits,
        recoveriesMs: result.recoveries, groups: new Set(delivered).size, pulses: result.pulses.length, ends: [result.end, result.audio, result.video] });
      for (const name of ['key', 'meta']) assert.equal(requests.filter(u => u === `${origin}/${name}.bin`).length, 1);
      for (const end of [result.end, result.audio, result.video]) assert.ok(Math.abs(end * control.rate - control.count) <= 1);
      assert.ok(result.corrections > 0 && tracks.includes('zh'));
      if (abr) {
        if (networkFailure) throw networkFailure;
        if (jitter) {
          console.log('Injected disconnects', drops);
          assert.equal(drops, 2);
          assert.ok(requests.includes(`${origin}/pkg/ump-record-worker.js`));
        }
        assert.deepEqual(rates, recovery ? [6, 1, 6, 1, 6] : [6, 1, 6]);
        assert.ok(result.auto && tracks.includes('video') && tracks.includes('high'));
        assert.deepEqual(widths, recovery ? [320, 640, 320, 640, 320, 640] : [320, 640, 320, 640]);
        assert.equal(result.flashes.length, recovery || defaults ? 62 : 22);
        assert.equal(result.pulses.length, result.flashes.length);
        if (defaults) assert.deepEqual(result.waits, []);
        if (recovery) {
          assert.ok(stalled && released && result.waits.some(t => Math.abs(t - stallTime) < 0.2));
          assert.equal(result.recoveries.length, 1);
          assert.ok(result.recoveries[0] > 0 && result.recoveries[0] < 3000);
        }
      } else {
        assert.ok(result.switches.includes(1) && tracks.includes('en'));
        assert.deepEqual(widths, mode === 'avc' ? [320, 640] : [640]);
        for (const t of [20, 8, 40]) assert.ok(result.seeks.some(s => Math.abs(s - t) < 0.3));
        const times = [1, 3, 5, 7, 21, 9, 41, 42.2];
        assert.equal(result.flashes.length, times.length);
        assert.ok(result.flashes.every((f, i) => Math.abs(f.time - times[i]) < 0.041));
        assert.equal(result.pulses.length, 2 * times.length - 1);
        for (let i = 2; i < result.pulses.length; i += 2) {
          assert.ok(Math.abs(result.pulses[i].data - result.pulses[i - 1].data - 0.12) < 0.001);
        }
        for (const group of [3, 1, 6]) for (const track of ['en', mode === 'avc' ? 'high' : 'hevc']) {
          assert.ok(delivered.includes(`release/${track}/${group}.m4s`));
        }
      }
    } finally {
      await page.evaluate(() => window.cleanup?.());
      await page.close();
    }
  }
}
