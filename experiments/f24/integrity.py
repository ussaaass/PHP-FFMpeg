"""Run the 30-second integrity acceptance in a new work directory; leave original media untouched."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys

source = Path(sys.argv[1]).resolve()
root = Path(sys.argv[2]).resolve()
root.mkdir(mode=0o700)
scripts = Path(__file__).resolve().parent
encoder = root / 'encoder'
shutil.copyfile(scripts / 'integrity-encoder.sh', encoder)
encoder.chmod(0o700)


def digest(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


source_hash = digest(source)
for name, ladder, fault, truncated, prior in [
    ('single', 'one', '', 'all', []),
    ('all', 'three', '', 'all', []),
    ('first', 'three', '', 'low', []),
    ('second', 'three', '', 'mid', ['low']),
    ('third', 'three', '', 'high', ['low', 'mid']),
    ('audio-short', 'three', 'audio', 'all', []),
    ('video-short', 'three', 'video', 'all', []),
    ('audio-missing', 'three', 'no-audio', 'all', []),
    ('audio-offset', 'three', 'audio-offset', 'all', []),
    ('audio-tail', 'three', 'audio-extra', 'all', []),
    ('audio-gap', 'three', 'audio-gap', 'all', []),
    ('video-gap', 'three', 'video-gap', 'all', []),
    ('video-extra', 'three', 'video-extra', 'all', []),
    ('normal', 'three', '', '', []),
    ('publish', 'three', '', '', []),
    ('after-rename', 'three', '', '', []),
]:
    work = root / name
    (work / 'private').mkdir(mode=0o700, parents=True)
    shutil.copyfile(source, work / 'input.mp4')
    target = work / 'published'
    trace = work / 'encoders'
    env = dict(os.environ, F24_KEY=secrets.token_hex(32), F24_LADDER=ladder, F24_ENCODER=str(encoder),
               F24_ENCODER_TRACE=str(trace), F24_EVENTS='yes')

    def call(action, expected=0, **options):
        child = subprocess.run(['php', scripts / 'recovery.php', work, action], env=dict(env, **options), capture_output=True)
        suffix = ('-break' if expected == 73 else '')
        (work / (action + suffix + '.json')).write_bytes(child.stdout)
        (work / (action + suffix + '.events')).write_bytes(child.stderr)
        (work / (action + suffix + '.exit')).write_text(str(child.returncode))
        assert child.returncode == expected, (name, action, child.stdout, child.stderr[-1000:])
        return json.loads(child.stdout) if child.stdout else None

    def encoders():
        return [(int(pid), rendition.removeprefix('init_').removesuffix('.mp4'))
                for pid, rendition in (line.split() for line in trace.read_text().splitlines())]

    def copies(state):
        return {item['path']: (item['sha256'], digest(work / 'private' / state['job'] / entry['generation'] / item['path']))
                for entry in state['tracks'].values() for item in entry['inventory']['files']}

    expected_order = ['low'] if ladder == 'one' else ['low', 'mid', 'high']
    if truncated:
        result = call('start', 1, F24_TRUNCATE=truncated, F24_FAULT=fault)
        stage = 'low' if truncated == 'all' else truncated
        assert result['status'] == 'failed' and result['stage'] == 'validate:' + stage
        assert result['error'].endswith('WorkflowMediaCoverageException'), result
        assert result['report']['status'] == 'failed' and 'artifacts' not in result['report'] and not target.exists()
        events = [json.loads(line) for line in (work / 'start.events').read_text().splitlines()]
        assert [event['status'] for event in events if event['status'] != 'running'] == ['failed']
        assert max(event['percent'] for event in events) < 100 and events[-1]['etaSeconds'] is None
        before = call('status')
        assert list(before['tracks']) == ['v' + rendition for rendition in prior]
        if name not in ['second', 'third']:
            print(name, result['stage'], encoders(), flush=True)
            continue
        old = copies(before)
        first = encoders()
        assert [track for _, track in first] == prior + [stage]
        resumed = call('resume')
        assert resumed['reused'] == prior and resumed['pid'] != result['pid']
        assert [track for _, track in encoders()[len(first):]] == expected_order[len(prior):]
        for path, (signed, actual) in old.items():
            assert signed == actual == digest(target / path)
        print(name, 'reused files', len(old), flush=True)
    elif name in ['publish', 'after-rename']:
        call('start', 73, F24_BREAK='published' if name == 'after-rename' else name)
        before = call('status')
        first = encoders()
        inode = target.stat().st_ino if target.exists() else next(work.glob('.published.clear-*')).stat().st_ino
        result = call('resume')
        assert result['attempt'] == before['attempt'] and call('status')['run'] == before['run']
        assert encoders() == first and target.stat().st_ino == inode
    else:
        call('start')
    state = call('status')
    assert state['status'] == 'completed'
    assert all(signed == actual == digest(target / path) for path, (signed, actual) in copies(state).items())
    published = {path: digest(path) for path in target.rglob('*') if path.is_file()}
    release = call('cleanup')
    assert len(release['deleted']) == 51 and not release['failed']
    assert all(digest(path) == checksum for path, checksum in published.items())
    assert digest(work / 'input.mp4') == source_hash
    print(name, encoders(), len(published), flush=True)
assert digest(source) == source_hash
