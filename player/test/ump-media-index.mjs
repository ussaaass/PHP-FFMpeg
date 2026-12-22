import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const script = fileURLToPath(new URL('./ump-media-index.php', import.meta.url));
function php(request, rejection) {
  const result = spawnSync('php', [script], { input: JSON.stringify(request), encoding: 'utf8' });
  if (result.error) throw result.error;
  assert.equal(result.status, rejection ? 2 : 0, result.stderr);
  assert.equal(result.stderr, rejection ?? '');
  if (!rejection) return JSON.parse(result.stdout);
  assert.equal(result.stdout, '');
}

export function renderMedia(index, uris) {
  return php({ index, expectedVersion: index.versionId, uris, presentation: false });
}

export function master(index, select) {
  const lines = ['#EXTM3U', '#EXT-X-VERSION:7'];
  for (const t of index.tracks.filter(t => t.groupId)) {
    lines.push(`#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID="${t.groupId}",NAME="${t.name}",LANGUAGE="${t.language}",DEFAULT=${t.default ? 'YES' : 'NO'},AUTOSELECT=YES,URI="${t.trackId}.m3u8"`);
  }
  for (const v of index.variants.filter(select)) {
    lines.push(`#EXT-X-STREAM-INF:BANDWIDTH=${v.bandwidth},RESOLUTION=${v.resolution},CODECS="${v.codecs}",AUDIO="${v.audioGroupId}"`, `${v.videoTrackId}.m3u8`);
  }
  return [...lines, ''].join('\n');
}

function negativeCases(request) {
  const cases = [
    ['profile', i => { i.schemaVersion = 'unknown'; }],
    ['version', i => { i.versionId = 'stale'; }],
    ['duplicate object', i => i.objects.push(i.objects[0])],
    ['coverage', i => i.objects[0].lengthBytes++],
    ['object', i => { i.tracks[0].init.objectId = 'missing'; }],
    ['init', i => { i.tracks[0].init.sequence = 0; }],
    ['offset', i => i.tracks[0].segments[0].offsetBytes++],
    ['offset', i => i.tracks[0].segments[0].offsetBytes--],
    ['integer', i => { i.objects[0].lengthBytes = 2 ** 53; }],
    ['sequence', i => { i.tracks[0].segments[2].sequence = 0; }],
    ['packet gap', i => i.tracks[0].segments[1].startTicks++],
    ['trim', i => i.tracks[1].primingSamples++],
    ['trim evidence', i => { i.tracks[1].trimSource = 'unknown'; }],
    ['variant', i => { i.variants[0].audioGroupId = 'missing'; }],
  ];
  for (const [reason, mutate] of cases) {
    const copy = structuredClone(request);
    mutate(copy.index);
    php(copy, reason);
  }
  php({ ...request, uris: {} }, 'uri');
  const copy = structuredClone(request);
  for (const segment of copy.index.tracks[0].segments) segment.sequence += 65536;
  assert.match(php(copy).video, /^#EXT-X-MEDIA-SEQUENCE:65536$/m);
  console.log('MediaIndex rejected', cases.length + 1, 'invalid cases; nonzero sequence passed');
}

export function exerciseIndex(layout, measured, files, pulses, { centiseconds = 1036, presentation = false } = {}) {
  const uris = {};
  const facts = { layout, versionId: `fixture-${layout}`, tracks: [], variants: [], objects: [] };
  for (const { id, entries, segments, rate, size, avcCodec } of measured) {
    const { timescale } = segments[0].timing;
    const control = pulses.find(p => p.rate === rate);
    const codec = rate ? 'mp4a.40.2' : id === 'hevc' ? 'hvc1.1.6.L93.90' : avcCodec ?? 'avc1.42c01e';
    const [init, ...media] = entries.map(({ objectId, url, offset, data }, i) => {
      uris[objectId] = url;
      const unit = { objectId, offsetBytes: offset, lengthBytes: data.length, encrypted: false };
      if (!i) return { ...unit, type: 'init' };
      const { timing, duration } = segments[i - 1];
      assert.equal(timing.timescale, timescale);
      return { ...unit, type: 'media', sequence: i - 1, startTicks: timing.startTicks, packetTicks: timing.packetTicks,
        playlistTicks: Math.round(Number(duration) * timescale) };
    });
    const track = { trackId: id, kind: rate ? 'audio' : 'video', codec, timescale, init, segments: media,
      durationTicks: rate ? control.count : timescale * centiseconds / 100 };
    if (rate) {
      Object.assign(track, { sampleRate: rate, primingSamples: control.delay, trimSource: 'synthetic-control' });
      if (id !== 'control') Object.assign(track, { groupId: 'a', language: id, name: id.toUpperCase(), default: id === 'zh' });
    } else {
      facts.variants.push({ videoTrackId: id, audioGroupId: 'a', resolution: size, codecs: `${codec},mp4a.40.2`,
        bandwidth: id === 'high' ? 2400000 : 1200000 });
    }
    facts.tracks.push(track);
  }
  facts.objects = Object.entries(uris).map(([objectId, url]) => ({ objectId, lengthBytes: files.get(url).length }));
  const index = php({ facts });
  const request = { index, expectedVersion: facts.versionId, uris, presentation: true };
  const exact = php(request);
  const baseline = php({ ...request, presentation: false });
  const alternate = php({ ...request, uris: Object.fromEntries(Object.entries(uris).map(([id, url]) => [id, `/mirror${url}`])) });
  for (const [n, track] of index.tracks.entries()) {
    const { id, entries, segments } = measured[n];
    assert.equal(track.trackId, id);
    assert.equal(alternate[id], exact[id].replaceAll(`/${layout}/`, `/mirror/${layout}/`));
    assert.equal(exact[id].replace(/^#EXTINF:.*$/gm, ''), baseline[id].replace(/^#EXTINF:.*$/gm, ''));
    const durations = list => Array.from(list.matchAll(/^#EXTINF:([\d.]+),$/gm), m => Math.round(+m[1] * track.timescale));
    assert.deepEqual(durations(baseline[id]), segments.map(s => Math.round(+s.duration * track.timescale)));
    assert.equal(durations(exact[id]).reduce((a, b) => a + b), track.durationTicks);
    if (track.kind === 'audio') assert.equal(track.paddingSamples, pulses.find(p => p.rate === track.sampleRate).padding);
    for (const [i, unit] of [track.init, ...track.segments].entries()) {
      const bytes = files.get(uris[unit.objectId]);
      assert.deepEqual(bytes.subarray(unit.offsetBytes, unit.offsetBytes + unit.lengthBytes), entries[i].data);
    }
    files.set(`/${layout}/${id}.m3u8`, presentation ? exact[id] : baseline[id]);
    if (layout === 'bytes' && ['zh', 'control'].includes(id)) {
      files.set(`/exact/${id}.m3u8`, exact[id]);
    }
  }
  if (layout === 'grouped') {
    negativeCases(request);
    files.set('/grouped/master.m3u8', master(index, v => v.videoTrackId === 'video'));
  } else if (layout === 'bytes') {
    files.set('/bytes/master.m3u8', master(index, v => v.videoTrackId !== 'hevc'));
    files.set('/bytes/master-hevc.m3u8', master(index, v => v.videoTrackId === 'hevc'));
  }
  console.log('MediaIndex', layout, index.objects.length, 'objects', Buffer.byteLength(JSON.stringify(index)), 'JSON bytes');
  return index;
}
