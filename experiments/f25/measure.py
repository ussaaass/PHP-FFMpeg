"""Measure the persistent fixture with macOS time -l; no object store credentials."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys

PART = 5 * 1024**2
SIZE = 3 * PART + 17
WORKER = Path(__file__).resolve().parents[2] / 'tests/FFMpeg/Unit/Storage/upload-worker.php'


def sha256(path):
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(65536), b''):
            digest.update(block)
    return digest.hexdigest()


def run(root, mode, fault, code):
    command = ['/usr/bin/time', '-l', 'php', str(WORKER), str(root), mode, fault, 'job',
               'test-bucket', 'fixture.bin', 'fixture', str(PART), '1', '0']
    proc = subprocess.run(command, capture_output=True, text=True, timeout=45)
    (root / f'{mode}.out').write_text(proc.stdout)
    (root / f'{mode}.time').write_text(proc.stderr)
    assert proc.returncode == code, (mode, fault, proc.returncode, proc.stdout, proc.stderr)
    resource = re.search(r'([0-9.]+) real\s+([0-9.]+) user\s+([0-9.]+) sys', proc.stderr)
    rss = re.search(r'(\d+)\s+maximum resident set size', proc.stderr)
    result = json.loads(proc.stdout) if proc.stdout else {}
    state = root / 'private/job.json'
    disk = [f for f in (root / 'remote').rglob('*') if f.is_file() and f.name != 'requests']
    result.update(exit=code, wallSeconds=float(resource[1]), userSeconds=float(resource[2]), systemSeconds=float(resource[3]),
                  peakRssBytes=int(rss[1]), checkpointBytes=state.stat().st_size,
                  checkpointAllocatedBytes=state.stat().st_blocks * 512,
                  fixtureRemoteBytesAtExit=sum(f.stat().st_size for f in disk))
    return result


def scenario(base, name, fault, code, expected_parts):
    root = base / name
    root.mkdir(mode=0o700)
    for child in ('private', 'remote'):
        (root / child).mkdir(mode=0o700)
    source = root / 'input'
    with source.open('wb') as output:
        for offset in range(0, SIZE, 65536):
            output.write((hashlib.sha256(str(offset).encode()).digest() * 2048)[: min(65536, SIZE - offset)])
    expected = sha256(source)
    first = run(root, 'upload', fault, code)
    final = run(root, 'resume', '', 0) if code else first
    objects = list((root / 'remote').glob('object-*/data'))
    assert len(objects) == 1 and sha256(objects[0]) == sha256(source) == expected == final['object']['sha256']
    assert objects[0].stat().st_size == SIZE
    requests = [json.loads(line) for line in (root / 'remote/requests').read_text().splitlines()]
    assert [n for op, n, _ in requests if op == 'part'] == expected_parts
    assert sum(op == 'create' for op, _, _ in requests) == 1
    assert sum(op == 'complete' for op, _, _ in requests) == 1
    print(json.dumps({'scenario': name, 'sourceBytes': SIZE, 'partBytes': PART, 'sha256': expected,
                      'partRequests': expected_parts, 'observedRequests': len(requests), 'upload': first,
                      'resume': final if code else None}), flush=True)


if __name__ == '__main__':
    os.umask(0o077)
    base = Path(sys.argv[1]).resolve()
    base.mkdir(mode=0o700)
    scenario(base, 'normal', '', 0, [1, 2, 3, 4])
    scenario(base, 'failed-part-two', 'fail-2', 10, [1, 2, 2, 3, 4])
    scenario(base, 'lost-part-checkpoint', 'exit-2', 73, [1, 2, 3, 4])
    scenario(base, 'lost-complete', 'complete-lost', 11, [1, 2, 3, 4])
    scenario(base, 'failed-final-save', 'checkpoint-write', 10, [1, 2, 3, 4])
