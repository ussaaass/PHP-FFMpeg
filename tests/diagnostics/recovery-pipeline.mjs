import assert from 'node:assert/strict';
import { promisify } from 'node:util';
import { execFile } from 'node:child_process';
import { createHash } from 'node:crypto';
import { writeFileSync } from 'node:fs';

const exec = promisify(execFile);
process.chdir(process.argv[2]);
const repeats = Number(process.argv[3] ?? 32);
assert(Number.isInteger(repeats) && repeats > 1);
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const results = [];

// Capture checksums on the actual filter path feeding x264. Use two concurrent
// processes to approximate the independent-rendition case without PHP or MP4.
async function encode(start, mode) {
  const seek = start ? ['-copyts', '-ss', '3'] : [];
  const filters = ['fps=30000/1001:round=near', ...(start ? ['trim=start_pts=120', 'setpts=PTS-STARTPTS'] : []),
    'scale=160:90', 'setsar=1', 'format=yuv420p', 'showinfo'];
  const args = ['-nostdin', '-nostats', '-hide_banner', ...seek, '-filter_threads', mode === 'filter1' ? '1' : '2',
    '-threads', '2', '-i', 'input.mp4', '-map', '0:0', '-vf', filters.join(','), '-c:v', 'libx264',
    '-sc_threshold', '0', '-bf', '2', '-flags', '+cgop', '-threads', mode === 'encoder1' ? '1' : '2', '-preset', 'fast',
    '-g', '30', '-b:v', '150000', ...(mode === 'sync' ? ['-x264-params', 'sync-lookahead=0'] : []), '-f', 'h264', '-'];
  const { stdout, stderr } = await exec('ffmpeg', args, { encoding: 'buffer', maxBuffer: 4 << 20 });
  const frames = Array.from(stderr.toString().matchAll(/\bn:\s*(\d+)\s+pts:\s*(-?\d+).*?plane_checksum:\[([^\]]+)\]/g),
    m => [Number(m[1]), Number(m[2]), m[3]]);
  assert.equal(frames.length, 251 - start);
  return { frames, stdout };
}

for (const start of [120, 0]) {
  for (const mode of ['default', 'encoder1', 'filter1', 'sync']) {
    const counts = {};
    const name = `pipeline-${start}-${mode}`;
    for (let i = 0; i < repeats; i++) {
      const pair = await Promise.all([encode(start, mode), encode(start, mode)]);
      for (const { frames, stdout } of pair) {
        const key = digest(JSON.stringify(frames)) + '-' + digest(stdout);
        if (!counts[key] && Object.keys(counts).length < 4) {
          const file = `${name}-${Object.keys(counts).length}`;
          writeFileSync(`${file}.json`, JSON.stringify(frames));
          writeFileSync(`${file}.h264`, stdout);
        }
        counts[key] = (counts[key] ?? 0) + 1;
      }
    }
    if (Object.keys(counts).length > 1) process.exitCode = 1;
    results.push({ name, counts });
    console.log(name, Object.values(counts));
    writeFileSync('pipeline.json', JSON.stringify(results, null, 2));
  }
}
