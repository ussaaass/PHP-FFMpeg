import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright-core';

const root = mkdtempSync(join(tmpdir(), 'storyboard-'));
let browser;
try {
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', 'color=red:s=160x90:r=5:d=23', '-vf',
    "drawbox=color=green:t=fill:enable='gte(t,5)',drawbox=color=blue:t=fill:enable='gte(t,20)'", '-c:v', 'mpeg4', join(root, 'clip.mp4')]);
  execFileSync('php', ['-r', 'require "../vendor/autoload.php"; (new FFMpeg\\Preview\\Storyboard)->generate($argv[1], $argv[2]);',
    join(root, 'clip.mp4'), join(root, 'out')]);
  const index = JSON.parse(readFileSync(join(root, 'out/index.json')));
  const sheets = Object.fromEntries(index.cues.map(({ sheet }) => [sheet, readFileSync(join(root, 'out', sheet), 'base64')]));
  const executablePath = [process.env.CHROME_PATH, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome', '/usr/bin/chromium'].find(path => path && existsSync(path));
  browser = await chromium.launch({ executablePath });
  const page = await browser.newPage({ hasTouch: true });
  await page.setContent('<style>body{margin:0}div{width:230px;height:30px;touch-action:none}</style><div></div><canvas></canvas>');
  await page.evaluate(async source => {
    const url = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
    try { window.attach = (await import(url)).attachStoryboard; }
    finally { URL.revokeObjectURL(url); }
  }, readFileSync('dist/index.js', 'utf8'));
  await assert.rejects(page.evaluate(index => {
    index.cues[0].sheet = '../private.jpg';
    window.attach(document.querySelector('div'), document.querySelector('canvas'), index, async () => {});
  }, index), /Invalid storyboard cue/);
  await page.evaluate(({ index, sheets }) => {
    const bar = document.querySelector('div');
    const canvas = document.querySelector('canvas');
    const state = window.state = { calls: [], errors: 0, canvas, pixel: () => [...canvas.getContext('2d').getImageData(80, 45, 1, 1).data] };
    bar.addEventListener('storyboarderror', () => state.errors++);
    state.dispose = window.attach(bar, canvas, index, async name => {
      state.calls.push(name);
      if (state.deny) throw Error('Denied');
      if (state.delay) await new Promise(resolve => { state.resume = resolve; });
      return new Blob([Uint8Array.from(atob(sheets[name]), c => c.charCodeAt(0))]);
    }, 1);
  }, { index, sheets });
  const visible = channel => page.waitForFunction(c => !state.canvas.hidden && state.pixel()[c] > 100, channel, { timeout: 3000 });
  await page.mouse.move(1, 10);
  await visible(0);
  await page.mouse.move(50, 10);
  await visible(1);
  await page.mouse.move(200, 10);
  await visible(2);
  await page.mouse.move(1, 10);
  await visible(0);
  assert.deepEqual(await page.evaluate(() => state.calls), ['sheet-00001.jpg', 'sheet-00002.jpg', 'sheet-00001.jpg']);
  await page.evaluate(() => { state.delay = true; });
  await page.mouse.move(220, 10);
  await page.waitForFunction(() => state.resume);
  await page.mouse.move(1, 10);
  await page.evaluate(() => { state.delay = false; state.resume(); state.deny = true; });
  await visible(0);
  await page.mouse.move(220, 10);
  await page.waitForFunction(() => state.errors === 1 && state.canvas.hidden);
  await page.evaluate(() => { state.deny = false; });
  const session = await page.context().newCDPSession(page);
  const touch = (type, x) => session.send('Input.dispatchTouchEvent', { type, touchPoints: x ? [{ x, y: 10 }] : [] });
  await touch('touchStart', 10);
  await visible(0);
  await touch('touchMove', 229);
  await visible(2);
  await touch('touchEnd');
  await page.waitForFunction(() => state.canvas.hidden);
  const calls = await page.evaluate(() => { state.dispose(); return state.calls.length; });
  await page.mouse.move(60, 10);
  assert.deepEqual(await page.evaluate(() => [state.calls.length, state.canvas.hidden, state.pixel()[3]]), [calls, true, 0]);
  console.log('Storyboard: PHP to Chrome, cue pixels, eviction, stale response, denial, touch and disposal passed');
} finally {
  await browser?.close();
  rmSync(root, { recursive: true, force: true });
}
