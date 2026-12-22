import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { createServer } from 'node:http';
import { chromium } from 'playwright-core';
import { decode, lookup, makeIndex, representations } from './ump-meta-fixtures.mjs';

function randomReads(tracks, count) {
  let seed = 1, sum = 0;
  for (let i = 0; i < 10000; i++) {
    seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
    const track = tracks[seed % tracks.length];
    const u = lookup(track, track.first + (seed >>> 8) % count);
    sum += u.offsetBytes + u.lengthBytes + u.objectId.length;
  }
  return sum;
}

function worker() {
  self.onmessage = async ({ data: { format, version, count } }) => {
    try {
      const response = await fetch(`/${format}`, { cache: 'no-store' });
      const bytes = new Uint8Array(await response.arrayBuffer());
      const start = performance.now();
      const tracks = decode(bytes, format, version);
      const parsed = performance.now();
      self.postMessage({ parse: parsed - start });
      const before = performance.now();
      const sum = randomReads(tracks, count);
      self.postMessage({ sum, reads: performance.now() - before });
    } catch (error) { self.postMessage({ error: error.message }); }
  };
}

function trial(input) {
  return new Promise((resolve, reject) => {
    const start = performance.now();
    const w = new Worker('/worker.js');
    const timeout = setTimeout(() => finish(Error('worker timeout')), 15000);
    let ready, parse;
    function finish(error, result) {
      clearTimeout(timeout);
      w.terminate();
      if (error) reject(error);
      else resolve(result);
    }
    w.onerror = e => finish(Error(e.message));
    w.onmessage = ({ data }) => {
      if (data.error) return finish(Error(data.error));
      if ('parse' in data) {
        ready = performance.now() - start;
        parse = data.parse;
      } else finish(null, { ready, parse, ...data });
    };
    w.postMessage(input);
  });
}

// Page isolate proxy for the same decoder. Includes typed-array backing stores.
async function memory(browser, origin, input) {
  const page = await browser.newPage();
  try {
    await page.goto(origin);
    const cdp = await page.context().newCDPSession(page);
    const usage = async gc => {
      if (gc) await cdp.send('HeapProfiler.collectGarbage');
      const { usedSize, backingStorageSize } = await cdp.send('Runtime.getHeapUsage');
      return usedSize + backingStorageSize;
    };
    const base = await usage(true);
    await page.evaluate(async ({ format, version }) => {
      const response = await fetch(`/${format}`);
      window.retained = decode(new Uint8Array(await response.arrayBuffer()), format, version);
    }, input);
    const beforeGC = await usage(false) - base;
    await usage(true);
    return { beforeGC, retained: await usage(true) - base };
  } finally { await page.close(); }
}

function verify(index, payloads) {
  for (const [format, bytes] of Object.entries(payloads)) {
    const tracks = decode(bytes, format, index.versionId);
    assert.equal(tracks.length, index.tracks.length);
    for (const [i, t] of index.tracks.entries()) {
      assert.equal(tracks[i].id, t.trackId);
      for (const key of ['timescale', 'durationTicks', 'primingSamples', 'paddingSamples']) assert.equal(tracks[i][key], t[key]);
      for (const unit of [t.init, ...t.segments]) {
        const found = lookup(tracks[i], unit.sequence ?? null);
        for (const key of ['objectId', 'offsetBytes', 'lengthBytes']) assert.equal(found[key], unit[key]);
      }
      assert.equal(lookup(tracks[i], t.segments.length), undefined);
    }
    assert.throws(() => decode(bytes, format, 'stale'), /version/);
    assert.throws(() => decode(bytes.subarray(0, -1), format, index.versionId));
  }
  const extra = Buffer.concat([payloads.binary, Buffer.alloc(4)]);
  assert.throws(() => decode(extra, 'binary', index.versionId), /trailing/);
  const changed = Buffer.from(payloads.binary);
  changed[changed.length - 4] ^= 1;
  assert.throws(() => decode(changed, 'binary', index.versionId), /coverage/);
}

const shared = `${decode}\n${lookup}\n${randomReads}`;
let payloads, browser;
const server = createServer((req, res) => {
  res.setHeader('Cache-Control', 'no-store');
  res.setHeader('Cross-Origin-Opener-Policy', 'same-origin');
  res.setHeader('Cross-Origin-Embedder-Policy', 'require-corp');
  if (req.url === '/') return res.writeHead(200, { 'Content-Type': 'text/html' }).end(`<script>${shared}</script>`);
  if (req.url === '/worker.js') return res.writeHead(200, { 'Content-Type': 'text/javascript' }).end(`${shared}\n(${worker})();`);
  const key = req.url.slice(1);
  if (!payloads || !Object.hasOwn(payloads, key)) return res.writeHead(404).end();
  res.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': payloads[key].length }).end(payloads[key]);
});

try {
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  const origin = `http://127.0.0.1:${server.address().port}`;
  const executablePath = [process.env.CHROME_PATH, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome', '/usr/bin/chromium'].find(path => path && existsSync(path));
  browser = await chromium.launch({ executablePath });
  const page = await browser.newPage();
  await page.goto(origin);
  console.log('Chrome', browser.version(), 'Node', process.version, 'isolated', await page.evaluate(() => crossOriginIsolated));
  for (const [count, groupSize, width = 0] of [[4, 2], [2250, 100], [2250, 2250], [2250, 1], [2250, 1, 36]]) {
    const index = makeIndex(count, groupSize, width);
    payloads = representations(index);
    verify(index, payloads);
    const expected = randomReads(decode(payloads.full, 'full', index.versionId), count);
    const formats = Object.keys(payloads);
    const timings = new Map(formats.map(f => [f, []]));
    const request = format => ({ format, version: index.versionId, count });
    // Rotate order, discard one warm-up and record nine new workers per format.
    for (let i = 0; i < 10; i++) {
      for (const format of formats) {
        const result = await page.evaluate(trial, request(format));
        assert.equal(result.sum, expected);
        if (i) timings.get(format).push(result);
      }
      formats.push(formats.shift());
    }
    console.log(index.versionId, 'ID width', width || 'short', 'objects', index.objects.length, 'units', (count + 1) * index.tracks.length);
    console.log('format bytes medianReadyMs medianParseMs median10kMs beforeGCBytes retainedBytes');
    for (const [format, results] of timings) {
      const samples = [];
      for (let i = 0; i < 3; i++) samples.push(await memory(browser, origin, request(format)));
      const median = (key, rows = results) => rows.map(r => r[key]).sort((a, b) => a - b)[Math.floor(rows.length / 2)];
      console.log(format, payloads[format].length, ...['ready', 'parse', 'reads'].map(k => median(k).toFixed(3)),
        median('beforeGC', samples), median('retained', samples));
    }
  }
} finally {
  await browser?.close();
  server.close();
}
