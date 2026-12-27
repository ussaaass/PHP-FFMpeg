#!/usr/bin/env python3
"""POSIX acceptance. Keep the private directory for review. 长任务验收，保留私有证据。"""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile


entry = Path(__file__).resolve().with_name('recovery.php')
root = Path(tempfile.mkdtemp(prefix='f24-long-')).resolve()
print(root, flush=True)
(root / 'private').mkdir(mode=0o700)
(root / 'bin').mkdir(mode=0o700)
ffmpeg = shutil.which('ffmpeg')
if not ffmpeg:
    raise SystemExit('ffmpeg required')
subprocess.run([ffmpeg, '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=2',
                '-t', '2050', '-c:v', 'libx264', '-preset', 'ultrafast', '-movflags', '+faststart',
                str(root / 'input.mp4')], check=True)
wrapper = root / 'bin' / 'ffmpeg'
wrapper.write_text('''#!/usr/bin/env python3
import os, sys, time
from pathlib import Path
args = sys.argv[1:]
trace = Path(__file__).resolve().parent.parent / 'encoders'
if '-progress' in args:
    if not trace.exists():
        index = args.index('-i')
        args[index:index] = ['-readrate', '32']
    with trace.open('a') as stream:
        print(os.getpid(), time.monotonic(), args[args.index('-var_stream_map') + 1], file=stream)
os.execv(os.environ['F24_REAL'], ['ffmpeg', *args])
''')
wrapper.chmod(0o700)
env = dict(os.environ, F24_REAL=ffmpeg, F24_KEY=secrets.token_hex(32), F24_EVENTS='yes',
           PATH=str(root / 'bin') + os.pathsep + os.environ['PATH'])


def attempt(mode):
    child = subprocess.Popen(['php', str(entry), str(root), mode], stdout=subprocess.PIPE,
                             stderr=subprocess.PIPE, env=env, text=True)
    events = []
    try:
        for line in child.stderr:
            event = json.loads(line)
            events.append(event)
            if mode == 'start' and event['stage'] == 'encode:low' and event['percent'] > 0:
                (root / 'pause').touch()
        result = json.loads(child.stdout.read())
    finally:
        child.wait()
        (root / (mode + '.json')).write_text(json.dumps(events))
    print(child.pid, child.returncode, result['status'], result['reused'], len(events), flush=True)
    assert [e['sequence'] for e in events] == list(range(1, len(events) + 1))
    assert [e['percent'] for e in events] == sorted(e['percent'] for e in events)
    assert all(e['percent'] < 100 for e in events[:-1])
    snapshot = subprocess.run(['php', str(entry), str(root), 'status'], env=env, capture_output=True, check=True)
    state = json.loads(snapshot.stdout)
    assert all(events[-1][k] == state[k] for k in ['job', 'run', 'attempt', 'revision', 'stage', 'status', 'reason'])
    assert len({e['run'] for e in events}) == 1
    assert [e['status'] for e in events if e['status'] not in ('running', 'publishing')] == [result['status']]
    assert [e['revision'] for e in events] == sorted(e['revision'] for e in events)
    assert all(e['attempt'] == result['attempt'] for e in events)
    assert all(e['etaSeconds'] is None or e['stage'].startswith('encode:') or e['status'] == 'completed' for e in events)
    assert all(e['etaSeconds'] is None or e['etaScope'] == 'remaining_encoding_at_current_pixel_rate' for e in events[:-1])
    assert all(e['etaSeconds'] is None for e in events if e['stage'].startswith('restore:'))
    assert all(e['renditionEtaSeconds'] is None and e['stageEtaSeconds'] is None for e in events[-1:])
    assert [e['percent'] for e in events if e['stage'] == 'validated:low'] == ([20, 20] if mode == 'start' else [20])
    return child.returncode, result, events


def hashes(directory):
    return {file.name: hashlib.sha256(file.read_bytes()).digest() for file in directory.iterdir()}


code, first, samples = attempt('start')
assert code == 1 and first['status'] == 'paused' and not (root / 'published').exists()
assert samples[-1]['percent'] == 20 and samples[-1]['etaSeconds'] is None
assert samples[-1]['stage'] == 'validated:low' and samples[-1]['renditionPercent'] == 100
first_run = samples[-1]['run']
clock = [e['elapsedSeconds'] for e in samples if e['stage'] == 'encode:low']
assert clock[-1] - clock[0] > 60 and any(e['etaSeconds'] is not None for e in samples)
original = hashes(next((root / 'private').glob('*/*/vlow')))
assert len(original) == 1027
(root / 'pause').unlink()
code, second, samples = attempt('resume')
assert code == 0 and first['pid'] != second['pid'] and second['reused'] == ['low']
assert samples[0]['run'] != first_run and samples[-1]['etaSeconds'] == 0
assert samples[-1]['percent'] == 100 and all(e['stage'] != 'encode:low' for e in samples)
assert hashes(root / 'published/vlow') == original
assert len(list((root / 'published/vhigh').glob('*.m4s'))) == 1025
trace = (root / 'encoders').read_text().splitlines()
assert len(trace) == 2 and 'name:low' in trace[0] and 'name:high' in trace[1]
print('verified', len(original), 'files; low encode seconds', clock[-1] - clock[0])
