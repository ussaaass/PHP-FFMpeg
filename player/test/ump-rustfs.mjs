import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { createInterface } from 'node:readline';
import { createHash, randomBytes } from 'node:crypto';
import { linkSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { open } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright-core';
import { buildFixtures } from './ump-clear-fixtures.mjs';
import { exercise, pluginScript } from './ump-protected.mjs';
import { hdSource } from './vod-hd-source.mjs';
import { seekHd, seekTargets } from './ump-hd-seek.mjs';
import { playHd, monitorHd } from './ump-hd-play.mjs';
import { decryptUmpUnit, openUmpMeta } from '../src/ump-protection.js';

// Optional test dependencies only. Never use credentials or data from the running service.
const require = createRequire(import.meta.url);
const s3 = require('@aws-sdk/client-s3');
const { getSignedUrl } = require('@aws-sdk/s3-request-presigner');
const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', env }).trim();
const token = () => randomBytes(16).toString('hex');
const env = { ...process.env, RUSTFS_ACCESS_KEY: token().slice(0, 16), RUSTFS_SECRET_KEY: token() };
const image = docker('inspect', '-f', '{{.Image}}', 'rustfs-container');
const Bucket = `ump-${token()}`;
const root = mkdtempSync(join(tmpdir(), 'ump-store-'));
const path = name => fileURLToPath(new URL(name, import.meta.url));
let container, client, browser, endpoint;
const cdn = process.argv.includes('--cdn');
const send = (action, input = {}) => client.send(new s3[`${action}Command`]({ Bucket, ...input }));
const sign = Key => getSignedUrl(client, new s3.GetObjectCommand({ Bucket, Key }), { expiresIn: process.argv.includes('--soak') ? 8100 : 300 });

async function start(large) {
  const storage = large ? ['-v', '/data'] : ['--tmpfs', '/data:uid=10001,gid=10001,size=256m'];
  container = docker('run', '--rm', '-d', '-p', '127.0.0.1::9000', ...(cdn ? ['-p', '127.0.0.1::8080'] : []), ...storage,
    '-e', 'RUSTFS_ACCESS_KEY', '-e', 'RUSTFS_SECRET_KEY', image);
  endpoint = `http://${docker('port', container, '9000/tcp')}`;
  for (let i = 0; i < 60; i++) {
    if ((await fetch(`${endpoint}/health/ready`, { signal: AbortSignal.timeout(1000) }).catch(() => null))?.ok) break;
    if (i === 59) throw Error('Temporary RustFS did not become ready');
    await delay(250);
  }
  client = new s3.S3Client({ endpoint, region: 'us-east-1', forcePathStyle: true,
    credentials: { accessKeyId: env.RUSTFS_ACCESS_KEY, secretAccessKey: env.RUSTFS_SECRET_KEY } });
  await send('CreateBucket');
  console.log('Temporary RustFS ready', image.slice(0, 19));
}

async function resumeStore() {
  const secret = randomBytes(32), records = [], committed = new Set(), uploaded = new Set();
  let ranges = 0, aborted = false, result;
  execFileSync('ffmpeg', ['-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
    '-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-f', 'lavfi', '-i', 'sine=frequency=880:sample_rate=44100',
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-t', '32.36', '-c:v', 'libx264', '-preset', 'ultrafast', '-c:a', 'alac', 'source.mp4'], { cwd: root });
  const read = async (Key, Range) => {
    const response = await send('GetObject', { Key, Range });
    assert.equal(response.$metadata.httpStatusCode, Range ? 206 : 200);
    return Buffer.from(await response.Body.transformToByteArray());
  };
  const receipt = bytes => ({ lengthBytes: bytes.length, sha256: createHash('sha256').update(bytes).digest('hex') });
  for (const attempt of [0, 1]) {
    async function dispatch(op, id, value, length) {
      if (op === 'open') return [secret.toString('base64'), records, attempt ? 8 : 0];
      if (op === 'put') {
        assert.ok(!uploaded.has(id));
        await send('PutObject', { Key: id, Body: Buffer.from(value, 'base64'), IfNoneMatch: '*' });
        uploaded.add(id);
        return receipt(await read(id));
      }
      if (op === 'receipt') return receipt(await read(id));
      if (op === 'range') {
        assert.ok(attempt && committed.has(id));
        ranges++;
        return (await read(id, `bytes=${value}-${value + length - 1}`)).toString('base64');
      }
      if (op === 'commit') {
        if (!attempt && records.length === 8) return false;
        const key = JSON.parse(id)[3];
        assert.ok(uploaded.has(key) && !committed.has(key));
        records.push(id);
        committed.add(key);
      } else if (op === 'abort') aborted = true;
      else if (op === 'finish') result = { index: id, receipts: value };
      else throw Error('Unknown recovery operation');
      return true;
    }
    const child = spawn('php', ['-d', 'display_errors=stderr', path('./vod-resume-store.php')], { cwd: root, stdio: ['pipe', 'pipe', 'inherit'] });
    const exit = once(child, 'close');
    try {
      for await (const line of createInterface({ input: child.stdout })) {
        child.stdin.write(JSON.stringify(await dispatch(...JSON.parse(line))) + '\n');
      }
    } finally {
      child.stdin.end();
      await exit;
    }
    assert.equal((await exit)[0], attempt ? 0 : 41);
    if (!attempt) {
      assert.ok(aborted && !result && records.length === 8);
      const leftovers = (await send('ListObjectsV2')).Contents.filter(({ Key }) => !committed.has(Key));
      assert.equal(leftovers.length, 1);
      const [{ Key }] = leftovers;
      assert.ok(uploaded.delete(Key));
      await send('DeleteObject', { Key });
      aborted = false;
    }
  }
  assert.ok(result && !aborted && ranges >= 16);
  assert.equal(uploaded.size, records.length + 1);
  const { mapping } = await openUmpMeta(await read('store/meta.bin'), 'store', secret, 2);
  let units = 0;
  for (const Key of uploaded) {
    const bytes = await read(Key);
    assert.deepEqual(receipt(bytes), result.receipts[Key]);
    for (const [track, sequence, object, offset, length, total, nonce, tag] of mapping) {
      if (object !== Key) continue;
      assert.equal(total, bytes.length);
      const kind = sequence === null ? 'init' : 'media';
      await decryptUmpUnit(bytes.subarray(offset, offset + length), { release: 'store', track, kind, sequence, object, offset, length }, secret, nonce, tag);
      units++;
    }
    await send('DeleteObject', { Key });
  }
  assert.equal(units, 48);
  for (const track of Object.values(result.index.tracks)) assert.equal(track.durationTicks * 100, 3236 * track.timescale);
  console.log('RustFS resumed', { retained: 8, orphanRemoved: 1, ranges, units, media: records.length });
}

async function largeMedia() {
  const Key = 'large.mp4', boundary = 2 ** 32, chunk = 32 * 1024 ** 2;
  const input = join(root, Key);
  // CBR filler keeps encoding cheap while producing real 64-bit byte offsets.
  execFileSync('ffmpeg', ['-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'color=size=320x180:rate=25',
    '-t', '1080', '-c:v', 'libx264', '-threads', '1', '-preset', 'ultrafast', '-g', '80',
    '-b:v', '32M', '-maxrate', '32M', '-bufsize', '32M', '-x264-params', 'nal-hrd=cbr',
    '-movflags', 'frag_keyframe+empty_moov+default_base_moof', input]);
  const total = statSync(input).size;
  assert.ok(total > boundary + 65536);
  const file = await open(input);
  const read = async (offset, size) => {
    const data = Buffer.alloc(size);
    const { bytesRead } = await file.read(data, 0, size, offset);
    assert.equal(bytesRead, size);
    return data;
  };
  const Parts = [], expected = createHash('sha256');
  let UploadId;
  try {
    ({ UploadId } = await send('CreateMultipartUpload', { Key }));
    for (let offset = 0; offset < total; offset += chunk) {
      const Body = await read(offset, Math.min(chunk, total - offset));
      expected.update(Body);
      const PartNumber = Parts.length + 1;
      const { ETag } = await send('UploadPart', { Key, UploadId, PartNumber, Body });
      Parts.push({ ETag, PartNumber });
    }
    await send('CompleteMultipartUpload', { Key, UploadId, MultipartUpload: { Parts } });
    UploadId = undefined;
    assert.equal((await send('HeadObject', { Key })).ContentLength, total);
    for (const offset of [boundary - 65536, boundary - 32768, boundary + 1, total - 65536]) {
      const range = `${offset}-${offset + 65535}`;
      const res = await send('GetObject', { Key, Range: `bytes=${range}` });
      assert.equal(res.$metadata.httpStatusCode, 206);
      assert.equal(res.ContentRange, `bytes ${range}/${total}`);
      assert.deepEqual(Buffer.from(await res.Body.transformToByteArray()), await read(offset, 65536));
    }
    const actual = createHash('sha256');
    for await (const bytes of (await send('GetObject', { Key })).Body) actual.update(bytes);
    assert.equal(actual.digest('hex'), expected.digest('hex'));
    console.log('Large media verified', { total, parts: Parts.length, ranges: 4 });
  } finally {
    await file.close();
    if (UploadId) await send('AbortMultipartUpload', { Key, UploadId });
    await send('DeleteObject', { Key });
  }
}

async function multipart() {
  const Key = 'multipart.bin';
  const { UploadId } = await send('CreateMultipartUpload', { Key });
  const parts = [randomBytes(5 * 1024 * 1024), randomBytes(32768)];
  const Parts = await Promise.all(parts.map(async (Body, i) => {
    const PartNumber = i + 1;
    const { ETag } = await send('UploadPart', { Key, UploadId, PartNumber, Body });
    return { PartNumber, ETag };
  }));
  await send('CompleteMultipartUpload', { Key, UploadId, MultipartUpload: { Parts } });
  const offset = parts[0].length - 16;
  const response = await send('GetObject', { Key, Range: `bytes=${offset}-${offset + 31}` });
  assert.equal(response.$metadata.httpStatusCode, 206);
  assert.deepEqual(Buffer.from(await response.Body.transformToByteArray()), Buffer.concat([parts[0].subarray(-16), parts[1].subarray(0, 16)]));
  const aborted = await send('CreateMultipartUpload', { Key: 'cancel' });
  await send('UploadPart', { Key: 'cancel', UploadId: aborted.UploadId, PartNumber: 1, Body: parts[1] });
  await send('AbortMultipartUpload', { Key: 'cancel', UploadId: aborted.UploadId });
  assert.equal((await send('ListMultipartUploads')).Uploads?.length ?? 0, 0);
  await send('DeleteObject', { Key });
  console.log('Multipart completion, cross-part range and cancellation passed');
}


async function runPage(files, options, safari) {
  const nonce = token();
  let finish;
  const result = new Promise(resolve => { finish = resolve; });
  const server = createServer((req, res) => {
    const url = new URL(req.url, 'http://localhost');
    if (req.headers.host !== `127.0.0.1:${server.address().port}`) return res.writeHead(403).end();
    if (url.pathname === `/done/${nonce}`) {
      finish({ ...Object.fromEntries(url.searchParams), ua: req.headers['user-agent'] });
      return res.writeHead(204).end();
    }
    const file = files.get(url.pathname);
    if (!file) return res.writeHead(404).end();
    const mime = url.pathname.endsWith('.js') ? 'text/javascript' : url.pathname.endsWith('.bin') ? 'application/octet-stream' :
      url.pathname === `/${nonce}` ? 'text/html' : 'application/vnd.apple.mpegurl';
    res.writeHead(200, { 'Content-Type': mime, 'Cache-Control': 'no-store', 'Referrer-Policy': 'no-referrer' }).end(file);
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = `http://127.0.0.1:${server.address().port}`;
  const digests = {};
  for (const [key, text] of files) if (key.startsWith('/playlist/') || key === '/protected.m3u8') {
    digests[origin + key + (key.startsWith('/playlist/') ? '?epoch=2' : '')] = createHash('sha256').update(text).digest('base64');
  }
  files.set(`/${nonce}`, '<meta charset="utf-8"><title>VOD test</title><body><script src="/hls.js"></script><script src="/run.js"></script>');
  const aac = await build({ entryPoints: [path('../src/vod-aac.js')], bundle: true, write: false, format: 'iife', globalName: 'Aac' });
  const controller = options.targets ? (await build({ entryPoints: [path('../src/ump-playback.js')], bundle: true,
    write: false, format: 'iife', globalName: 'Playback' })).outputFiles[0].text : '';
  files.set('/run.js', `${aac.outputFiles[0].text}\nwindow.aac = Aac.vodAacConfig; window.workerUrl = '/worker.js';
    ${await pluginScript()}
    ${controller}
    const report = data => { document.body.textContent = JSON.stringify(data); fetch('/done/${nonce}?' + new URLSearchParams(data)); };
    (${options.test ? playHd : options.targets ? seekHd : exercise})(${JSON.stringify({ ...options, digests, clickToPlay: !safari })}).then(report, e => report({ error: String(e.name), reason: /^[a-zA-Z0-9 ._-]+$/.test(e.message) ? e.message : 'failed' }));`);
  let page, timer, monitor;
  try {
    await send('PutBucketCors', { CORSConfiguration: { CORSRules: [{ AllowedOrigins: [origin],
      AllowedMethods: ['GET', 'HEAD'], AllowedHeaders: ['Range', 'Cache-Control', 'Pragma'],
      ExposeHeaders: ['Content-Range', 'ETag', 'Content-Length', 'Content-Encoding'] }] } });
    const probe = await fetch(options.metaUrl, { headers: { Origin: origin } });
    console.log('Descriptor', probe.status, probe.headers.get('access-control-allow-origin'), probe.headers.get('access-control-expose-headers'));
    await probe.arrayBuffer();
    assert.equal(probe.status, 200);
    assert.equal(probe.headers.get('access-control-allow-origin'), origin);
    if (safari) execFileSync('open', ['-g', '-a', 'Safari', `${origin}/${nonce}`]);
    else {
      page = await browser.newPage();
      if (options.test) monitor = await monitorHd(page, options.test);
      await page.goto(`${origin}/${nonce}`);
      if (!options.targets && !options.test) await Promise.race([page.getByRole('button', { name: 'Play' }).click({ timeout: 10000 }), result]);
    }
    const timeout = options.test ? (options.seconds + 120) * 1000 : options.targets ? 180000 : 40000;
    const data = await Promise.race([result, new Promise((_, reject) => { timer = setTimeout(() => reject(Error('Browser timeout')), timeout); })]);
    console.log(safari ? 'Safari' : 'Chrome', options.playback, data);
    assert.match(data.ua, safari ? /Version\/[\d.]+ Safari/ : /Chrome/);
    assert.equal(data.error, undefined);
    assert.equal(data.statuses, options.playback === 'video' ? '206' : '200');
    if (options.test) {
      const heights = JSON.parse(data.heights);
      assert.ok(heights.includes(2160));
      if (options.test === 'abr') {
        const switches = JSON.parse(data.switches);
        if (options.drop) {
          assert.ok(+data.aborts > 0 && data.recovered === 'true');
          assert.ok(heights.some(h => h < 2160));
        } else if (!safari) {
          const low = switches.findIndex(([h, , automatic]) => h === 360 && automatic);
          const lock = switches.findIndex(([, , automatic]) => !automatic);
          assert.ok(low > 0 && lock > low && switches.slice(low + 1, lock).some(([h, , automatic]) => h === 2160 && automatic));
        }
        if (!options.drop) {
          assert.ok(switches.some(([h, , automatic]) => h === 1080 && !automatic));
          assert.equal(data.auto, 'true');
        }
        assert.equal(switches.at(-1)[2], true);
      }
      if (options.test === 'soak') {
        assert.equal(+data.units, options.rows.length);
        monitor.check(options.seconds);
      }
    } else if (options.targets) {
      assert.equal(+data.frames, options.targets.length);
      assert.ok(+data.maxError <= 0.12);
      const expected = options.targets.filter(t => t.boundary);
      assert.equal(+data.renewals, expected.length || 1);
      assert.ok(+data.controllerError <= 0.12);
      const crossings = JSON.parse(data.crossings);
      assert.equal(crossings.length, expected.length);
      for (const [i, [boundary, sequence, time]] of crossings.entries()) {
        assert.equal(boundary, expected[i].boundary);
        assert.equal(sequence, expected[i].sequence);
        assert.ok(Math.abs(time - expected[i].time) <= 0.12);
      }
    } else if (options.rows.some(row => row.track === 'low')) {
      const deliveries = JSON.parse(data.deliveries);
      const initialized = new Set(), used = new Set(), video = [], audio = [];
      for (const [track, sequence] of deliveries) {
        assert.ok(['video', 'low', 'zh'].includes(track));
        if (sequence === null) {
          assert.ok(!initialized.has(track));
          initialized.add(track);
        } else {
          // Worker completions for init and media can race before hls.js appends them.
          used.add(track);
          (track === 'zh' ? audio : video).push(sequence);
        }
      }
      assert.deepEqual(video, [70000, 70001, 70002, 70003]);
      assert.deepEqual(audio, video);
      assert.deepEqual(initialized, used);
      assert.equal(+data.delivered, 8 + initialized.size);
    } else assert.equal(+data.delivered, options.playback === 'video' ? 10 : 7);
    for (const value of [data.end, data.duration, data.buffered]) {
      const track = options.timing.tracks[0];
      assert.ok(Math.abs(+value * track.sampleRate - track.validSamples) <= 1);
    }
  } finally {
    clearTimeout(timer);
    await monitor?.close();
    await page?.close();
    server.close(); server.closeAllConnections();
  }
}

// Drop the acknowledgment only after RustFS accepted the part. Never send credentials to this listener.
async function retryPart(input, permanent) {
  let received = 0, failure;
  const endpoint = `/${token()}`;
  const server = createServer(async (req, res) => {
    if (req.method !== 'PUT' || req.url !== endpoint) return res.writeHead(404).end();
    try {
      const chunks = [];
      for await (const chunk of req) chunks.push(chunk);
      const Body = Buffer.concat(chunks);
      assert.ok(Body.equals(input.Body));
      const { ETag } = await send('UploadPart', { ...input, Body });
      received++;
      if (received === 1) await delay(450);
      if (permanent || received === 1) res.destroy();
      else res.writeHead(200, { ETag }).end();
    } catch (error) { failure = error; res.destroy(); }
  });
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  try {
    for (let attempt = 1; attempt <= 2; attempt++) {
      try {
        const response = await fetch(`http://127.0.0.1:${server.address().port}${endpoint}`, {
          method: 'PUT', body: input.Body, signal: AbortSignal.timeout(10000),
        });
        assert.ok(response.ok && response.headers.has('etag') && received === 2 && !permanent);
        return { ETag: response.headers.get('etag') };
      } catch (error) {
        if (failure) throw failure;
        if (error.cause?.code !== 'UND_ERR_SOCKET' || received !== attempt) throw error;
        if (attempt === 2) {
          assert.ok(permanent);
          return { exhausted: true };
        }
        await delay(100);
      }
    }
  } finally { server.close(); }
}

async function recoverFirstPart(cwd, file, { Body, ...request }) {
  const part = { Bucket, ...request };
  const worker = spawn(process.execPath, [path('./ump-part-worker.mjs')], { cwd, stdio: ['pipe', 'ignore', 'inherit'] });
  const exit = once(worker, 'close');
  worker.stdin.end(JSON.stringify({ part, endpoint, file,
    credentials: { accessKeyId: env.RUSTFS_ACCESS_KEY, secretAccessKey: env.RUSTFS_SECRET_KEY } }));
  assert.deepEqual(await exit, [null, 'SIGKILL']);
  const { sha256, ETag, ...saved } = JSON.parse(readFileSync(join(cwd, 'checkpoint.json'), 'utf8'));
  assert.ok(Object.keys(saved).length === Object.keys(part).length && Object.keys(part).every(k => saved[k] === part[k]));
  assert.equal(sha256, createHash('sha256').update(Body).digest('hex'));
  const { Key, UploadId } = saved;
  const { Parts, IsTruncated } = await send('ListParts', { Key, UploadId });
  assert.ok(!IsTruncated && Parts.length === 1 && Parts[0].PartNumber === 1 && Parts[0].Size === Body.length && ETag && Parts[0].ETag === ETag);
  console.log('Recovered upload after SIGKILL; reused first part', Body.length);
  return { ETag };
}

async function liveUpload(baseline, fault = '') {
  const cwd = mkdtempSync(join(root, 'live-'));
  const hd = fault === 'hd';
  if (hd) hdSource(cwd, baseline.height, baseline.cs / 100, baseline.codec);
  const pipes = ['pipes', 'pipe-cancel'].includes(fault);
  const tracks = {};
  for (const t of baseline.tracks.filter(t => ['zh', 'en'].includes(t.trackId))) {
    tracks[t.trackId] = t;
    if (pipes) continue;
    for (const ext of ['.mp4', ...t.segments.map((_, i) => `-${i}.m4s`)]) {
      const file = t.trackId + ext;
      linkSync(join(root, file), join(cwd, file));
    }
  }
  const startedAt = performance.now(), initialCpu = process.cpuUsage();
  let peakFiles = 0, peakNode = 0, samples = 0;
  function sample() {
    const bytes = readdirSync(cwd).reduce((sum, file) =>
      sum + (statSync(join(cwd, file), { throwIfNoEntry: false })?.size ?? 0), 0);
    peakFiles = Math.max(peakFiles, bytes);
    peakNode = Math.max(peakNode, process.memoryUsage.rss());
    samples++;
  }
  const child = spawn('php', [path('./ump-live.php'), fault, String(baseline.height ?? 0), baseline.test || (baseline.play ? 'play' : ''), baseline.codec ?? 'h264'], { cwd, stdio: ['pipe', 'pipe', 'inherit'] });
  const exited = once(child, 'close');
  const active = new Map(), pending = new Map(), objects = {};
  const dual = pipes || ['lost', 'retry'].includes(fault);
  const sampler = dual ? setInterval(sample, 100) : undefined;
  const blocked = [];
  let waitMs, retryMs, exhausted = false;
  let early = false, release, failure, aborted = false, rejected = false, accepted = false;
  async function discard() {
    await Promise.all(pending.values());
    pending.clear();
    for (const [object, { Key, UploadId }] of active) {
      await send('AbortMultipartUpload', { Key, UploadId });
      active.delete(object);
    }
    for (const object of Object.keys(objects)) {
      await send('DeleteObject', { Key: `video/${object}` });
      delete objects[object];
    }
  }
  async function dispatch(op, args) {
    if (dual) sample();
    if (op === 'attach' && fault === 'reattach') {
      const object = 'spool.bin', Key = `video/${object}`;
      const { UploadId } = await send('CreateMultipartUpload', { Key });
      const Parts = [];
      active.set(object, { Key, UploadId, Parts });
      const Body = randomBytes(5242880);
      writeFileSync(join(cwd, 'first'), Body);
      writeFileSync(join(cwd, 'spool'), Buffer.concat([Body, randomBytes(32768)]));
      const { ETag } = await recoverFirstPart(cwd, 'first', { Key, UploadId, PartNumber: 1, Body });
      Parts.push({ ETag, PartNumber: 1 });
      early = true;
      return [object, createHash('sha256').update(Body).digest('hex')];
    }
    if (op === 'tracks') return tracks;
    if (op === 'blocked') { blocked.push(args); return []; }
    if (op === 'release') { release = args; return []; }
    if (op === 'early') { early = true; console.log('First 5 MiB confirmed while FFmpeg running'); return []; }
    if (op === 'abort') { await discard(); aborted = true; return []; }
    if (op === 'rejected') { rejected = true; return []; }
    const [object, PartNumber, id] = args;
    const Key = `video/${object}`;
    if (op === 'begin') {
      const { UploadId } = await send('CreateMultipartUpload', { Key });
      active.set(object, { Key, UploadId, Parts: [] });
    } else if (op === 'submit') {
      assert.ok(pending.size < (dual ? 1 : 2));
      const { UploadId, Parts } = active.get(object);
      const Body = readFileSync(join(cwd, `part-${id}`));
      if (fault === 'reattach') assert.deepEqual([id, PartNumber, Body.length], [1, 2, 32768]);
      else if (id === 1) assert.equal(Body.length, hd ? 16777216 : 5242880);
      const input = { Key, UploadId, PartNumber, Body };
      const submitted = performance.now();
      // Hold the producer until reconciliation: no other part may race ListParts.
      const restart = baseline.restart && id === 1;
      const upload = restart ? recoverFirstPart(cwd, `part-${id}`, input)
        : dual && id === 2 ? retryPart(input, fault === 'lost') : send('UploadPart', input);
      pending.set(id, upload.then(result => {
        if (hd && id === 1) {
          early = active.has(object) && !release;
          console.log('First 16 MiB confirmed at ms', Math.round(performance.now() - startedAt));
        }
        if (dual && id === 2) retryMs = performance.now() - submitted;
        if (pipes && id === 1) {
          const elapsed = performance.now() - startedAt;
          early = elapsed < 10360;
          console.log('First 5 MiB confirmed at ms', Math.round(elapsed));
        }
        if (result.exhausted) return result;
        const { ETag } = result;
        Parts[PartNumber - 1] = { ETag, PartNumber };
      }, error => error));
      if (restart) await upload;
    } else if (op === 'wait') {
      assert.ok(pending.has(object));
      const started = performance.now();
      const error = await pending.get(object);
      if (dual && object === 2) waitMs = performance.now() - started;
      pending.delete(object);
      if (error?.exhausted) { exhausted = true; return null; }
      if (error) throw error;
    } else if (op === 'complete') {
      const started = performance.now();
      const { UploadId, Parts } = active.get(object);
      await send('CompleteMultipartUpload', { Key, UploadId, MultipartUpload: { Parts } });
      active.delete(object);
      objects[object] = null;
      const { Body, ETag, ContentLength } = await send('GetObject', { Key });
      const hash = createHash('sha256');
      for await (const chunk of Body) hash.update(chunk);
      objects[object] = ETag;
      console.log('Verified', object, Parts.length, 'parts', ContentLength, 'bytes, completion and readback ms', Math.round(performance.now() - started));
      const corrupt = fault === 'receipt' || (fault === 'descriptor' && object === 'live/meta.bin');
      return { lengthBytes: ContentLength, sha256: corrupt ? '0'.repeat(64) : hash.digest('hex') };
    } else throw Error('Unexpected bridge operation');
    return [];
  }
  child.stdin.on('error', error => { failure ??= error; });
  try {
    for await (const line of createInterface({ input: child.stdout })) {
      let reply = null;
      try { reply = await dispatch(...JSON.parse(line)); } catch (e) { failure ??= e; }
      if (!child.stdin.destroyed) child.stdin.write(JSON.stringify(reply) + '\n');
    }
    const [code] = await exited;
    if (failure) throw failure;
    assert.ok(code === 0 && early && !active.size && !pending.size);
    if (fault === 'reattach') {
      assert.deepEqual(release, ['spool.bin']);
      return;
    }
    if (hd) {
      assert.ok(release && !aborted);
      console.log('Encrypted delivery including receipt readback', { height: baseline.height,
        elapsedMs: Math.round(performance.now() - startedAt), staging: release.peak, waits: release.waits, phpPeak: release.phpPeakBytes });
      const hashes = await verifyHd(release, baseline.cs, baseline.test);
      if (baseline.play) {
        const targets = baseline.test ? undefined : seekTargets(release.index, baseline.height, baseline.cs);
        const media = { ...objects };
        delete media[release.descriptorRef];
        await scenario(null, 'video', baseline.worker, { ...release, hashes, objects: media, targets, test: baseline.test, seconds: baseline.cs / 100 });
      }
      return; // finally discards every object, including the descriptor
    }
    if (fault === 'pipe-cancel') {
      assert.ok(aborted && !release && blocked.length === 1);
      assert.equal((await send('ListMultipartUploads')).Uploads?.length ?? 0, 0);
      assert.equal((await send('ListObjectsV2')).KeyCount, 0);
      console.log('Cancelled concurrent pipes after first confirmation; bucket and uploads empty');
      return;
    }
    if (dual) {
      if (pipes) assert.ok(blocked.length);
      else assert.deepEqual(blocked[0], ['low', 1]);
      assert.equal(exhausted, fault === 'lost');
      assert.ok(retryMs >= 500 && waitMs >= (pipes ? 0 : 400));
      console.log(fault, 'part 2 accepted twice, blocked units', blocked.length, 'retry ms', Math.round(retryMs), 'wait ms', Math.round(waitMs));
    }
    if (fault && fault !== 'retry' && !pipes) {
      assert.ok(aborted && !release && rejected === (fault !== 'cancel'));
      assert.equal((await send('ListMultipartUploads')).Uploads?.length ?? 0, 0);
      assert.equal((await send('ListObjectsV2')).KeyCount, 0);
      console.log(fault, 'no release, no staged objects or pending uploads');
      return;
    }
    assert.ok(release && !aborted);
    if (pipes) {
      assert.ok(release.peak > 5242880 && release.peak <= 12582912);
      console.log('Peak reserved pipe bytes', release.peak);
      for (const id of ['zh', 'en']) {
        const t = release.index.tracks[id];
        assert.deepEqual([t.durationTicks, t.primingSamples, t.paddingSamples], [497280, 1024, 0]);
        assert.deepEqual(t.segments.map(s => s.packetTicks), [153600, 153600, 153600, 37504]);
      }
    }
    assert.deepEqual(readdirSync(cwd).filter(name => name.endsWith('.m4s') || name.startsWith('part-')), []);
    if (dual) {
      const { low, video } = release.index.tracks;
      assert.deepEqual(low.segments.map(s => s.startTicks), video.segments.map(s => s.startTicks));
      assert.equal(low.durationTicks, video.durationTicks);
      const cpu = process.cpuUsage(initialCpu);
      console.log('Dual rendition resources', { elapsedMs: Math.round(performance.now() - startedAt),
        ...release.usage, phpAllocatorBytes: release.phpPeakBytes, nodeCpuMs: (cpu.user + cpu.system) / 1000,
        sampledNodeRssBytes: peakNode, sampledFileBytes: peakFiles, samples });
    }
    assert.ok(objects[release.descriptorRef]);
    delete objects[release.descriptorRef];
    accepted = true;
    return { ...release, objects };
  } finally {
    clearInterval(sampler);
    if (!accepted) await discard();
    rmSync(cwd, { recursive: true, force: true });
  }
}

async function verifyHd({ index, key, descriptorRef, revision, video }, cs, test) {
  const hashes = new Map();
  assert.equal(revision, 2);
  const secret = Buffer.from(key, 'base64');
  const get = (id, Range) => send('GetObject', { Key: `video/${id}`, Range });
  const meta = await (await get(descriptorRef)).Body.transformToByteArray();
  const { mapping } = await openUmpMeta(meta, 'live', secret, revision);
  assert.deepEqual(Object.keys(index.tracks), test === 'abr' ? ['video', 'low', 'mid', 'high', 'en'] :
    video && test !== 'soak' ? ['video', 'low', 'en'] : ['video', 'en']);
  let row = 0, crossings = 0;
  for (const [track, t] of Object.entries(index.tracks)) {
    const object = t.init.objectId, total = index.objects[object];
    const body = (await get(object)).Body;
    const chunks = body[Symbol.asyncIterator]();
    let rest = Buffer.alloc(0), cursor = 0, ticks = 0;
    try {
      for (const unit of [t.init, ...t.segments]) {
        const [id, sequence, name, offset, length, size, nonce, tag] = mapping[row++];
        assert.deepEqual([id, sequence, name, offset, length, size], [track, unit.sequence ?? null, object, cursor, unit.lengthBytes, total]);
        assert.equal(unit.objectId, object);
        assert.equal(unit.offsetBytes, cursor);
        const bytes = Buffer.allocUnsafe(length);
        for (let filled = 0; filled < length;) {
          if (!rest.length) {
            const next = await chunks.next();
            assert.ok(!next.done);
            rest = next.value;
          }
          const count = rest.copy(bytes, filled);
          rest = rest.subarray(count);
          filled += count;
        }
        cursor += length;
        if (Math.floor(offset / 2 ** 32) !== Math.floor((cursor - 1) / 2 ** 32)) {
          const res = await get(object, `bytes=${offset}-${cursor - 1}`);
          assert.equal(res.$metadata.httpStatusCode, 206);
          assert.equal(res.ContentRange, `bytes ${offset}-${cursor - 1}/${total}`);
          assert.ok(bytes.equals(await res.Body.transformToByteArray()));
          crossings++;
        }
        const kind = sequence === null ? 'init' : 'media';
        const clear = await decryptUmpUnit(bytes, { release: 'live', track, kind, sequence, object, offset, length }, secret, nonce, tag);
        assert.equal(clear.length, length);
        if (cdn) hashes.set(`${object}:${offset}`, createHash('sha256').update(bytes).digest('hex'));
        assert.equal(Buffer.from(clear.subarray(4, 8)).toString(), sequence === null ? 'ftyp' : 'moof');
        if (sequence !== null) {
          assert.equal(unit.presentationStartTicks, ticks);
          ticks += unit.durationTicks;
        }
      }
      assert.equal(rest.length, 0);
      assert.ok((await chunks.next()).done);
      assert.equal(cursor, total);
      assert.equal(ticks * 100, cs * t.timescale);
    } finally { body.destroy(); }
  }
  assert.equal(row, mapping.length);
  if (cs === 720236) assert.ok(crossings > 0);
  console.log('Authenticated HD units', { row, crossings, metaBytes: meta.length });
  return hashes;
}

async function scenario(baseline, playback, worker, live = false) {
  const video = playback === 'video';
  const result = live?.index ? live : live ? await liveUpload(baseline, live === true ? '' : live) : JSON.parse(execFileSync('php', [path('./vod-sdk.php'), video ? 'grouped' : 'separate', video ? '1' : '0', 'stream', 'lab'],
    { input: JSON.stringify(baseline), cwd: root, maxBuffer: 32 * 1024 * 1024 }));
  const { master, media } = result[playback];
  const files = new Map([['/hls.js', readFileSync(path('../node_modules/hls.js/dist/hls.min.js'))], ['/worker.js', worker],
    ['/key.bin', Buffer.from(result.key, 'base64')], ['/protected.m3u8', master]]);
  const rows = [], uploaded = [];
  for (const [object, encoded] of Object.entries(result.objects)) {
    const Key = `${playback}/${object}`;
    const etag = live ? encoded : (await send('PutObject', { Key, Body: Buffer.from(encoded, 'base64') })).ETag;
    uploaded.push(Key);
    const url = cdn ? `/object/${object}` : await sign(Key);
    const track = object.split('/')[1];
    const t = result.index.tracks[track];
    for (const unit of [t.init, ...t.segments]) if (unit.objectId === object) {
      rows.push({ object, url, etag, track, sequence: unit.sequence ?? null, offset: unit.offsetBytes,
        length: unit.lengthBytes, total: result.index.objects[object] });
    }
    if (media[track]) media[track] = media[track].replaceAll(`/object/${object}?epoch=2`, () => url);
  }
  for (const [id, list] of Object.entries(media)) files.set(`/playlist/${id}`, list);
  const Key = `${playback}/${result.descriptorRef ?? 'meta.bin'}`;
  if (!live) {
    const descriptor = Buffer.from(result.meta, 'base64');
    await send('PutObject', { Key, Body: descriptor });
    const stored = await send('GetObject', { Key });
    assert.ok(descriptor.equals(Buffer.from(await stored.Body.transformToByteArray())));
  }
  uploaded.push(Key);
  if (cdn) {
    const { runStoreCdn } = await import('./ump-store-cdn.mjs');
    const internal = new s3.S3Client({ endpoint: 'http://127.0.0.1:9000', region: 'us-east-1', forcePathStyle: true,
      credentials: { accessKeyId: env.RUSTFS_ACCESS_KEY, secretAccessKey: env.RUSTFS_SECRET_KEY } });
    try {
      const urls = {};
      for (const object of Object.keys(result.objects)) urls[`/object/${object}`] = await getSignedUrl(internal,
        new s3.GetObjectCommand({ Bucket, Key: `video/${object}` }), { expiresIn: 1800 });
      return await runStoreCdn({ root, container, urls, rows, result, files, play: async (files, rows) => runPage(files,
        { rows, metaUrl: await sign(Key), playback, revision: result.revision, releaseId: result.index.versionId,
          timing: result.timing, targets: result.targets, profile: result.index.profile, test: result.test, seconds: result.seconds }, false) });
    } finally { internal.destroy(); }
  }
  const metaUrl = await sign(Key);
  if (result.targets || result.test) {
    return runPage(files, { rows, metaUrl, playback, revision: result.revision, releaseId: result.index.versionId,
      timing: result.timing, targets: result.targets, profile: result.index.profile, test: result.test, seconds: result.seconds,
      drop: process.argv.includes('--hd-drop') },
      process.argv.includes('--safari-hd') || process.argv.includes('--safari-seek'));
  }
  const tracks = (video ? ['zh', 'en'] : ['control']).map(id => {
    const t = result.index.tracks[id];
    return { sampleRate: t.timescale, primingSamples: t.primingSamples, validSamples: t.durationTicks,
      paddingSamples: t.paddingSamples, lastSequence: t.segments.at(-1).sequence };
  });
  for (const safari of [false, true]) {
    try { await runPage(files, { rows, metaUrl, playback, revision: result.revision ?? 1, releaseId: result.index.versionId, timing: { tracks, audioOnly: !video } }, safari); }
    catch (e) { console.error(safari ? 'Safari' : 'Chrome', playback, e.name, e.$metadata?.httpStatusCode ?? e.code ?? 'failed'); process.exitCode = 1; }
  }
  for (const key of uploaded) await send('DeleteObject', { Key: key });
}

async function publication() {
  const input = JSON.stringify(buildFixtures(root).indexes.get('single'));
  const read = async Key => Buffer.from(await (await send('GetObject', { Key })).Body.transformToByteArray());
  const current = async () => (await read('current')).toString();
  function pack(version) {
    const { objects, meta, index } = JSON.parse(execFileSync('php',
      [path('./vod-sdk.php'), 'single', '1', 'stream', 'lab', '2', '', version],
      { input, cwd: root, maxBuffer: 32 * 1024 * 1024 }));
    assert.equal(index.versionId, version);
    const media = Object.entries(objects).map(([Key, data]) => ({ Key, Body: Buffer.from(data, 'base64') }));
    assert.ok(media.length && media.every(({ Key }) => Key.startsWith(`${version}/`)));
    return { version, media, descriptor: { Key: `${version}/meta.bin`, Body: Buffer.from(meta, 'base64') } };
  }
  const stage = object => send('PutObject', { ...object, IfNoneMatch: '*' });
  const missing = error => error.$metadata?.httpStatusCode === 404;
  async function publish({ version, media, descriptor }) {
    for (const { Key, Body } of [...media, descriptor]) assert.ok((await read(Key)).equals(Body));
    await send('PutObject', { Key: 'current', Body: version });
    assert.equal(await current(), version);
  }
  const a = pack('A'), b = pack('B');
  for (const object of [...a.media, a.descriptor, ...b.media]) await stage(object);
  await publish(a);
  const old = await Promise.all(a.media.map(({ Key }) => sign(Key)));
  await assert.rejects(publish(b), missing);
  assert.equal(await current(), 'A');
  await stage(b.descriptor);
  await publish(b);
  await Promise.all(old.map(async (url, i) => {
    const response = await fetch(url, { headers: { Range: 'bytes=0-' }, signal: AbortSignal.timeout(15000) });
    assert.equal(response.status, 206);
    assert.ok(Buffer.from(await response.arrayBuffer()).equals(a.media[i].Body));
  }));
  await publish(a);
  await publish(b);
  for (const { Key } of [...a.media, a.descriptor]) {
    await send('DeleteObject', { Key });
    await assert.rejects(read(Key), missing);
  }
  assert.equal(await current(), 'B');
  for (const { Key, Body } of [...b.media, b.descriptor]) assert.ok((await read(Key)).equals(Body));
  for (const { Key } of [{ Key: 'current' }, ...b.media, b.descriptor]) await send('DeleteObject', { Key });
  console.log('Publication A/B/A/B, incomplete B blocked, old media read concurrently:', old.length);
}

async function playbackTests() {
  const pipes = process.argv.includes('--pipes');
  const baseline = pipes ? { tracks: [{ trackId: 'zh' }, { trackId: 'en' }] } : buildFixtures(root).indexes.get('single');
  const worker = await build({ entryPoints: [path('../src/ump-record-worker.js')], bundle: true, write: false, format: 'esm' });
  if (process.argv.includes('--faults')) {
    for (const fault of ['cancel', 'receipt', 'descriptor', 'lost']) await liveUpload(baseline, fault);
    return;
  }
  browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' });
  if (pipes) {
    await liveUpload(baseline, 'pipe-cancel');
    await scenario(baseline, 'video', worker.outputFiles[0].text, 'pipes');
  } else if (process.argv.includes('--resilience')) {
    await liveUpload(baseline, 'lost');
    await scenario(baseline, 'video', worker.outputFiles[0].text, 'retry');
  } else if (process.argv.includes('--live')) {
    for (const fault of ['cancel', 'receipt', 'descriptor']) await liveUpload(baseline, fault);
    await scenario(baseline, 'video', worker.outputFiles[0].text, true);
  }
  else for (const playback of ['video', 'audio']) await scenario(baseline, playback, worker.outputFiles[0].text);
}

try {
  const args = process.argv.slice(2);
  const modes = ['--soak', '--hd-play', '--hd-resume', '--hd-abr', '--hd-drop', '--hd', '--safari-seek', '--safari-hd'];
  const hdMode = args.find(arg => modes.includes(arg));
  if (cdn && !['--hd-play', '--hd-abr'].includes(hdMode)) throw Error('Use --cdn with --hd-play or --hd-abr');
  if (hdMode || args.includes('--hevc')) {
    if (!hdMode || args.some(arg => ![hdMode, '--hevc', '--full', '--cdn'].includes(arg)) ||
        (args.includes('--full') && ['--hd-abr', '--hd-drop', '--safari-hd'].includes(hdMode))) throw Error('Invalid HD arguments');
  }
  const large = process.argv.includes('--large');
  const safari = hdMode?.startsWith('--safari-');
  const test = hdMode === '--soak' ? 'soak' : ['--safari-hd', '--hd-abr', '--hd-drop'].includes(hdMode) ? 'abr' : undefined;
  const play = !!hdMode && hdMode !== '--hd';
  const hd = !!hdMode;
  await start(large || hd);
  await multipart();
  if (hd) {
    const cs = test === 'abr' ? (safari ? 3236 : hdMode === '--hd-drop' ? 6436 : 21836) : process.argv.includes('--full') ? 720236 : 3236;
    let worker;
    if (play) {
      worker = (await build({ entryPoints: [path('../src/ump-record-worker.js')], bundle: true, write: false, format: 'esm' })).outputFiles[0].text;
      if (!safari) browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' });
    }
    for (const height of test ? [2160] : [1080, 2160]) await liveUpload({ tracks: [], height, cs, play, worker, test,
      restart: hdMode === '--hd-resume', codec: process.argv.includes('--hevc') ? 'hevc' : 'h264' }, 'hd');
  } else if (args.includes('--publication')) {
    await publication();
  } else if (args.includes('--resume')) {
    await liveUpload({ tracks: [] }, 'reattach');
    await resumeStore();
  }
  else if (large) await largeMedia();
  else await playbackTests();
  assert.equal((await send('ListMultipartUploads')).Uploads?.length ?? 0, 0);
  assert.equal((await send('ListObjectsV2')).KeyCount, 0);
  await send('DeleteBucket');
  console.log('Temporary bucket deleted');
} catch (e) {
  console.error(e.name, e.$metadata?.httpStatusCode ?? e.code ?? 'test failed', e.stack?.split('\n').find(line => /ump-(rustfs|store-cdn)\.mjs:/.test(line)));
  if (typeof e.actual === 'number' && typeof e.expected === 'number') console.error({ actual: e.actual, expected: e.expected });
  process.exitCode = 1;
} finally {
  client?.destroy();
  if (container) docker('rm', '-f', container);
  await browser?.close();
  rmSync(root, { recursive: true, force: true });
}
