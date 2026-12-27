"""Measure real progress at cancellation; sample logical/allocated disk and process RSS."""
import json, os, pathlib, secrets, shutil, subprocess, sys, tempfile, time

root = pathlib.Path(sys.argv[1]).resolve()
base = pathlib.Path(tempfile.mkdtemp(prefix='loss-', dir=root))
wrapper = base / 'ffmpeg'
wrapper.write_text('#!/bin/sh\nexec "$F24_REAL" -stats_period 0.05 "$@"\n')
wrapper.chmod(0o700)
for threshold in [10, 50, 90]:
    work = base / str(threshold)
    work.mkdir()
    (work / 'private').mkdir(0o700)
    shutil.copyfile(root / 'input.mp4', work / 'input.mp4')
    env = dict(os.environ, PATH=str(base) + os.pathsep + os.environ['PATH'], F24_REAL=shutil.which('ffmpeg'),
               F24_KEY=secrets.token_hex(32), F24_EVENTS='yes', F24_LADDER='three')
    for action in ['start', 'resume', 'cleanup']:
        start = time.monotonic()
        if action == 'start':
            env['F24_CANCEL_PERCENT'] = str(threshold)
        else:
            env.pop('F24_CANCEL_PERCENT', None)
        if action == 'resume':
            (work / 'cancel').unlink()
        with (work / (action + '.out')).open('w') as out, (work / (action + '.err')).open('w') as err:
            proc = subprocess.Popen(['php', 'experiments/f24/recovery.php', work, action], stdout=out, stderr=err, env=env)
            samples = []
            while proc.poll() is None:
                sizes = []
                for path in work.rglob('*'):
                    if path.name == 'input.mp4' or path.suffix in ['.out', '.err']:
                        continue
                    try:
                        st = path.stat()
                        if path.is_file():
                            sizes.append((st.st_size, 512 * st.st_blocks))
                    except FileNotFoundError:
                        continue
                rows = subprocess.check_output(['ps', '-axo', 'pid=,ppid=,rss=,time=,comm='], text=True).splitlines()
                related = []
                for row in rows:
                    pid, ppid, rss, cpu, command = row.split(maxsplit=4)
                    if int(pid) == proc.pid or int(ppid) == proc.pid:
                        related.append([int(pid), int(rss) * 1024, cpu, pathlib.Path(command).name])
                samples.append([time.monotonic() - start, sum(s[0] for s in sizes), sum(s[1] for s in sizes), related])
                time.sleep(.08)
            code = proc.wait()
        assert code == (1 if action == 'start' else 0)
        result = json.loads((work / (action + '.out')).read_text())
        events = [json.loads(line) for line in (work / (action + '.err')).read_text().splitlines()]
        record = dict(action=action, elapsed=time.monotonic() - start, samples=samples, result=result)
        if action == 'start':
            assert result['status'] == 'cancelled' and not (work / 'published').exists()
            assert events[-1]['etaSeconds'] is None
            encoding = [e for e in events if e['stage'] == 'encode:high' and e['status'] == 'running']
            record['percent'] = encoding[-1]['renditionPercent']
            record['encodeSpan'] = events[-1]['elapsedSeconds'] - encoding[0]['elapsedSeconds']
            assert threshold <= record['percent'] <= min(100, threshold + 20)
        elif action == 'resume':
            assert result['reused'] == ['low', 'mid'] and result['status'] == 'completed'
        else:
            assert result['failed'] == []
        (work / (action + '.json')).write_text(json.dumps(record))
        print(threshold, action, round(record['elapsed'], 3), record.get('percent'), record.get('encodeSpan'),
              max((s[1] for s in samples), default=None), flush=True)
