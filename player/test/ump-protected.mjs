import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

export async function pluginScript() {
  const bundle = await build({ entryPoints: [fileURLToPath(new URL('../src/ump-plugin.js', import.meta.url))],
    bundle: true, write: false, format: 'iife', globalName: 'Ump' });
  return bundle.outputFiles[0].text;
}

// Trusted fixture URLs and timing come directly from the local PHP process.
async function verifyUnits({ rows, fault, metaUrl = '/meta.bin', releaseId = 'release', revision = 1 }) {
  const worker = new Worker(window.workerUrl, { type: 'module' });
  let id = 0, delivered = 0;
  const pending = new Map();
  worker.onmessage = ({ data }) => {
    const finish = pending.get(data.id);
    pending.delete(data.id);
    finish(data);
  };
  const call = (message, transfer) => new Promise(resolve => {
    pending.set(++id, resolve);
    worker.postMessage({ generation: 1, ...message, id }, transfer);
  });
  const read = async path => (await fetch(path, { cache: 'no-store' })).arrayBuffer();
  const [masterKey, meta] = await Promise.all(['/key.bin', metaUrl].map(read));
  if (fault === 'key') new Uint8Array(masterKey)[0] ^= 1;
  if (fault === 'meta') new Uint8Array(meta)[2] ^= 1;
  const init = await call({ type: 'init', masterKey, meta, revision, releaseId: fault === 'version' ? 'old' : releaseId }, [masterKey, meta]);
  if (init.error) { worker.terminate(); return 'init'; }
  if (init.custom.title !== '中文') throw Error('KV mismatch');
  const url = row => row.url ?? `${location.origin}/object/${row.object}?epoch=2`;
  async function decrypt(row, ciphertext) {
    const request = { ...row, type: 'decrypt', ciphertext };
    if (fault === 'generation') request.generation++;
    if (fault === 'track') request.track = 'other';
    if (fault === 'sequence') request.sequence = 65536;
    if (fault === 'offset') request.offset++;
    if (fault === 'corrupt') new Uint8Array(ciphertext)[0] ^= 1;
    if (fault === 'truncate') request.ciphertext = ciphertext.slice(1);
    const result = await call(request, [request.ciphertext]);
    if (result.error && !result.clear) throw Error('rejected');
    if (result.generation !== 1 || result.clear.byteLength !== row.length) throw Error('Unexpected delivery');
    delivered++;
    return result.clear;
  }
  {
    try {
      for (const row of rows) {
        const bytes = await read(url(row));
        if (bytes.byteLength !== row.total) throw Error('Object size');
        const clear = await decrypt(row, bytes.slice(row.offset, row.offset + row.length));
        const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', clear));
        if (btoa(String.fromCharCode(...hash)) !== row.digest) throw Error('Readback mismatch');
      }
      return delivered;
    } catch (e) {
      if (fault && !delivered && e.message === 'rejected') return 'unit';
      throw e;
    } finally { worker.terminate(); }
  }
}

export async function exercise({ rows, playback, timing, digests, metaUrl = '/meta.bin', clickToPlay = false, releaseId = 'release', revision = 1 }) {
  const expiresAt = Date.now() + 60000;
  let delivered = 0, fail;
  const url = row => row.url ?? `${location.origin}/object/${row.object}?epoch=2`;
  const statuses = new Set(), deliveries = [];
  const plugin = window.Ump.createUmpPlugin(Hls, {
    workerUrl: window.workerUrl, keyUrl: '/key.bin', metaUrl, releaseId, revision, generation: 1, expiresAt,
    playlists: digests, units: rows.map(row => ({ ...row, url: url(row), etag: row.etag ?? `"/object/${row.object}"` })),
  }, {
    onError: error => fail?.(error),
    prepareMedia(row, clear, status) {
      statuses.add(status);
      deliveries.push([row.track, row.sequence]);
      delivered++;
      return clear;
    },
  });
  const custom = await plugin.ready;
  if (!Object.isFrozen(custom) || custom.title !== '中文') { plugin.dispose(); throw Error('KV mismatch'); }
  const media = document.createElement(playback === 'video' ? 'video' : 'audio');
  media.muted = true;
  media.playsInline = true;
  document.body.append(media);
  const done = new Promise((resolve, reject) => { media.onended = resolve; fail = reject; });
  const hls = new Hls(window.aac(Hls, timing, plugin.config));
  const timeout = setTimeout(() => fail(Error('Playback timeout')), 25000);
  try {
    hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) fail(Error(e.details)); });
    hls.once(Hls.Events.MEDIA_ATTACHED, () => hls.loadSource(`${location.origin}/protected.m3u8`));
    hls.attachMedia(media);
    if (clickToPlay) {
      const button = document.createElement('button');
      button.textContent = 'Play';
      button.onclick = () => media.play().catch(fail);
      document.body.append(button);
    } else media.play().catch(fail);
    await done;
    return { end: media.currentTime, duration: media.duration, buffered: media.buffered.end(media.buffered.length - 1),
      delivered, statuses: [...statuses], deliveries: JSON.stringify(deliveries) };
  } finally {
    clearTimeout(timeout);
    plugin.dispose(); hls.destroy(); media.remove();
  }
}

export async function protectedPlayback(browser, origin, root, files, baseline) {
  const page = await browser.newPage();
  const path = name => fileURLToPath(new URL(name, import.meta.url));
  const bundle = await build({ entryPoints: [path('../src/ump-record-worker.js')], bundle: true, write: false, format: 'esm' });
  await page.goto(origin);
  const aac = await build({ entryPoints: [path('../src/vod-aac.js')], bundle: true, write: false, format: 'iife', globalName: 'Aac' });
  await page.addScriptTag({ content: `${aac.outputFiles[0].text}\nwindow.aac = Aac.vodAacConfig; ${await pluginScript()}` });
  await page.evaluate(source => { window.workerUrl = URL.createObjectURL(new Blob([source], { type: 'text/javascript' })); }, bundle.outputFiles[0].text);
  const counts = new Map();
  page.on('request', req => counts.set(req.url(), (counts.get(req.url()) ?? 0) + 1));
  for (const revision of [1, 2]) for (const layout of ['grouped', 'separate', 'single', 'bytes']) for (const joined of ['1', '0']) {
    const result = JSON.parse(execFileSync('php', [path('./vod-sdk.php'), layout, joined, 'stream', 'lab', String(revision)],
      { input: JSON.stringify(baseline), cwd: root, maxBuffer: 32 * 1024 * 1024 }));
    const { index } = result;
    files.set('/key.bin', Buffer.from(result.key, 'base64'));
    files.set('/meta.bin', Buffer.from(result.meta, 'base64'));
    for (const [key, bytes] of Object.entries(result.objects)) files.set(`/object/${key}`, Buffer.from(bytes, 'base64'));
    const rows = Object.entries(index.tracks).flatMap(([track, t]) => [t.init, ...t.segments].map((unit, i) => ({
      track, object: unit.objectId, sequence: unit.sequence ?? null, offset: unit.offsetBytes,
      length: unit.lengthBytes, total: index.objects[unit.objectId], digest: createHash('sha256')
        .update(readFileSync(join(root, i ? `${track}-${i - 1}.m4s` : `${track}.mp4`))).digest('base64'),
    })));
    assert.equal(await page.evaluate(verifyUnits, { rows, revision }), rows.length);
    console.log(layout, joined, rows.length, 'units; meta bytes', files.get('/meta.bin').length);
    if (layout === 'grouped' && joined === '1') {
      assert.equal(await page.evaluate(verifyUnits, { rows, revision: 3 - revision }), 'init');
      for (const fault of ['key', 'version', 'meta', 'generation', 'track', 'sequence', 'offset', 'corrupt', 'truncate']) {
        assert.equal(await page.evaluate(verifyUnits, { rows, fault, revision }), ['key', 'version', 'meta'].includes(fault) ? 'init' : 'unit');
      }
    }
    const playback = layout === 'grouped' && joined === '1' ? 'video' : layout === 'separate' && joined === '0' ? 'audio' : null;
    if (!playback) continue;
    const { master, media } = result[playback];
    const digest = text => createHash('sha256').update(text).digest('base64');
    const digests = { [`${origin}/protected.m3u8`]: digest(master) };
    for (const [id, list] of Object.entries(media)) {
      files.set(`/playlist/${id}`, list);
      digests[`${origin}/playlist/${id}?epoch=2`] = digest(list);
    }
    const audioOnly = playback === 'audio';
    const tracks = (audioOnly ? ['control'] : ['zh', 'en']).map(id => {
      const t = index.tracks[id];
      return { sampleRate: t.timescale, validSamples: t.durationTicks, primingSamples: t.primingSamples,
        paddingSamples: t.paddingSamples, lastSequence: t.segments.at(-1).sequence };
    });
    const { sampleRate, validSamples } = tracks[0];
    const options = { rows, revision, playback, digests, timing: { tracks, audioOnly } };
    counts.clear();
    files.set('/protected.m3u8', master.replace('epoch=2', 'epoch=1'));
    await assert.rejects(page.evaluate(exercise, options), /Playlist mismatch/);
    assert.ok(![...counts.keys()].some(u => u.startsWith(`${origin}/object/`) || u.startsWith(`${origin}/playlist/`)));
    files.set('/protected.m3u8', master);
    counts.clear();
    const played = await page.evaluate(exercise, options);
    console.log(playback, played);
    assert.ok(Math.abs(played.end * sampleRate - validSamples) <= 1 && played.delivered > 1);
    assert.ok(played.statuses.includes(playback === 'video' ? 206 : 200));
    for (const name of ['key', 'meta']) assert.equal(counts.get(`${origin}/${name}.bin`), 1);
  }
  await page.close();
}
