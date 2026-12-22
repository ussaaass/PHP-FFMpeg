import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { grantFor } from './ump-grants.mjs';
import { pluginScript } from './ump-protected.mjs';
import { clearVodAacConfig } from '../src/vod-aac.js';

let scenario;

// Only intercept the first video media unit. Leave init and concurrent audio untouched.
export function intercept(req, res, body, data) {
  if (!scenario || req.url !== scenario.path || req.headers.range !== scenario.range) return false;
  const { mode, target, attempts } = scenario;
  attempts.push(req.headers.range);
  if (attempts.length > 1 && mode !== 'persistent') return false;
  const start = target.offset, end = start + data.length - 1;
  const headers = { 'Content-Range': `bytes ${start}-${end}/${body.length}`, ETag: target.etag,
    'Content-Length': data.length, 'Cache-Control': 'no-store' };
  if (mode === '503' || mode === 'persistent') res.writeHead(503).end();
  else if (mode === '416') res.writeHead(416).end();
  else if (mode === 'redirect') res.writeHead(302, { Location: `${req.url}&moved=1` }).end();
  else if (mode === 'whole') res.writeHead(200, { ETag: target.etag }).end(body);
  else if (mode === 'headers') return true; // The client must cancel the stalled request.
  else if (mode === 'disconnect' || mode === 'stall') {
    res.writeHead(206, headers);
    res.write(data.subarray(0, data.length >> 1), () => { if (mode === 'disconnect') res.destroy(); });
  } else {
    if (mode === 'shift') headers['Content-Range'] = `bytes ${start + 1}-${end + 1}/${body.length}`;
    if (mode === 'total') headers['Content-Range'] = `bytes ${start}-${end}/${body.length + 1}`;
    if (mode === 'etag') headers.ETag = '"different"';
    if (mode === 'encoding') headers['Content-Encoding'] = 'x-unsupported';
    if (mode === 'short') {
      data = data.subarray(1);
      headers['Content-Length'] = data.length;
    }
    if (mode === 'corrupt') { data = Buffer.from(data); data[0] ^= 1; }
    res.writeHead(206, headers).end(data);
  }
  return true;
}

async function play({ grant, target }) {
  const events = [], delivered = [];
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = true;
  let finish;
  const done = new Promise(resolve => { finish = resolve; });
  const plugin = window.Ump.createUmpPlugin(Hls, { ...grant, generation: 1, workerUrl: window.workerUrl, expiresAt: Date.now() + 30000 }, {
    onError: error => finish(error.message),
    prepareMedia(row, clear) {
      if (row.track === target.track && row.sequence !== null) delivered.push(row.sequence);
      return clear;
    },
  });
  const retry = { maxNumRetry: 2, retryDelayMs: 100, maxRetryDelayMs: 200 };
  const fragLoadPolicy = { default: { maxTimeToFirstByteMs: 700, maxLoadTimeMs: 1500, timeoutRetry: retry, errorRetry: retry } };
  const timeout = setTimeout(() => finish('Harness timeout'), 20000);
  let hls;
  try {
    await plugin.ready;
    hls = new Hls(window.aac(Hls, grant.timing, { ...plugin.config, fragLoadPolicy }));
    hls.on(Hls.Events.ERROR, (_, e) => {
      events.push([e.details, e.response?.code ?? null]);
      if (e.fatal) finish(e.details);
    });
    video.onended = () => finish('ended');
    hls.attachMedia(video);
    hls.loadSource(grant.entryUrl);
    video.play().catch(e => finish(e.name));
    const outcome = await done;
    return { outcome, events, delivered, end: video.currentTime };
  } finally {
    clearTimeout(timeout);
    plugin.dispose();
    hls?.destroy();
    video.remove();
  }
}

export async function checkNetwork(browser, origin, root, files, baseline) {
  const path = name => fileURLToPath(new URL(name, import.meta.url));
  const release = JSON.parse(execFileSync('php', [path('./vod-sdk.php'), 'grouped', '1', 'stream', 'lab', '2'],
    { input: JSON.stringify(baseline), cwd: root, maxBuffer: 32 * 1024 * 1024 }));
  for (const [id, bytes] of Object.entries(release.objects)) files.set(`/object/${id}`, Buffer.from(bytes, 'base64'));
  const grant = grantFor(origin, files, release, 1);
  const video = grant.units.filter(u => u.track === 'video' && u.sequence !== null);
  const target = video[0];
  const range = `bytes=${target.offset}-${target.offset + target.length - 1}`;
  const page = await browser.newPage();
  try {
    await page.goto(origin);
    const installed = process.argv.includes('--installed');
    if (installed) await page.evaluate(async () => {
      window.Ump = await import('/pkg/experimental.js');
      window.aac = (await import('/pkg/index.js')).clearVodAacConfig;
    });
    else {
      const bundle = await build({ entryPoints: [path('../src/ump-record-worker.js')], bundle: true, write: false, format: 'esm' });
      await page.addScriptTag({ content: `window.aac = ${clearVodAacConfig}; ${await pluginScript()}` });
      await page.evaluate(source => { window.workerUrl = URL.createObjectURL(new Blob([source], { type: 'text/javascript' })); }, bundle.outputFiles[0].text);
    }
    const requests = [];
    page.on('request', req => requests.push(req.url()));
    const failures = { corrupt: 'UMP rejected', persistent: 'fragLoadError', redirect: 'Unexpected response URL' };
    for (const mode of ['whole', 'shift', 'total', 'etag', 'encoding', 'short', 'corrupt', '416', 'redirect', 'persistent',
      '503', 'disconnect', 'headers', 'stall']) {
      requests.length = 0;
      scenario = { mode, target, path: target.url.slice(origin.length), range, attempts: [] };
      const result = await page.evaluate(play, { grant, target });
      console.log(mode, scenario.attempts, result);
      if (installed) assert.ok(requests.includes(`${origin}/pkg/ump-record-worker.js`));
      for (const url of [grant.keyUrl, grant.metaUrl, grant.entryUrl]) assert.equal(requests.filter(u => u === url).length, 1);
      const recover = ['503', 'disconnect', 'headers', 'stall'].includes(mode);
      assert.equal(scenario.attempts.length, recover ? 2 : mode === 'persistent' ? 3 : 1);
      assert.deepEqual(result.delivered, recover ? video.map(u => u.sequence) : []);
      if (recover) {
        assert.equal(result.outcome, 'ended');
        assert.ok(result.events.some(([detail]) => detail === (['headers', 'stall'].includes(mode) ? 'fragLoadTimeOut' : 'fragLoadError')));
        assert.ok(Math.abs(result.end * grant.timing.sampleRate - grant.timing.validSamples) <= 1);
      } else {
        assert.equal(result.outcome, failures[mode] ?? 'Range mismatch');
      }
    }
  } finally { scenario = undefined; await page.close(); }
}
