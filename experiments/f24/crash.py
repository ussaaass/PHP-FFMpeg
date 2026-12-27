"""SIGKILL only our PHP child, identify its actual encoder, resume in another process."""
import json, os, pathlib, secrets, shutil, subprocess, sys, tempfile, time

root = pathlib.Path(sys.argv[1])
work = pathlib.Path(tempfile.mkdtemp(prefix='parent-', dir=root))
(work / 'private').mkdir(0o700)
shutil.copyfile(root / 'input.mp4', work / 'input.mp4')
wrapper = work / 'ffmpeg'
wrapper.write_text("""#!/usr/bin/env python3
import sys, os, pathlib
args = sys.argv[1:]
if '-hls_segment_filename' in args:
    name = next(a for a in args if a.startswith('v:0,')).split('name:')[1]
    with open(os.environ['TRACE'], 'a') as out:
        print(name, os.getpid(), file=out)
    if name == 'mid' and os.environ['HOLD'] == '1':
        args.insert(args.index('-i'), '-re')
os.execv(os.environ['REAL'], ['ffmpeg', *args])
""")
wrapper.chmod(0o700)
trace = work / 'trace'
env = dict(os.environ, F24_LADDER='three', F24_KEY=secrets.token_hex(32), F24_EVENTS='yes',
           REAL=shutil.which('ffmpeg'), TRACE=str(trace), PATH=str(work) + ':' + os.environ['PATH'])
cmd = ['php', 'experiments/f24/recovery.php', work]
with (work / 'start.events').open('w') as stream:
    parent = subprocess.Popen(cmd + ['start'], env=dict(env, HOLD='1'), stderr=stream)
    until = time.monotonic() + 25
    while not list(work.glob('.published.clear-*/vmid/segment_00000.m4s')):
        if parent.poll() is not None or time.monotonic() > until:
            raise RuntimeError('no interrupt window')
        time.sleep(.05)
    name, pid = trace.read_text().splitlines()[-1].split()
    assert name == 'mid'
    parent.kill()
    assert parent.wait() == -9


def alive():
    info = subprocess.run(['ps', '-p', pid, '-o', 'command='], capture_output=True, text=True)
    return str(work) in info.stdout


print('survived', alive(), flush=True)
result = subprocess.run(cmd + ['resume'], env=dict(env, HOLD='0'), capture_output=True)
(work / 'resume.events').write_bytes(result.stderr)
(work / 'resume.json').write_bytes(result.stdout)
print('resume', result.returncode, 'child remaining', alive(), flush=True)
assert result.returncode == 0 and json.loads(result.stdout)['reused'] == ['low']
assert [row.split()[0] for row in trace.read_text().splitlines()] == ['low', 'mid', 'mid', 'high']
limit = time.monotonic() + 40
while alive() and time.monotonic() < limit:
    time.sleep(.2)
assert not alive()
print('stale logical bytes', sum(f.stat().st_size for f in work.glob('.published.clear-*/**/*') if f.is_file()))
