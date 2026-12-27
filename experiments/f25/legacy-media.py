"""Exercise genuine 21fbccf7 checkpoints, using the caller's read-only historical sources."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys

sdk, historical, original, destination = sys.argv[1:]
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
    print(json.dumps(result), flush=True)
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
