"""Offline official SDK handler and real local F24 encoding. Supply a fresh private workspace."""
import collections, hashlib, json, os, pathlib, resource, secrets, subprocess, sys, time

sdk, destination = sys.argv[1:]
live = os.environ.get('F25_ASSET_RUSTFS') == '1'
root = pathlib.Path(destination).resolve()
root.mkdir(mode=0o700)
(root/'store').mkdir(mode=0o700)
key = secrets.token_hex(32)
env = dict(os.environ, F24_KEY=key, F25_FIXTURE_KEY=key, F24_LADDER='three')
workers = []


def media(name, index):
    job = root/name
    job.mkdir(mode=0o700)
    for sub in ['jobs', 'private']:
        (job/sub).mkdir(mode=0o700)
    subprocess.run(['ffmpeg','-v','error','-f','lavfi','-i','testsrc2=size=1280x720:rate=25',
                    '-f','lavfi','-i',f'sine=frequency={440+index*53}:sample_rate=48000',
                    '-vf',f'hue=h={index*51}', '-t','30','-frames:v','750','-c:a','aac','-c:v','libx264','-preset','veryfast',
                    '-movflags','+faststart',job/'input.mp4'],check=True)
    subprocess.run(['php','experiments/f24/recovery.php',job,'start'],env=env,check=True)


def start(name, mode='publish', fault='normal', fault_path=''):
    proc = subprocess.Popen(['php','experiments/f25/asset-worker.php',sdk,root,mode,name,fault],env=dict(env,F25_FIXTURE_PUT_PATH=fault_path),stdout=subprocess.PIPE)
    workers.append(proc)
    return proc


def finish(proc, expected=0):
    output = proc.communicate(timeout=250)[0]
    if proc.returncode != expected:
        raise RuntimeError((proc.pid,proc.returncode,output[:2048]))
    if output:
        print(output.decode().strip(),flush=True)
        return json.loads(output)


def barrier(name, filename, worker):
    until = time.monotonic()+120
    while not (root/name/filename).exists():
        if worker.poll() is not None or time.monotonic()>until:
            raise RuntimeError((name,filename,worker.returncode))
        time.sleep(.01)


def pointer():
    if live:
        result = json.loads(subprocess.check_output(['php', 'experiments/f25/rustfs-inspect.php', sdk, 'pointer'], env=env))
        return json.dumps(result['pointer']).encode(), json.dumps({'ETag': result['etag'], 'version': result['versionId']}).encode()
    path = root/'store'/hashlib.sha256(b'assets/demo/current.json').hexdigest()
    return path.read_bytes(),path.with_suffix('.json').read_bytes()


try:
    for i, name in enumerate(['V1','V2','V3']):
        media(name,i)
    assert finish(start('V1',fault='lost'))['status']=='published'
    first = pointer()
    assert finish(start('V2',fault='bad-seal'),10)['reason']=='invalid_asset'
    assert pointer()==first
    old = start('V1','session',fault='late-cancel')
    barrier('V1','opened',old)
    for relative in ([] if live else ['master.m3u8','vlow/index.m3u8','vlow/init_low.mp4','vlow/segment_00000.m4s']):
        file = root/'V2'/'published'/relative
        parked = root/'V2'/'parked'
        file.rename(parked)
        try:
            finish(start('V2',fault='local-invalid'),10)
            assert pointer()==first
        finally:
            parked.rename(file)
    file = root/'V2'/'published'/'vlow'/'segment_00000.m4s'
    with file.open('r+b') as stream:
        byte = stream.read(1)
        stream.seek(0)
        stream.write(bytes([byte[0]^0xff]))
    try:
        finish(start('V2',fault='local-invalid'),10)
        assert pointer()==first
    finally:
        with file.open('r+b') as stream:
            stream.write(byte)
    if not live:
        assert finish(start('V2',fault='object-unavailable',fault_path='assets/demo/versions/V2/master.m3u8'),10)['stage']=='asset_upload'
        assert pointer()==first
    finish(start('V2',fault='interrupt'),71)
    assert pointer()==first and finish(start('V1','open'))['version']=='V1'
    for path in ([] if live else ['vmid/segment_00005.m4s','vhigh/segment_00014.m4s']):
        assert finish(start('V2',fault='object-unavailable',fault_path='assets/demo/versions/V2/'+path),10)['stage']=='asset_upload'
        assert pointer()==first
    if not live:
        assert finish(start('V2',fault='manifest-unavailable'),10)['stage']=='asset_upload'
        assert pointer()==first
    assert finish(start('V2',fault='save-before-pointer'),10)['reason']=='checkpoint_io'
    assert pointer()==first
    assert finish(start('V2',fault='pause-before-pointer'),10)['reason']=='paused'
    assert pointer()==first
    assert finish(start('V2',fault='cancel-before-pointer'),10)['reason']=='cancelled'
    assert pointer()==first
    for fault, stage in ([('before-deadline', 'publish_commit')] if live else [('asset-head-deadline', 'asset_verify'), ('manifest-deadline', 'asset_verify'), ('before-deadline', 'publish_commit')]):
        error = finish(start('V2',fault=fault),10)
        assert error['reason']=='deadline' and error['stage']==stage and pointer()==first
    if not live:
        assert finish(start('V2',fault='replaced'),10)['reason']=='conflict'
        assert pointer()==first
        late = finish(start('V2',fault='lost-deadline'))
        assert late['status']=='published' and late['controlOutcome']=='deadline' and late['percent'] is None
    assert finish(start('V2'))['status']=='published'
    assert finish(start('V1'))['status']=='superseded'
    second = start('V2','session')
    barrier('V2','opened',second)
    media('V4',3)
    race = [start(name,fault='race') for name in ['V3','V4']]
    for name,proc in zip(['V3','V4'],race): barrier(name,'ready',proc)
    (root/'release').touch()
    results = [finish(proc) for proc in race]
    assert sorted(x['status'] for x in results)==['conflict','published']
    winner = next(x['version'] for x in results if x['status']=='published')
    assert finish(start(winner,'open'))['version']==winner
    loser = next(x['version'] for x in results if x['status']=='conflict')
    assert finish(start(loser))['status']=='conflict'
    assert finish(start(winner,'open'))['version']==winner
    (root/'V1'/'rollback').touch()
    for name,proc in [('V1',old),('V2',second)]:
        (root/name/'restore').touch()
        restored = finish(proc)
        if name == 'V1':
            rolled = restored['rollback']
            assert rolled['status']=='published' and rolled['version']=='V1' and rolled['revision']==4
            assert live or (root/'V1'/'cancelled').exists()
            assert pointer()!=first and json.loads(pointer()[1])['ETag']!=json.loads(first[1])['ETag']
        for playlist in sorted((root/name/'restore-media').glob('v*/index.m3u8')):
            probe = subprocess.check_output(['ffprobe','-v','error','-count_frames','-show_entries','stream=codec_type,nb_read_frames,width,height','-of','json',playlist])
            streams = json.loads(probe)['streams']
            assert streams[0]['nb_read_frames']=='750' and [stream['codec_type'] for stream in streams]==['video','audio']
            subprocess.run(['ffmpeg','-v','error','-xerror','-i',playlist,'-f','null','-'],check=True)
            print(name,playlist.parent.name,streams,flush=True)
    media('V5',4)
    if live:
        assert finish(start('V5',fault='lost'))['status']=='published'
    else:
        assert finish(start('V5',fault='save-after-pointer'),10)['reason']=='checkpoint_io'
    assert json.loads(pointer()[0])['version']=='V5'
    media('V6',5)
    if live:
        assert finish(start('V6',fault='save-after-pointer'),10)['reason']=='checkpoint_io'
    else:
        finish(start('V6',fault='killed'),72)
    assert finish(start('V6'))['status']=='published'
    latest = pointer()
    assert finish(start('V5'))['status']==('superseded' if live else 'publication_unknown')
    assert pointer()==latest
    rows = [json.loads(line) for line in (root/'trace.ndjson').read_text().splitlines()]
    requests = [row for row in rows if 'method' in row]
    assert not any(row['method']=='DELETE' for row in requests)
    puts = [row['name'] for row in requests if row['method']=='PUT' and not row['name'].endswith('current.json') and not row['failure']]
    assert len(puts)==len(set(puts))
    assert all(row['progress']['percent']!=100 or row['progress'].get('status')=='published'
               for row in rows if row.get('progress',{}).get('scope')=='asset')
    race_writes = [row for row in requests if row['method']=='PUT' and row['name'].endswith('current.json') and row['job'] in ['V3','V4']]
    assert len(race_writes)==2 and race_writes[0]['condition']==race_writes[1]['condition']
    assert sum(row['method']=='PUT' and row['name'].endswith('current.json') and row['job']=='V6' for row in requests)==1
    if live:
        subprocess.run(['php', 'experiments/f25/rustfs-inspect.php', sdk, 'snapshot', root/'store'], env=env, check=True)
    print(json.dumps(dict(requests=collections.Counter(row['method'] for row in requests),
                          uploadedBytes=sum(row['bytes'] for row in requests if row['method']=='PUT' and not row['name'].endswith('current.json') and not row['failure']),
                          maxCheckpoint=max(p.stat().st_size for p in root.glob('V*/jobs/*.json')),
                          maxPublication=max(p.stat().st_size for p in root.glob('V*/jobs/publication-*.json')),
                          uniqueUploads=len(puts),pointerWrites=sum(row['method']=='PUT' and row['name'].endswith('current.json') for row in requests),
                          retained=sum(p.stat().st_size for p in (root/'store').iterdir() if len(p.name)==64),
                          rss=resource.getrusage(resource.RUSAGE_CHILDREN).ru_maxrss)))
finally:
    for worker in workers:
        if worker.poll() is None:
            worker.terminate()
            worker.wait(timeout=10)
