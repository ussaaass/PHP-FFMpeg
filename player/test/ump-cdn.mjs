import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { copyFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8' }).trim();
const digest = (bytes, encoding = 'hex') => createHash('sha256').update(bytes).digest(encoding);

export function config(origin, size, capacity = 64) {
  return `worker_processes 1;
events { worker_connections 512; }
http {
  access_log off;
  map $http_origin $local_origin { default ""; ~^http://127\\.0\\.0\\.1:[0-9]+$ $http_origin; }
  proxy_cache_path /tmp/slices keys_zone=media:4m max_size=${capacity}m inactive=5m;
  server {
    listen 8080;
    location = /authorize {
      internal;
      proxy_pass_request_body off;
      proxy_set_header Content-Length "";
      proxy_set_header X-Original-URI $request_uri;
      proxy_pass http://127.0.0.1:9090/auth;
    }
    location /object/ {
      if ($request_method != GET) { return 405; }
      auth_request /authorize;
      proxy_pass http://127.0.0.1:8081$uri;
      add_header Access-Control-Allow-Origin ${origin} always;
      add_header Access-Control-Expose-Headers "ETag, Content-Range, Content-Length, Content-Encoding" always;
      add_header Cache-Control no-store always;
    }
    location / { return 404; }
  }
  server {
    listen 127.0.0.1:8081;
    location /object/ {
      slice ${size};
      proxy_cache media;
      proxy_cache_key "$uri|$slice_range";
      proxy_cache_valid 206 5m;
      proxy_cache_lock on;
      proxy_set_header Range $slice_range;
      proxy_set_header Accept-Encoding "";
      proxy_pass http://127.0.0.1:9090$uri;
      add_header X-Cache $upstream_cache_status always;
    }
    location / { return 404; }
  }
}`;
}

export async function startCdn(root, origin, files, grants) {
  const dir = join(root, 'cdn');
  mkdirSync(dir);
  const secret = randomBytes(32).toString('hex');
  const size = Number(process.env.UMP_SLICE_BYTES ?? 65536);
  assert.ok([16384, 65536, 262144].includes(size));
  const objects = {};
  for (const [uri, bytes] of files) {
    if (!uri.startsWith('/object/')) continue;
    objects[uri] = digest(uri);
    writeFileSync(join(dir, objects[uri]), bytes);
  }
  // Separate cache keys keep deterministic range measurements independent of browser scheduling.
  const sample = Object.keys(objects).filter(u => u.startsWith('/object/A/')).sort((a, b) => files.get(b).length - files.get(a).length)[0];
  const uri = '/object/probe/crossing.m4s';
  const bytes = files.get(sample);
  assert.ok(bytes.length > size + 16);
  objects[uri] = objects[sample];
  objects['/object/outage/test.m4s'] = objects[sample];
  for (const unit of grants[0].units) objects[`/object/trace/${unit.object}`] = objects[`/object/${unit.object}`];
  writeFileSync(join(dir, 'manifest.json'), JSON.stringify({ secret, objects }), { mode: 0o600 });
  copyFileSync(new URL('./ump-cdn-origin.mjs', import.meta.url), join(dir, 'origin.mjs'));
  const conf = join(dir, 'nginx.conf');
  writeFileSync(conf, config(origin, size));
  const containers = [];
  const close = () => { if (containers.length) docker('rm', '-f', ...containers.reverse()); };
  try {
    const proxy = docker('run', '--pull=never', '--rm', '-d', '-p', '127.0.0.1::8080', '--tmpfs', '/tmp:rw,size=96m',
      '-v', `${conf}:/etc/nginx/nginx.conf:ro`, '--entrypoint', 'nginx', 'nginx:stable-alpine', '-g', 'daemon off;');
    containers.push(proxy);
    const backend = docker('run', '--pull=never', '--rm', '-d', '--network', `container:${proxy}`, '-v', `${dir}:/fixture:ro`,
      'node:22-alpine', 'node', '/fixture/origin.mjs');
    containers.push(backend);
    const edge = `http://${docker('port', proxy, '8080/tcp')}`;
    const stats = () => JSON.parse(docker('exec', backend, 'node', '-e',
      "fetch('http://127.0.0.1:9090/stats').then(r=>r.text()).then(console.log)"));
    function sign(uri, epoch, expires = Date.now() + 180000) {
      const text = `${uri}?epoch=${epoch}&expires=${expires}`;
      return `${edge}${text}&sig=${createHmac('sha256', secret).update(text).digest('hex')}`;
    }
    function issue(grant, expires) {
      const urls = new Map();
      for (const unit of grant.units) {
        const { pathname, searchParams } = new URL(unit.url);
        if (!urls.has(pathname)) urls.set(pathname, sign(pathname, searchParams.get('epoch'), expires));
        unit.url = urls.get(pathname);
        unit.etag = `"${digest(files.get(pathname))}"`;
      }
      for (const url of Object.keys(grant.playlists)) {
        const path = new URL(url).pathname;
        const text = files.get(path).replace(/\/object\/[^?"\s]+\?epoch=\d+/g, old => urls.get(old.split('?')[0]));
        files.set(path, text);
        grant.playlists[url] = digest(text, 'base64');
      }
    }
    for (const grant of grants) issue(grant);
    for (let i = 0; i < 60; i++) {
      const response = await fetch(`${edge}/object/invalid`).catch(() => null);
      if (response?.status === 403) break;
      if (i === 59) throw Error('CDN fixture unavailable');
      await delay(100);
    }
    async function read(url, start, end, status = 206, expected = bytes) {
      const response = await fetch(url, { headers: { Range: `bytes=${start}-${end}`, Origin: origin } });
      assert.equal(response.status, status);
      assert.equal(response.headers.get('access-control-allow-origin'), origin);
      const body = Buffer.from(await response.arrayBuffer());
      if (status === 206) {
        assert.equal(response.headers.get('content-range'), `bytes ${start}-${end}/${expected.length}`);
        assert.equal(response.headers.get('etag'), `"${digest(expected)}"`);
        assert.equal(Number(response.headers.get('content-length')), end - start + 1);
        assert.ok(body.equals(expected.subarray(start, end + 1)));
      }
      return response.headers.get('x-cache');
    }
    const start = size - 16, end = size + 15;
    const expires = Date.now() + 2000;
    const first = sign(uri, 100, expires);
    const concurrent = await Promise.all(Array.from({ length: 8 }, () => read(first, start, end)));
    assert.equal(concurrent.filter(status => status === 'MISS').length, 1);
    const cold = stats();
    assert.equal(cold.requests, 2);
    assert.equal(cold.bytes, Math.min(bytes.length, size * 2));
    await delay(Math.max(0, expires - Date.now() + 100));
    const fresh = sign(uri, 101);
    assert.equal(await read(fresh, start, end), 'HIT');
    const versionA = grants[0].units.find(u => u.track === 'zh').url;
    for (const bad of [first, fresh.replace('epoch=101', 'epoch=99'),
      versionA.replace('/A/', '/B/'), `${fresh}&epoch=100`, edge + uri]) await read(bad, start, end, 403);
    for (const headers of [{}, { Range: 'bytes=0-' }, { Range: 'bytes=1-0' }, { Range: 'bytes=0-1,4-5' }]) {
      const response = await fetch(fresh, { headers });
      assert.equal(response.status, 403);
      await response.arrayBuffer();
    }
    const warm = stats();
    assert.equal(warm.bytes, cold.bytes);
    assert.equal(warm.requests, cold.requests);
    assert.equal(warm.denied - cold.denied, 9);
    await read(fresh, bytes.length - 16, bytes.length - 1);
    await read(fresh, bytes.length, bytes.length + 1, 416);
    console.log('Slice probe', { size, concurrent: 8, bytesPerRequest: 32, originBytes: cold.bytes, warmBytes: 0, rejected: 9 });
    const trace = ['video', 'zh'].flatMap(track => {
      const units = grants[0].units.filter(u => u.track === track);
      assert.equal(units[0].sequence, null);
      assert.ok(units[1].sequence > 0 && units.at(-1).sequence > units[1].sequence);
      return [units[0], units[1], units.at(-1)];
    });
    assert.equal(trace.length, 6);
    const before = stats();
    const needed = new Map();
    let clientBytes = 0;
    for (const { object, offset, length, total } of trace) {
      clientBytes += length;
      for (let pos = Math.floor(offset / size) * size; pos < offset + length; pos += size) {
        needed.set(`${object}:${pos}`, Math.min(size, total - pos));
      }
    }
    for (const epoch of [200, 201]) {
      for (const { object, offset, length } of trace) {
        await read(sign(`/object/trace/${object}`, epoch), offset, offset + length - 1, 206, files.get(`/object/${object}`));
      }
      const after = stats();
      assert.equal(after.requests - before.requests, needed.size);
      assert.equal(after.bytes - before.bytes, [...needed.values()].reduce((sum, n) => sum + n, 0));
    }
    const playbackStart = stats();
    console.log('Startup and tail', { size, clientBytes, requests: needed.size, originBytes: playbackStart.bytes - before.bytes });
    return { edge, close, async verify(page) {
      const statuses = await page.evaluate(async ({ first, fresh, length }) => {
        const get = async (url, offset) => {
          const response = await fetch(url, { headers: { Range: `bytes=${offset}-${offset + 1}` } });
          await response.arrayBuffer();
          return response.status;
        };
        return Promise.all([get(first, 0), get(fresh, length), get(fresh, 0)]);
      }, { first, fresh, length: bytes.length });
      assert.deepEqual(statuses, [403, 416, 206]);
      const result = stats();
      assert.ok(result.versions.A && result.versions.B && result.allowed > playbackStart.allowed);
      assert.equal(result.denied, warm.denied + 1);
      console.log('CDN totals including probes', result);
    }, async lifecycle(page, worker, [old, renewed]) {
      const control = action => docker('exec', backend, 'node', '-e',
        `fetch('http://127.0.0.1:9090/${action}', {method:'POST'}).then(r=>{if(r.status!==204)process.exitCode=1})`);
      const deadline = Date.now() + 2500;
      issue(old, deadline);
      issue(renewed);
      const target = old.units.filter(u => u.track === 'video' && u.sequence !== null)[1];
      const matches = request => request.url() === target.url && request.headers().range ===
        `bytes=${target.offset}-${target.offset + target.length - 1}`;
      // Let the first fragment play, then send the next real hls.js request after expiry.
      const hold = async route => {
        if (matches(route.request())) await delay(Math.max(0, deadline - Date.now() + 100));
        await route.continue();
      };
      const matchUrl = url => url.href === target.url;
      await page.route(matchUrl, hold);
      const responses = [];
      const record = response => {
        if (matches(response.request())) responses.push(response.status());
      };
      page.on('response', record);
      try {
        const recovery = await page.evaluate(expireDuringPlayback, { edge, worker, old, renewed });
        assert.ok(responses.length > 0 && responses.every(status => status === 403));
        assert.ok(recovery.position > 0 && recovery.position <= 3.21 && Math.abs(recovery.end - 10.36) < 0.05);
        console.log('Expired media URL, replacement', recovery);
      } finally {
        page.off('response', record);
        await page.unroute(matchUrl, hold);
        console.log('Target media statuses', responses);
      }

      const outage = sign('/object/outage/test.m4s', 300);
      control('offline');
      await read(outage, 0, 31, 503);
      control('online');
      assert.equal(await read(outage, 0, 31), 'MISS');
      control('offline');
      assert.equal(await read(outage, 0, 31), 'HIT');
      await delay(3200);
      await read(outage, 0, 31, 503);
      control('online');
      const refresh = await Promise.all(Array.from({ length: 8 }, () => read(outage, 0, 31)));
      assert.equal(await read(outage, 0, 31), 'HIT');
      const recovered = stats();
      assert.equal(recovered.failures, 2);
      // Cache lock on a cold miss does not guarantee a single expired-entry refresh.
      const refills = recovered.versions.outage - 1;
      assert.ok(refills > 0 && refills <= refresh.length);
      assert.ok(refresh.every(status => status === 'EXPIRED' || status === 'HIT'));
      assert.equal(refresh.filter(status => status === 'EXPIRED').length, refills);
      assert.equal(recovered.payload.outage, (refills + 1) * size);
      console.log('Origin recovery', { refills, refresh });

      const a = renewed.units.find(u => u.track === 'zh');
      const b = grants[2].units.find(u => u.track === 'zh');
      const readVersion = (u, status = 206) => read(u.url, 0, 31, status, files.get(`/object/${u.object}`));
      assert.notEqual(a.etag, b.etag);
      await readVersion(b);
      assert.equal(await readVersion(a), 'HIT');
      const retained = stats();
      control('retire-A');
      await readVersion(a, 403);
      await readVersion({ ...a, url: sign(`/object/${a.object}`, 301) }, 403);
      assert.equal(await readVersion(b), 'HIT');
      const retired = stats();
      assert.equal(retired.requests, retained.requests);
      assert.equal(retired.denied - retained.denied, 2);
      console.log('Retained A rollback, retired A blocked, B still cached');
    } };
  } catch (error) { close(); throw error; }
}

async function expireDuringPlayback({ edge, worker, old, renewed }) {
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = true;
  const workerUrl = URL.createObjectURL(new Blob([worker], { type: 'text/javascript' }));
  let grant = old, position = 0, failed, timer;
  const stopped = new Promise(resolve => { failed = resolve; });
  const errors = [];
  const player = window.Ump.createUmpPlayback(Hls, video, { workerUrl, allowedOrigins: [location.origin, edge],
    authorize: () => ({ ...grant, expiresAt: Date.now() + 60000 }),
    onError(error) { errors.push(error.message); failed(); } });
  const timeout = new Promise((_, reject) => { timer = setTimeout(() => reject(Error(
    `Recovery timeout: old=${grant === old} position=${position} now=${video.currentTime} errors=${errors.length}`)), 90000); });
  try {
    video.ontimeupdate = () => { position = Math.max(position, video.currentTime); };
    await player.replace('A');
    await Promise.race([video.play(), timeout]);
    await Promise.race([stopped, timeout]);
    video.ontimeupdate = null;
    if (!video.paused || video.hasAttribute('src') || player.selection) throw Error('Expired generation still active');
    grant = renewed;
    const { generation } = await player.replace('A', position);
    const ended = new Promise(resolve => { video.onended = resolve; });
    await Promise.race([video.play(), timeout]);
    if (Math.abs(video.currentTime - position) > 0.3) throw Error('Resume position mismatch');
    await Promise.race([ended, timeout]);
    if (errors.length !== 1 || generation !== 2) throw Error('Unexpected generation');
    return { position, end: video.currentTime, generation, errors };
  } finally {
    clearTimeout(timer);
    player.dispose();
    video.remove();
    URL.revokeObjectURL(workerUrl);
  }
}
