import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { copyFileSync, mkdtempSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { config } from './ump-cdn.mjs';

const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8' }).trim();

async function measure(name, trace, size, sign, stats, hashes) {
  const slices = new Map();
  let client = 0;
  for (const { object, offset, length, total } of trace) {
    client += length;
    for (let p = Math.floor(offset / size) * size; p < offset + length; p += size) {
      slices.set(`${object}:${p}`, Math.min(size, total - p));
    }
  }
  // All observed requests resolve to canonical index rows, including cancelled retries.
  const unique = [...new Set(trace)].reduce((sum, row) => sum + row.length, 0);
  const origin = [...slices.values()].reduce((a, b) => a + b, 0);
  assert.ok(origin >= unique && unique > 0);
  const before = stats();
  for (const epoch of [2, 3]) {
    for (const { object, offset, length, total, etag } of trace) {
      const end = offset + length - 1;
      const response = await fetch(sign(name, object, epoch), { headers: { Range: `bytes=${offset}-${end}` },
        signal: AbortSignal.timeout(30000) });
      assert.equal(response.status, 206);
      assert.equal(response.headers.get('content-range'), `bytes ${offset}-${end}/${total}`);
      assert.equal(response.headers.get('etag'), etag);
      const body = Buffer.from(await response.arrayBuffer());
      assert.equal(body.length, length);
      assert.equal(createHash('sha256').update(body).digest('hex'), hashes.get(`${object}:${offset}`));
    }
    const after = stats();
    assert.equal(after.allowed - before.allowed, trace.length * (epoch - 1));
    // The adapter survives proxy replacement between slice sizes.
    assert.equal(after.versions[name] - (before.versions[name] ?? 0), slices.size);
    assert.equal(after.payload[name] - (before.payload[name] ?? 0), origin);
  }
  console.log('RustFS trace', name, JSON.stringify({ size, ranges: trace.length, client, unique, requests: slices.size, origin, warm: 0 }));
}

export async function runStoreCdn({ root, container, urls, rows, result, files, play }) {
  const dir = mkdtempSync(join(root, 'edge-'));
  const edge = `http://${docker('port', container, '8080/tcp')}`;
  const secret = randomBytes(32).toString('hex');
  const objects = {};
  const byOffset = new Map();
  for (const row of rows) {
    byOffset.set(`${row.object}:${row.offset}`, row);
    if (row.sequence !== null) continue;
    for (const name of ['browser', 'sequential', 'seek', 'abr']) {
      objects[`/object/${name}/${row.object}`] = { url: urls[row.url], total: row.total, etag: row.etag };
    }
  }
  const expires = Date.now() + 1200000;
  function sign(name, object, epoch) {
    const text = `/object/${name}/${object}?epoch=${epoch}&expires=${expires}`;
    return `${edge}${text}&sig=${createHmac('sha256', secret).update(text).digest('hex')}`;
  }
  writeFileSync(join(dir, 'manifest.json'), JSON.stringify({ secret, objects }), { mode: 0o600 });
  copyFileSync(new URL('./ump-cdn-origin.mjs', import.meta.url), join(dir, 'origin.mjs'));
  const network = ['--network', `container:${container}`];
  const backend = docker('run', '--pull=never', '--rm', '-d', ...network, '-v', `${dir}:/fixture:ro`,
    'node:22-alpine', 'node', '/fixture/origin.mjs');
  const stats = () => JSON.parse(docker('exec', backend, 'node', '-e',
    "fetch('http://127.0.0.1:9090/stats').then(r=>r.text()).then(console.log)"));
  const traces = {};
  try {
    for (const size of [1048576, 262144, 4194304]) {
      const conf = join(dir, `${size}.conf`);
      writeFileSync(conf, config('$local_origin', size, 2048));
      const proxy = docker('run', '--pull=never', '--rm', '-d', ...network, '-v', `${conf}:/etc/nginx/nginx.conf:ro`,
        '--entrypoint', 'nginx', 'nginx:stable-alpine', '-g', 'daemon off;');
      try {
        for (let i = 0; i < 60; i++) {
          const probe = await fetch(`${edge}/object/invalid`, { signal: AbortSignal.timeout(1000) }).catch(() => null);
          await probe?.body?.cancel();
          if (probe?.status === 403) break;
          if (i === 59) throw Error('Store CDN unavailable');
          await delay(100);
        }
        if (size === 1048576) {
          const signed = rows.map(row => ({ ...row, url: sign('browser', row.object, 1) }));
          for (const row of signed.filter(r => r.sequence === null)) {
            const path = `/playlist/${row.track}`;
            files.set(path, files.get(path).replaceAll(`/object/${row.object}`, () => row.url));
          }
          await play(files, signed);
          const { trace, versions, payload } = stats();
          assert.ok(trace.length > 0);
          console.log('Browser media at snapshot', { requests: versions.browser, bytes: payload.browser });
          const observed = trace.map(([object, offset, end]) => {
            const row = byOffset.get(`${object}:${offset}`);
            assert.equal(row.offset + row.length - 1, end);
            return row;
          });
          if (result.test) {
            assert.equal(new Set(observed.filter(row => row.sequence !== null).map(row => row.track)).size, 5);
            traces.abr = observed;
          } else {
            const tracks = ['video', 'en'].map(id => rows.filter(r => r.track === id));
            traces.sequential = Array.from({ length: 11 }, (_, i) => tracks.map(t => t[i])).flat();
            traces.seek = observed;
            for (const target of result.targets.filter(t => t.boundary)) {
              assert.ok(observed.some(r => r.track === 'video' && r.offset < target.boundary && r.offset + r.length > target.boundary));
            }
          }
        }
        for (const [name, trace] of Object.entries(traces)) await measure(name, trace, size, sign, stats, result.hashes);
      } finally { docker('rm', '-f', proxy); }
    }
  } finally { docker('rm', '-f', backend); }
}
