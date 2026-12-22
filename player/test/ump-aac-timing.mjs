import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

// Inspect only the single-track, version-zero edit lists produced by this fixture.
function mediaTime(bytes) {
  const pos = bytes.indexOf('elst');
  if (pos < 0) return null;
  assert.equal(bytes[pos + 4], 0);
  assert.equal(bytes.readUInt32BE(pos + 8), 1);
  return bytes.readInt32BE(pos + 16);
}

function peak(pcm, start, end) {
  let best = start;
  for (let i = start; i < end; i++) {
    if (Math.abs(pcm.readInt16LE(i * 2)) > Math.abs(pcm.readInt16LE(best * 2))) best = i;
  }
  assert.ok(Math.abs(pcm.readInt16LE(best * 2)) > 2000);
  return best;
}

export function checkTiming(root, files) {
  const cases = [];
  for (const rate of [48000, 44100]) {
    const count = rate * 1036 / 100;
    const input = Buffer.alloc(count * 2);
    const first = 256, last = count - 257;
    const middle = rate * 3;
    for (const i of [first, middle, last]) input.writeInt16LE(30000, i * 2);
    const prefix = `pulse${rate}`;
    const run = (args, stdin) => execFileSync('ffmpeg', ['-nostdin', '-v', 'error', ...args], { cwd: root, input: stdin });
    run(['-f', 's16le', '-ar', String(rate), '-ac', '1', '-i', 'pipe:0', '-c:a', 'aac', `${prefix}.m4a`,
      '-c:a', 'aac', '-f', 'hls', '-hls_playlist_type', 'vod', '-hls_segment_type', 'fmp4',
      '-hls_time', rate === 48000 ? '3.2' : '2', '-hls_fmp4_init_filename', `${prefix}.mp4`, `${prefix}.m3u8`], input);
    for (const ext of ['m4a', 'm3u8']) {
      const edit = mediaTime(readFileSync(join(root, `${prefix}.${ext === 'm4a' ? 'm4a' : 'mp4'}`)));
      const pcm = run(['-i', `${prefix}.${ext}`, '-f', 's16le', 'pipe:1']);
      const samples = pcm.length / 2;
      const delay = peak(pcm, 0, 4096) - first;
      const padding = samples - delay - count;
      console.log(rate, ext, { edit, samples, delay, padding });
      assert.equal(peak(pcm, samples - 4096, samples) - last, delay);
      // FFmpeg 9.1 native AAC baseline, not a general trimming rule.
      assert.deepEqual([edit, delay, padding], ext === 'm4a' ? [1024, 0, 0] : [0, 1024, (1024 - count % 1024) % 1024]);
      const trimmed = pcm.subarray(delay * 2, (delay + count) * 2);
      assert.equal(trimmed.length, input.length);
      assert.equal(peak(trimmed, 0, 1024), first);
      assert.equal(peak(trimmed, count - 1024, count), last);
      if (ext === 'm3u8') {
        const url = `/${prefix}.m4s`;
        const parts = [];
        let offset = 0;
        const range = name => {
          const bytes = readFileSync(join(root, name));
          const bounds = `${bytes.length}@${offset}`;
          parts.push(bytes);
          offset += bytes.length;
          return bounds;
        };
        const path = `/${prefix}.m3u8`;
        const playlist = readFileSync(join(root, `${prefix}.m3u8`), 'utf8')
          .replace(/^#EXT-X-MAP:URI="([^"]+)"$/m, (_, name) => `#EXT-X-MAP:URI="${url}",BYTERANGE="${range(name)}"`)
          .replace(/^(pulse\d+\.m4s)$/gm, (_, name) => `#EXT-X-BYTERANGE:${range(name)}\n${url}`);
        assert.equal(parts.length, rate === 48000 ? 5 : 7);
        files.set(path, playlist);
        files.set(url, Buffer.concat(parts));
        cases.push({ rate, count, delay, padding, samples, path, url, positions: [first, middle, last], spacing: [middle - first, last - middle] });
      }
    }
  }
  return cases;
}
