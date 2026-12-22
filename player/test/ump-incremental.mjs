import assert from 'node:assert/strict';
import { spawn, spawnSync, execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync, statSync, watch } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { buildFixtures } from './ump-clear-fixtures.mjs';

const script = fileURLToPath(new URL('./ump-incremental.php', import.meta.url));
const root = mkdtempSync(join(tmpdir(), 'ump-incremental-'));
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const line = value => JSON.stringify(value) + '\n';

// Supply only timing and completion facts, never static object IDs or offsets.
function notifications(index) {
  const { layout, versionId, variants } = index;
  const tracks = [], events = [];
  for (const { init, segments, packetTicks, paddingSamples, ...track } of index.tracks) {
    const name = track.trackId;
    const size = file => statSync(join(root, file)).size;
    const length = size(`${name}.mp4`);
    const limit = layout === 'bytes' ? length + size(`${name}-0.m4s`) + size(`${name}-1.m4s`) - 1 : 2;
    tracks.push({ ...track, limit });
    events.push({ track: name, type: 'init', closed: true, length });
    for (const { sequence, startTicks, packetTicks, playlistTicks } of segments) {
      events.push({ track: name, type: 'media', closed: true, sequence, startTicks, packetTicks, playlistTicks,
        length: size(`${name}-${sequence}.m4s`) });
    }
    events.push({ track: name, type: 'finishTrack', count: segments.length, playlistTicks: segments.map(s => s.playlistTicks) });
  }
  return [{ facts: { layout, versionId, tracks, variants }, fault: '' }, ...events, { type: 'finish', exit: 0 }];
}

function replay(events, reason) {
  const result = spawnSync('php', [script], { cwd: root, input: events.map(line).join(''), encoding: 'utf8' });
  assert.equal(result.stderr, '');
  assert.equal(result.status, reason ? 2 : 0, result.stdout.slice(0, 120));
  const output = JSON.parse(result.stdout);
  if (reason) assert.deepEqual(output, { state: 'aborted', reason });
  else assert.equal(output.state, 'publishable');
  return output;
}

function verify({ indexes, files }) {
  for (const [layout, index] of indexes) {
    const events = notifications(index);
    events[0].fault = 'retry';
    const { index: actual, receipts, stats } = replay(events);
    assert.deepEqual(actual, index);
    assert.equal(Object.keys(receipts).length, index.objects.length);
    for (const { objectId } of index.objects) {
      assert.equal(receipts[objectId], digest(files.get(`/${layout}/${objectId}.m4s`)));
    }
    assert.equal(stats.peak, 2);
    assert.equal(stats.retries, 1);
    assert.ok(stats.waits > 0 && stats.early > 0);
    console.log(layout, index.objects.length, 'objects', stats);
  }
  const source = notifications(indexes.get('single'));
  const cases = [
    ['completion', e => { e[2].closed = false; }], ['completion', e => e.splice(1, 1)],
    ['track', e => { e[2].track = 'en'; }], ['sequence', e => e[3].sequence--],
    ['sequence', e => e.splice(2, 1)], ['missing', e => e.splice(5, 1)],
    ['timeline', e => e[3].startTicks--], ['truncated', e => e[2].length++],
    ['unit limit', e => { e[2].length = 4194305; }], ['incomplete', e => e.pop()],
    ['encoder', e => { e.at(-1).exit = 1; }], ['cancel', e => { e[0].fault = 'cancel'; }],
    ['retry exhausted', e => { e[0].fault = 'permanent'; }],
    ['receipt', e => { e[0].fault = 'missing receipt'; }], ['receipt', e => { e[0].fault = 'wrong receipt'; }],
    ['playlist', e => e[6].playlistTicks[3]++],
    ['variant', e => { e[0].facts.variants[0].audioGroupId = 'missing'; }],
  ];
  for (const [reason, change] of cases) {
    const copy = structuredClone(source);
    change(copy);
    replay(copy, reason);
  }
  const boundary = notifications(indexes.get('bytes'));
  boundary[0].facts.tracks[0].limit = boundary[1].length;
  const { index } = replay(boundary);
  assert.equal(index.objects[0].lengthBytes, boundary[1].length);
  assert.equal(index.objects[1].lengthBytes, boundary[2].length);
  assert.equal(index.tracks[0].segments[0].offsetBytes, 0);
  console.log(cases.length, 'aborted; init-only and oversized segment passed');
}

async function live() {
  const php = spawn('php', [script], { cwd: root, timeout: 20000 });
  const send = event => php.stdin.write(line(event));
  const track = { trackId: 'live', kind: 'video', codec: 'avc1.42c01e', timescale: 12800, durationTicks: 12800 * 8, limit: 2 };
  send({ facts: { layout: 'single', versionId: 'live-test', tracks: [track], variants: [] }, fault: 'observe' });
  let count = 0, output = '', early = false, failure;
  const file = name => join(root, name);
  const consume = () => {
    while (existsSync(file(`live-${count}.m4s`))) {
      const init = readFileSync(file('live.mp4'));
      const data = readFileSync(file(`live-${count}.m4s`));
      const probe = JSON.parse(execFileSync('ffprobe', ['-v', 'error', '-show_entries',
        'stream=time_base:packet=pts,duration', '-of', 'json', 'pipe:0'], { input: Buffer.concat([init, data]) }));
      assert.equal(probe.streams[0].time_base, `1/${track.timescale}`);
      if (!count) send({ type: 'init', track: 'live', length: init.length, closed: true });
      const ticks = probe.packets.reduce((sum, p) => sum + p.duration, 0);
      send({ type: 'media', track: 'live', closed: true, length: data.length, sequence: count++,
        startTicks: probe.packets[0].pts, packetTicks: ticks, playlistTicks: ticks });
    }
  };
  const watcher = watch(root, () => {
    try { consume(); } catch (error) { failure = error; watcher.close(); }
  });
  const encoder = spawn('ffmpeg', ['-v', 'error', '-nostdin', '-readrate', '2', '-f', 'lavfi', '-i',
    'testsrc2=size=320x180:rate=25', '-t', '8', '-c:v', 'libx264', '-profile:v', 'baseline', '-level', '3.0',
    '-tune', 'zerolatency', '-g', '80', '-sc_threshold', '0', '-f', 'hls', '-hls_flags', 'temp_file',
    '-hls_time', '3.2', '-hls_playlist_type', 'vod', '-hls_segment_type', 'fmp4', '-hls_fmp4_init_filename',
    'live.mp4', '-hls_segment_filename', 'live-%d.m4s', 'live.m3u8'], { cwd: root, timeout: 15000 });
  const done = child => new Promise((resolve, reject) => {
    child.once('error', reject);
    child.once('close', resolve);
  });
  const closed = done(php);
  php.stdout.on('data', data => {
    output += data;
    if (output.includes('part acknowledged') && encoder.exitCode === null && count === 1) early = true;
  });
  try {
    const exit = await done(encoder);
    watcher.close();
    if (failure) throw failure;
    assert.equal(exit, 0);
    consume();
    const playlist = readFileSync(file('live.m3u8'), 'utf8');
    const names = playlist.match(/^live-\d+\.m4s$/gm);
    assert.deepEqual(names, Array.from({ length: count }, (_, i) => `live-${i}.m4s`));
    assert.match(playlist, /#EXT-X-ENDLIST/);
    const playlistTicks = Array.from(playlist.matchAll(/^#EXTINF:([\d.]+),/gm), m => Math.round(+m[1] * track.timescale));
    send({ type: 'finishTrack', track: 'live', count, playlistTicks });
    php.stdin.end(line({ type: 'finish', exit }));
    assert.equal(await closed, 0, output);
    assert.ok(early, 'no acknowledgement during encoding');
    const result = JSON.parse(output.slice(output.indexOf('{')));
    assert.equal(result.state, 'publishable');
    assert.equal(result.receipts['live-0'], digest(Buffer.concat(['live.mp4', ...names].map(n => readFileSync(file(n))))));
    console.log('live: part acknowledged during encoding after first segment;', count, 'segments reconciled');
  } finally {
    watcher.close();
    if (php.exitCode === null) php.kill();
    await closed;
  }
}

try {
  verify(buildFixtures(root));
  await live();
} finally { rmSync(root, { recursive: true, force: true }); }
