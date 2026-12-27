"""Generate only synthetic sources. Run from repo with a new private output directory."""
import hashlib, json, os, subprocess as sp, sys
from pathlib import Path

repo = Path.cwd()
root = Path(sys.argv[1]).resolve()
root.mkdir(mode=0o700)
os.chdir(root)
records = open('matrix.ndjson', 'x')

def command(*args):
    return sp.check_output(args, stderr=sp.PIPE)

def mux(target, *args):
    command('ffmpeg','-v','error','-nostdin','-n',*args,target)

def probe(path):
    return json.loads(command('ffprobe','-v','error','-show_streams','-show_format','-show_chapters','-show_programs','-of','json',path))

def digest(path,stream):
    typ = stream['codec_type']
    if typ not in ('video','audio') or stream['disposition']['attached_pic']: return None
    args = ['ffmpeg','-v','error','-xerror','-i',path,'-map','0:'+str(stream['index'])]
    if typ=='video': args+=['-fps_mode','passthrough','-pix_fmt','rgb24','-f','rawvideo','-']
    else: args+=['-c:a','pcm_s32le','-f','s32le','-']
    data=command(*args)
    return [typ,len(data),hashlib.sha256(data).hexdigest(),len(data)//(stream['channels']*4 if typ=='audio' else stream['width']*stream['height']*3)]

def sanitize(src, name, option='', markers=()):
    dst='clean-'+name+Path(src).suffix
    d=probe(src);before=json.dumps(d,ensure_ascii=False)
    Path(name+'.before.json').write_text(before)
    for m in markers: assert m in before,(name,m)
    row={'case':name,'src':src,'confirmed':markers,'bytesIn':os.stat(src).st_size}
    r=sp.run(['php',str(repo/'experiments/f09/cli.php'),option or 'clean',src,dst],capture_output=True,text=True)
    if r.returncode:
        assert not Path(dst).exists() and not list(Path('.').glob('.f09-*'))
        row['rejected']=r.stderr.strip()
    else:
        j=json.loads(r.stdout);assert j['verified'];row['report']=j
        out=probe(dst);Path(name+'.after.json').write_text(json.dumps(out,ensure_ascii=False))
        if not option:
            for m in markers: assert m.encode() not in Path(dst).read_bytes() and m not in json.dumps(out,ensure_ascii=False),(name,m)
        row['decoded']=[x for s in d['streams'] if (x:=digest(src,s))]
        assert row['decoded']==[x for s in out['streams'] if (x:=digest(dst,s))],name
        row['bytesOut']=os.stat(dst).st_size
    print(json.dumps(row,ensure_ascii=False),file=records,flush=True)
    print(name,row.get('rejected','OK'),flush=True)
    return dst

video=['-f','lavfi','-i','testsrc2=s=160x96:r=12:d=1','-vf','drawbox=x=0:y=0:w=42:h=24:c=red:t=fill,drawbox=x=120:y=60:w=12:h=24:c=blue:t=fill','-c:v','libx264']
audio=['-f','lavfi','-i','sine=d=1:r=48000']
mux('plain.mp4',*video,'-metadata','title=TITLE09','-metadata','artist=ARTIST09','-metadata','location=+12.3456+023.4567/','-metadata','creation_time=2012-03-04T05:06:07Z')
first=sanitize('plain.mp4','ordinary',markers=['TITLE09','ARTIST09','+12.3456+023.4567/','2012-03-04'])
sanitize(first,'again');sanitize('plain.mp4','kept','title',['TITLE09']);
for name,opts in [('r90',['-display_rotation','90']),('r180',['-display_rotation','180']),('r270',['-display_rotation','270']),('mirrorX',['-display_hflip']),('mirrorY',['-display_vflip']),('combo',['-display_rotation','90','-display_hflip'])]:
    mux(name+'.mp4',*opts,'-i','plain.mp4','-c','copy');sanitize(name+'.mp4',name,markers=['TITLE09'])
for k,opts in [('portrait',['-vf','transpose=1']),('sar',['-vf','setsar=4/3']),('601',['-colorspace','smpte170m','-color_range','tv','-color_primaries','smpte170m','-color_trc','smpte170m']),('709',['-colorspace','bt709','-color_range','pc','-color_primaries','bt709','-color_trc','bt709'])]:
    mux(k+'.mp4',*video[:4],*opts,'-c:v','libx264','-metadata','comment=SDR09'+k);sanitize(k+'.mp4',k,markers=['SDR09'+k])
for trc in ['smpte2084','arib-std-b67']:
    params='pools=1:frame-threads=1:log-level=error:colorprim=bt2020:transfer='+trc+':colormatrix=bt2020nc'
    if trc=='smpte2084':params+=':master-display=G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1):max-cll=1000,400'
    f=trc+'.mp4';mux(f,*video[:4],'-c:v','libx265','-pix_fmt','yuv420p10le','-x265-params',params,'-metadata','title=HDR09');o=sanitize(f,trc,markers=['HDR09'])
    for p in [f,o]:
        if Path(p).exists(): Path(p+'.frame').write_bytes(command('ffprobe','-v','error','-show_frames','-read_intervals','%+#1','-of','json',p))
for ext,codec in [('webm','libvpx-vp9'),('mp4','libsvtav1'),('mov','libx264')]:
    mux('codec.'+ext,*video[:4],'-c:v',codec,'-metadata','title=CODEC09');sanitize('codec.'+ext,codec,markers=['CODEC09'])
for ext,codec in [('mp3','libmp3lame'),('m4a','aac'),('flac','flac'),('ogg','vorbis'),('opus','libopus'),('wav','pcm_s16le')]:
    name='voice.'+ext;mux(name,*audio,'-ac','2','-strict','experimental','-c:a',codec,'-metadata','artist=VOICE09'+ext);sanitize(name,ext,markers=['VOICE09'+ext])
mux('cover.png','-f','lavfi','-i','color=c=red:s=48x48','-frames:v','1')
for ext in ['mp3','m4a','flac']:
    f='art.'+ext;mux(f,'-i','voice.'+ext,'-i','cover.png','-map','0:a','-map','1:v','-c','copy','-disposition:v','attached_pic');assert any(s['disposition']['attached_pic'] for s in probe(f)['streams']);sanitize(f,ext+'art',markers=['VOICE09'+ext]);sanitize(f,ext+'reject','reject')
mux('51.m4a',*audio,'-ac','6','-c:a','aac','-metadata','title=SIX09');sanitize('51.m4a','surround',markers=['SIX09'])
mux('time.mov','-i','plain.mp4','-c','copy','-timecode','01:02:03:04');assert any(s['codec_tag_string']=='tmcd' for s in probe('time.mov')['streams']);sanitize('time.mov','timecode')
Path('telemetry.bin').write_bytes(b'SYNTHETICGPS09')
mux('telemetry.ts','-i','plain.mp4','-f','data','-i','telemetry.bin','-map','0:v','-map','1','-c','copy','-f','mpegts');assert any(s['codec_type']=='data' for s in probe('telemetry.ts')['streams']);sanitize('telemetry.ts','telemetry')
Path('s.srt').write_text('1\n00:00:00,000 --> 00:00:00,500\nBODY09\n')
for ext,codec in [('mp4','mov_text'),('mkv','ass'),('webm','webvtt')]:
    m='sub.'+ext;mux(m,'-i','codec.webm' if ext=='webm' else 'plain.mp4','-i','s.srt','-map','0:v','-map','1','-c:v','copy','-c:s',codec,'-metadata:s:s','language=jpn','-disposition:s','forced');sanitize(m,codec)
for name in ['tracks','attachment','tags','subs','chapters']:
    f='../perf/input-'+name+'.mkv';o=sanitize(f,name,markers=['F09_FORMAT']);sanitize(o,name+'-again') if Path(o).exists() else None
Path('fake.ttf').write_bytes(b'NOT_A_REAL_FONT')
mux('fonts.mkv','-i','sub.mkv','-map','0','-c','copy','-attach','fake.ttf','-metadata:s:t','mimetype=application/x-truetype-font');sanitize('fonts.mkv','fonts')
