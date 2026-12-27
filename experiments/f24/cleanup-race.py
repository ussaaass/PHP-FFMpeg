"""Exercise cross-process cleanup refusals at a publishing boundary."""
import json, os, pathlib, secrets, shutil, subprocess, sys, tempfile, time

root = pathlib.Path(sys.argv[1]).resolve()
work = pathlib.Path(tempfile.mkdtemp(prefix='cleanup-race-', dir=root))
(work / 'private').mkdir(0o700)
shutil.copyfile(root / 'input.mp4', work / 'input.mp4')
env = dict(os.environ, F24_KEY=secrets.token_hex(32), F24_JOB='race', F24_LADDER='three')
entry = ['php', 'experiments/f24/recovery.php', work]
example = ['php', 'experiments/f24/example.php']
state = work / 'private'
with (work / 'original.stderr').open('w') as err, (work / 'original.stdout').open('w') as out:
    owner = subprocess.Popen(entry + ['start'], env=dict(env, F24_BREAK='publish', F24_HOLD='yes'), stdout=out, stderr=err)
    try:
        limit = time.monotonic() + 30
        while not (work / 'ready').is_file():
            if owner.poll() is not None or time.monotonic() >= limit:
                raise RuntimeError('No publish boundary observed')
            time.sleep(.02)
        snapshot = next(state.glob('*/state.json'))
        prior = snapshot.read_bytes()
        for action in ['preview', 'release', 'abandon']:
            attempt = subprocess.run(example + [action, work], env=env, capture_output=True)
            assert attempt.returncode == 1 and json.loads(attempt.stdout)['status'] == 'publishing'
            assert snapshot.read_bytes() == prior
        assert not (work / 'published').exists()
    finally:
        (work / 'release').touch()
        assert owner.wait(timeout=12) == 73
for action in ['release', 'abandon']:
    attempt = subprocess.run(example + [action, work], env=env, capture_output=True)
    assert attempt.returncode == 1 and json.loads(attempt.stdout)['status'] == 'publishing'
    assert snapshot.read_bytes() == prior
resume = subprocess.run(entry + ['resume'], env=dict(env, F24_EVENTS='yes'), capture_output=True, check=True)
assert json.loads(resume.stdout)['status'] == 'completed'
assert not any(e['stage'].startswith('encode:') for e in map(json.loads, resume.stderr.splitlines()))
(work / 'resume.json').write_bytes(resume.stdout)
(work / 'resume.events').write_bytes(resume.stderr)
release = subprocess.run(example + ['release', work], env=env, capture_output=True, check=True)
summary = json.loads(release.stdout)
assert len(summary['deleted']) == 51 and (work / 'published/master.m3u8').is_file()
(work / 'release.json').write_bytes(release.stdout)
print(work.name, 'five refusals, one reconciled publication, 51 released copies')
