import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { makeIndex } from './ump-meta-fixtures.mjs';
import { writeDescriptor } from './ump-meta-contract.mjs';
import { readDescriptor } from './ump-meta-read.mjs';

// Only playlist text may be speculative. Keep all media on the native loader.
async function run({ strategy, fault, workerSource, version, digests }) {
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = true;
  const controller = new AbortController();
  const { signal } = controller;
  const tasks = new Map();
  const aborted = [], completed = [];
  let hls, ready, playlists;
  const start = performance.now();
  const url = URL.createObjectURL(new Blob([workerSource], { type: 'text/javascript' }));
  const worker = new Worker(url);
  const path = id => `/grouped/${id}.m3u8`;
  function load(key) {
    if (tasks.has(key)) return tasks.get(key);
    const task = (async () => {
      const response = await fetch(key, { cache: 'no-store', signal, redirect: 'error' });
      if (!response.ok) throw Error('http');
      const bytes = await response.arrayBuffer();
      completed.push(key);
      if (key === '/meta.bin') {
        const valid = await new Promise((resolve, reject) => {
          worker.onmessage = e => resolve(e.data);
          worker.onerror = e => reject(Error(e.message));
          signal.addEventListener('abort', () => reject(signal.reason), { once: true });
          worker.postMessage({ bytes, version }, [bytes]);
        });
        if (!valid) throw Error('descriptor');
        ready = performance.now() - start;
        return;
      }
      const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));
      if (hash.toHex() !== digests[key]) throw Error('digest');
      return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    })().catch(error => {
      if (error.name === 'AbortError') aborted.push(key);
      throw error;
    });
    tasks.set(key, task);
    return task;
  }
  try {
    const initial = [load('/meta.bin')];
    if (strategy !== 'A') initial.push(load(path('master')));
    if (strategy === 'C') initial.push(load(path('video')), load(path(fault === 'miss' ? 'en' : 'zh')));
    await Promise.all(initial);
    await load(path('master'));
    // Fixed selection supplied by the harness; hls.js parses the same verified text.
    const selected = [path('master'), path('video'), path('zh')];
    const cache = new Map(await Promise.all(selected.map(async key => [origin + key, await load(key)])));
    playlists = performance.now() - start;
    class Cached extends Hls.DefaultConfig.loader {
      load(context, config, callbacks) {
        this.context = context;
        const target = new URL(context.url, location.href).href;
        const data = cache.get(target);
        if (!data) throw Error(`unexpected playlist ${target}`);
        this.stats.loading.start = this.stats.loading.first = this.stats.loading.end = performance.now();
        this.stats.loaded = this.stats.total = new TextEncoder().encode(data).length;
        queueMicrotask(() => {
          if (!signal.aborted) callbacks.onSuccess({ url: target, data, code: 200 }, this.stats, context, { url: target });
        });
      }
    }
    hls = new Hls({ pLoader: Cached, progressive: false, startLevel: 0 });
    return await new Promise((resolve, reject) => {
      video.requestVideoFrameCallback((now, frame) => resolve({ ready, playlists, frame: now - start, width: frame.width }));
      video.onerror = () => reject(Error(video.error.message));
      hls.on(Hls.Events.ERROR, (_, e) => reject(Error(`${e.details}: ${e.error?.message}`)));
      hls.once(Hls.Events.MEDIA_ATTACHED, () => hls.loadSource(path('master')));
      hls.attachMedia(video);
      video.play().catch(reject);
    });
  } catch (error) {
    controller.abort();
    await Promise.allSettled(tasks.values());
    return { error: error.message, aborted, completed };
  } finally {
    controller.abort();
    worker.terminate();
    URL.revokeObjectURL(url);
    hls?.destroy();
  }
}

export async function compareStartup(browser, origin, files) {
  const index = makeIndex(2250, 100);
  files.set('/meta.bin', writeDescriptor(index));
  const workerSource = `${readDescriptor}\nself.onmessage = ({data}) => {
    try { self.postMessage(readDescriptor(new Uint8Array(data.bytes), data.version).tracks.size === 9); }
    catch { self.postMessage(false); }
  };`;
  const keys = ['master', 'video', 'zh', 'en'].map(id => `/grouped/${id}.m3u8`);
  const hashes = Object.fromEntries(keys.map(k => [k, createHash('sha256').update(files.get(k)).digest('hex')]));
  async function trial(mbps, latency, strategy, fault) {
    const page = await browser.newPage();
    let timeout;
    try {
      await page.goto(origin);
      const cdp = await page.context().newCDPSession(page);
      await cdp.send('Network.enable');
      const rate = mbps * 125000;
      await cdp.send('Network.emulateNetworkConditions', { offline: false, latency, downloadThroughput: rate, uploadThroughput: rate });
      const requests = [], media = [], ranges = [];
      page.on('request', req => {
        const path = new URL(req.url()).pathname;
        if (/\.(bin|m3u8)$/.test(path)) requests.push(path);
        if (path.endsWith('.m4s')) media.push(path);
      });
      page.on('response', res => { if (res.status() === 206) ranges.push(new URL(res.url()).pathname); });
      const digests = { ...hashes };
      if (fault === 'digest') digests[keys[0]] = 'wrong';
      const version = fault === 'descriptor' ? 'stale' : index.versionId;
      const errors = new Promise((_, reject) => page.once('pageerror', reject));
      const result = await Promise.race([errors, page.evaluate(run, { strategy, fault, workerSource, version, digests }),
        new Promise((_, reject) => { timeout = setTimeout(() => reject(Error(`timeout ${strategy}: ${requests} ${media}`)), 15000); })]);
      if (fault && fault !== 'miss') {
        assert.equal(result.error, fault);
        assert.equal(media.length, 0);
        if (fault === 'digest') assert.ok(result.aborted.includes('/meta.bin'));
        console.log(strategy, fault, 'started', requests.length, 'completed', result.completed.length, 'aborted', result.aborted.length);
        return;
      }
      assert.equal(result.error, undefined);
      assert.equal(result.width, 320);
      assert.ok(result.frame > result.playlists && result.playlists >= result.ready);
      assert.deepEqual(requests.sort(), ['/meta.bin', ...keys.slice(0, fault === 'miss' ? 4 : 3)].sort());
      for (const id of ['video', 'zh']) assert.ok(ranges.filter(p => p.startsWith(`/grouped/${id}-`)).length >= 2);
      assert.ok(media.every(p => !p.startsWith('/grouped/en-')));
      return { ...result, requests: requests.length, media: media.length,
        bytes: requests.reduce((sum, key) => sum + Buffer.byteLength(files.get(key)), 0) };
    } finally { clearTimeout(timeout); await page.close(); }
  }
  for (const [mbps, latency] of [[10, 40], [2, 100]]) {
    const samples = { A: [], B: [], C: [] };
    for (const order of ['ABC', 'BCA', 'CAB']) {
      for (const strategy of order) samples[strategy].push(await trial(mbps, latency, strategy));
    }
    for (const [strategy, rows] of Object.entries(samples)) {
      const median = key => Math.round(rows.map(row => row[key]).sort((a, b) => a - b)[1]);
      console.log(mbps, latency, strategy, 'ready/lists/frame', median('ready'), median('playlists'), median('frame'),
        'requests/bytes', rows[0].requests, rows[0].bytes, 'media', rows.map(r => r.media));
    }
  }
  const miss = await trial(2, 100, 'C', 'miss');
  console.log('miss', miss.requests, miss.bytes, 'waste', Buffer.byteLength(files.get(keys[3])));
  for (const strategy of ['B', 'C']) await trial(2, 100, strategy, 'digest');
  for (const strategy of ['A', 'B', 'C']) await trial(2, 100, strategy, 'descriptor');
}
