"""Frame aligned high rendition against the same 720p source; no rescaling."""
import pathlib, sys, tempfile, subprocess, json, re

root = pathlib.Path(sys.argv[1]).resolve()
out = pathlib.Path(tempfile.mkdtemp(prefix='quality-', dir=root))
print(out.name, flush=True)
for run in ['1A', '1B', '1D']:
    playlist = root / run / 'published/vhigh/index.m3u8'
    cmd = ['ffmpeg', '-nostdin', '-i', playlist, '-i', root / 'input.mp4', '-filter_complex',
           '[0:v]settb=AVTB,setpts=PTS-STARTPTS,split=3[x][y][z];'
           '[1:v]settb=AVTB,setpts=PTS-STARTPTS,split=3[a][b][c];'
           '[x][a]ssim=stats_file=' + run + '.ssim[s];[y][b]psnr=stats_file=' + run + '.psnr[p];'
           '[z][c]libvmaf=n_threads=4:log_fmt=json:log_path=' + run + '.json[v]',
           '-map', '[s]', '-map', '[p]', '-map', '[v]', '-f', 'null', '-']
    proc = subprocess.run(cmd, cwd=out, capture_output=True, text=True)
    (out / (run + '.txt')).write_text(proc.stderr.replace(str(root), '<fixture>'))
    proc.check_returncode()
    data = json.loads((out / (run + '.json')).read_text())
    assert len(data['frames']) == 750
    for ext in ['ssim', 'psnr']:
        assert len((out / (run + '.' + ext)).read_text().splitlines()) == 750
    print(run, re.findall(r'(?:All:|average:)([0-9.]+)', proc.stderr), data['pooled_metrics']['vmaf']['mean'], flush=True)
