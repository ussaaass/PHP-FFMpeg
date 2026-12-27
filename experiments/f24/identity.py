"""Conservative identity and integrity refusal, then explicit operator repair."""
import pathlib, sys, os, subprocess, secrets, tempfile, shutil, json

source = pathlib.Path(sys.argv[1]) / 'input.mp4'
work = pathlib.Path(tempfile.mkdtemp(prefix='identity-', dir=source.parent))
private = work / 'private'
private.mkdir(0o700)
media = work / 'input.mp4'
shutil.copyfile(source, media)
env = dict(os.environ, F24_LADDER='three', F24_KEY=secrets.token_hex(32), F24_EVENTS='yes')


def invoke(action, n, **extra):
    child = subprocess.run(['php', 'experiments/f24/recovery.php', work, action], capture_output=True,
                           env=dict(env, **extra))
    result = json.loads(child.stdout)
    assert child.returncode == int(n != 'complete')
    assert env['F24_KEY'].encode() not in child.stdout and str(work).encode() not in child.stdout
    (work / (n + '.json')).write_bytes(child.stdout)
    (work / (n + '.events')).write_bytes(child.stderr)
    assert (work / 'published').exists() == (n == 'complete')
    print(n, result['status'], result['attempt'], result['stage'], flush=True)
    return result


assert invoke('start', 'pause', F24_PAUSE_AT='validated:mid')['status'] == 'paused'
(work / 'pause').unlink()
state = next(private.glob('*/state.json'))
original = state.read_bytes()
for case in ['missing', 'changed', 'length', 'plan']:
    if case == 'missing':
        media.rename(work / 'saved')
    if case == 'changed':
        with media.open('r+b') as stream:
            stream.seek(-12, 2)
            last = stream.read(1)
            stream.seek(-1, 1)
            stream.write(bytes([last[0] ^ 1]))
    if case == 'length':
        with media.open('ab') as stream:
            stream.write(b'xxxx')
    invoke('resume', case, F24_LADDER='two' if case == 'plan' else 'three')
    assert state.read_bytes() == original
    shutil.copyfile(source, media)
segment = next(private.glob('*/*/vmid/segment_00000.m4s'))
backup = segment.read_bytes()
segment.write_bytes(bytes([backup[0] ^ 1]) + backup[1:])
assert invoke('resume', 'damaged')['status'] == 'failed'
assert not any(e['stage'].startswith('encode:') for e in map(json.loads, (work / 'damaged.events').read_text().splitlines()))
segment.write_bytes(backup)
assert invoke('resume', 'complete')['reused'] == ['low', 'mid']
