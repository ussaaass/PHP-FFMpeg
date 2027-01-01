import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync, copyFileSync, readdirSync } from 'node:fs';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { resolve, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const root = resolve(process.argv[2]);
mkdirSync(root);
const example = fileURLToPath(new URL('../../examples/f10/', import.meta.url));
const save = (name, value) => writeFileSync(join(root, name + '.json'), JSON.stringify(value));
const hash = data => createHash('sha256').update(data).digest('hex');
const source = join(root, 'source.mp4');
// Nine visible frame bits; the last AAC access unit carries a distinct tail marker.
const bars = Array.from({ length: 9 }, (_, i) => `drawbox=x=${i*64}:y=0:w=64:h=64:t=fill:color=white:enable='mod(floor(n/${2**i}),2)'`);
const args = ['-v','error','-n','-f','lavfi','-i',`testsrc2=s=640x360:r=25:d=16,drawbox=y=0:h=64:t=fill:color=black,${bars.join(',')}`];
for (const hz of [440,880]) args.push('-f','lavfi','-i',`aevalsrc='if(gte(n,766976),0.7*sin(2*PI*3000*t),if(between(t,1,1.12)+between(t,8,8.12)+between(t,15,15.12),0.6,0.15)*sin(2*PI*${hz}*t))':s=48000:d=16`);
args.push('-map','0:v','-map','1:a','-map','2:a','-t','16','-c:v','libx264','-g','40','-c:a','aac','-b:a','128k',source);
save('ffmpeg', args);
execFileSync('ffmpeg', args);
const spec = JSON.parse(readFileSync(join(example,'authorized.json')));
copyFileSync(join(example,'sample.srt'), join(root,'sample.srt'));
function pack(name, tracks) {
  const dir = join(root,name);
  save(name+'-config', {...spec, authorizedAudio: tracks});
  const receipts = JSON.parse(execFileSync('php',[join(example,'pack.php'),source,dir+'-config.json',dir]));
  save(name+'-receipts', receipts);
  const read = file => readFileSync(join(dir,file),'utf8');
  const master = read('master.m3u8');
  assert.equal(master.match(/AUDIO="audio"/g).length, 2);
  assert.equal(master.match(/TYPE=AUDIO/g).length, tracks.length);
  const catalog = JSON.parse(read('media.json'));
  assert.deepEqual(catalog.audio.map(t=>t.lang),tracks.map(t=>t.language));
  assert.equal(catalog.timing.tracks.length,tracks.length);
  const objects = new Set();
  for (const id of ['v0','v1',...catalog.audio.map(t=>t.id)]) {
    assert.equal(master.split(`${id}.m3u8`).length,2);
    for (const file of read(`${id}.m3u8`).match(/[a-f0-9]{64}\.mp4/g)) {
      assert(!objects.has(file)); objects.add(file);
    }
  }
  assert.equal(objects.size,Object.keys(receipts).length);
  assert.equal(objects.size,readdirSync(dir).filter(f=>f.endsWith('.mp4')).length);
  for (const [id,receipt] of Object.entries(receipts)) {
    const file = hash(id)+'.mp4';
    assert(objects.has(file));
    const bytes = readFileSync(join(dir,file));
    assert.equal(bytes.length,receipt.lengthBytes);
    assert.equal(hash(bytes),receipt.sha256);
  }
  console.log(name,'objects',objects.size);
  return dir;
}
const both = pack('both',spec.authorizedAudio);
const restricted = pack('restricted',spec.authorizedAudio.slice(1));
assert(!readFileSync(join(restricted,'master.m3u8'),'utf8').includes('English'));
const browser = await chromium.launch({channel:'chrome',headless:true,args:['--autoplay-policy=no-user-gesture-required']});
console.log('Chrome',browser.version());

async function observe() {
  const video = document.querySelector('video'), ctx = new AudioContext({sampleRate:48000});
  const log = window.log = {events:[],frames:[],blocks:[],samples:[]};
  const mark = window.mark = name => log.events.push([performance.now(),video.currentTime,name,
    ...['status','picture','problem'].map(id=>document.getElementById(id).textContent)]);
  for (const name of ['playing','pause','waiting','seeking','seeked','error','ended']) video.addEventListener(name,()=>mark(name));
  for (const id of ['status','problem','picture']) new MutationObserver(()=>mark(id)).observe(document.getElementById(id),{childList:true});
  await ctx.audioWorklet.addModule(URL.createObjectURL(new Blob([`registerProcessor('pcm',class extends AudioWorkletProcessor {
    process([[x]]) {if(x){let n=0,s=0;for(let i=0;i<x.length;i++){s+=x[i]*x[i];if(i&&x[i-1]<0&&x[i]>=0)n++}
    if(s>.01)this.port.postMessage([currentFrame,n,s]);}return true;}})`],{type:'text/javascript'})));
  const tap = new AudioWorkletNode(ctx,'pcm'), source = ctx.createMediaElementSource(video), mute = ctx.createGain();
  mute.gain.value=0; source.connect(tap).connect(mute).connect(ctx.destination);
  tap.port.onmessage = e=>log.blocks.push([...e.data,video.currentTime]);
  const analyser=ctx.createAnalyser(); analyser.fftSize=1024; source.connect(analyser).connect(mute);
  const pcm=new Float32Array(1024), c=document.createElement('canvas').getContext('2d',{willReadFrequently:true});
  function frame(now,m) {
    c.drawImage(video,0,0,160,90); let number=0;
    for(let i=0;i<9;i++) if(c.getImageData(i*16+8,8,1,1).data[0]>128) number+=2**i;
    log.frames.push([now,m.mediaTime,number,m.width,video.currentTime]);
    video.requestVideoFrameCallback(frame);
  }
  video.requestVideoFrameCallback(frame);
  setInterval(()=>{
    analyser.getFloatTimeDomainData(pcm); let n=0;
    for(let i=1;i<pcm.length;i++) if(pcm[i-1]<0&&pcm[i]>=0)n++;
    const rms=Math.sqrt(pcm.reduce((s,x)=>s+x*x,0)/pcm.length);
    log.samples.push([performance.now(),video.currentTime,n*ctx.sampleRate/pcm.length,
      video.textTracks[0]?.activeCues?.[0]?.text??null,video.paused,rms]);
  },10);
}

async function run(name, dir, query='') {
  const requests=[], errors=[];
  let rejected=false;
  const server=createServer((req,res)=>{
    const file=new URL(req.url,'http://localhost').pathname.slice(1)||'index.html';
    const type={html:'text/html',mjs:'text/javascript',js:'text/javascript',json:'application/json',m3u8:'application/vnd.apple.mpegurl',mp4:'video/mp4',vtt:'text/vtt'}[file.split('.').pop()];
    let status=type && /^[a-z0-9]+\.[a-z0-9]+$/.test(file) && readdirSync(dir).includes(file)?200:404;
    if(!rejected && ((name==='temporary'&&file.endsWith('.mp4'))||(name==='fatal'&&file==='master.m3u8'))) {
      rejected=true; status=name==='temporary'?503:404;
    }
    const data=status===200?readFileSync(join(dir,file)):Buffer.alloc(0);
    requests.push([Date.now(),file,status,data.length]);
    res.writeHead(status,{'Content-Type':type||'text/plain','Cache-Control':'no-store'});res.end(data);
  });
  server.listen(0,'127.0.0.1');await once(server,'listening');
  const port=server.address().port;
  const page=await browser.newPage();
  page.on('pageerror',e=>errors.push(String(e)));
  const at=t=>page.waitForFunction(t=>document.querySelector('video').currentTime>=t,t,{timeout:35000});
  const select=(id,value)=>page.selectOption('#'+id,String(value));
  const act=code=>page.evaluate(code);
  try {
    await page.goto(`http://127.0.0.1:${port}/${query}`);
    await act(observe);
    await page.click('#start');
    if(name==='fatal') {
      await page.waitForFunction(()=>document.querySelector('#status').textContent==='Stopped');
      const count=requests.length;
      await page.waitForTimeout(1200);
      assert.equal(requests.length,count);
      assert(await act(()=>document.querySelector('video').paused && !!document.querySelector('#problem').textContent));
      await page.click('#start');
    }
    if(name==='quality') await select('quality',0);
    await at(1);
    if(name==='quality') {
      await at(2); await select('audio',1);
      await at(3); await select('captions','captions');
      await at(4.25); await select('quality',1);
      await at(9.4); await select('quality',0);
      await at(13); await select('captions','');
      await at(14); await select('quality',-1);
    } else if(name==='controls') {
      await at(2); await select('audio',0);
      await at(4); await select('audio',1);
      await at(6); await act(()=>document.querySelector('video').pause());
      const paused=await act(()=>document.querySelector('video').currentTime);
      await page.waitForTimeout(600);
      assert(await page.evaluate(t=>{const v=document.querySelector('video');return v.paused&&v.currentTime===t},paused));
      await act(()=>document.querySelector('video').play());
      await at(6.6); await act(()=>{document.querySelector('video').currentTime=10});
      await at(11.4); await act(()=>{document.querySelector('video').currentTime=7});
      await at(8);
    }
    await page.waitForFunction(()=>document.querySelector('video').ended,null,{timeout:35000});
    const log=await act(()=>window.log);
    assert.deepEqual(errors,[]);
    check(name,log,requests);
  } finally {
    save(name,{port,version:browser.version(),requests,errors,...await act(()=>window.log)});
    await page.close();server.close();await once(server,'close');console.log(name,'closed',port);
  }
}

function check(name,{frames,events,blocks,samples},requests) {
  const tone=(from,to,hz)=>{
    const a=samples.filter(([,t,,,paused])=>!paused&&t>from&&t<to);
    assert(a.length>10&&a.every(s=>Math.abs(s[2]-hz)<60),`tone ${from}-${to} ${hz}`);
  };
  assert(events.some(e=>e[2]==='ended'));
  assert.equal(frames.at(-1)[2],399);
  assert(blocks.slice(-8).reduce((n,b)=>n+b[1],0)>=58,'tail');
  assert(frames.every(([,pts,n])=>Math.abs(pts-n/25)<0.041),'frame clock');
  tone(1,1.8,['controls','restricted'].includes(name)?880:440);
  if(name==='quality') {
    tone(3.2,15.8,880);
    assert.equal(frames.length,400);
    assert(frames.every(([now,t,n],i)=>i===n&&(!i||now-frames[i-1][0]<=200&&t-frames[i-1][1]<=0.2)));
    assert(blocks.every(([n],i)=>!i||n-blocks[i-1][0]===128));
    assert(frames.some(f=>f[3]===640)&&frames.at(-1)[3]===320);
    assert(events.some(e=>e[4].includes('Switching'))&&events.at(-1)[4].includes('Mode: Auto'));
    assert(samples.filter(s=>s[1]>4&&s[1]<12).every(s=>s[3]==='Shared audio'));
    assert(samples.filter(s=>s[1]>14).every(s=>s[3]===null));
    assert(!events.some(e=>e[2]==='waiting'&&e[1]>0));
  }
  if(name==='controls') {
    tone(3,3.9,440);tone(5,5.9,880);tone(7.5,9,880);tone(10.5,11.3,880);
    for(const target of [10,7]) assert(events.some(e=>e[2]==='seeked'&&Math.abs(e[1]-target)<0.1));
  }
  if(name==='restricted') assert(!requests.some(r=>r[1]==='a1.m3u8'));
  if(name==='temporary'||name==='fatal') {
    const bad=requests.filter(r=>name==='temporary'?r[1].endsWith('.mp4')&&r[2]===503:r[1]==='master.m3u8'&&r[2]===404);
    assert.equal(bad.length,1);
    assert(requests.some(r=>r[0]>bad[0][0]&&r[1]===bad[0][1]&&r[2]===200));
    assert(events.some(e=>e[5].includes('networkError')));
  }
  if(name==='quality'||name==='controls') {
    for(const t of [1,8,15]) {
      const marker=samples.find(s=>Math.abs(s[1]-t)<0.2&&s[5]>0.2);
      const frame=frames.find(f=>f[2]===25*t);
      assert(marker&&frame&&Math.abs(marker[1]-frame[1])<=0.1,`sync at ${t}`);
      console.log(name,'marker',t,'delta ms',Math.round((marker[1]-frame[1])*1000));
    }
  }
  console.log(name,'PASS',frames.length,blocks.length);
}

try {
  for(const [name,dir,query] of [['quality',both],['controls',both,'?lang=ja'],['missing',both,'?lang=fr'],
    ['restricted',restricted,'?lang=en'],['temporary',both],['fatal',both]]) {
    try { await run(name,dir,query); } catch(error) { console.error(name,error);process.exitCode=1; }
  }
} finally { await browser.close(); }
