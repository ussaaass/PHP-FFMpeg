"""Check one native run or serial native-core/native-perf shards, and summarize samples."""
import collections
import hashlib
import json
from pathlib import Path
import statistics
import sys

if not __debug__ or len(sys.argv) not in (2, 3):
    raise SystemExit('Usage: python3 experiments/f25/rustfs-summary.py CORE [PERF]')

MIB = 2**20
core, perf = Path(sys.argv[1]), Path(sys.argv[-1])


def records(path):
    with path.open() as stream:
        for line in stream:
            yield json.loads(line)


def validate_upload(sample):
    transfer = sample['transfer']
    size = sample['bytes']
    digest = sample['sha256']
    audit = sample['audit']
    metrics = transfer['metrics']
    assert sample['classification'] == 'strict_supported' and transfer['returnedReceipt']
    assert transfer['checkpoint']['state'] == 'verified' and transfer['checkpoint']['verified']['sha256'] == digest
    assert transfer['checkpoint']['verified']['bytes'] == audit['bodyBytes'] == size
    assert audit['bodySha256'] == digest and audit['auditSeconds'] > 0
    assert metrics['submittedBytes'] == metrics['readbackBytes'] == size
    assert metrics['reusedBytes'] == metrics['retransmittedBytes'] == 0
    assert transfer['progress'][-1]['percent'] == 100 and all(e['percent'] < 100 for e in transfer['progress'][:-1])
    requests = transfer['requests']
    assert [r['request'] for r in requests] == ['HEAD', 'CreateMultipartUpload', 'ListParts'] + [
        'UploadPart'] * ((size + sample['part'] - 1) // sample['part']) + ['ListParts', 'CompleteMultipartUpload', 'HEAD', 'GET', 'HEAD']
    assert len({r['uploadIdHash'] for r in requests if r['uploadIdHash']}) == 1
    assert requests[-4]['ifNoneMatch'] == '*' and len(transfer['responses']) == len(requests)
    assert all(resp['status'] == 200 for resp in transfer['responses'][1:])
    assert any(r['offset'] < sample['part'] < r['offset'] + r['length'] for r in audit['ranges'])
    # GET headers precede streaming body consumption. Include consumption through final HEAD dispatch.
    durations = collections.Counter()
    for i, (request, response) in enumerate(zip(requests, transfer['responses'])):
        action = request['request']
        assert action == response['response']
        end = requests[i+1]['seconds'] if action == 'GET' else response['seconds']
        durations[action] += end - request['seconds']
    def mib(value):
        return value / MIB
    return dict(source=metrics['sourceHashSeconds'], parts=durations['UploadPart'], listing=durations['ListParts'],
                complete=durations['CompleteMultipartUpload'], get=durations['GET'],
                finalHead=transfer['responses'][-1]['seconds'] - requests[-1]['seconds'], api=metrics['elapsedSeconds'],
                mibps=mib(size)/metrics['elapsedSeconds'], worker=transfer['seconds'], audit=audit['auditSeconds'],
                php=mib(transfer['peakPhpBytes']), rss=mib(transfer['peakRssBytes']), spool=mib(metrics['spoolPeakBytes']),
                allocated=mib(max(t['visibleAllocatedBytes'] for t in transfer['tempSamples'])))


def matrix(path):
    groups = collections.defaultdict(list)
    for batch in records(path):
        if batch['group'].startswith('mp-'):
            groups[batch['group']].append(batch)
    summary = {}
    for size in [64, 256]:
        for part in [5, 8, 16, 32]:
            for parallel in [1, 2, 4, 8]:
                group = f'mp-{size}-{part}-{parallel}'
                rows = groups[group]
                assert [row['trial'] for row in rows] == [0, 1, 2, 3], group
                measurements = []
                for row in rows:
                    assert row['parallel'] == len(row['samples']) == parallel
                    for item in row['samples']:
                        assert (item['bytes'], item['part']) == (size*MIB, part*MIB)
                        assert item['phase'] == ('warmup' if not row['trial'] else 'sample')
                        stats = validate_upload(item)
                        if row['trial']:
                            measurements.append(stats)
                med = {key: statistics.median(m[key] for m in measurements) for key in measurements[0]}
                peaks = {key: max(m[key] for m in measurements) for key in ('rss', 'php', 'spool', 'allocated')}
                summary[group] = dict(median=med, maximum=peaks, serverKiB=rows[-1]['serverKiB'],
                                      batchSeconds=statistics.median(row['elapsed'] for row in rows[1:]),
                                      workerMiBps=size*parallel/statistics.median(row['workerSpan'] for row in rows[1:]))
    assert set(groups) == set(summary)
    return summary


for root in {core, perf}:
    assert (root/'cleanup.out').read_text().strip() == 'exit=0'
    assert (root/'container-removed').read_text().strip() == (root/'container-started').read_text().strip()
    assert (root/'image').read_text().strip() == 'sha256:502109e401e377cb4bfb3fd3e2980aebaadbe21fd9db859deb967030107e6af7 linux/arm64'
    assert (root/'image').read_bytes() == (core/'image').read_bytes()
    assert (root/'server-version.out').read_bytes() == (core/'server-version.out').read_bytes()
    for line in (root/'scripts.sha256').read_text().splitlines():
        digest, filename = line.split(maxsplit=1)
        assert hashlib.sha256(Path(filename).read_bytes()).hexdigest() == digest, filename
    protocol = list(records(root/'multipart.ndjson'))
    assert protocol[-1] == {'case': 'multipart-capability', 'classification': 'strict_supported', 'counts': {'attempted': 8, 'created': 6, 'expectedRejected': 2, 'badDigestsRejected': 6, 'listPages': 18, 'partObservations': 24, 'matchedChecksums': 24}, 'completeCases': 20}
    assert [row['case'] for row in protocol if row.get('classification') == 'observed'] == [f'C{i:02}' for i in range(1,21)]
    assert len(list(records(root/'inventory-final.ndjson'))) > 0
    assert int((root/'server-disk-kib.out').read_text().split()[0]) > 0

jobs = {row['job']: row for row in records(core/'transfer.ndjson')}
for index in [*range(1, 6), 17, 18, 19]:
    assert f'm{index:02}' in jobs
for index in [*range(6, 15), *range(24, 31)]:
    assert f'm{index:02}-mp' in jobs
for job in ['final-timeout-mp', 'save-mp', 'exit-head-mp', 'm21-m22-mp']:
    assert job in jobs
for size in (16*MIB, 16*MIB+1, 32*MIB, 64*MIB, 128*MIB, 256*MIB):
    validate_upload(dict(jobs[f'size-{size}'], part=5*MIB))
owned = list(records(core/'ownership.ndjson'))
assert len([item for item in owned if item.get('reason') == 'busy']) == 3
assert len([item for item in owned if 'after' in item]) == 7
large, = records(core/'large.ndjson')
assert large['bytes'] == 1024*MIB
assert len(json.loads((core/'media-live-audit.out').read_text())) == 6
for name in ('range-live.ndjson', 'legacy.out', 'media-live.out'):
    assert (core/name).stat().st_size > 0
print(json.dumps(dict(large=validate_upload(large), sha256=large['sha256'], matrix=matrix(perf/'perf.ndjson')), indent=2))
