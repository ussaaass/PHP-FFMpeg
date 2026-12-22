import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createHash } from 'node:crypto';
import { exerciseIndex } from './ump-media-index.mjs';
import { checkTiming } from './ump-aac-timing.mjs';

// Only handles the fixed, local FFmpeg fixtures below. No user playlists.
export function makeTrack(root, id, rate, target, frequency, source, seconds = 10.36, reorder = false) {
  const size = id === 'video' ? '320x180' : '640x360';
  const input = frequency ? `sine=frequency=${frequency}:sample_rate=${rate}` : `testsrc2=size=${size}:rate=25`;
  const codec = frequency ? ['-c:a', 'aac', '-profile:a', 'aac_low'] :
    id === 'hevc' ? ['-c:v', 'libx265', '-preset', 'ultrafast', '-tag:v', 'hvc1', '-g', String(25 * target),
      '-x265-params', `bframes=${reorder ? 2 : 0}:scenecut=0:open-gop=0:level-idc=3.1:log-level=error`] :
    ['-c:v', 'libx264', '-profile:v', reorder ? 'main' : 'baseline', '-level', '3.0', '-g', String(25 * target), '-sc_threshold', '0'];
  if (reorder) codec.push('-bf', '2', '-avoid_negative_ts', 'disabled');
  execFileSync('ffmpeg', ['-nostdin', '-v', 'error', '-f', 'lavfi', '-i', source ?? input, '-t', String(seconds), ...codec,
    '-f', 'hls', '-hls_playlist_type', 'vod', '-hls_time', String(target), '-hls_segment_type', 'fmp4',
    '-hls_fmp4_init_filename', `${id}.mp4`, '-hls_segment_filename', `${id}-%d.m4s`, `${id}.m3u8`], { cwd: root });
  const playlist = readFileSync(join(root, `${id}.m3u8`), 'utf8');
  const init = readFileSync(join(root, `${id}.mp4`));
  if (id === 'hevc') assert.ok(init.includes(Buffer.from('687663430101600000009000000000005d', 'hex')),
    'Check the hvc1.1.6.L93.90 fixture declaration against hvcC');
  const segments = [];
  let previousEnd;
  for (const [, duration, path] of playlist.matchAll(/^#EXTINF:([\d.]+),\r?\n([^\r\n]+\.m4s)$/gm)) {
    const data = readFileSync(join(root, path));
    const probe = JSON.parse(execFileSync('ffprobe', ['-v', 'error', '-show_entries',
      'stream=codec_name,time_base,sample_rate:packet=pts,dts,duration,flags', '-of', 'json', 'pipe:0'],
    { input: Buffer.concat([init, data]) }));
    const [stream] = probe.streams;
    const packets = probe.packets;
    assert.equal(probe.streams.length, 1);
    assert.equal(stream.codec_name, frequency ? 'aac' : id === 'hevc' ? 'hevc' : 'h264');
    if (frequency) assert.equal(+stream.sample_rate, rate);
    const [num, timescale] = stream.time_base.split('/').map(Number);
    assert.equal(num, 1);
    const start = packets[0].pts;
    if (previousEnd !== undefined) assert.equal(start, previousEnd, `${path}: discontinuous packet timeline`);
    assert.ok(packets[0].flags.includes('K'));
    if (reorder) {
      if (!segments.length) assert.ok(packets.some((p, i) => i && p.pts < packets[i - 1].pts));
      packets.sort((a, b) => a.pts - b.pts);
    }
    previousEnd = start;
    for (const packet of packets) {
      assert.equal(packet.pts, previousEnd, `${path}: packet gap`);
      assert.ok(packet.duration > 0);
      previousEnd += packet.duration;
    }
    const seconds = (previousEnd - start) / timescale;
    assert.ok(Math.abs(seconds - Number(duration)) <= (frequency ? 1024 / rate : 1 / 25) + 1e-6, path);
    const timing = { timescale, startTicks: start, packetTicks: previousEnd - start };
    segments.push({ data, duration, timing, seconds, samples: packets.length });
  }
  assert.equal(segments.length, Math.ceil(seconds / target));
  assert.ok(+segments.at(-1).duration < target);
  if (!frequency) assert.ok(segments.slice(0, -1).every(s => s.samples === 25 * target));
  if (rate === 48000) assert.ok(segments.slice(0, -1).every(s => s.samples === 150));
  console.log(id, 'EXTINF', segments.map(s => +s.duration), 'packets', segments.map(s => s.samples),
    'packet span', segments.reduce((sum, s) => sum + s.seconds, 0).toFixed(6));
  const avc = init.indexOf('avcC');
  return { id, init, segments, rate, size, avcCodec: reorder && avc > 0 ? `avc1.${init.subarray(avc + 5, avc + 8).toString('hex')}` : undefined };
}

function byteGroups(units, budget) {
  let group = 0, used = 0;
  return units.map(({ length }) => {
    if (used && used + length > budget) { group++; used = 0; }
    used += length;
    return group;
  });
}

export function buildFixtures(root) {
  const files = new Map();
  const pulses = checkTiming(root, files);
  const layouts = ['separate', 'single', 'grouped', 'bytes'];
  const measurements = new Map(layouts.map(layout => [layout, []]));
  const index = {};
  const tracks = [makeTrack(root, 'video', 0, 3.2), makeTrack(root, 'zh', 48000, 3.2, 440),
    makeTrack(root, 'en', 48000, 3.2, 880), makeTrack(root, 'control', 44100, 2, 660),
    makeTrack(root, 'high', 0, 3.2), makeTrack(root, 'hevc', 0, 3.2)];
  for (const { id, init, segments, rate, size } of tracks) {
    const units = [init, ...segments.map(s => s.data)];
    const exact = init.length + units[1].length + units[2].length;
    assert.deepEqual(byteGroups(units, exact).slice(0, 4), [0, 0, 0, 1]);
    const budget = exact - 1;
    const groups = byteGroups(units, budget);
    assert.deepEqual(groups.slice(0, 3), [0, 0, 1]);
    assert.deepEqual(byteGroups(units, Math.min(init.length, units[1].length - 1)).slice(0, 3), [0, 1, 2]);
    for (const layout of layouts) {
      const prefix = `/${layout}/${id}`;
      const objects = new Map();
      const entries = units.map((data, i) => {
        const group = layout === 'bytes' ? groups[i] : layout === 'separate' ? i :
          layout === 'single' ? 0 : Math.floor(Math.max(0, i - 1) / 2);
        const url = `${prefix}-${group}.m4s`;
        const offset = objects.get(url)?.length ?? 0;
        objects.set(url, Buffer.concat([objects.get(url) ?? Buffer.alloc(0), data]));
        const range = layout === 'separate' ? '' : `bytes=${offset}-${offset + data.length - 1}`;
        const key = `${url}:${range}`;
        assert.ok(!index[key]);
        index[key] = { id, sn: i ? i - 1 : 'initSegment', objectId: url, offsetBytes: offset,
          lengthBytes: data.length, ...segments[i - 1]?.timing, digest: createHash('sha256').update(data).digest('hex') };
        return { url, offset, data, objectId: `${id}-${group}` };
      });
      for (const [url, bytes] of objects) {
        if (layout === 'bytes') assert.ok(bytes.length <= budget || entries.filter(e => e.url === url).length === 1);
        files.set(url, bytes);
      }
      for (const { url, offset, data } of entries) {
        assert.deepEqual(files.get(url).subarray(offset, offset + data.length), data);
      }
      measurements.get(layout).push({ id, rate, size, entries, segments });
    }
  }
  const indexes = new Map();
  for (const [layout, measured] of measurements) indexes.set(layout, exerciseIndex(layout, measured, files, pulses));
  for (const entry of Object.values(index)) entry.total = files.get(entry.objectId).length;
  return { files, index, pulses, indexes };
}
