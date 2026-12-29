from pathlib import Path
import sys, subprocess
root = Path(sys.argv[1]).resolve()
root.mkdir()
(root/'c.txt').write_text(';FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=1000\ntitle=F09_C\n')
(root/'s.srt').write_text('1\n00:00:00,000 --> 00:00:01,000\nF09\n')
(root/'marker.bin').write_bytes(b'F09_ATTACHMENT')
for name,seconds in [('10',9.1),('100',91),('1024',930),('tracks',10),('subs',10),('chapters',10),('attachment',10),('tags',10)]:
    opts=['-f','lavfi','-i',f'testsrc2=size=96x64:r=2:d={seconds}', '-f','lavfi','-i',f'anullsrc=r=192000:cl=stereo:d={seconds}']
    if name=='subs': opts+=['-i',str(root/'s.srt')]
    if name=='chapters': opts+=['-i',str(root/'c.txt'),'-map_chapters','2']
    opts+=['-map','0','-map','1','-c:v','libx264','-preset','ultrafast','-c:a','pcm_s24le','-metadata','title=F09_FORMAT']
    if name=='subs': opts+=['-map','2','-c:s','copy']
    if name=='tracks': opts+=['-map','1','-metadata:s:a:0','language=jpn','-metadata:s:a:1','language=eng']
    if name=='attachment': opts+=['-attach',str(root/'marker.bin'),'-metadata:s:t','mimetype=application/octet-stream']
    if name=='tags':
        for i in range(500): opts+=['-metadata',f'private{i}=F09_{i}_'+('a'*100)]
    subprocess.run(['ffmpeg','-nostdin','-v','error','-n',*opts,str(root/f'input-{name}.mkv')],check=True)
