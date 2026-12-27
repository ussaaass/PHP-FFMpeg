"""Serial synthetic three-rendition comparison. Run from repository root."""
import hashlib, json, os, pathlib, secrets, shutil, subprocess, tempfile, time, resource

root = pathlib.Path(tempfile.mkdtemp(prefix='ladder-', dir=os.environ['F24_RESULTS']))
source = root / 'input.mp4'
if os.environ.get('F24_SOURCE'):
    shutil.copyfile(os.environ['F24_SOURCE'], source)
else:
    subprocess.run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=1280x720:rate=25',
                    '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-t', '30', '-c:v', 'libx264',
                    '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-ac', '2', '-movflags', '+faststart', source], check=True)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def inventory(path):
    return {str(f.relative_to(path)): digest(f) for f in path.rglob('*') if f.is_file()}


for tool in ['ffmpeg', 'ffprobe']:
    (root / tool).write_bytes(subprocess.check_output([tool, '-version']))
for round_id in range(4):
    for offset in range(5):
        mode = 'ABCDE'[(offset + round_id) % 5]
        work = root / (str(round_id) + mode)
        work.mkdir()
        private = work / 'private'
        private.mkdir(0o700)
        os.link(source, work / 'input.mp4')
        env = dict(os.environ, F24_KEY=secrets.token_hex(32), F24_EVENTS='yes', F24_LADDER='three')
        target = work / 'published'

        def invoke(action, expected, **options):
            start = time.monotonic()
            run = subprocess.run(['php', 'experiments/f24/recovery.php', work, action],
                                 capture_output=True, env=dict(env, **options))
            elapsed = time.monotonic() - start
            (work / (action + '.events')).write_bytes(run.stderr)
            record = dict(schema=1, runId=work.name, scenario=mode, inputFingerprint=digest(source),
                          elapsed=elapsed, result=run.returncode, action=action, publication=target.exists(),
                          childMaxRssCumulative=resource.getrusage(resource.RUSAGE_CHILDREN).ru_maxrss,
                          **json.loads(run.stdout))
            with (root / 'runs.jsonl').open('a') as stream:
                print(json.dumps(record), file=stream)
            assert run.returncode == expected, record
            return record

        count = max(0, ord(mode) - ord('B'))
        if count:
            first = invoke('start', 1, F24_PAUSE_AT='validated:' + ['low', 'mid', 'high'][count - 1])
            assert first['status'] == 'paused' and not target.exists()
            (work / 'pause').unlink()
        result = invoke('default' if mode == 'A' else ('resume' if count else 'start'), 0)
        assert result['reused'] == ['low', 'mid', 'high'][:count]
        assert result['report']['status'] == 'success'
        before = inventory(target)
        assert before and len(list(target.glob('v*/index.m3u8'))) == 3
        if mode != 'A':
            for f in private.glob('*/*/v*/*'):
                assert digest(f) == before[f.parent.name + '/' + f.name]
            assert not invoke('cleanup', 0)['failed']
            assert inventory(target) == before
        print(work.name, result['elapsed'], flush=True)
