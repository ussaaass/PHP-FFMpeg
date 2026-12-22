import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { play } from './ump-av-sync.mjs';
import { grantFor } from './ump-grants.mjs';
import { pluginScript } from './ump-protected.mjs';
import { clearVodAacConfig } from '../src/vod-aac.js';

function encode(root, centiseconds) {
  const seconds = String(centiseconds / 100);
  const tail = centiseconds * 480 - 7680;
  const sources = {
    video: `color=c=black:size=320x180:rate=25,drawbox=x=0:y=0:w=64:h=64:color=white:t=fill:` +
      `enable='between(mod(n,50),25,27)+between(n,${tail / 1920},${tail / 1920 + 2})'`,
    zh: `aevalsrc='0.9*(eq(mod(n,96000),48000)+eq(n,${tail}))':s=48000`,
  };
  for (const [id, source] of Object.entries(sources)) {
    const codec = id === 'zh' ? ['-c:a', 'aac', '-profile:a', 'aac_low'] :
      ['-c:v', 'libx264', '-preset', 'ultrafast', '-profile:v', 'baseline', '-level', '3.0', '-g', '80', '-sc_threshold', '0'];
    execFileSync('ffmpeg', ['-nostdin', '-v', 'error', '-f', 'lavfi', '-i', source, '-t', seconds, ...codec,
      '-f', 'hls', '-hls_playlist_type', 'vod', '-hls_time', '3.2', '-hls_segment_type', 'fmp4',
      '-hls_fmp4_init_filename', `${id}.mp4`, '-hls_segment_filename', `${id}-%d.m4s`, `${id}.m3u8`], { cwd: root });
  }
  const pcm = execFileSync('ffmpeg', ['-v', 'error', '-i', 'zh.m3u8', '-t', '2', '-f', 'f32le', 'pipe:1'], { cwd: root });
  const samples = new Float32Array(pcm.buffer, pcm.byteOffset, pcm.length / 4);
  let peak = 48000;
  for (let i = peak; i < 52096; i++) if (Math.abs(samples[i]) > Math.abs(samples[peak])) peak = i;
  assert.ok(samples[peak] > 0.05);
  return peak - 48000;
}

async function setup({ grant, worker, seconds }) {
  const timings = [], pending = new Map(), seen = new Set();
  let bytes = 0;
  // Measure round trips including queues and transfers, without changing the Worker protocol.
  window.Worker = class extends Worker {
    constructor(...args) {
      super(...args);
      this.addEventListener('message', ({ data }) => {
        if (!pending.has(data.id)) return;
        timings.push(performance.now() - pending.get(data.id));
        pending.delete(data.id);
      });
    }
    postMessage(message, transfer) {
      if (message.type === 'decrypt') pending.set(message.id, performance.now());
      super.postMessage(message, transfer);
    }
  };
  const workerUrl = worker && URL.createObjectURL(new Blob([worker], { type: 'text/javascript' }));
  const plugin = window.Ump.createUmpPlugin(Hls, { ...grant, workerUrl, generation: 1, expiresAt: Date.now() + (seconds + 300) * 1000 }, {
    onError: error => window.rejectPlayback?.(error),
    prepareMedia(unit, clear) {
      seen.add(`${unit.track}:${unit.sequence}`);
      bytes += clear.byteLength;
      return clear;
    },
  });
  await plugin.ready;
  if (workerUrl) URL.revokeObjectURL(workerUrl);
  window.protectedConfig = { ...plugin.config, backBufferLength: 30 };
  window.measure = () => ({ timings, bytes, unique: seen.size, pending: pending.size });
  window.cleanup = plugin.dispose;
}

export async function checkEndurance(browser, origin, root, files) {
  const full = process.argv.includes('--full');
  const centiseconds = full ? 720236 : 2636;
  const seconds = centiseconds / 100;
  const path = name => fileURLToPath(new URL(name, import.meta.url));
  const delay = encode(root, centiseconds);
  const release = JSON.parse(execFileSync('php', [path('./ump-endurance.php'), String(centiseconds), String(delay)],
    { cwd: root, maxBuffer: 16 * 1024 * 1024 }));
  for (const id of Object.keys(release.index.objects)) files.set(`/object/${id}`, readFileSync(join(root, id.replaceAll('/', '-'))));
  const grant = grantFor(origin, files, release, 2);
  const control = { rate: 48000, count: centiseconds * 480, delay };
  console.log('Endurance', { seconds, delay, units: grant.units.length, objects: Object.keys(release.index.objects).length,
    metaBytes: Buffer.byteLength(release.meta, 'base64'), phpPeak: release.phpPeak });
  const page = await browser.newPage();
  const heap = [], requests = new Map();
  let timer, failed = false, closing = false;
  const report = event => console.error('Endurance interrupted', { event, uptime: process.uptime(), samples: heap.length });
  const disconnected = () => { if (!closing) report('browser disconnected'); };
  const terminated = () => report('SIGTERM');
  process.once('SIGTERM', terminated);
  browser.once('disconnected', disconnected);
  page.once('crash', () => report('page crash'));
  page.once('close', () => { if (!closing) report('page closed'); });
  try {
    page.on('request', req => requests.set(req.url(), (requests.get(req.url()) ?? 0) + 1));
    await page.goto(origin);
    const installed = process.argv.includes('--installed');
    let worker;
    if (installed) await page.evaluate(async () => {
      window.Ump = await import('/pkg/experimental.js');
      window.clearVodAacConfig = (await import('/pkg/index.js')).clearVodAacConfig;
    });
    else {
      await page.addScriptTag({ content: `window.clearVodAacConfig = ${clearVodAacConfig}; ${await pluginScript()}` });
      const bundle = await build({ entryPoints: [path('../src/ump-record-worker.js')], bundle: true, format: 'esm', write: false });
      worker = bundle.outputFiles[0].text;
    }
    await page.evaluate(setup, { grant, worker, seconds });
    if (installed) assert.equal(requests.get(`${origin}/pkg/ump-record-worker.js`), 1);
    const cdp = await page.context().newCDPSession(page);
    let sampleError;
    const sample = async () => {
      heap.push((await cdp.send('Runtime.getHeapUsage')).usedSize);
      if (full && heap.length % 20 === 0) console.log('Checkpoint', {
        position: await page.evaluate(() => document.querySelector('video')?.currentTime), heapBytes: heap.at(-1),
      });
    };
    await sample();
    timer = setInterval(() => sample().catch(error => { sampleError = error; }), full ? 30000 : 5000);
    const start = performance.now();
    const r = await page.evaluate(play, { control, mode: 'endurance', protectedUrl: grant.entryUrl });
    const elapsed = (performance.now() - start) / 1000;
    clearInterval(timer);
    await sample();
    if (sampleError) throw sampleError;
    const m = await page.evaluate(() => window.measure());
    const sorted = m.timings.sort((a, b) => a - b);
    console.log('Playback', { elapsed, markers: r.flashes.length, pulses: r.pulses.length, waits: r.waits.slice(0, 10),
      ends: [r.end, r.video, r.audio], heapBytes: [heap[0], Math.max(...heap), heap.at(-1)], samples: heap.length,
      unique: m.unique, bytes: m.bytes, corrections: r.corrections, recoveriesMs: r.recoveries.slice(0, 10),
      roundTripMs: [sorted[Math.floor(sorted.length / 2)], sorted[Math.floor(sorted.length * 0.95)], sorted.at(-1)] });
    for (const url of [grant.keyUrl, grant.metaUrl, grant.entryUrl]) assert.equal(requests.get(url), 1);
    assert.equal(m.unique, grant.units.length);
    assert.equal(sorted.length, m.unique);
    assert.equal(m.pending, 0);
    assert.ok(elapsed >= seconds - 1);
    for (const end of [r.end, r.video, r.audio]) assert.ok(Math.abs(end * control.rate - control.count) <= 1);
    assert.equal(r.flashes.length, Math.floor(seconds / 2) + 1);
    assert.equal(r.pulses.length, r.flashes.length);
    const expected = r.flashes.map((_, i) => i === r.flashes.length - 1 ? seconds - 0.16 : 2 * i + 1);
    for (const clock of ['graph', 'output']) {
      const offsets = r.flashes.map((frame, i) => r.pulses[i][clock] - frame.display);
      const median = values => values.sort((a, b) => a - b)[Math.floor(values.length / 2)];
      const n = Math.min(15, Math.floor(offsets.length / 2));
      const first = median(offsets.slice(0, n)), last = median(offsets.slice(-n));
      assert.ok(offsets.every(Number.isFinite));
      const midpoint = full ? median(offsets.slice(1793, 1808)) : undefined;
      console.log(clock, { first, midpoint, last, changeMs: last - first, window: n });
    }
    assert.ok(r.flashes.every((frame, i) => Math.abs(frame.time - expected[i]) < 0.041));
    assert.equal(r.waits.length, 0);
  } catch (error) {
    failed = true;
    throw error;
  } finally {
    closing = true;
    clearInterval(timer);
    process.off('SIGTERM', terminated);
    browser.off('disconnected', disconnected);
    try {
      if (!page.isClosed()) await page.evaluate(() => window.cleanup?.());
      await page.close();
    } catch (error) {
      if (!failed) throw error;
    }
  }
}
