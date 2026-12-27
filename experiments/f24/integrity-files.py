"""Mutate a private FFmpeg output after a successful real encode, then return success."""
import os
from pathlib import Path
import re
import subprocess
import sys

args = sys.argv[1:]
if not args or args[0] != '-nostats':
    os.execvp('ffmpeg', ['ffmpeg', *args])

mode = os.environ['F24_FILE_FAULT']
if mode == 'forged-duration':
    args = ['-t', '4.28', *args]
subprocess.run(['ffmpeg', *args], check=True)
output = Path(args[-1].replace('%v', 'low'))
lines = output.read_text().splitlines()
last = max(i for i, line in enumerate(lines) if line.endswith('.m4s'))
segment = output.parent / lines[last]
if mode == 'master-only':
    output.unlink()
elif mode == 'empty-playlist':
    output.touch()
    output.write_bytes(b'')
elif mode == 'no-init':
    (output.parent / 'init_low.mp4').unlink()
elif mode == 'missing-fragment':
    segment.unlink()
elif mode == 'missing-tail':
    segment.unlink()
    del lines[last - 1:last + 1]
elif mode == 'forged-duration':
    assert lines[last - 1] == '#EXTINF:0.280000,'
    lines[last - 1] = '#EXTINF:1.400000,'
elif mode == 'broken-fragment':
    data = segment.read_bytes()
    start = data.index(b'mdat') + 4
    segment.write_bytes(data[:start] + b'\0' * (len(data) - start))
elif mode == 'bad-reference':
    lines[last] = '../bad.m4s'
elif mode == 'misaligned-segment':
    # Shift the declared boundary without changing total EXTINF time or video data.
    positions = [i for i, line in enumerate(lines) if line.startswith('#EXTINF:')]
    assert len(positions) > 1
    for i, delta in zip(positions, [-.12, .12]):
        value = float(re.fullmatch(r'#EXTINF:([0-9.]+),', lines[i])[1])
        lines[i] = f'#EXTINF:{value + delta:.6f},'
    # Keep every EXTINF inside the structural bound so media alignment must reject it.
    assert float(lines[positions[1]].split(':')[1].strip(',')) <= 2.1
else:
    raise SystemExit('unknown fault')

if mode in ['missing-tail', 'forged-duration', 'bad-reference', 'misaligned-segment']:
    output.write_text('\n'.join(lines) + '\n')
