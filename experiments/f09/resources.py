"""macOS: one warmup and three fresh workers per local synthetic file and route."""
import ctypes, json, subprocess, sys, time
from pathlib import Path

lib = ctypes.CDLL('/usr/lib/libproc.dylib')

def rss(pid):
    data = (ctypes.c_uint64 * 64)()
    n = lib.proc_pidinfo(pid, 4, ctypes.c_uint64(0), data, ctypes.sizeof(data))
    return data[1] if n >= 16 else 0

def trial(source, mode, trial_id, root):
    target = root / ('out' + source.suffix)
    assert not target.exists()
    args = ['php', '-d', 'memory_limit=64M', 'experiments/f09/worker.php', str(source), str(target), mode]
    peaks = {'php': 0, 'ffmpeg': 0, 'ffprobe': 0}
    disk = 0
    with subprocess.Popen(args, stdout=subprocess.PIPE, text=True) as p:
        while p.poll() is None:
            peaks['php'] = max(peaks['php'], rss(p.pid))
            children = (ctypes.c_int * 16)()
            count = lib.proc_listchildpids(p.pid, children, ctypes.sizeof(children))
            for child in children[:max(0, count)]:
                name = ctypes.create_string_buffer(256)
                lib.proc_name(child, name, len(name))
                key = name.value.decode()
                if key in peaks:
                    peaks[key] = max(peaks[key], rss(child))
            for item in root.glob('.f09-*/media.*'):
                try:
                    disk = max(disk, item.stat().st_size)
                except FileNotFoundError:
                    pass
            time.sleep(.002)
        stdout, _ = p.communicate()
    if p.returncode:
        raise RuntimeError(source)
    row = json.loads(stdout)
    row.update(group=source.stem, mode=mode, trial=trial_id, rss=peaks, stageBytes=disk,
               inputBytes=source.stat().st_size, outputBytes=target.stat().st_size)
    assert not list(root.glob('.f09-*'))
    target.unlink()
    return row

if __name__ == '__main__':
    root = Path(sys.argv[1]).resolve()
    with (root / 'runs.ndjson').open('x') as out:
        for source in sorted(root.glob('input-*')):
            for mode in ('copy', 'sanitize'):
                for i in range(4):
                    print(json.dumps(trial(source, mode, i, root)), file=out, flush=True)
                print(source.name, mode, flush=True)
