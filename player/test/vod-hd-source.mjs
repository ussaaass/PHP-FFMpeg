import { execFileSync } from 'node:child_process';

export function hdSource(cwd, height, duration, codec = 'h264') {
  const source = `testsrc2=size=${height * 16 / 9}x${height}:rate=25`;
  execFileSync('ffmpeg', ['-y', '-v', 'error', '-f', 'lavfi', '-i', source, '-frames:v', '80', '-g', '80',
    ...(codec === 'hevc' ? ['-c:v', 'libx265', '-tag:v', 'hvc1', '-x265-params', 'open-gop=0:bframes=0:pools=4:log-level=error'] : ['-c:v', 'libx264']),
    '-threads', '2', '-preset', 'ultrafast', '-b:v', height === 1080 ? '5M' : '16M', 'gop.mp4'], { cwd });
  execFileSync('ffmpeg', ['-y', '-v', 'error', '-stream_loop', '-1', '-i', 'gop.mp4', '-f', 'lavfi', '-i',
    'sine=sample_rate=48000', '-t', String(duration), '-c:v', 'copy', '-c:a', 'aac', 'source.mp4'], { cwd });
}
