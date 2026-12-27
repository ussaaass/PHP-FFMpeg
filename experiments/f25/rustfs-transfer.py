"""Replay production transfers in fresh PHP processes against the private RustFS bucket."""
import hashlib
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time

MIB = 1024**2
HERE = Path(__file__).resolve().parent
SDK, ROOT = sys.argv[1:3]
ROOT = Path(ROOT).resolve()
os.umask(0o077)
ROOT.mkdir()


def source(path, size):
    digest = hashlib.sha256()
    with path.open('xb') as stream:
        for offset in range(0, size, MIB):
            block = hashlib.shake_256(str(offset).encode()).digest(min(MIB, size - offset))
            stream.write(block)
            digest.update(block)
    return digest.hexdigest()


def invoke(directory, job, mode, threshold=16*MIB, part=5*MIB, fault='none', expected_exit=0):
    tmp = directory / 'tmp'
    tmp.mkdir(exist_ok=True)
    command = ['/usr/bin/time', '-l', 'php', '-d', f'sys_temp_dir={tmp}', '-d', 'display_errors=0',
               HERE / 'rustfs-upload.php', SDK, directory, '-transfer', job, mode, str(threshold), str(part), fault]
    result = subprocess.run(command, capture_output=True, text=True, timeout=180)
    traces = sorted(directory.glob(f'{job}-{mode}-*.ndjson'), key=lambda path: path.stat().st_mtime_ns)
    trace = traces[-1] if traces else None
    (directory / f'{job}-{mode}-{fault}.time').write_text(result.stderr)
    if result.returncode != expected_exit:
        raise RuntimeError((job, mode, fault, result.returncode))
    rows = [json.loads(line) for line in trace.read_text().splitlines()] if trace else []
    output = json.loads(result.stdout) if result.stdout else {}
    rss = re.search(r'(\d+)\s+maximum resident set size', result.stderr)
    requests = [row for row in rows if 'request' in row]
    return output | dict(exit=result.returncode, fault=fault, pid=output.get('pid', rows[0]['pid'] if rows else None),
                         peakRssBytes=int(rss[1]) if rss else None, requests=requests,
                         responses=[row for row in rows if 'response' in row], remainingTempFiles=len(list(tmp.iterdir())),
                         tempSamples=[row['temp'] for row in rows if 'temp' in row])


def measure(job, size, threshold, part, phase):
    directory = ROOT / job
    directory.mkdir()
    digest = source(directory / 'source', size)
    result = invoke(directory, job, 'upload', threshold, part)
    if size >= threshold:
        assert_multipart_refusal(result)
    else:
        assert result['checkpoint']['verified']['sha256'] == digest, result
    return dict(job=job, phase=phase, bytes=size, part=part, sha256=digest, transfer=result)


def assert_multipart_refusal(result):
    assert result['reason'] == 'part_mismatch' and result['checkpoint']['state'] == 'uploading', result
    assert result['checkpoint']['verified'] is None and 'CompleteMultipartUpload' not in [row['request'] for row in result['requests']], result


if sys.argv[3:] == ['perf']:
    for label, size, threshold, part, parallel in [
        ('put-one', MIB, 16*MIB, 5*MIB, 1), ('put-sixteen', 16*MIB, 32*MIB, 5*MIB, 1),
        ('put-two', 16*MIB, 32*MIB, 5*MIB, 2), ('put-four', 16*MIB, 32*MIB, 5*MIB, 4),
        ('mp-five', 64*MIB, 16*MIB, 5*MIB, 1), ('mp-eight', 64*MIB, 16*MIB, 8*MIB, 1),
        ('mp-sixteen', 64*MIB, 16*MIB, 16*MIB, 1), ('mp-thirtytwo', 64*MIB, 16*MIB, 32*MIB, 1),
        ('mp-large', 256*MIB, 16*MIB, 32*MIB, 1),
    ]:
        for trial in range(4):
            start = time.monotonic()
            with ThreadPoolExecutor(max_workers=parallel) as executor:
                workers = [executor.submit(measure, f'{label}-{trial}-{n}', size, threshold, part,
                                           'warmup' if trial == 0 else 'sample') for n in range(parallel)]
                samples = [worker.result() for worker in workers]
            print(json.dumps(dict(group=label, trial=trial, parallel=parallel, elapsed=time.monotonic()-start, samples=samples)), flush=True)
    sys.exit(0)


if sys.argv[3:] == ['ownership']:
    job = 'ownership'
    directory = ROOT / job
    directory.mkdir()
    size = 10485777
    sha = source(directory / 'source', size)
    with ThreadPoolExecutor(max_workers=1) as executor:
        worker = executor.submit(invoke, directory, job, 'upload', 1, 5*MIB, 'hold')
        barrier = directory / 'tmp/held'
        try:
            deadline = time.monotonic() + 10
            while not barrier.exists():
                if worker.done() or time.monotonic() > deadline:
                    raise RuntimeError('Worker did not reach upload barrier')
                time.sleep(.01)
            status = invoke(directory, job, 'status')
            trace = next(directory.glob(f'{job}-upload-*.ndjson'))
            pid = json.loads(trace.read_text().splitlines()[0])['pid']
            descriptors = subprocess.run(['lsof', '-nP', '-a', '-p', str(pid), '-Fftsn'], capture_output=True, text=True)
            names = descriptors.stdout.splitlines()
            files = [line for line in names if line.startswith('n' + str(directory / 'tmp'))]
            unlinked = subprocess.run(['lsof', '-nP', '-a', '-p', str(pid), '+L1', '-Fftsn'], capture_output=True, text=True)
            print(json.dumps(dict(job=job, phase='held', pid=pid, sha256=sha, checkpoint=status['checkpoint'],
                                  tempDescriptors=files, unlinkedFound=any(line.startswith('n') for line in unlinked.stdout.splitlines()))), flush=True)
            for operation in ['resume', 'abort', 'cleanup']:
                contender = invoke(directory, job, operation, 1)
                assert contender['reason'] == 'busy' and not contender['requests'], contender
                print(json.dumps(contender), flush=True)
        finally:
            barrier.with_suffix('.release').touch()
        assert worker.result()['reason'] == 'part_mismatch'
    barrier.unlink()
    barrier.with_suffix('.release').unlink()
    for fault in ['wrong-scope', 'wrong-target']:
        result = invoke(directory, job, 'abort', 1, fault=fault)
        assert result['reason'] == 'cleanup_protected' and not result['requests']
        print(json.dumps(result), flush=True)
    source_path = directory / 'source'
    with source_path.open('r+b') as stream:
        stream.write(b'changed')
    changed = invoke(directory, job, 'resume', 1)
    assert changed['reason'] == 'identity_conflict' and not changed['requests']
    print(json.dumps(changed), flush=True)
    aborted = invoke(directory, job, 'abort', 1)
    assert aborted['abort'] == 'aborted'
    print(json.dumps(aborted), flush=True)
    sys.exit(0)


sizes = [0, 1, 20, 65536, MIB, 5*MIB, 5*MIB+1, 10485777, 15728657, 16*MIB-1, 16*MIB, 16*MIB+1, 64*MIB, 256*MIB]
for size in ([] if sys.argv[3:] == ['replacement'] else sizes):
    job = f'size-{size}'
    directory = ROOT / job
    directory.mkdir()
    sha = source(directory / 'source', size)
    result = invoke(directory, job, 'upload')
    state = result['checkpoint']['state']
    if size < 16*MIB:
        assert state == 'verified' and result['checkpoint']['verified']['sha256'] == sha, result
        audit = invoke(directory, job, 'audit')
        assert audit['audit']['sdk']['bodyBytes'] == size
    else:
        assert_multipart_refusal(result)
        audit = None
    print(json.dumps(dict(job=job, bytes=size, sha256=sha, transfer=result, audit=audit)), flush=True)

faults = [('m01', 'exit-saved-1', 73), ('m02', 'exit-saved-2', 73),
                             ('m03', 'exit-saved-3', 73), ('m04', 'exit-part-1', 72), ('m05', 'exit-create', 71),
                             ('abort-one', 'exit-saved-1', 73), ('abort-two-lost', 'exit-saved-2', 73),
                             ('head-pause', 'pause-head', 0), ('head-cancel', 'cancel-head', 0),
                             ('head-deadline', 'late-head', 0), ('put-response-lost', 'lost-put', 0)]
replacement = [('head-replaced', 'pause-head', 0), ('head-missing', 'pause-head', 0)]
for job, fault, expected in (replacement if sys.argv[3:] == ['replacement'] else faults + replacement):
    directory = ROOT / job
    directory.mkdir()
    size = 10485777 if expected else 2397
    sha = source(directory / 'source', size)
    first = invoke(directory, job, 'upload', 1 if expected else 16*MIB, fault=fault, expected_exit=expected)
    before = invoke(directory, job, 'status')
    if job.startswith('abort'):
        outcome = invoke(directory, job, 'abort', fault='lost-abort' if job.endswith('lost') else 'none')
        assert outcome['abort'] == ('abort_unknown' if job.endswith('lost') else 'aborted'), outcome
    else:
        if job in ('head-replaced', 'head-missing'):
            subprocess.run(['php', HERE / 'rustfs-inspect.php', SDK, 'mutate-after-head', job], check=True)
        outcome = invoke(directory, job, 'resume', 1 if expected else 16*MIB)
        if expected and job != 'm05':
            assert_multipart_refusal(outcome)
            upload_ids = {row['uploadId'] for result in (first, outcome) for row in result['requests'] if row['uploadId']}
            assert len(upload_ids) == 1, outcome
            assert [row['part'] for row in outcome['requests'] if row['request'] == 'UploadPart'] == ['1', '2', '3'], outcome
        elif job == 'm05':
            assert before['checkpoint']['state'] == outcome['checkpoint']['state'] == 'initiating' and not outcome['requests'], outcome
        elif job in ('head-replaced', 'head-missing'):
            assert [row['request'] for row in outcome['requests']] == ['HEAD']
            assert outcome['checkpoint']['state'] == ('conflict' if job == 'head-replaced' else 'verifying')
            assert not outcome['returnedReceipt']
        elif not expected:
            initial_state = 'completion_unknown' if job == 'put-response-lost' else 'verifying'
            assert before['checkpoint']['state'] == initial_state and before['checkpoint']['verified'] is None, before
            assert [row['request'] for row in outcome['requests']] == ['HEAD', 'GET', 'HEAD'], (first, outcome)
            assert outcome['checkpoint']['verified']['sha256'] == sha
    print(json.dumps(dict(job=job, bytes=size, sha256=sha, first=first, before=before, outcome=outcome)), flush=True)
