"""Run after compare.py; use only an isolated generated fixture."""
import json, os, pathlib, subprocess, sys, secrets, shutil, tempfile, hashlib

root = pathlib.Path(tempfile.mkdtemp(prefix='faults-', dir=sys.argv[1]))
source = pathlib.Path(sys.argv[1]) / 'input.mp4'
wrapper = root / 'ffmpeg'
shutil.copyfile('experiments/f24/fault.py', wrapper)
wrapper.chmod(0o700)
tracks = ['low', 'mid', 'high']
for i, track in enumerate(tracks):
    work = root / track
    work.mkdir()
    (work / 'private').mkdir(0o700)
    shutil.copyfile(source, work / 'input.mp4')
    trace = work / 'encoders'
    env = dict(os.environ, F24_REAL=shutil.which('ffmpeg'), F24_KEY=secrets.token_hex(32),
               F24_LADDER='three', F24_EVENTS='yes', F24_TRACK=track, F24_TRACE=str(trace),
               PATH=str(root) + os.pathsep + os.environ['PATH'])

    def call(action, fail):
        run = subprocess.run(['php', 'experiments/f24/recovery.php', work, action], capture_output=True,
                             env=dict(env, F24_FAIL='yes' if fail else 'no'))
        (work / (action + '.events')).write_bytes(run.stderr)
        (work / (action + '.json')).write_bytes(run.stdout)
        assert run.returncode == int(fail)
        assert str(work).encode() not in run.stdout and env['F24_KEY'].encode() not in run.stdout
        result = json.loads(run.stdout)
        events = list(map(json.loads, run.stderr.splitlines()))
        assert events[-1]['status'] == result['status'] and len([e for e in events if e['status'] in ['failed', 'completed']]) == 1
        assert events[-1]['etaSeconds'] == (None if fail else 0)
        assert result['report']['status'] == ('failed' if fail else 'success')
        assert result['attempt'] == (1 if fail else 2)
        assert (work / 'published').exists() != fail
        assert hashlib.sha256(source.read_bytes()).digest() == hashlib.sha256((work / 'input.mp4').read_bytes()).digest()
        return result

    assert call('start', True)['status'] == 'failed'
    assert call('resume', False)['reused'] == tracks[:i]
    records = [line.split() for line in trace.read_text().splitlines()]
    assert [row[0] for row in records] == tracks[:i + 1] + ['interrupted'] + tracks[i:]
    assert records[i + 1][-1] == 'True'
    for row in records:
        try:
            os.kill(int(row[1]), 0)
        except ProcessLookupError:
            continue
        raise RuntimeError('PID still present')
    print(track, records, flush=True)
