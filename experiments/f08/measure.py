"""Run each peak measurement in a fresh PHP process. Requires POSIX ps and FFmpeg."""
import argparse
import itertools
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time


def measure(worker, source, resolution, mode, scratch):
    env = dict(os.environ, TMPDIR=str(scratch), TMP=str(scratch), TEMP=str(scratch))
    command = ['php', '-d', 'memory_limit=4096M', str(worker), str(source), str(resolution), mode]
    with subprocess.Popen(command, env=env, stdout=subprocess.PIPE, text=True) as process:
        php_rss = ffmpeg_rss = disk = 0
        while process.poll() is None:
            output = subprocess.check_output(['ps', '-axo', 'pid=,ppid=,rss=,comm='], text=True)
            for line in output.splitlines():
                pid, parent, rss, comm = line.strip().split(maxsplit=3)
                if int(pid) == process.pid:
                    php_rss = max(php_rss, int(rss) * 1024)
                if int(parent) == process.pid and Path(comm).name == 'ffmpeg':
                    ffmpeg_rss = max(ffmpeg_rss, int(rss) * 1024)
            disk = max(disk, sum(p.stat().st_blocks * 512 for p in scratch.rglob('*') if p.is_file()))
            time.sleep(0.025)
        stdout, _ = process.communicate()
        if process.returncode:
            raise RuntimeError(f'worker failed: {command}')
        result = json.loads(stdout)
        result.update(phpRssBytes=php_rss or None, ffmpegRssBytes=ffmpeg_rss or None, scratchBytes=disk)
        return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('results', type=Path, help='new output directory')
    parser.add_argument('--durations', type=int, nargs='+', default=[10, 60, 600, 3600])
    parser.add_argument('--sample-rate', type=int, default=8000)
    args = parser.parse_args()
    out = args.results.resolve()
    out.mkdir()
    worker = Path(__file__).resolve().with_name('measure.php')
    ffmpeg = subprocess.check_output(['ffmpeg', '-version'], text=True).splitlines()[0]
    with (out / 'runs.ndjson').open('w') as records:
        for duration, channels in itertools.product(args.durations, [1, 2]):
            source = out / f'{duration}s-{channels}ch.flac'
            tones = '0.4*sin(2*PI*173*t)' + ('|-0.25*sin(2*PI*307*t)' if channels == 2 else '')
            subprocess.run(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i',
                            f'aevalsrc={tones}:s={args.sample_rate}:d={duration}',
                            '-sample_fmt', 's16', str(source)], check=True)
            for resolution, mode in itertools.product([10, 100, 1000], ['stream', 'collect']):
                for run in range(4):
                    with tempfile.TemporaryDirectory(dir=out) as scratch:
                        row = measure(worker, source, resolution, mode, Path(scratch))
                    assert row['frames'] == duration * args.sample_rate
                    assert row['windows'] == duration * resolution
                    assert row['pcmBytes'] == duration * args.sample_rate * channels * 8
                    row.update(duration=duration, channels=channels, resolution=resolution, mode=mode,
                               trial=run, sampleRate=args.sample_rate, realtime=duration / row['seconds'], ffmpeg=ffmpeg)
                    records.write(json.dumps(row) + '\n')
                    records.flush()
                print(duration, channels, resolution, mode, flush=True)


if __name__ == '__main__':
    main()
