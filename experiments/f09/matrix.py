"""Generate only synthetic sources. Run from repo with a new private output directory."""
import hashlib, json, os, re, subprocess as sp, sys
from pathlib import Path

repo = Path.cwd()
root = Path(sys.argv[1]).resolve()
root.mkdir(mode=0o700)
os.chdir(root)
records = open('matrix.ndjson', 'x')
if not __debug__:
    raise RuntimeError('Matrix requires assertions enabled')

verified = set('''ordinary again kept r90 r180 r270 mirrorX mirrorY combo portrait sar 601 709
smpte2084 arib-std-b67 libvpx-vp9 libsvtav1 libx264 mp3 m4a flac opus wav mp3art m4aart flacart
surround webvtt tracks attachment tags subs chapters tracks-again attachment-again tags-again
subs-again chapters-again quicktime hidden scoped bare'''.split())
rejected = {name: 'plan' for name in 'mp3reject m4areject flacreject timecode telemetry ass fonts privateLanguage'.split()}
rejected.update(ogg='verify', mov_text='verify')
seen = set()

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

def sanitize(src, name, option='', markers=(), exploration=None):
    if name in seen:
        raise ValueError(name)
    seen.add(name)
    if name in verified:
        expected = 'expected_verified'
    elif name in rejected:
        expected = 'expected_rejected'
    elif exploration in ('unsupported', 'unqualified'):
        expected = exploration
    else:
        raise ValueError('Missing expectation: '+name)
    dst='clean-'+name+Path(src).suffix
    d=probe(src);before=json.dumps(d,ensure_ascii=False)
    Path(name+'.before.json').write_text(before)
    scopes = [d['format'], *d['streams'], *d['chapters']]
    tags = json.dumps([item.get('tags', {}) for item in scopes], ensure_ascii=False)
    row = dict(id=f'M{len(seen):02}', case=name, src=src, inputType=Path(src).suffix,
               expected=expected, expectedStage=rejected.get(name), actual='unexpected_failure', actualStage=None,
               bytesIn=os.stat(src).st_size, confirmed=[m for m in markers if m in tags],
               sourceEvidence=name+'.before.json', output=None, decoded=None,
               scope='source probe only', verdict='unexpected_failure')
    try:
        assert len(row['confirmed']) == len(markers), (name, markers)
        r=sp.run(['php',str(repo/'experiments/f09/cli.php'),option or 'clean',src,dst],capture_output=True,text=True)
        assert not list(Path('.').glob('.f09-*')), name
        if r.returncode:
            failure = re.fullmatch(r'Metadata sanitization failed: (\w+)\.', r.stderr.strip())
            assert failure and r.returncode == 1 and not r.stdout and not os.path.lexists(dst), name
            row.update(actual='rejected', actualStage=failure[1], scope='source probe; no publication or staging')
        else:
            j=json.loads(r.stdout)
            assert j['verified'] is True and j['status']=='published', name
            row.update(actual='verified',report=j,output=name+'.after.json')
            out=probe(dst)
            Path(row['output']).write_text(json.dumps(out,ensure_ascii=False))
            if option == 'title':
                assert out['format']['tags']['title'] == d['format']['tags']['title']
            else:
                for m in markers:
                    assert m.encode() not in Path(dst).read_bytes() and m not in json.dumps(out,ensure_ascii=False),(name,m)
            row['decoded']=[x for s in d['streams'] if (x:=digest(src,s))]
            assert row['decoded'] and row['decoded']==[x for s in out['streams'] if (x:=digest(dst,s))],name
            if any(s['codec_type']=='subtitle' for s in d['streams']):
                captions = [command('ffmpeg','-v','error','-i',p,'-map','0:s:0','-f','srt','-') for p in [src,dst]]
                assert captions[0] and captions[0]==captions[1]
                row['subtitleSha256']=hashlib.sha256(captions[0]).hexdigest()
            row.update(bytesOut=os.stat(dst).st_size,scope='fresh probes; listed literals; RGB/PCM; first subtitle SRT if present')
        if expected.startswith('expected_'):
            assert expected == 'expected_'+row['actual'] and row['actualStage']==row['expectedStage'], row
            row['verdict']=expected
        else:
            row['verdict']=expected
    finally:
        print(json.dumps(row,ensure_ascii=False),file=records,flush=True)
    print(name,row['verdict'],flush=True)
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

mux('qt.mov','-i','plain.mp4','-c','copy','-movflags','use_metadata_tags',
    '-metadata','com.apple.quicktime.location.ISO6709=+11.2222+033.4444/',
    '-metadata','make=MAKER09','-metadata','model=MODEL09','-metadata','custom.private=KEY09','-metadata','date=2011-12-13')
sanitize('qt.mov','quicktime',markers=['+11.2222+033.4444/','MAKER09','MODEL09','KEY09','2011-12-13'])
mux('hidden.mkv','-i','plain.mp4','-c','copy','-attach','telemetry.bin','-metadata:s:t','filename=.PRIVATE_FILE09',
    '-metadata:s:t','mimetype=application/octet-stream')
sanitize('hidden.mkv','hidden',markers=['.PRIVATE_FILE09'])
Path('chapter.txt').write_text(';FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=500\ntitle=CHAPTER09\nother=CHKEY09\n')
mux('scoped.mkv','-i','plain.mp4','-i','voice.flac','-i','s.srt','-i','chapter.txt','-map','0:v','-map','1:a','-map','2:s',
    '-c','copy','-map_chapters','3','-metadata','title=GLOBAL09','-metadata:s:v','title=VIDEO09',
    '-metadata:s:a','title=AUDIO09','-metadata:s:s','title=SUBTITLE09','-disposition:s','forced')
sanitize('scoped.mkv','scoped',markers=['GLOBAL09','VIDEO09','AUDIO09','SUBTITLE09','CHAPTER09','CHKEY09'])
mux('bare.wav',*audio,'-fflags','+bitexact','-map_metadata','-1')
assert not any(i.get('tags') for i in [probe('bare.wav')['format'],*probe('bare.wav')['streams']])
sanitize('bare.wav','bare')
mux('private.mkv','-i','scoped.mkv','-map','0','-c','copy','-metadata:s:a','language=eng-x-REVIEW-PRIVATE-12345678')
sanitize('private.mkv','privateLanguage',markers=['eng-x-REVIEW-PRIVATE-12345678'])
assert not (verified | rejected.keys()) - seen
