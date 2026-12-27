"""Exercise genuine 21fbccf7 checkpoints, using the caller's read-only historical sources."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys

sdk, historical, original, destination, *baseline_storage = sys.argv[1:]
root = Path(destination).resolve()
root.mkdir(mode=0o700)
store = root / 'store'
store.mkdir(mode=0o700)
key = secrets.token_hex(32)
env = dict(os.environ, F24_KEY=key, F25_FIXTURE_KEY=key, F24_LADDER='three', F24_OLD=str(Path(historical).resolve()))
encoder = root / 'encoder'
shutil.copyfile('experiments/f24/integrity-encoder.sh', encoder)
encoder.chmod(0o700)
loader = root / 'old.php'
loader.write_text(r'''<?php
require getcwd().'/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'FFMpeg\\Format\\Hls\\Workflow\\';
    if (!str_starts_with($class, $prefix)) return;
    $file = getenv('F24_OLD').'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (!is_file($file)) throw new LogicException('Missing historical class');
    require $file;
}, true, true);
require getcwd().'/experiments/f24/recovery.php';
''')


def run(args, expected=0, **options):
    child = subprocess.run(args, env=dict(env, **options), capture_output=True)
    result = json.loads(child.stdout)
    summary = {key: value for key, value in result.items() if key not in ('tracks', 'files', 'deleted')}
    print(json.dumps(summary), flush=True)
    assert child.returncode == expected, (args, result, child.stderr[-1000:])
    return result


def digest(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def snapshot(path):
    return {p.relative_to(path): (p.stat().st_ino, digest(p)) for p in path.rglob('*') if p.is_file()}


def encode(name, old, truncate='', fault='', expected=0):
    job = root / name
    job.mkdir(mode=0o700)
    (job/'jobs').mkdir(mode=0o700)
    (job/'private').mkdir(mode=0o700)
    shutil.copyfile(original, job/'input.mp4')
    result = run(['php', loader if old else 'experiments/f24/recovery.php', job, 'start'], expected,
                 F24_ENCODER=str(encoder), F24_TRUNCATE=truncate, F24_FAULT=fault)
    if expected:
        assert result['error'].endswith('WorkflowMediaCoverageException') and not (job/'published').exists()
    else:
        assert result['status'] == 'completed' and result['report']['status'] == 'success'
        state = run(['php', 'experiments/f24/recovery.php', job, 'status'])
        assert state['identity']['source'] == digest(job/'input.mp4')
        for track in state['tracks'].values():
            assert track['validated'] is True
            for entry in track['inventory']['files']:
                assert digest(job/'published'/entry['path']) == entry['sha256']
        assert digest(job/'published/master.m3u8') == state['publication']['proof']['masterSha256']
    return job


def reject(job):
    before = snapshot(job), snapshot(store)
    trace = root/'trace.ndjson'
    length = trace.stat().st_size if trace.exists() else 0
    result = run(['php', 'experiments/f25/asset-worker.php', sdk, root, 'publish', job.name, 'normal'], 10)
    assert result['reason'] == 'media_coverage_required' and result['stage'] == 'inventory'
    assert before == (snapshot(job), snapshot(store)) and (trace.stat().st_size if trace.exists() else 0) == length
    assert not list((job/'jobs').iterdir())


bad = encode('V2', True, 'all')
for file in [bad/'input.mp4', *sorted((bad/'published').glob('v*/index.m3u8'))]:
    probe = json.loads(subprocess.check_output(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-count_frames',
        '-show_entries', 'stream=width,height,nb_read_frames:format=duration', '-of', 'json', file]))
    print(json.dumps(probe), flush=True)
    assert int(probe['streams'][0]['nb_read_frames']) == (750 if file.name == 'input.mp4' else 100)
    assert float(probe['format']['duration']) == (30 if file.name == 'input.mp4' else 4)
reject(bad)
complete = encode('LegacyComplete', True)
reject(complete)
source_file = complete/'input.mp4'
parked = complete/'original.mp4'
source_file.rename(parked)
reject(complete)
shutil.copyfile(parked, source_file)
with source_file.open('r+b') as stream:
    byte = stream.read(1)
    stream.seek(0)
    stream.write(bytes([byte[0] ^ 255]))
assert source_file.stat().st_size == parked.stat().st_size and digest(source_file) != digest(parked)
reject(complete)
parked.replace(source_file)
for name, trim, fault in [('ShortVideo', 'mid', 'video'), ('ShortAudio', 'mid', 'audio'), ('AllShortAudio', 'all', 'audio')]:
    encode(name, False, trim, fault, 1)

normal = encode('V1', False)
worker = ['php', 'experiments/f25/asset-worker.php', sdk, root]
assert run([*worker, 'publish', 'V1', 'seal-only'])['status'] == 'sealed'
run(['php', 'experiments/f24/recovery.php', normal, 'cleanup'])
session = None
if baseline_storage:
    old_worker = root/'old-storage.php'
    old_worker.write_text(r'''<?php
require getcwd().'/vendor/autoload.php';
foreach (['AssetManifest', 'AssetPublisher', 'PublicationCheckpoint'] as $name) {
    require getenv('F25_OLD').'/'.$name.'.php';
}
require getcwd().'/experiments/f25/asset-worker.php';
''')
    old = ['php', old_worker, sdk, root]
    baseline_env = {'F25_OLD': str(Path(baseline_storage[0]).resolve())}
    trace = root/'trace.ndjson'
    journal = bad/'jobs/publication-publish.json'

    def check_intent(intent, finding, remote_reads):
        previous = snapshot(bad), snapshot(store)
        length = trace.stat().st_size
        error = run([*worker, 'publish-against-legacy', 'V2', 'normal'], 10)
        diagnosis = run([*worker, 'inspect-legacy', 'V2', 'normal'])
        assert error['reason'] == 'media_coverage_required' and error['diagnosis']['status'] == finding
        assert diagnosis['intent'] == intent and diagnosis['status'] == finding and diagnosis['percent'] is None
        assert previous == (snapshot(bad), snapshot(store))
        with trace.open() as stream:
            stream.seek(length)
            requests = [json.loads(line) for line in stream]
        assert len(requests) == remote_reads and all(row['method'] in ('HEAD', 'GET') for row in requests)

    assert run([*old, 'publish', 'V2', 'seal-only'], **baseline_env)['status'] == 'sealed'
    assert run([*worker, 'resume-sealed', 'V2', 'normal'], 10)['reason'] == 'media_coverage_required'
    interrupted = subprocess.run([*old, 'publish', 'V2', 'interrupt'], env=dict(env, **baseline_env))
    assert interrupted.returncode == 71 and journal.is_file()
    check_intent('building', 'not_submitted', 0)
    assert run([*old, 'publish', 'V2', 'pause-before-pointer'], 10, **baseline_env)['reason'] == 'paused'
    check_intent('prepared', 'not_submitted', 0)
    assert run([*old, 'publish', 'V2', 'lost-before-write'], **baseline_env)['status'] == 'publication_unknown'
    check_intent('attempted', 'publication_unknown', 2)
    interrupted = subprocess.run([*old, 'publish', 'V2', 'killed'], env=dict(env, **baseline_env))
    assert interrupted.returncode == 72
    check_intent('attempted', 'current', 6)
    assert run([*old, 'publish', 'V2', 'normal'], **baseline_env)['status'] == 'published'
    check_intent('published', 'current', 6)
    length = trace.stat().st_size
    assert run([*worker, 'rollback-current', 'V2', 'normal'], 10)['reason'] == 'media_coverage_required'
    assert not (bad/'jobs/publication-rollback.json').exists()
    with trace.open() as stream:
        stream.seek(length)
        assert all(json.loads(line)['method'] in ('HEAD', 'GET') for line in stream)
    session = subprocess.Popen([*worker, 'session', 'V2', 'normal'], env=env, stdout=subprocess.PIPE)

try:
    if session:
        from time import monotonic, sleep
        until = monotonic() + 10
        while not (bad/'opened').exists():
            assert session.poll() is None and monotonic() < until
            sleep(.01)
    baseline = run([*worker, 'resume-sealed', 'V1', 'late-deadline'])
    assert baseline['status'] == 'published' and baseline['controlOutcome'] == 'deadline' and baseline['percent'] is None
    if session:
        check_intent('published', 'superseded', 6)
        (bad/'restore').touch()
        output, _ = session.communicate(timeout=30)
        result = json.loads(output)
        assert session.returncode == 0 and result['objects'] == 13 and result['ranges'] > 0
        print(json.dumps(result), flush=True)
finally:
    if session and session.poll() is None:
        session.terminate()
        session.communicate(timeout=10)
if not baseline_storage:
    reject(bad)
assert run([*worker, 'open', 'V1', 'normal'])['version'] == 'V1'
