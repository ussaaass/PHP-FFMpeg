"""Synthetic sources only. Uses macOS say for offline speech."""
from pathlib import Path
import math, struct, subprocess as sp, sys, wave

root = Path(sys.argv[1]).resolve()
root.mkdir()

def ff(name,*args):
    sp.run(['ffmpeg','-nostdin','-v','error','-n',*args,name],cwd=root,check=True)

def synth(name,expr,*args):
    ff(name,'-f','lavfi','-i',expr,*args)

def tone(d=10,r=48000,f=440):
    return f'sine=r={r}:f={f}:d={d}'

step = tone()+r',volume=if(lt(t\,5)\,0.5\,1):eval=frame'
synth('step.wav',step)
synth('steady.wav',tone())
synth('dual.wav',step+',pan=stereo|c0=c0|c1=c0')
synth('range.wav',tone(8)+r',volume=if(lt(t\,4)\,0.09\,1):eval=frame')
for rate in (8000,16000,22050,32000,44100,48000,88200,96000,192000):
    synth(f'r{rate}.wav',tone(r=rate))
for ms in (10,50,100,200,399,400,401,500,1000,2000,2900,3000,3100,5000,10000,30000):
    synth(f'd{ms}.wav',tone(ms/1000))
for ms in (100,300,400,1000,3000,10000,60000,600000):
    synth(f's{ms}.flac',f'anullsrc=r=48000:cl=stereo:d={ms/1000}')
for layout in ['mono','5.1']:
    synth('sil'+layout+'.flac','anullsrc=r=48000:cl='+layout+':d=5')
for layout,n in [('stereo',2),('2.1',3),('3.0',3),('4.0',4),('quad',4),('5.1',6),('5.1(side)',6),('7.1',8)]:
    signal = '|'.join(f'0.05*sin(2*PI*{f}*t)' for f in [310,530,770,80,1090,1370,1510,1700][:n])
    synth(layout+'.wav',f'aevalsrc={signal}:c={layout}:s=48000:d=8','-c:a','pcm_s24le')
for name,expr in {'left':'0|0.1*sin(2*PI*640*t)','right':'0.1*sin(2*PI*640*t)|0',
                  'lfe':'0|0|0|0.1*sin(2*PI*80*t)|0|0',
                  'hit':r'0.08*sin(2*PI*500*t)+if(lt(mod(t\,1)\,0.001)\,0.8\,0)',
                  'isp':'1.2*sin(2*PI*12000*t+PI/4)',
                  'envelope':'0.09*sin(2*PI*218*t)*pow(sin(2*PI*2*t)\,2)',
                  'near':'0.99*sin(2*PI*440*t)'}.items():
    synth(name+'.wav','aevalsrc='+expr+':s=48000:d=8'+(':c=5.1' if name=='lfe' else ''),'-c:a','pcm_f32le')
for name,graph in {'low':'volume=0.1','tiny':'volume=0.00001','gain':'volume=0.01','hot':'volume=6',
                   'clip':'volume=12','fade':'afade=in:d=3,afade=out:st=7:d=3',
                   'front':'adelay=12000','back':'apad=pad_dur=12','middle':r'volume=0:enable=between(t\,2\,8)'}.items():
    synth(name+'.wav',tone()+','+graph,'-c:a','pcm_s16le' if name=='clip' else 'pcm_f32le')
for name,color,amp in [('noise','white',.00001),('white','white',.1),('pink','pink',.1)]:
    synth(name+'.wav',f'anoisesrc=color={color}:seed=42:amplitude={amp}:d=8:r=48000','-c:a','pcm_f32le')

sp.run(['say','-o',root/'voice.aiff','These recordings are synthetic. Can you hear a brief pause? We measure the quiet part first, and then compare the stronger voice in the second passage.'],check=True)
ff('voice.wav','-i','voice.aiff','-ar','48000','-map_metadata','-1')
# Original arpeggiated test phrase with a decaying bass and changing accents.
with wave.open(str(root/'music.wav'),'wb') as w:
    w.setparams((1,2,48000,0,'NONE',''))
    for j,note in enumerate([50,57,65,61,64,57,62,69,53,60,67,64,72,69,60,57,55,62,70,65,74,65,62,58,52,59,68,71,64,59,66,62]):
        f = 440*2**((note-69)/12)
        block = bytearray()
        for i in range(18000):
            t = i/48000
            v = math.sin(math.pi*t/.375)**.5*math.exp(-4*t)*(.12*math.sin(2*math.pi*f*t)+.06*math.sin(math.pi*f*t))
            block.extend(struct.pack('<h',int(32767*v*(1 if j%4 else 1.3))))
        w.writeframes(block)
ff('mix.wav','-i','voice.wav','-i','music.wav','-filter_complex','amix=weights=1 0.3')
for name,files in {'pair':['step.wav','r44100.wav'],'three':['step.wav','stereo.wav','5.1.wav'],
                   'silence':['silmono.flac','step.wav'],'gated':['step.wav','tiny.wav']}.items():
    args = [v for f in files for v in ('-i',f)]
    for i in range(len(files)): args += ['-map',str(i),f'-metadata:s:a:{i}','language='+['eng','jpn','fra'][i],f'-metadata:s:a:{i}',f'title=Track{i}']
    ff(name+'.mkv',*args,'-disposition:a:0','default','-disposition:a:1','forced+hearing_impaired','-c:a','flac')
(root/'text.srt').write_text('1\n00:00:01,000 --> 00:00:04,000\nSynthetic caption\n')
(root/'chapters.txt').write_text(';FFMETADATA1\ntitle=Test\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=5000\ntitle=One\n')
for name,v,a in [('av.mp4','libx264','aac'),('hevc.mp4','libx265','aac'),('av.mkv','libx264','aac'),('opus.mkv','libx264','libopus'),
                 ('av.webm','libvpx-vp9','libopus'),('subs.mkv','libx264','flac'),('chapter.mkv','libx264','flac'),
                 ('offset.mkv','libx264','flac'),('vfr.mp4','libx264','aac')]:
    args = ['-itsoffset','0.25'] if name.startswith('offset') else []
    args += ['-i','step.wav']
    if name=='subs.mkv': args += ['-i','text.srt','-c:s','srt']
    if name=='chapter.mkv': args += ['-i','chapters.txt','-map_chapters','2','-map_metadata','2']
    if name=='vfr.mp4': args += ['-vf',r'select=lt(t\,5)+mod(n\,2)','-fps_mode','vfr']
    synth(name,'testsrc2=s=96x64:r=10:d=10',*args,'-c:v',v,'-c:a',a)
synth('mute.mp4','testsrc2=s=96x64:r=10:d=5','-c:v','libx264')
(root/'broken.wav').write_bytes(b'broken')
(root/'truncated.mp4').write_bytes((root/'av.mp4').read_bytes()[:4096])
