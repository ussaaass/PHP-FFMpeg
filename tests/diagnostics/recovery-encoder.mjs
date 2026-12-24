import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { writeFileSync } from 'node:fs';

process.chdir(process.argv[2]);
const repeats = Number(process.argv[3] ?? 3);
assert(Number.isInteger(repeats) && repeats >= 2);
const ff = (args, input) => execFileSync('ffmpeg', ['-v', 'error', ...args], { input, maxBuffer: 16 << 20 });
const hash = bytes => createHash('sha256').update(bytes).digest('hex');
// Vary one factor at a time. Each encoder invocation gets the same 131 frames.
const raw = ff(['-threads', '2', '-filter_threads', '2', '-i', 'input.mp4', '-vf',
  'fps=30000/1001:round=near,trim=start_frame=120,setpts=PTS-STARTPTS,scale=160:90,setsar=1,format=yuv420p', '-f', 'rawvideo', '-']);
assert.equal(raw.length, 131 * 160 * 90 * 3 / 2);
console.log('YUV', hash(raw));
const cases = [1, 2, 4, 8].map(threads => ({ threads }));
cases.push({ crf: true }, { hevc: true }, ...['24', '25', '30', '50', '60', '24000/1001', '60000/1001'].map(rate => ({ rate })));
const isolated = process.argv[4] === '--isolated';
if (isolated) cases.splice(0, cases.length, { threads: 2 }, { threads: 1 }, { sync: true }, { crf: true });
const results = [];
for (const [index, { threads = 2, rate = '30000/1001', hevc, crf, sync }] of cases.entries()) {
  const args = ['-f', 'rawvideo', '-pixel_format', 'yuv420p', '-video_size', '160x90', '-framerate', rate, '-i', '-',
    ...(hevc ? ['-c:v', 'libx265', '-x265-params', 'pools=none:frame-threads=2:open-gop=0:scenecut=0:bframes=2:log-level=error']
      : ['-c:v', 'libx264', '-sc_threshold', '0', '-bf', '2', '-flags', '+cgop']),
    '-threads', String(threads), '-preset', 'fast', '-g', '30', ...(sync ? ['-x264-params', 'sync-lookahead=0'] : []),
    ...(crf ? ['-crf', '23'] : ['-b:v', '150000']), '-f', hevc ? 'hevc' : 'h264', '-'];
  const counts = {};
  const prefix = isolated ? 'isolated-encoder' : 'matrix';
  for (let i = 0; i < repeats; i++) {
    const bytes = ff(args, raw);
    const key = hash(bytes);
    if (!counts[key] && Object.keys(counts).length < 4) {
      writeFileSync(`${prefix}-${index}-${key}.${hevc ? 'hevc' : 'h264'}`, bytes);
    }
    counts[key] = (counts[key] ?? 0) + 1;
  }
  if (Object.keys(counts).length > 1) process.exitCode = 1;
  results.push({ args, input: hash(raw), counts });
  console.log(index, JSON.stringify(cases[index]), counts);
  writeFileSync(`${prefix}.json`, JSON.stringify(results, null, 2));
}
