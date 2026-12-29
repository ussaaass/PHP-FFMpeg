"""Offline consumer: compare two tracked trees with the same installed dependencies."""
import json
import os
from pathlib import Path
import subprocess
import sys

if not __debug__:
    raise RuntimeError('Enable assertions')
root = Path(sys.argv[1]).resolve()
root.mkdir(mode=0o700)
os.environ['COMPOSER_DISABLE_NETWORK'] = '1'
os.environ['COMPOSER_HOME'] = str(root / 'home')


def run(*args):
    return subprocess.check_output(args, cwd=root)


def mux(*args):
    run('ffmpeg', '-nostdin', '-v', 'error', '-n', *args)


def probe(path):
    return json.loads(run('ffprobe', '-v', 'error', '-show_format', '-show_streams', '-of', 'json', path))


def decode(path, stream, fmt):
    return run('ffmpeg', '-v', 'error', '-xerror', '-i', path, '-map', '0:'+stream, '-f', fmt, '-')


mux('-f', 'lavfi', '-i', 'testsrc2=size=160x96:r=25:d=1.12', '-f', 'lavfi', '-i',
    'aevalsrc=0.3*sin(440*2*PI*t)|0.6*sin(880*2*PI*t):s=48000:d=1.12', '-c:v', 'libx264', '-c:a', 'aac', 'base.mp4')
(root/'sub.srt').write_text('1\n00:00:00,000 --> 00:00:01,000\nCAPTION21\n')
mux('-display_rotation', '90', '-i', 'base.mp4', '-i', 'sub.srt', '-map', '0', '-map', '1', '-c', 'copy',
    '-metadata', 'title=PRIVATE21', '-metadata:s:a', 'language=eng', '-metadata:s:s', 'language=jpn',
    '-metadata:s:s', 'title=PRIVATE21_SUB', '-disposition:s', 'forced', 'source.mkv')
source = probe('source.mkv')
assert source['format']['tags']['title']=='PRIVATE21' and source['streams'][2]['tags']['title']=='PRIVATE21_SUB'
packages = json.loads(Path('composer.lock').read_bytes())['packages']
repos = [{'packagist.org': False}]
for pkg in packages:
    folder = Path('vendor', pkg['name']).resolve(strict=True)
    repos.append({'type':'path', 'url':str(folder), 'options':{'symlink':False, 'versions':{pkg['name']:pkg['version']}}})
name = 'php-ffmpeg/php-ffmpeg'
for folder, ref, version in [('stable','v2.0.0','2.0.0'), ('candidate',sys.argv[2],'dev-local')]:
    dest = root/folder
    dest.mkdir()
    subprocess.run(['tar','-xf','-','-C',dest],input=subprocess.check_output(['git','archive',ref]),check=True)
    assert not (dest/'share-note.md').exists()
    repos.append({'type':'path','url':str(dest),'canonical':False,'options':{'symlink':False,'versions':{name:version}}})

for step, version in [('install','2.0.0'), ('upgrade','dev-local'), ('rollback','2.0.0')]:
    (root/'composer.json').write_text(json.dumps({'repositories':repos,'require':{name:version}}))
    run('composer','update','--no-plugins','--no-scripts','--no-interaction','--no-audit')
    result = json.loads(run('php', Path(__file__).with_name('consumer.php').resolve(), step))
    print(step, result, flush=True)
    if step=='install':
        baseline = result
    else:
        assert baseline == result
    if step=='upgrade':
        clean = probe('clean.mkv')
        assert 'PRIVATE21' not in json.dumps(clean)
        for info in (source,clean):
            v,a,s = info['streams']
            assert v['side_data_list'][0]['rotation']==90 and s['disposition']['forced']==1
            assert (a['tags']['language'],s['tags']['language'])==('eng','jpn')
        assert source['format']['duration']==clean['format']['duration']
        for stream,fmt in [('a','s32le'),('v','rawvideo'),('s','srt')]:
            data = decode('source.mkv',stream,fmt)
            assert data and data==decode('clean.mkv',stream,fmt)
            print(stream,len(data))
