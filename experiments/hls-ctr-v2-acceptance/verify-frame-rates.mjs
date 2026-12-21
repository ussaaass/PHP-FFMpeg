import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const root = mkdtempSync(join(tmpdir(), 'v2-rates-'));
try {
  for (const rate of ['24', '25', '30', '30000/1001']) {
    const [num, den = 1] = rate.split('/').map(Number);
    const source = join(root, `${num}.mp4`);
    const output = join(root, String(num));
    execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', `testsrc2=size=640x360:rate=${rate}`,
      '-f', 'lavfi', '-i', 'sine=frequency=440', '-t', '9', '-c:v', 'libx264', '-c:a', 'aac', source]);
    execFileSync('bash', [join(import.meta.dirname, 'generate-500ms-media.sh'), source, output], { stdio: 'pipe' });
    let reference;
    let peak = 0;
    for (const rendition of ['h264-360', 'h264-720', 'h264-1080', 'hevc-720', 'hevc-1080']) {
      const dir = join(output, rendition);
      const files = readFileSync(join(dir, 'index.m3u8'), 'utf8').split('\n').filter(f => f.endsWith('.m4s'));
      const report = JSON.parse(readFileSync(join(dir, 'fragment-report.json')));
      const init = readFileSync(join(dir, 'init.mp4'));
      assert.equal(files.length, 3);
      const starts = files.map((file, i) => {
        const segment = report[file];
        assert.ok(segment.startsWithKeyframe && segment.maxVideoUnitDurationMs <= 600);
        peak = Math.max(peak, segment.maxMoofMdatBytes);
        const input = Buffer.concat([init, readFileSync(join(dir, file))]);
        const probe = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v:0', '-show_entries',
          'packet=dts_time,flags', '-of', 'json', 'pipe:0'], { input });
        const first = JSON.parse(probe).packets[0];
        assert.match(first.flags, /K/);
        assert.ok(Math.abs(Number(first.dts_time) - i * 4) < den / num + 0.000001);
        execFileSync('ffmpeg', ['-v', 'error', '-xerror', '-i', 'pipe:0', '-f', 'null', '-'], { input });
        return first.dts_time;
      });
      reference ??= starts;
      assert.deepEqual(starts, reference);
    }
    console.log({ rate, starts: reference, maxMoofMdatBytes: peak, decoded: 15 });
  }
} finally {
  rmSync(root, { recursive: true, force: true });
}
