"""Run real short media through additional boundary stops and observer failure."""
import hashlib, json, os, pathlib, secrets, shutil, subprocess, sys, tempfile

source = pathlib.Path(sys.argv[1]).resolve()
base = pathlib.Path(tempfile.mkdtemp(prefix='f24-control-'))
fingerprint = hashlib.sha256(source.read_bytes()).digest()
for name, stage, retained, status in [
    ('pause-normalize', 'normalize', [], 'paused'),
    ('pause-low', 'encode:low', ['low'], 'paused'),
    ('cancel-mid', 'encode:mid', ['low'], 'cancelled'),
    ('cancel-validation', 'validate:mid', ['low'], 'cancelled'),
    ('cancel-restore', 'restore:mid', ['low', 'mid'], 'cancelled'),
    ('cancel-commit', 'publish_prepare', ['low', 'mid', 'high'], 'cancelled'),
    ('observer', None, [], 'completed'),
]:
    work = base / name
    (work / 'private').mkdir(parents=True, mode=0o700)
    shutil.copyfile(source, work / 'input.mp4')
    env = dict(os.environ, F24_KEY=secrets.token_hex(32), F24_LADDER='three', F24_EVENTS='yes')

    def call(action, record, expected, reuse=None, **extra):
        child = subprocess.run(['php', 'experiments/f24/recovery.php', work, action], capture_output=True,
                               env=dict(env, **extra))
        (work / (record + '.json')).write_bytes(child.stdout)
        (work / (record + '.events')).write_bytes(child.stderr)
        assert child.returncode == (0 if expected == 'completed' else 1)
        result = json.loads(child.stdout)
        events = [json.loads(line) for line in child.stderr.splitlines()]
        assert result['status'] == expected and events[-1]['status'] == expected
        assert sum(e['status'] not in ['running', 'publishing'] for e in events) == 1
        assert events[-1]['etaSeconds'] == (0 if expected == 'completed' else None)
        assert (work / 'published').is_dir() == (expected == 'completed')
        assert result['report']['status'] == ('success' if expected == 'completed' else 'failed')
        assert str(work).encode() not in child.stdout and env['F24_KEY'].encode() not in child.stdout
        assert hashlib.sha256((work / 'input.mp4').read_bytes()).digest() == fingerprint
        if reuse is not None:
            assert result['reused'] == reuse
            assert not any(e['stage'] in ['encode:' + r for r in reuse] for e in events)
        print(name, record, result['attempt'], events[-1]['revision'], result['stage'], result['reused'], flush=True)

    if name == 'observer':
        call('start', 'complete', status, F24_THROW_AFTER_COMPLETE='yes')
        continue
    if name == 'cancel-restore':
        call('start', 'setup', 'paused', F24_PAUSE_AT='validated:mid')
        (work / 'pause').unlink()
    flag = 'pause' if status == 'paused' else 'cancel'
    call('resume' if name == 'cancel-restore' else 'start', 'stop', status,
         **{'F24_' + flag.upper() + '_AT': stage})
    (work / flag).unlink()
    call('resume', 'complete', 'completed', retained)
print(base.name)
