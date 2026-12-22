import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// Each epoch represents a newly issued trusted snapshot. Only locations and text digests change on renewal.
export function grantFor(origin, files, release, epoch) {
  const { index, video } = release;
  const base = `/${epoch}`;
  const locate = text => text.replaceAll('/playlist/', `${base}/playlist/`).replaceAll('epoch=2', `epoch=${epoch}`);
  const playlists = {};
  function playlist(path, text) {
    const body = locate(text);
    files.set(base + path, body);
    const url = `${origin}${base}${path}?epoch=${epoch}`;
    playlists[url] = createHash('sha256').update(body).digest('base64');
    return url;
  }
  const entryUrl = playlist('/master.m3u8', video.master);
  const units = Object.entries(video.media).flatMap(([track, list]) => {
    playlist(`/playlist/${track}`, list);
    const t = index.tracks[track];
    return [t.init, ...t.segments].map(u => ({ track, sequence: u.sequence ?? null, object: u.objectId,
      url: `${origin}/object/${u.objectId}?epoch=${epoch}`, etag: `"/object/${u.objectId}"`, offset: u.offsetBytes,
      length: u.lengthBytes, total: index.objects[u.objectId] }));
  });
  for (const name of ['key', 'meta']) files.set(`${base}/${name}.bin`, Buffer.from(release[name], 'base64'));
  const { timescale: sampleRate, primingSamples, durationTicks: validSamples } = index.tracks.zh;
  return { releaseId: index.versionId, profile: index.profile, revision: 2, entryUrl, playlists, units,
    keyUrl: `${origin}${base}/key.bin`, metaUrl: `${origin}${base}/meta.bin`, timing: { sampleRate, primingSamples, validSamples } };
}

async function exercise({ grants, worker, edge }) {
  const media = document.body.appendChild(document.createElement('video'));
  media.muted = true;
  const workerUrl = worker && URL.createObjectURL(new Blob([worker], { type: 'text/javascript' }));
  const errors = [], frames = [], generations = [];
  let issue, notify;
  const playback = window.Ump.createUmpPlayback(Hls, media, { workerUrl, allowedOrigins: edge ? [location.origin, edge] : [location.origin],
    authorize: request => issue(request), onError: error => { errors.push(error.message); notify?.(error); } });
  const fresh = i => ({ ...grants[i], expiresAt: Date.now() + 60000 });
  const stopped = () => media.paused && !media.hasAttribute('src') && !media.buffered.length;
  async function frame(min) {
    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(Error(`Frame timeout: ${media.currentTime} ${errors}`)), 8000);
      function next(_, info) {
        if (info.mediaTime < min) return media.requestVideoFrameCallback(next);
        clearTimeout(timer);
        frames.push([info.width, info.mediaTime]);
        resolve();
      }
      media.requestVideoFrameCallback(next);
    });
  }
  async function start(i, position) {
    issue = () => fresh(i);
    const result = await playback.replace(grants[i].releaseId, position);
    generations.push(result.generation);
    await media.play();
    await frame(position - 0.05);
  }
  try {
    await start(0, 2);
    const before = media.currentTime;
    issue = () => fresh(1);
    generations.push((await playback.renew()).generation);
    await frame(0);
    await start(2, 4);
    playback.revoke();
    if (!stopped()) throw Error('Revoked media still attached');
    let late, signal;
    issue = request => new Promise(resolve => { late = resolve; signal = request.signal; });
    const stale = playback.replace('B').catch(error => error.name);
    await start(3, 1);
    if (!signal.aborted || await stale !== 'AbortError') throw Error('Stale authorization survived');
    late(fresh(2));
    await frame(1.4);
    issue = () => ({ ...fresh(0), units: grants[0].units.slice(1) });
    const changed = await playback.renew().then(() => true, () => false);
    if (changed || !stopped()) throw Error('Renewal changed selection');
    await start(4, 1);
    const modified = structuredClone(fresh(4));
    modified.timing.tracks[1].primingSamples++;
    modified.timing.tracks[1].paddingSamples--;
    issue = () => modified;
    if (await playback.renew().then(() => true, () => false) || !stopped()) throw Error('Renewal changed trim');
    for (const invalid of [{ profile: 'unknown' }, { revision: 3 }, { releaseId: 'B' }, { expiresAt: 0 },
      { keyUrl: 'https://example.invalid/key' }, { entryUrl: `${location.origin}/unbound` }]) {
      issue = () => ({ ...fresh(0), ...invalid });
      const accepted = await playback.replace('A').then(() => true, () => false);
      if (accepted || !stopped()) throw Error('Invalid grant accepted');
    }
    const expired = new Promise(resolve => { notify = resolve; });
    issue = () => ({ ...fresh(5), expiresAt: Date.now() + 2000 });
    await playback.replace('A');
    await media.play();
    await frame(0);
    const timeout = setTimeout(() => notify(Error('Expiry timeout')), 5000);
    const reason = await expired;
    clearTimeout(timeout);
    if (!/expired/i.test(reason.message) || !stopped()) throw Error('Expiry failed to stop playback');
    playback.dispose();
    if (await playback.replace('A').then(() => true, () => false)) throw Error('Disposed playback reopened');
    return { frames, generations, before, errors };
  } finally {
    playback.dispose();
    if (workerUrl) URL.revokeObjectURL(workerUrl);
    media.remove();
  }
}

async function multiple(grants) {
  const errors = [];
  const videos = [0, 1].map(() => {
    const video = document.body.appendChild(document.createElement('video'));
    video.muted = true;
    return video;
  });
  const make = (media, epoch) => window.Ump.createUmpPlayback(Hls, media, {
    allowedOrigins: [location.origin], onError: error => errors.push(error.message),
    authorize: () => ({ ...grants[epoch++], expiresAt: Date.now() + 60000 }),
  });
  const [a, b] = videos;
  const first = make(a, 0), second = make(b, 5);
  async function until(check, message) {
    const start = performance.now();
    while (!check()) {
      if (errors.length || performance.now() - start > 7000) {
        throw Error(`${message}: ${JSON.stringify([errors, first.selection, second.selection, a.currentTime, b.currentTime])}`);
      }
      await new Promise(resolve => setTimeout(resolve, 30));
    }
  }
  try {
    let duplicate = false;
    try { make(a, 0); } catch { duplicate = true; }
    if (!duplicate) throw Error('Duplicate owner');
    await Promise.all([first.replace('C', 1), second.replace('C')]);
    await Promise.all([a.play(), b.play()]);
    await until(() => a.currentTime >= 1.1 && b.currentTime > 0 && first.selection?.audioTracks.length === 2, 'startup');
    for (const select of [() => first.selectLevel(2), () => first.selectAudio(-1)]) {
      try { select(); throw Error('Invalid selection accepted'); } catch (e) { if (!(e instanceof RangeError)) throw e; }
    }
    first.selectAudio(1);
    first.selectLevel(1);
    await until(() => first.selection.audioTrack === 1 && a.videoWidth === 640, 'manual');
    const before = a.currentTime;
    await first.renew();
    await until(() => first.selection?.manualLevel === 1 && first.selection.audioTrack === 1 && a.videoWidth === 640 && a.currentTime > before, 'renew');
    if (Math.abs(a.currentTime - before) > 0.5 || second.selection.manualLevel !== -1 || second.selection.audioTrack !== 0) throw Error('Isolation');
    const restored = first.selection;
    a.pause();
    first.selectLevel(-1);
    await first.renew();
    await until(() => first.selection?.manualLevel === -1 && first.selection.audioTrack === 1 && a.readyState >= 2, 'paused renewal');
    if (!a.paused) throw Error('Paused player resumed');
    await first.replace('C');
    await until(() => first.selection?.audioTrack === 0 && first.selection.manualLevel === -1, 'reset');
    first.selectLevel(0);
    await first.renew();
    await until(() => errors.length > 0, 'changed level');
    if (errors.shift() !== 'Renewal changed manual selection' || first.selection || a.hasAttribute('src')) {
      throw Error('Changed level was not rejected');
    }
    const position = b.currentTime;
    first.revoke();
    first.dispose();
    first.dispose();
    make(a, 0).dispose();
    await until(() => b.currentTime > position + 0.2, 'peer stopped');
    if (errors.length || a.hasAttribute('src')) throw Error('Cleanup failed');
    return { before, restored, peer: b.currentTime };
  } catch (error) {
    throw Error(`${error.message}; controller errors: ${errors.join(', ')}; ${error.stack}`);
  } finally {
    first.dispose(); second.dispose();
    a.remove(); b.remove();
  }
}

async function cyclePair(grants) {
  const errors = [];
  const run = async (video, side) => {
    let issued = 0, cancelled = 0;
    const player = window.Ump.createUmpPlayback(Hls, video, {
      allowedOrigins: [location.origin], onError: error => errors.push(error.message),
      authorize({ signal, renewal }) {
        if (renewal !== (issued > 0) || cancelled !== issued) throw Error('Generation overlap');
        signal.addEventListener('abort', () => ++cancelled, { once: true });
        return { ...grants[2 * issued++ + side], expiresAt: Date.now() + 60000 };
      },
    });
    try {
      for (let i = 0; i < grants.length / 2; i++) {
        if (i && side) video.pause();
        const before = i ? video.currentTime : 1;
        const result = i ? await player.renew() : await player.replace('C', before);
        if (!i) await video.play();
        const start = performance.now();
        while (!player.selection || video.readyState < 2 || (!side && video.currentTime <= before)) {
          if (errors.length || performance.now() - start > 7000) throw Error(`Cycle stalled: ${errors}`);
          await new Promise(resolve => setTimeout(resolve, 25));
        }
        if (result.generation !== i + 1 || video.paused !== Boolean(i && side) || Math.abs(video.currentTime - before) > 0.5) {
          throw Error(`Unexpected resume: ${i} ${side} ${before} ${video.currentTime}`);
        }
      }
      if (side) player.revoke();
    } finally { player.dispose(); }
    if (cancelled !== issued || player.selection || video.hasAttribute('src') || video.buffered.length || !video.paused) {
      throw Error('Incomplete teardown');
    }
  };
  const videos = window.cycleVideos ??= [0, 1].map(() => {
    const video = document.body.appendChild(document.createElement('video'));
    video.muted = true;
    return video;
  });
  await Promise.all(videos.map(run));
  if (errors.length) throw Error(errors.join(', '));
}

async function checkCycles(page, origin, files, release, requests) {
  const cdp = await page.context().newCDPSession(page);
  const workers = new Set();
  let created = 0, peak = 0;
  page.on('worker', worker => {
    if (worker.url() !== `${origin}/pkg/ump-record-worker.js`) return;
    created++;
    workers.add(worker);
    peak = Math.max(peak, workers.size);
    worker.on('close', () => workers.delete(worker));
  });
  const rounds = process.argv.includes('--full') ? 63 : 5;
  for (let round = 0; round < rounds; round++) {
    const grants = Array.from({ length: 10 }, (_, i) => ({
      ...grantFor(origin, files, release, 100 + round * 10 + i), timing: release.timing,
    }));
    requests.length = 0;
    let deadline;
    try {
      await Promise.race([page.evaluate(cyclePair, grants), new Promise((_, reject) => {
        deadline = setTimeout(() => reject(Error(`Cycle timeout ${round}`)), 45000);
      })]);
    } finally { clearTimeout(deadline); }
    for (const grant of grants) {
      for (const url of [grant.keyUrl, grant.metaUrl, grant.entryUrl]) assert.equal(requests.filter(u => u === url).length, 1);
    }
    await cdp.send('HeapProfiler.collectGarbage');
    const heap = await cdp.send('Runtime.getHeapUsage');
    const dom = await cdp.send('Memory.getDOMCounters');
    if (round % 10 === 0 || round === rounds - 1 || rounds === 5) {
      console.log('After disposal', { round, created, peak, live: workers.size, heap: heap.usedSize, ...dom });
    }
    assert.equal(created, (round + 1) * 10);
    assert.equal(workers.size, 0);
  }
}

export async function checkGrants(browser, origin, root, files, baseline) {
  const path = name => fileURLToPath(new URL(name, import.meta.url));
  function pack(version, level) {
    const result = JSON.parse(execFileSync('php', [path('./vod-sdk.php'), 'grouped', '1', 'stream', 'lab', '2', level, version],
      { input: JSON.stringify(baseline), cwd: root, maxBuffer: 32 * 1024 * 1024 }));
    for (const [id, data] of Object.entries(result.objects)) files.set(`/object/${id}`, Buffer.from(data, 'base64'));
    return result;
  }
  const a = pack('A', 'video'), b = pack('B', 'high');
  const grants = [a, a, b, a, a, a].map((release, i) => grantFor(origin, files, release, i + 1));
  for (const i of [0, 1, 3, 4]) {
    grants[i].timing = { tracks: ['zh', 'en'].map(id => {
      const t = a.index.tracks[id];
      return { sampleRate: t.timescale, validSamples: t.durationTicks, primingSamples: t.primingSamples,
        paddingSamples: t.paddingSamples, lastSequence: t.segments.at(-1).sequence };
    }) };
  }
  const bundle = async (name, options) => (await build({ entryPoints: [path(`../src/${name}.js`)],
    bundle: true, write: false, ...options })).outputFiles[0].text;
  const page = await browser.newPage();
  let cdn;
  try {
    if (process.argv.includes('--cdn')) {
      const { startCdn } = await import('./ump-cdn.mjs');
      cdn = await startCdn(root, origin, files, grants);
    }
    await page.goto(origin);
    const installed = process.argv.includes('--installed');
    if (installed) await page.evaluate(async () => { window.Ump = await import('/pkg/experimental.js'); });
    else await page.addScriptTag({ content: await bundle('ump-playback', { format: 'iife', globalName: 'Ump' }) });
    const worker = installed ? undefined : await bundle('ump-record-worker', { format: 'esm' });
    const requests = [];
    page.on('request', req => requests.push(req.url()));
    const result = await page.evaluate(exercise, { grants, worker, edge: cdn?.edge });
    console.log(result);
    assert.deepEqual(result.frames.map(([width]) => width), [320, 320, 640, 320, 320, 320, 320]);
    assert.ok(Math.abs(result.frames[1][1] - result.before) < 0.25);
    assert.deepEqual(result.generations, [1, 2, 3, 6, 8]);
    assert.equal(result.errors.length, 9);
    assert.deepEqual(result.errors.slice(0, 2), Array(2).fill('Renewal changed media selection'));
    for (const grant of grants) {
      for (const url of [grant.keyUrl, grant.metaUrl, grant.entryUrl]) assert.equal(requests.filter(u => u === url).length, 1);
      assert.ok(requests.some(u => grant.units.some(unit => unit.url === u && unit.sequence !== null)));
    }
    assert.ok(requests.every(u => u.startsWith(origin + '/') || u.startsWith('blob:') || (cdn && u.startsWith(cdn.edge + '/object/'))));
    if (cdn) await cdn.verify(page);
    if (cdn && process.argv.includes('--lifecycle')) {
      const snapshots = [7, 8].map(epoch => ({ ...grantFor(origin, files, a, epoch), timing: grants[0].timing }));
      await cdn.lifecycle(page, worker, snapshots);
    }
    if (installed) {
      const release = pack('C', 'switching');
      if (process.argv.includes('--cycles')) return await checkCycles(page, origin, files, release, requests);
      const snapshots = Array.from({ length: 6 }, (_, i) => ({ ...grantFor(origin, files, release, i + 10), timing: release.timing }));
      const changed = snapshots[4];
      const path = new URL(changed.entryUrl).pathname;
      const master = files.get(path).replace(/BANDWIDTH=\d+/, 'BANDWIDTH=500000');
      files.set(path, master);
      changed.playlists[changed.entryUrl] = createHash('sha256').update(master).digest('base64');
      const result = await page.evaluate(multiple, snapshots);
      console.log('Installed playback', result);
      assert.ok(requests.includes(`${origin}/pkg/ump-record-worker.js`));
      for (const grant of snapshots) {
        for (const url of [grant.keyUrl, grant.metaUrl, grant.entryUrl]) assert.equal(requests.filter(u => u === url).length, 1);
      }
      for (const track of ['high', 'en']) assert.ok(requests.some(url => snapshots[1].units.some(u => u.track === track && u.url === url)));
    }
  } finally {
    try { await page.close(); } finally { cdn?.close(); }
  }
}
