import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';

// Only for the fixed recovery.php fixture and its controlled FFmpeg box layout.
process.chdir(process.argv[2]);
const run = (bin, args) => execFileSync(bin, ['-v', 'error', ...args], { encoding: 'utf8' });
const frames = (file, filters = '', seek = 0) => run('ffmpeg', [
  '-copyts', ...(seek ? ['-ss', String(seek)] : []), '-threads', '2', '-filter_threads', '2', '-i', file,
  ...(filters ? ['-vf', filters] : []), '-fps_mode', 'passthrough', '-f', 'framehash', '-'
]).trim().split('\n').filter(line => !line.startsWith('#')).map(line => {
  const [, , pts, , , hash] = line.split(',').map(s => s.trim());
  return [Number(pts), hash];
});

function boxes(file) {
  const bytes = readFileSync(file);
  const out = {};
  for (let pos = 0; pos < bytes.length;) {
    const size = bytes.readUInt32BE(pos);
    assert(size >= 8 && pos + size <= bytes.length);
    const type = bytes.toString('ascii', pos + 4, pos + 8);
    (out[type] ??= []).push(createHash('sha256').update(bytes.subarray(pos, pos + size)).digest('hex'));
    pos += size;
  }
  assert.equal(out.moof.length, 9);
  assert.equal(out.mdat.length, 9);
  return out;
}

function inspect(file) {
  const { packets, streams } = JSON.parse(run('ffprobe', ['-show_entries',
    'stream=time_base:packet=pts,dts,duration,flags,data_hash', '-show_data_hash', 'sha256', '-of', 'json', file]));
  assert.equal(streams[0].time_base, '1/30000');
  assert.equal(packets.length, 251);
  const pts = packets.map(p => p.pts).sort((a, b) => a - b);
  const decoded = frames(file);
  assert.equal(decoded.length, packets.length);
  for (const [i, p] of packets.entries()) {
    assert.equal(pts[i], i * 1001);
    assert.equal(p.dts, packets[0].dts + i * 1001);
    assert.equal(p.duration, 1001);
    assert.equal(decoded[i][0], i);
    assert(p.data_hash);
  }
  return { timeline: packets.map(p => [p.pts, p.dts, p.duration, p.flags]),
    payload: packets.map(p => p.data_hash), decoded, ...boxes(file) };
}

const report = {};
let failed = false;
function compare(label, left, right, allowRestart = false) {
  const differences = {};
  for (const key of new Set([...Object.keys(left), ...Object.keys(right)])) {
    const a = left[key] ?? [], b = right[key] ?? [];
    const indices = [];
    for (let i = 0; i < Math.max(a.length, b.length); ++i) {
      if (JSON.stringify(a[i]) !== JSON.stringify(b[i])) indices.push(i);
    }
    if (!indices.length) continue;
    const i = indices[0];
    differences[key] = { first: i, count: indices.length, left: a[i], right: b[i] };
    if (!allowRestart || !['payload', 'decoded', 'moof', 'mdat'].includes(key)) failed = true;
  }
  report[label] = differences;
  console.log(label, Object.entries(differences).map(([key, v]) => `${key}@${v.first}(${v.count})`).join(' ') || 'equal');
}

// Independent filter replays localize systematic errors; they cannot observe a past transient.
const fps = 'fps=30000/1001:round=near';
const raw = frames('input.mp4');
const grid = frames('input.mp4', fps);
assert.equal(raw.length, 209);
assert.equal(grid.length, 251);
const files = readdirSync('.');
for (const track of ['low', 'v']) {
  const start = track === 'low' ? 120 : 180;
  const scale = track === 'low' ? '160:90' : '320:180';
  const resize = `setpts=PTS-STARTPTS,scale=${scale},setsar=1,format=yuv420p`;
  for (const seek of track === 'low' ? [3] : [3, 5]) {
    const before = frames('input.mp4', `${fps},trim=start_frame=${start},${resize}`);
    assert.equal(before.length, 251 - start);
    compare(`${track} seek=${seek}`, {
      source: raw.slice(seek * 25), grid: grid.slice(start), scaled: before
    }, {
      source: frames('input.mp4', '', seek), grid: frames('input.mp4', `${fps},trim=start_pts=${start}`, seek),
      scaled: frames('input.mp4', `${fps},trim=start_pts=${start},${resize}`, seek)
    });
  }
  for (const mode of ['shared', 'independent', 'isolated']) {
    const baseline = {};
    for (const group of ['A', 'B', 'C', 'D']) {
      const stem = `${mode}-${group}-`;
      const samples = files.filter(f => f.startsWith(stem) && f.endsWith(`-${track}.mp4`)).sort((a, b) =>
        parseInt(a.slice(stem.length)) - parseInt(b.slice(stem.length)));
      const first = samples.shift();
      if (!first || (group === 'D' && !baseline.C)) {
        console.error('Incomplete samples:', stem, track);
        failed = true;
        continue;
      }
      baseline[group] = inspect(first);
      if (group !== 'A') compare(`${mode}/${track} ${group}`, baseline[group === 'D' ? 'C' : 'A'], baseline[group], group === 'C');
      for (const file of samples) {
        compare(file, baseline[group], inspect(file));
      }
    }
  }
}
writeFileSync('inspection.json', JSON.stringify(report, null, 2));
if (failed) process.exitCode = 1;
