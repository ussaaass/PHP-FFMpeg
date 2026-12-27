#!/usr/bin/env python3
"""Isolated POSIX experiment: record actual encoder PIDs, terminate only our second child."""
import os
import subprocess
import sys
import time
from pathlib import Path

args = sys.argv[1:]
if '-hls_segment_filename' not in args:
    os.execv(os.environ['F24_REAL'], [os.environ['F24_REAL'], *args])

track = Path(args[-1]).parent.name
assert track == 'v%v'
name = next(a for a in args if a.startswith('v:0,')).split('name:')[1]
if name == os.environ.get('F24_TRACK', 'high') and os.environ['F24_FAIL'] == 'yes':
    args.insert(args.index('-i'), '-re')
child = subprocess.Popen([os.environ['F24_REAL'], *args])
with open(os.environ['F24_TRACE'], 'a') as trace:
    print(name, child.pid, flush=True, file=trace)
if name == os.environ.get('F24_TRACK', 'high') and os.environ['F24_FAIL'] == 'yes':
    try:
        segment = Path(args[-1]).parent.parent / ('v' + name) / 'segment_00000.m4s'
        until = time.monotonic() + 10
        while not segment.exists() and time.monotonic() < until and child.poll() is None:
            time.sleep(0.02)
        if child.poll() is None:
            child.terminate()
            with open(os.environ['F24_TRACE'], 'a') as trace:
                print('interrupted', child.pid, segment.exists(), file=trace)
    finally:
        try:
            child.wait(timeout=3)
        except subprocess.TimeoutExpired:
            child.kill()
            child.wait()
    sys.exit(71)
sys.exit(child.wait())
