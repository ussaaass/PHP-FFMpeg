"""Deterministic test signals. No external footage, fonts or audio."""
from pathlib import Path
from fractions import Fraction
import hashlib, json, subprocess as sp, sys, array

W,H=96,48
digits=['75557','26227','71747','71717','55711','74717','74757','71111','75757','75717']
def frame(n,still=False):
    y=bytearray([32])*(W*H)
    code=(n<<6)|(n%61)
    for b in range(22):
        if code>>b&1:
            for j in range(12): y[j*W+4*b:j*W+4*b+4]=b'\xeb'*4
    for k,d in enumerate(f'{n:05}'):
        for j,line in enumerate(digits[int(d)]):
            for i in range(3):
                if int(line)>>(2-i)&1:
                    for l in range(3):
                        p=(16+j*3+l)*W+15*k+3*i
                        y[p:p+3]=b'\xda'*3
    x=0 if still else n%84
    for j in range(36,46): y[j*W+x:j*W+x+10]=b'\xad'*10
    return y+bytes([128])*(W*H//2)

def marker(y):
    code=sum((sum(y[j*W+b*4+i] for j in (3,7) for i in (1,2))>512)<<b for b in range(22))
    n=code>>6
    assert n%61==code%64,(n,code)
    return n

def ff(*args): return sp.check_output(['ffmpeg','-nostdin','-v','error','-n',*args])
def sha(p):
    with p.open('rb') as f: return hashlib.file_digest(f,'sha256').hexdigest()

def make(root,name,seconds=6,fps='25',g=25,b=3,tracks=(0,),rate=48000,pcm=False,extra='',vf='',length=None,still=False):
    path=root/(name+'.mkv')
    args=['ffmpeg','-v','error','-n','-f','rawvideo','-pix_fmt','yuv420p','-s',f'{W}x{H}','-r',fps,'-i','-']
    for i,offset in enumerate(tracks):
        opts={'gap':",aselect='not(between(t,2,2.25))'",'overlap':",asetpts='PTS-if(gte(T,2),0.012/TB,0)'"}
        # Distinct three-sample signatures across every 100 ms edge.
        a='0' if name=='silent' else f'0.{7-i}*eq(mod(n,{rate//10}),0)-0.4*eq(mod(n,{rate//10}),1)+0.2*eq(mod(n,{rate//10}),{rate//10-1})'
        args+=['-itsoffset',str(offset),'-f','lavfi','-i',f"aevalsrc='{a}':s={rate}:d={length or seconds}"+opts.get(name,'')]
    args+=['-map','0:0']
    for i in range(len(tracks)): args+=['-map',f'{i+1}:0',f'-metadata:s:a:{i}','language='+('eng' if not i else 'fra'),f'-disposition:a:{i}','default' if not i else 'forced']
    if vf: args+=['-vf',vf,'-fps_mode','passthrough','-enc_time_base:v','1:1000']
    args+=['-c:v','libx264','-threads:v','1','-crf','15','-bf',str(b),'-g',str(g),'-x264-params','scenecut=0:b-adapt=0'+extra]
    if tracks: args+=['-c:a','pcm_s16le'] if pcm else ['-c:a','flac','-sample_fmt','s16','-frame_size',str(rate//10)]
    args+=['-avoid_negative_ts','disabled',str(path)]
    count=int(seconds*Fraction(fps))
    with sp.Popen(args,stdin=sp.PIPE) as proc:
        for n in range(count): proc.stdin.write(frame(n,still))
        proc.stdin.close();assert proc.wait()==0
    with (root/'generate.ndjson').open('a') as out: print(json.dumps(dict(name=name,count=count,args=args,sha256=sha(path))),file=out)

if __name__=='__main__':
    root=Path(sys.argv[1]);root.mkdir()
    for tool in ('ffmpeg','ffprobe'):(root/(tool+'.txt')).write_bytes(sp.check_output([tool,'-version']))
    if 'long' in sys.argv:
        for s in (10,60,600,3600):make(root,'b'+str(s),s,'10',10)
    else:
        make(root,'base');make(root,'intra',g=1);make(root,'longgop',g=150);make(root,'open',extra=':open-gop=1')
        for name,rate in [('24','24'),('23976','24000/1001'),('2997','30000/1001'),('5994','60000/1001')]:make(root,name,fps=rate)
        make(root,'alternate',vf="settb=1/1000,setpts='PTS+10*mod(N,2)'")
        make(root,'switch',vf="settb=1/1000,setpts='PTS+20*max(N-75,0)'")
        make(root,'still',still=True,vf="settb=1/1000,setpts='PTS+1000*gte(N,50)'")
        make(root,'pcm',pcm=True,rate=44100);make(root,'late',tracks=(.25,));make(root,'early',vf='settb=1/1000,setpts=PTS+250')
        make(root,'multi',tracks=(0,.25));make(root,'video',tracks=());make(root,'short',length=3);make(root,'silent')
        make(root,'positive',tracks=(1,),vf='settb=1/1000,setpts=PTS+1000');make(root,'gap',pcm=True);make(root,'overlap',pcm=True)
        make(root,'sar',vf='setsar=4/3,setparams=color_primaries=bt709:color_trc=bt709:colorspace=bt709')
