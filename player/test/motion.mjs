import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright-core';

const root = mkdtempSync(join(tmpdir(), 'motion-'));
let browser;
try {
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=15:d=5', '-c:v', 'libx264', join(root, 'clip.mp4')]);
  execFileSync('php', ['-r', `require "../vendor/autoload.php";
    $covers = (new FFMpeg\\Preview\\CoverSelector)->generate($argv[1], $argv[2], limit: 1);
    (new FFMpeg\\Preview\\MotionPreview)->generate($argv[1], $argv[3], array_column($covers, 'timeMs'));`,
    join(root, 'clip.mp4'), join(root, 'covers'), join(root, 'out')]);
  const executablePath = [process.env.CHROME_PATH, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome', '/usr/bin/chromium'].find(path => path && existsSync(path));
  browser = await chromium.launch({ executablePath });
  const page = await browser.newPage({ hasTouch: true });
  await page.setContent('<style>body{margin:0}a{display:block;width:320px;height:180px;background:red}</style><a href="#"><video></video></a>');
  await page.evaluate(async ({ source, bytes }) => {
    const url = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
    const { attachMotionPreview } = await import(url);
    URL.revokeObjectURL(url);
    const host = document.querySelector('a');
    const video = document.querySelector('video');
    const state = window.state = { video, calls: 0, errors: 0 };
    host.addEventListener('motionpreviewerror', () => state.errors++);
    state.dispose = attachMotionPreview(host, video, async signal => {
      state.calls++;
      state.signal = signal;
      if (state.denied) throw Error('Denied');
      if (state.delay) await new Promise(resolve => { state.resume = resolve; });
      return new Blob([Uint8Array.from(atob(bytes), c => c.charCodeAt(0))], { type: 'video/mp4' });
    });
  }, { source: readFileSync('dist/index.js', 'utf8'), bytes: readFileSync(join(root, 'out/preview.mp4'), 'base64') });
  const enter = () => page.mouse.move(100, 40);
  const leave = () => page.mouse.move(400, 200);
  const still = () => page.evaluate(() => state.video.hidden && !state.video.hasAttribute('src') && state.video.paused);
  await page.touchscreen.tap(40, 40);
  assert.equal(await page.evaluate(() => state.calls), 0);
  await leave();
  await enter();
  await page.waitForFunction(() => !state.video.hidden && state.video.currentTime > 0.1);
  assert.deepEqual(await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d');
    ctx.drawImage(state.video, 0, 0, 16, 9);
    const colors = new Set(ctx.getImageData(0, 0, 16, 9).data);
    return [state.video.muted, state.video.playsInline, colors.size > 10];
  }), [true, true, true]);
  await leave();
  assert.ok(await still());
  await page.evaluate(() => { state.video.play = () => Promise.reject(new DOMException('Blocked', 'NotAllowedError')); });
  await enter();
  await page.waitForFunction(() => state.errors === 1);
  assert.ok(await still());
  await leave();
  await page.evaluate(() => { delete state.video.play; state.denied = true; });
  await enter();
  await page.waitForFunction(() => state.errors === 2);
  assert.ok(await still());
  await leave();
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await enter();
  assert.equal(await page.evaluate(() => state.calls), 3);
  await leave();
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.evaluate(() => { state.denied = false; state.delay = true; });
  await enter();
  await page.waitForFunction(() => state.resume);
  await leave();
  assert.ok(await page.evaluate(() => { state.resume(); return state.signal.aborted; }));
  assert.ok(await still());
  await page.evaluate(() => state.dispose());
  await enter();
  assert.equal(await page.evaluate(() => state.calls), 4);
  console.log('Motion: F06 to MP4, playback pixels, touch, autoplay denial, authorization, reduced motion and disposal passed');
} finally {
  await browser?.close();
  rmSync(root, { recursive: true, force: true });
}
