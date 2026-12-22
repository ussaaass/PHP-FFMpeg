import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { master, renderMedia } from './ump-media-index.mjs';
import { parseSingleByteRange } from './streaming-range-server.mjs';

// The test harness supplies the expected playlist digests out of band.
function play({ grant, version, generation, entry }) {
  if (version !== grant.version || generation !== grant.generation) return 'stale';
  return new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(Error('binding timeout')), 12000);
    const video = document.body.appendChild(document.createElement('video'));
    video.muted = true;
    let stopped = false;
    function finish(result) {
      if (stopped) return;
      stopped = true;
      clearTimeout(timeout);
      hls.destroy();
      resolve(result);
    }
    class BoundPlaylist extends Hls.DefaultConfig.loader {
      load(context, config, callbacks) {
        const expected = grant.digests[context.url];
        if (!expected) return finish('location');
        super.load(context, config, { ...callbacks, onProgress: undefined, onSuccess: async (response, ...args) => {
          if (response.url !== context.url) return finish('redirect');
          const bytes = new TextEncoder().encode(response.data);
          const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));
          if (stopped) return;
          if (digest.toHex() !== expected) return finish('digest');
          callbacks.onSuccess(response, ...args);
        } });
      }
    }
    const hls = new Hls({ pLoader: BoundPlaylist, progressive: false, startLevel: 0 });
    hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) finish(e.details); });
    video.requestVideoFrameCallback((_, frame) => finish(frame.width));
    hls.attachMedia(video);
    hls.loadSource(entry);
    video.play().catch(e => { if (!stopped) reject(e); });
  });
}

export async function checkBindings(browser, origin, files, index) {
  const hits = [];
  const routes = new Map();
  const servers = [0, 1].map(site => createServer((req, res) => {
    const id = routes.get(`${site}:${req.url}`);
    hits.push({ site, id, range: req.headers.range });
    const body = files.get(`/bytes/${id}.m4s`);
    if (!body) return res.writeHead(404).end();
    const range = parseSingleByteRange(req.headers.range, body.length);
    if (!range || range.invalid) return res.writeHead(416).end();
    const { start, end } = range;
    res.writeHead(206, { 'Access-Control-Allow-Origin': origin, 'Cache-Control': 'no-store',
      'Content-Type': 'video/iso.segment', 'Content-Length': end - start + 1,
      'Content-Range': `bytes ${start}-${end}/${body.length}` }).end(body.subarray(start, end + 1));
  }));
  try {
    for (const server of servers) await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
    const entry = `${origin}/binding/master.m3u8`;
    function issue(site, generation, video, language) {
      const tracks = index.tracks.filter(t => [video, language].includes(t.trackId))
        .map(t => t.kind === 'audio' ? { ...t, default: true } : t);
      const ids = new Set(tracks.flatMap(t => [t.init, ...t.segments].map(u => u.objectId)));
      const selection = { ...index, tracks, objects: index.objects.filter(o => ids.has(o.objectId)),
        variants: index.variants.filter(v => v.videoTrackId === video) };
      const uris = {};
      routes.clear();
      for (const id of ids) {
        const path = `/object?release=${index.versionId}&id=${id}&epoch=${generation}`;
        routes.set(`${site}:${path}`, id);
        uris[id] = `http://127.0.0.1:${servers[site].address().port}${path}`;
      }
      const lists = { ...renderMedia(selection, uris), master: master(selection, () => true) };
      const digests = {};
      for (const [id, text] of Object.entries(lists)) {
        const path = `/binding/${id}.m3u8`;
        files.set(path, text);
        digests[origin + path] = createHash('sha256').update(text).digest('hex');
      }
      return { grant: { generation, version: index.versionId, digests }, generation, version: index.versionId, entry };
    }
    async function trial(input, expected, changed) {
      const page = await browser.newPage();
      try {
        await page.goto(origin);
        hits.length = 0;
        assert.equal(await page.evaluate(play, input), expected);
        // A verified sibling playlist can finish first and start its own requests.
        if (typeof expected === 'string') {
          const sibling = changed === 'zh' ? 'video' : changed === 'video' ? 'zh' : null;
          assert.ok(hits.every(hit => sibling && hit.id?.startsWith(`${sibling}-`)));
        }
        return hits.slice();
      } finally { await page.close(); }
    }
    async function positive(site, generation, video, language) {
      const input = issue(site, generation, video, language);
      const seen = await trial(input, video === 'high' ? 640 : 320);
      for (const t of index.tracks.filter(t => [video, language].includes(t.trackId))) {
        for (const u of [t.init, t.segments[0]]) {
          const range = `bytes=${u.offsetBytes}-${u.offsetBytes + u.lengthBytes - 1}`;
          assert.ok(seen.some(hit => hit.site === site && hit.id === u.objectId && hit.range === range), t.trackId);
        }
      }
      console.log('bound', site, generation, video, language);
      return input;
    }
    const old = await positive(0, 1, 'video', 'zh');
    const previous = files.get('/binding/video.m3u8');
    const renewed = await positive(0, 2, 'video', 'zh');
    await trial({ ...old, generation: 2 }, 'stale');
    await trial({ ...renewed, version: 'different' }, 'stale');
    await trial({ ...renewed, entry: `${origin}/binding/unknown.m3u8` }, 'location');
    const mutations = [
      ['master', s => s.replace('zh.m3u8', 'en.m3u8')],
      ['master', s => s.replace('AUDIO="a"', 'AUDIO="b"')],
      ['master', s => s.replace('video.m3u8', 'high.m3u8')],
      ['video', () => previous],
      ['video', s => s.replace('id=video-0', 'id=video-1')],
      ['video', s => s.replace('3.200000', '3.200001')],
      ['video', s => s.replace('SEQUENCE:0', 'SEQUENCE:1')],
      ['video', s => s.replace('@0"', '@1"')],
      ['video', s => s.replace(/(#EXT-X-BYTERANGE:\d+@)\d+/, (_, prefix) => `${prefix}0`)],
      ['zh', s => s.replace('id=zh-0', 'id=en-0')],
      ['zh', s => s.replace('epoch=2', 'epoch=1')],
      ['zh', s => s.replace('release=fixture-bytes', 'release=fixture-other')],
    ];
    for (const [id, change] of mutations) {
      const path = `/binding/${id}.m3u8`;
      const original = files.get(path);
      const altered = change(original);
      assert.notEqual(altered, original);
      files.set(path, altered);
      try { await trial(renewed, 'digest', id); } finally { files.set(path, original); }
    }
    await positive(1, 3, 'video', 'zh');
    await positive(1, 4, 'high', 'en');
    console.log('rejected', mutations.length + 3, 'binding cases');
  } finally { for (const server of servers) server.close(); }
}
