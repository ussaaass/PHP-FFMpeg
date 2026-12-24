import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import assert from 'node:assert/strict';

// Fan out identical raw frames to independent libx264 contexts, with no seek or MP4 muxer.
process.chdir(process.argv[2]);
const batches = Number(process.argv[3] ?? 16);
assert(Number.isInteger(batches) && batches > 0);
const hash = data => createHash('sha256').update(data).digest('hex');
const temp = mkdtempSync('raw-');
const results = [];
try {
  for (const start of [120, 0]) {
    const raw = `${temp}/input.yuv`;
    execFileSync('ffmpeg', ['-v', 'error', '-y', '-threads', '2', '-filter_threads', '2', '-i', 'input.mp4',
      '-vf', `fps=30000/1001:round=near,trim=start_frame=${start},setpts=PTS-STARTPTS,scale=160:90,setsar=1,format=yuv420p`,
      '-f', 'rawvideo', raw]);
    const pixels = readFileSync(raw);
    assert.equal(pixels.length, (251 - start) * 21600);
    for (const [threads, extra] of [[2, ''], [1, ''], [2, 'sync-lookahead=0']]) {
      const name = `${start}-${threads}-${extra || 'default'}`;
      const files = Array.from({ length: 8 }, (_, i) => `${temp}/${i}.h264`);
      const counts = {};
      for (let batch = 0; batch < batches; ++batch) {
        execFileSync('ffmpeg', ['-v', 'error', '-y', '-f', 'rawvideo', '-pixel_format', 'yuv420p', '-video_size', '160x90',
          '-framerate', '30000/1001', '-i', raw, ...files.flatMap(file => ['-map', '0:v', '-c:v', 'libx264',
            '-sc_threshold', '0', '-bf', '2', '-flags', '+cgop', '-threads', String(threads), '-preset', 'fast',
            '-g', '30', '-b:v', '150000', ...(extra ? ['-x264-params', extra] : []), '-f', 'h264', file])]);
        for (const file of files) {
          const bytes = readFileSync(file);
          const key = hash(bytes);
          if (!counts[key] && Object.keys(counts).length < 4) writeFileSync(`${name}-${key}.h264`, bytes);
          counts[key] = (counts[key] ?? 0) + 1;
        }
      }
      results.push({ name, input: hash(pixels), counts });
      console.log(name, counts);
      if (Object.keys(counts).length > 1) process.exitCode = 1;
      writeFileSync('stress.json', JSON.stringify(results, null, 2));
    }
  }
} finally {
  rmSync(temp, { recursive: true });
}
