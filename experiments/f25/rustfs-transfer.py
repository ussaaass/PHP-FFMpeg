"""Replay production transfers in fresh PHP processes against the private RustFS bucket."""
import base64
import hashlib
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time

if not __debug__:
    raise RuntimeError('Qualification requires Python assertions')

MIB = 1024**2
HERE = Path(__file__).resolve().parent
SDK, ROOT = sys.argv[1:3]
ROOT = Path(ROOT).resolve()
os.umask(0o077)
ROOT.mkdir()
QUALIFICATION = os.getenv('F25_MULTIPART_QUALIFICATION')
if QUALIFICATION not in ('strict_supported', 'strict_unsupported'):
    raise ValueError('Incomplete protocol evidence')
NATIVE = QUALIFICATION == 'strict_supported'


def failed(kind, value, trace):
    print(json.dumps(dict(classification='unexpected_failure', expected=QUALIFICATION,
                          operation=kind, reason=value, requests=trace)), flush=True)
    raise RuntimeError('Multipart qualification failed')


def verified(directory, job, size, sha, result, first=None, part=5*MIB):
    attempts = [first, result] if first else [result]
    wire = [row for attempt in attempts for row in attempt['requests']]
    requests = [row['request'] for row in wire]
    receipt = result['checkpoint']['verified']
    if result.get('reason') or result['checkpoint']['state'] != 'verified' or not receipt or not result.get('returnedReceipt'):
        failed(job, result.get('reason'), requests)
    assert receipt['sha256'] == sha and receipt['bytes'] == size
    assert sum(row['bytes'] for row in wire if row['request'] == 'UploadPart') == size + result['metrics']['retransmittedBytes']
    for attempt in attempts:
        for request, response in zip(attempt['requests'], attempt['responses']):
            if request['request'] == 'UploadPart':
                with (directory / 'source').open('rb') as stream:
                    stream.seek((int(request['part']) - 1) * part)
                    payload = stream.read(request['bytes'])
                checksum = base64.b64encode(hashlib.sha256(payload).digest()).decode()
                assert request['checksum'] == response['checksum'] == checksum

    assert sum(row['response'] == 'CompleteMultipartUpload' and row['status'] == 200
               for attempt in attempts for row in attempt['responses']) == 1
    assert requests.count('CreateMultipartUpload') == requests.count('CompleteMultipartUpload') == 1
    assert 'PUT' not in requests and requests[-3:] == ['HEAD', 'GET', 'HEAD']
    assert len({row['uploadIdHash'] for row in wire if row['uploadIdHash']}) == 1
    assert next(row for row in wire if row['request'] == 'CompleteMultipartUpload')['ifNoneMatch'] == '*'
    assert result['metrics']['readbackBytes'] == size
    assert result['progress'][-1]['percent'] == 100 and all(e['percent'] < 100 for e in result['progress'][:-1])
    independent = invoke(directory, job, 'audit', part=part)
    audit = independent['audit']['sdk'] | dict(auditSeconds=independent['seconds'], ranges=independent['ranges'],
                                               auditPid=independent['pid'], auditRssBytes=independent['peakRssBytes'])
    assert audit['auditPid'] != result['pid']
    if size > part:
        assert any(r['offset'] < part < r['offset'] + r['length'] for r in audit['ranges'])
    assert audit['bodyBytes'] == size and audit['bodySha256'] == sha
    return audit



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
        failed(job, f'{mode}/{fault} exit {result.returncode}', [])
    rows = [json.loads(line) for line in trace.read_text().splitlines()] if trace else []
    output = json.loads(result.stdout) if result.stdout else {}
    rss = re.search(r'(\d+)\s+maximum resident set size', result.stderr)
    requests = [row for row in rows if 'request' in row]
    return output | dict(exit=result.returncode, fault=fault, pid=output.get('pid', rows[0]['pid'] if rows else None),
                         peakRssBytes=int(rss[1]) if rss else None, requests=requests,
                         responses=[row for row in rows if 'response' in row],
                         injections=[row for row in rows if 'omittedChecksums' in row], remainingTempFiles=len(list(tmp.iterdir())),
                         progress=[row['progress'] for row in rows if 'progress' in row],
                         tempSamples=[row['temp'] for row in rows if 'temp' in row])


def measure(job, size, threshold, part, phase):
    directory = ROOT / job
    directory.mkdir()
    started = time.monotonic()
    digest = source(directory / 'source', size)
    generation_seconds = time.monotonic() - started
    begin = time.monotonic()
    result = invoke(directory, job, 'upload', threshold, part)
    result['workerStart'] = begin
    result['workerEnd'] = time.monotonic()
    audit = None
    if size >= threshold and NATIVE:
        audit = verified(directory, job, size, digest, result, part=part)
        qualification = QUALIFICATION
    elif size >= threshold:
        assert_multipart_refusal(result)
        qualification = QUALIFICATION
        assert invoke(directory, job, 'abort')['abort'] == 'aborted'
    else:
        assert result['checkpoint']['verified']['sha256'] == digest, result
        qualification = 'put_verified'
    return dict(job=job, phase=phase, bytes=size, part=part, sha256=digest, transfer=result,
                classification=qualification, audit=audit, generationSeconds=generation_seconds)


def assert_multipart_refusal(result):
    actions = [row['request'] for row in result['requests']]
    if result.get('reason') != 'part_mismatch':
        failed('reconcile', result.get('reason'), actions)
    assert result['checkpoint']['state'] == 'uploading' and result['checkpoint']['verified'] is None, result
    assert 'CompleteMultipartUpload' not in actions and 'PUT' not in actions and 'GET' not in actions, result
    assert not result.get('returnedReceipt') and all(event.get('percent') != 100 for event in result['progress']), result


def assert_multipart_disabled(result):
    assert result['reason'] == 'unsupported_multipart' and result['stage'] == 'configuration', result
    assert not result['requests'] and not result['progress'] and not result.get('returnedReceipt'), result
    assert result['metrics']['submittedBytes'] == 0 and result['metrics']['checkpointWrites'] == 0, result


if sys.argv[3:] == ['large']:
    # The large control is a separate experiment on a fresh service, never a retry of the failed client.
    print(json.dumps(measure('mp-one-gib', 1024*MIB, 16*MIB, 32*MIB, 'native' if NATIVE else 'strict_negative_control')), flush=True)
    sys.exit(0)


if sys.argv[3:] == ['perf']:
    groups = [
        ('put-one', MIB, 16*MIB, 5*MIB, 1), ('put-sixteen', 16*MIB, 32*MIB, 5*MIB, 1),
        ('put-two', 16*MIB, 32*MIB, 5*MIB, 2), ('put-four', 16*MIB, 32*MIB, 5*MIB, 4),
        ('mp-five', 64*MIB, 16*MIB, 5*MIB, 1), ('mp-eight', 64*MIB, 16*MIB, 8*MIB, 1),
        ('mp-sixteen', 64*MIB, 16*MIB, 16*MIB, 1), ('mp-thirtytwo', 64*MIB, 16*MIB, 32*MIB, 1),
        ('mp-large', 256*MIB, 16*MIB, 32*MIB, 1),
    ]
    if NATIVE:
        groups = [group for group in groups if group[0].startswith('put-')]
        groups.extend((f'mp-{size}-{part}-{parallel}', size*MIB, 16*MIB, part*MIB, parallel)
                      for size in (64, 256) for part in (5, 8, 16, 32) for parallel in (1, 2, 4, 8))
    for label, size, threshold, part, parallel in groups:
        for trial in range(4):
            start = time.monotonic()
            with ThreadPoolExecutor(max_workers=parallel) as executor:
                workers = [executor.submit(measure, f'{label}-{trial}-{n}', size, threshold, part,
                                           'warmup' if trial == 0 else 'sample') for n in range(parallel)]
                samples = [worker.result() for worker in workers]
            if NATIVE and size >= threshold:
                # Keep the digest and traces, not many GiB of regenerable source files.
                for sample in samples:
                    (ROOT / sample['job'] / 'source').unlink()
            finish = time.monotonic()
            batch = max(s['transfer']['workerEnd'] for s in samples) - min(s['transfer']['workerStart'] for s in samples)
            disk = None
            if NATIVE:
                disk = int(subprocess.check_output(['docker', 'exec', os.environ['F25_RUN_CONTAINER'], 'du', '-sk', '/data']).split()[0])
            print(json.dumps(dict(group=label, workerSpan=batch, serverKiB=disk, trial=trial, parallel=parallel, elapsed=finish-start, samples=samples)), flush=True)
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
        owner = worker.result()
        if NATIVE:
            audit = verified(directory, job, size, sha, owner)
            print(json.dumps(dict(job=job, classification=QUALIFICATION, transfer=owner, audit=audit)), flush=True)
            for operation in ['abort', 'cleanup']:
                protected = invoke(directory, job, operation, 1, fault='release-local' if operation == 'cleanup' else 'none')
                assert not protected['requests']
                if operation == 'abort':
                    assert protected['reason'] == 'cleanup_protected'
                else:
                    assert not protected['preview']['remoteObjectDeletion']
                print(json.dumps(protected), flush=True)
            after = invoke(directory, job, 'audit')
            assert after['checkpoint']['state'] == 'new' and after['audit']['sdk']['bodySha256'] == sha
            print(json.dumps(dict(job=job, afterCleanup=after)), flush=True)
        else:
            assert_multipart_refusal(owner)
    for fault in ['wrong-scope', 'wrong-target', 'wrong-bucket', 'changed', 'same-size', 'owned', 'lost-abort', 'verifying']:
        job = 'ownership-' + fault
        directory = ROOT / job
        directory.mkdir()
        path = directory / 'source'
        digest = source(path, size)
        if fault == 'verifying':
            if not NATIVE:
                continue
            initial = invoke(directory, job, 'upload', 1, fault='pause-head')
            assert initial['checkpoint']['state'] == 'verifying'
            for action in ['abort', 'cleanup']:
                denied = invoke(directory, job, action, 1)
                assert denied['reason'] == 'cleanup_protected' and not denied['requests']
                print(json.dumps(denied), flush=True)
            recovered = invoke(directory, job, 'resume', 1)
            audit = verified(directory, job, size, digest, recovered, initial)
            print(json.dumps(dict(job=job, initial=initial, recovered=recovered, audit=audit)), flush=True)
            continue
        initial = invoke(directory, job, 'upload', 1, fault='exit-saved-1', expected_exit=73)
        remote = invoke(directory, job, 'remote')
        assert remote['sessions'] == [initial['requests'][-1]['uploadIdHash']] and not remote['present']
        denied = None
        if fault.startswith('wrong-'):
            denied = invoke(directory, job, 'abort', 1, fault=fault)
            assert denied['reason'] == 'cleanup_protected'
        if fault in ('changed', 'same-size'):
            with path.open('ab' if fault == 'changed' else 'r+b') as stream:
                stream.write(b'changed')
            denied = invoke(directory, job, 'resume', 1)
            assert denied['reason'] == 'identity_conflict'
        if denied:
            assert not denied['requests'] and invoke(directory, job, 'remote')['sessions'] == remote['sessions']
        aborted = invoke(directory, job, 'abort', 1, fault='lost-abort' if fault == 'lost-abort' else 'none')
        assert aborted['abort'] == ('abort_unknown' if fault == 'lost-abort' else 'aborted')
        assert [r['uploadIdHash'] for r in aborted['requests'] if r['request'] == 'AbortMultipartUpload'] == remote['sessions']
        after = invoke(directory, job, 'remote')
        assert not after['sessions'] and not after['present']
        print(json.dumps(dict(job=job, initial=initial, remote=remote, denied=denied, aborted=aborted, after=after)), flush=True)
    sys.exit(0)


sizes = [0, 1, 20, 65536, MIB, 5*MIB, 5*MIB+1, 10485777, 15728657, 16*MIB-1, 16*MIB, 16*MIB+1,
         32*MIB, 64*MIB, 128*MIB, 256*MIB]
for size in ([] if sys.argv[3:] == ['replacement'] else sizes):
    job = f'size-{size}'
    directory = ROOT / job
    directory.mkdir()
    sha = source(directory / 'source', size)
    disabled = invoke(directory, job, 'upload', fault='disable-multipart') if size >= 16*MIB else None
    if disabled is not None:
        assert_multipart_disabled(disabled)
        assert disabled['checkpoint']['state'] == 'new' and disabled['checkpointBytes'] == 0
    result = invoke(directory, job, 'upload', fault='disable-multipart' if size == 16*MIB-1 else 'none')
    state = result['checkpoint']['state']
    gated = None
    if size >= 16*MIB and NATIVE:
        audit = verified(directory, job, size, sha, result)
        gated = invoke(directory, job, 'resume', fault='disable-multipart')
        assert [row['request'] for row in gated['requests']] == ['HEAD', 'GET', 'HEAD']
        assert gated['checkpoint']['verified'] == result['checkpoint']['verified']
    elif size < 16*MIB:
        assert state == 'verified' and result['checkpoint']['verified']['sha256'] == sha, result
        audit = invoke(directory, job, 'audit')
        assert audit['audit']['sdk']['bodyBytes'] == size
    else:
        assert_multipart_refusal(result)
        gated = invoke(directory, job, 'resume', fault='disable-multipart')
        assert_multipart_disabled(gated)
        assert gated['checkpoint'] == result['checkpoint']
        audit = None
        assert invoke(directory, job, 'abort', fault='disable-multipart')['abort'] == 'aborted'
    print(json.dumps(dict(job=job, bytes=size, sha256=sha, transfer=result, audit=audit, disabled=disabled,
                          classification=QUALIFICATION if disabled is not None else 'put_verified',
                          gateClassification='explicitly_disabled' if disabled is not None else None,
                          disabledResume=gated if disabled is not None else None)), flush=True)

faults = [('m01', 'exit-saved-1', 73), ('m02', 'exit-saved-2', 73),
                             ('m03', 'exit-saved-3', 73), ('m04', 'exit-part-1', 72), ('m05', 'exit-create', 71),
                             ('abort-one', 'exit-saved-1', 73), ('abort-two-lost', 'exit-saved-2', 73),
                             ('head-pause', 'pause-head', 0), ('head-cancel', 'cancel-head', 0),
                             ('head-deadline', 'wall-head', 0), ('put-response-lost', 'lost-put', 0)]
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
        if expected and job != 'm05' and NATIVE:
            assert first['pid'] != outcome['pid']
            reused = sum(row['bytes'] for row in first['requests'] if row['request'] == 'UploadPart')
            assert outcome['metrics']['submittedBytes'] == size - reused and outcome['metrics']['reusedBytes'] == reused
            assert outcome['metrics']['retransmittedBytes'] == 0
            assert [row['part'] for row in outcome['requests'] if row['request'] == 'UploadPart'] == list('123')[sum(row['request'] == 'UploadPart' for row in first['requests']):]
            outcome['independentGet'] = verified(directory, job, size, sha, outcome, first)
        elif expected and job != 'm05':
            assert_multipart_refusal(outcome)
            upload_ids = {row['uploadIdHash'] for result in (first, outcome) for row in result['requests'] if row['uploadIdHash']}
            assert len(upload_ids) == 1, outcome
            assert [row['part'] for row in outcome['requests'] if row['request'] == 'UploadPart'] == ['1', '2', '3'], outcome
            assert outcome['metrics']['submittedBytes'] == size and outcome['metrics']['reusedBytes'] == 0
            assert first['pid'] != outcome['pid'] and 'CreateMultipartUpload' not in [row['request'] for row in outcome['requests']]
            assert invoke(directory, job, 'abort', fault='disable-multipart')['abort'] == 'aborted'
        elif job == 'm05':
            assert before['checkpoint']['state'] == outcome['checkpoint']['state'] == 'initiating' and not outcome['requests'], outcome
            remote = invoke(directory, job, 'remote')
            assert len(remote['sessions']) == 1 and not remote['present']
            assert before['checkpoint'].get('uploadIdHash') is None
            refused = invoke(directory, job, 'abort', 1)
            assert not refused['requests'] and invoke(directory, job, 'remote')['sessions'] == remote['sessions']
            print(json.dumps(dict(job=job, first=first, before=before, outcome=outcome, remote=remote, refused=refused)), flush=True)
            continue
        elif job in ('head-replaced', 'head-missing'):
            assert [row['request'] for row in outcome['requests']] == ['HEAD']
            assert outcome['checkpoint']['state'] == ('conflict' if job == 'head-replaced' else 'verifying')
            assert not outcome['returnedReceipt']
        elif not expected:
            if job == 'head-deadline':
                assert [r['request'] for r in first['requests']] == ['HEAD', 'PUT', 'HEAD']
                assert (first['reason'], first['stage']) == ('deadline', 'request') and before['checkpoint']['snapshot']
            initial_state = 'completion_unknown' if job == 'put-response-lost' else 'verifying'
            assert before['checkpoint']['state'] == initial_state and before['checkpoint']['verified'] is None, before
            assert [row['request'] for row in outcome['requests']] == ['HEAD', 'GET', 'HEAD'], (first, outcome)
            assert outcome['checkpoint']['verified']['sha256'] == sha
    print(json.dumps(dict(job=job, bytes=size, sha256=sha, first=first, before=before, outcome=outcome)), flush=True)

if sys.argv[3:] == ['replacement']:
    sys.exit(0)

verification_faults = [
    ('m08-put', 'commit-evidence-write', 0, 'completing'), ('m09-put', 'exit-before-get', 76, 'verifying'),
    ('m10-put', 'exit-mid-get', 78, 'verifying'), ('m11-put', 'short-get', 0, 'verifying'),
    ('m12-put', 'exit-final-head', 77, 'verifying'), ('m13-put', 'exit-before-verified', 80, 'verifying'),
    ('m14-put', 'pause-head', 0, 'verifying'), ('m27-put', 'late-verify', 0, 'verifying'),
]
if NATIVE:
    verification_faults.extend((job.replace('-put', '-mp'), fault, code, phase)
                               for job, fault, code, phase in verification_faults.copy())
    verification_faults.extend([
        ('m06-mp', 'exit-before-complete', 74, 'completing'), ('m07-mp', 'lost-complete', 0, 'completion_unknown'),
        ('m24-mp', 'pause-head', 0, 'verifying'), ('m25-mp', 'cancel-head', 0, 'verifying'),
        ('m26-mp', 'late-head', 0, 'verifying'), ('m28-mp', 'exit-before-snapshot', 76, 'verifying'),
        ('final-timeout-mp', 'late-final-head', 0, 'verifying'), ('save-mp', 'verified-write', 0, 'verifying'),
        ('exit-head-mp', 'exit-first-head', 79, 'verifying'),
        ('m29-mp', 'pause-head', 0, 'verifying'), ('m30-mp', 'pause-head', 0, 'verifying'),
    ])
for job, fault, exit_code, phase in verification_faults:
    directory = ROOT / job
    directory.mkdir()
    multipart = job.endswith('-mp')
    size = 10485777 if multipart else MIB
    digest = source(directory / 'source', size)
    first = invoke(directory, job, 'upload', 1 if multipart else 16*MIB, fault=fault, expected_exit=exit_code)
    before = invoke(directory, job, 'status')
    assert before['checkpoint']['state'] == phase and before['checkpoint']['verified'] is None, (job, before, first)
    actions = [row['request'] for row in first['requests']]
    assert not first.get('returnedReceipt') and all(event.get('percent') != 100 for event in first['progress'])
    if multipart:
        assert before['checkpoint']['uploadIdHash'] == first['requests'][3]['uploadIdHash']
        assert first['responses'][0]['status'] == 404
        prefix = ['HEAD', 'CreateMultipartUpload', 'ListParts'] + ['UploadPart'] * 3 + ['ListParts']
        suffix = ['CompleteMultipartUpload', 'HEAD', 'GET', 'HEAD']
        steps = {'exit-before-complete': 0, 'lost-complete': 1, 'commit-evidence-write': 1,
                 'exit-mid-get': 3, 'short-get': 3, 'exit-final-head': 3, 'exit-before-verified': 4,
                 'late-final-head': 4, 'verified-write': 4}
        assert actions == prefix + suffix[:steps.get(fault, 2)], (job, actions)
        assert [r['response'] for r in first['responses']] == actions
        assert all(r['status'] == 200 for r in first['responses'][1:])
        assert len([r for r in first['requests'] if r['request'] == 'UploadPart']) == 3
        snapshot = before['checkpoint']['snapshot']
        assert snapshot == (len(actions) >= len(prefix)+2 and fault not in ('exit-before-snapshot', 'exit-first-head')), (job, before)
        if snapshot:
            head = first['responses'][len(prefix)+1]
            assert before['checkpoint']['identity'] == hashlib.sha256(head['etag'].encode()).hexdigest()
        errors = {'pause-head': ('paused', 'request'), 'cancel-head': ('cancelled', 'request'),
                  'late-head': ('deadline', 'request'), 'late-verify': ('deadline', 'verify'),
                  'late-final-head': ('deadline', 'verify'), 'verified-write': ('checkpoint_io', 'checkpoint'),
                  'commit-evidence-write': ('checkpoint_io', 'checkpoint'), 'short-get': ('short_read', 'verify')}
        if exit_code:
            assert first['exit'] == exit_code and 'reason' not in first
        if fault == 'lost-complete':
            assert not first.get('reason') and not snapshot and not first['returnedReceipt']
        if fault in errors:
            assert (first.get('reason'), first.get('stage')) == errors[fault], (job, first.get('reason'), first.get('stage'))
        if job in ('m29-mp', 'm30-mp'):
            subprocess.run(['php', HERE / 'rustfs-inspect.php', SDK, 'mutate-after-head', job], check=True)
            outcome = invoke(directory, job, 'resume', 1)
            assert [r['request'] for r in outcome['requests']] == ['HEAD']
            assert outcome['checkpoint']['state'] == ('conflict' if job == 'm29-mp' else 'verifying')
            assert not outcome['returnedReceipt'] and not outcome['checkpoint']['verified']
            assert outcome['responses'][0]['status'] == (200 if job == 'm29-mp' else 404)
            if job == 'm29-mp':
                assert outcome['responses'][0]['etag'] != head['etag']
            print(json.dumps(dict(job=job, first=first, before=before, outcome=outcome, sha256=digest)), flush=True)
            continue
    else:
        assert [row['request'] for row in first['requests']].count('PUT') == 1
    if fault == 'short-get':
        assert first['reason'] == 'short_read' and first['metrics']['readbackBytes'] == 7, first
    if fault == 'commit-evidence-write':
        assert first['reason'] == 'checkpoint_io' and 'GET' not in [row['request'] for row in first['requests']], first
    if fault == 'late-verify':
        assert first['reason'] == 'deadline' and first['stage'] == 'verify', job
    second = None
    if job.startswith('m14-'):
        second = invoke(directory, job, 'resume', 1 if multipart else 16*MIB, fault='short-get')
        assert second['checkpoint']['identity'] == before['checkpoint']['identity'] and second['checkpoint']['snapshot']
        assert not second.get('returnedReceipt') and all(e['percent'] < 100 for e in second['progress'])
        assert second['reason'] == 'short_read' and second['checkpoint']['state'] == 'verifying'
        assert [row['request'] for row in second['requests']] == ['HEAD', 'GET']
    outcome = invoke(directory, job, 'resume', 1 if multipart else 16*MIB)
    if multipart:
        assert len({attempt['pid'] for attempt in [first, second, outcome] if attempt}) == (3 if second else 2)
        assert outcome['metrics']['retransmittedBytes'] == 0
        assert outcome['checkpoint']['verified']['etag'] == outcome['responses'][-1]['etag']
        outcome['independentGet'] = verified(directory, job, size, digest, outcome, first)
    if job == 'm06-mp':
        assert [row['request'] for row in outcome['requests']] == ['HEAD', 'ListParts', 'CompleteMultipartUpload', 'HEAD', 'GET', 'HEAD']
    else:
        assert [row['request'] for row in outcome['requests']] == ['HEAD', 'GET', 'HEAD'], (job, outcome)
    assert outcome['returnedReceipt'] and outcome['metrics']['submittedBytes'] == 0
    assert outcome['checkpoint']['verified']['sha256'] == digest and outcome['pid'] != first['pid']
    if multipart:
        assert before['pid'] not in (first['pid'], outcome['pid'])
        assert len({r['uploadIdHash'] for attempt in [first, outcome] for r in attempt['requests'] if r['uploadIdHash']}) == 1
    print(json.dumps(dict(job=job, classification=QUALIFICATION if multipart else 'real_put_with_client_fault', sha256=digest, first=first,
                          before=before, second=second, outcome=outcome)), flush=True)

if NATIVE:
    # Controlled omission of one field in a real response is a failure of proof, not a service downgrade.
    job = 'm19'
    directory = ROOT / job
    directory.mkdir()
    digest = source(directory / 'source', 10485777)
    refused = invoke(directory, job, 'upload', 1, fault='omit-list-sha')
    assert_multipart_refusal(refused)
    assert [r['omittedChecksums'] for r in refused['injections']] == [0, 3]
    assert sum(r['request'] == 'UploadPart' for r in refused['requests']) == 3
    resumed = invoke(directory, job, 'resume', 1)
    assert resumed['metrics']['reusedBytes'] == 10485777
    audit = verified(directory, job, 10485777, digest, resumed, refused)
    print(json.dumps(dict(job=job, classification='client_omission', first=refused, outcome=resumed, audit=audit)), flush=True)


for job in ['m17', 'm18']:
    directory = ROOT / job
    directory.mkdir()
    digest = source(directory / 'source', 10485777)
    first = invoke(directory, job, 'upload', 1, fault='exit-saved-1', expected_exit=73)
    mutation = json.loads(subprocess.check_output(['php', HERE / 'rustfs-inspect.php', SDK, 'multipart-fault', job]))
    assert mutation['uploadIdHash'] in {row['uploadIdHash'] for row in first['requests']}
    outcome = invoke(directory, job, 'resume', 1)
    actions = [row['request'] for row in outcome['requests']]
    if job == 'm17':
        assert mutation['http'] == 204 and outcome['reason'] == 'missing_upload' and actions == ['HEAD', 'ListParts']
    else:
        assert mutation['http'] == 200 and mutation['sdk']['ETag'] != first['responses'][-1]['etag']
        if NATIVE:
            outcome['independentGet'] = verified(directory, job, 10485777, digest, outcome, first)
            assert outcome['metrics']['retransmittedBytes'] == 5*MIB
        else:
            assert_multipart_refusal(outcome)
            assert invoke(directory, job, 'abort')['abort'] == 'aborted'
        assert outcome['metrics']['reusedBytes'] == 0 and outcome['metrics']['submittedBytes'] == 10485777
        assert 'CreateMultipartUpload' not in actions
    print(json.dumps(dict(job=job, classification='missing_upload' if job == 'm17' else QUALIFICATION, sha256=digest,
                          first=first, mutation=mutation, outcome=outcome)), flush=True)

def race_writers(multipart):
    job = 'm21-mp' if multipart else 'm21'
    operation = 'CompleteMultipartUpload' if multipart else 'PUT'
    threshold = 1 if multipart else 16*MIB
    race = ROOT / job
    race.mkdir()
    writers = [race / 'a', race / 'b']
    for i, writer in enumerate(writers):
        writer.mkdir()
        (writer / 'source').write_bytes(f'writer-{i}'.encode() * (MIB if multipart else 1))
    with ThreadPoolExecutor(max_workers=2) as executor:
        workers = [executor.submit(invoke, writer, job, 'upload', threshold,
                                   fault='hold-complete' if multipart else 'hold-put') for writer in writers]
        try:
            deadline = time.monotonic() + 15
            while not all((writer / 'tmp/held').exists() for writer in writers):
                if any(worker.done() for worker in workers) or time.monotonic() > deadline:
                    raise RuntimeError('Both writers did not reach the barrier')
                time.sleep(.01)
        finally:
            for writer in writers:
                (writer / 'tmp').mkdir(exist_ok=True)
                (writer / 'tmp/held.release').touch()
        results = [worker.result() for worker in workers]
    states = [result['checkpoint']['state'] for result in results]
    assert sorted(states) == ['conflict', 'verified']
    assert sorted(row['status'] for result in results for row in result['responses'] if row['response'] == operation) == [200, 412]
    assert all(sum(r['request'] == operation and r['ifNoneMatch'] == '*' for r in result['requests']) == 1 for result in results)
    winner = invoke(writers[states.index('verified')], job, 'audit')
    late = race / 'late'
    late.mkdir()
    (late / 'source').write_bytes(b'existing-key-writer')
    blocked = invoke(late, job, 'upload', threshold)
    assert blocked['checkpoint']['state'] == 'conflict' and [row['request'] for row in blocked['requests']] == ['HEAD']
    assert not blocked['returnedReceipt']
    after = invoke(writers[states.index('verified')], job, 'audit')
    assert after['audit']['sdk']['bodySha256'] == winner['audit']['sdk']['bodySha256']
    print(json.dumps(dict(job='m21-m22-mp' if multipart else 'm21-m22-put', writers=results, winner=winner,
                          existingTarget=blocked, after=after)), flush=True)


race_writers(False)
if NATIVE:
    race_writers(True)
