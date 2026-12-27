"""Independently check a completed asset-media.py fixture without modifying it."""
import hashlib
import json
import pathlib
import sys


root = pathlib.Path(sys.argv[1]).resolve()
store = root / 'store'


def stored(key):
    return store / hashlib.sha256(key.encode()).hexdigest()


def digest(path):
    sha = hashlib.sha256()
    with path.open('rb') as file:
        for chunk in iter(lambda: file.read(65536), b''):
            sha.update(chunk)
    return sha.hexdigest()


def check_receipt(key, receipt):
    file = stored(key)
    headers = json.loads(file.with_suffix('.json').read_text())
    assert receipt == {'bytes': file.stat().st_size, 'etag': headers['ETag'],
                       'version': headers['x-amz-version-id'], 'marker': headers['x-amz-meta-ffmpeg-upload']}
    return file


def audit_version(version):
    source = root / version / 'published'
    prefix = 'assets/demo/versions/' + version + '/'
    manifest = json.loads(stored(prefix + 'manifest.json').read_text())
    assert manifest['asset'] == 'demo' and manifest['version'] == version
    assert manifest['source'] == digest(root / version / 'input.mp4')
    assert manifest['schema'] == 'f25-asset/2' and manifest['validation'] == 'f24-coverage/1'
    coverage = manifest['coverage']
    assert coverage['source'] == manifest['source'] and coverage['video']['frames'] == 750 and coverage['audio']['samples'] > 0
    assert list(coverage['tracks']) == ['vlow', 'vmid', 'vhigh']
    assert all(track['video']['frames'] == 750 and track['audio']['samples'] > 0 for track in coverage['tracks'].values())
    files = manifest['files']
    assert set(files) == {p.relative_to(source).as_posix() for p in source.rglob('*') if p.is_file()}
    for name, entry in files.items():
        file = check_receipt(prefix + name, entry['receipt'])
        assert entry['bytes'] == file.stat().st_size
        assert entry['sha256'] == digest(file) == digest(source / name)
        if entry['type'] == 'playlist':
            refs = []
            for line in file.read_text().splitlines():
                if line.startswith('#EXT-X-MAP:URI='):
                    line = line.split('"')[1]
                if line and not line.startswith('#'):
                    refs.append(str(pathlib.PurePosixPath(name).parent / line))
            assert refs == entry['refs'] and all(ref in files for ref in refs)
    return {'version': version, 'objects': len(files), 'sha256': digest(stored(prefix + 'manifest.json')),
            'bytes': sum(entry['bytes'] for entry in files.values())}


versions = [audit_version(f'V{i}') for i in range(1, 7)]
pointer = json.loads(stored('assets/demo/current.json').read_text())
assert pointer['revision'] == 6 and pointer['version'] == 'V6'
assert pointer['manifest']['sha256'] == versions[-1]['sha256']
check_receipt('assets/demo/versions/V6/manifest.json', pointer['manifest']['receipt'])
assert len([path for path in store.iterdir() if len(path.name) == 64]) == sum(v['objects'] + 1 for v in versions) + 1
print(json.dumps(versions))
