import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright-core';

const root = mkdtempSync(join(tmpdir(), 'subtitles-'));
let browser;
try {
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=15:d=6', '-c:v', 'libx264',
    '-g', '30', '-bf', '0', '-sc_threshold', '0', '-f', 'hls', '-hls_segment_type', 'fmp4', '-hls_time', '2', 'clip.m3u8'], { cwd: root });
  const tracks = JSON.parse(execFileSync('php', ['-r', String.raw`require "../vendor/autoload.php";
    $converter = new FFMpeg\Subtitle\SubtitleConverter();
    echo json_encode([
      $converter->convert("1\n00:00:01,250 --> 00:00:02,750\n跨段字幕", 'srt', 'zh', 'zh-Hans', '中文', 6000, 250, true),
      $converter->convert("WEBVTT\n\n00:02.500 --> 00:04.500\n[Door closes]", 'webvtt', 'en', 'en', 'English SDH', 6000, -500, false, true)
    ]);`]));
  const executablePath = [process.env.CHROME_PATH, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome', '/usr/bin/chromium'].find(path => path && existsSync(path));
  browser = await chromium.launch({ executablePath });
  const page = await browser.newPage();
  page.setDefaultTimeout(8000);
  await page.route('https://fixture.test/**', route => {
    const name = new URL(route.request().url()).pathname.slice(1);
    if (!name) return route.fulfill({ contentType: 'text/html', body: '<video muted></video>' });
    if (!/^(clip\.m3u8|init\.mp4|clip\d+\.m4s)$/.test(name)) return route.abort();
    return route.fulfill({ body: readFileSync(join(root, name)) });
  });
  await page.goto('https://fixture.test/');
  await page.addScriptTag({ path: 'node_modules/hls.js/dist/hls.min.js' });
  await page.evaluate(async ({ source, tracks }) => {
    const url = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
    const { attachSubtitles } = await import(url);
    URL.revokeObjectURL(url);
    const video = document.querySelector('video');
    const hls = new Hls();
    hls.attachMedia(video);
    hls.loadSource('/clip.m3u8');
    const metadata = tracks.map(result => result.track);
    const state = window.state = { hls, video, metadata, calls: [], attachSubtitles };
    state.binding = attachSubtitles(video, metadata, async (id, signal) => {
      state.calls.push(id);
      if (state.denied) throw Error('private URL');
      if (state.invalid) return 'WEBVTT\n\ninvalid';
      if (state.delay) {
        state.signal = signal;
        await new Promise(resolve => { state.resume = resolve; });
      }
      return tracks.find(result => result.track.id === id).webvtt;
    });
  }, { source: readFileSync('dist/index.js', 'utf8'), tracks });
  await page.waitForFunction(() => state.video.readyState >= 2 && state.video.buffered.end(0) >= 5);
  assert.deepEqual(await page.evaluate(() => [state.calls.length, state.hls.levels[0].details.fragments.length]), [0, 3]);
  const select = id => page.evaluate(id => state.binding.select(id), id);
  const seek = async (time, text) => {
    await page.evaluate(t => { state.video.currentTime = t; }, time);
    await page.waitForFunction(expected => !state.video.seeking && (state.video.textTracks[0].activeCues?.[0]?.text ?? '') === expected, text);
  };
  await assert.rejects(page.evaluate(() => state.attachSubtitles(state.video, [...state.metadata, state.metadata[0]], async () => '')), /Invalid subtitle track/);
  await select('zh');
  assert.deepEqual(await page.evaluate(() => [state.metadata[0].forced, state.video.textTracks[0].language, state.video.textTracks[0].kind]), [true, 'zh-Hans', 'subtitles']);
  await seek(1.4, '');
  await seek(1.9, '跨段字幕');
  await page.evaluate(() => state.video.play());
  await page.waitForFunction(() => state.video.currentTime > 2.1);
  assert.equal(await page.evaluate(() => { state.video.pause(); return state.video.textTracks[0].activeCues[0].text; }), '跨段字幕');
  await select('en');
  await seek(2.5, '[Door closes]');
  assert.deepEqual(await page.evaluate(() => [state.video.textTracks.length, state.video.textTracks[0].kind]), [1, 'captions']);
  await seek(4.1, '');
  await select(null);
  assert.equal(await page.evaluate(() => state.video.textTracks.length), 0);
  await assert.rejects(select('../unknown'), /Unknown subtitle/);
  await page.evaluate(() => { state.denied = true; });
  await assert.rejects(select('en'), /Subtitle load failed/);
  await page.evaluate(() => { state.denied = false; state.invalid = true; });
  await assert.rejects(select('en'), /Subtitle load failed/);
  await page.evaluate(() => { state.invalid = false; state.delay = true; state.pending = state.binding.select('zh'); });
  await page.evaluate(() => { state.delay = false; });
  await select('en');
  await page.evaluate(async () => { await state.pending; state.resume(); });
  assert.deepEqual(await page.evaluate(() => [state.signal.aborted, state.video.textTracks.length, state.video.textTracks[0].language]), [true, 1, 'en']);
  await page.evaluate(() => { state.binding.dispose(); state.binding.dispose(); });
  await assert.rejects(select('en'), /disposed/);
  assert.deepEqual(await page.evaluate(() => [state.video.textTracks.length, state.video.error]), [0, null]);
  console.log('External subtitles: PHP to Chrome, spanning HLS cues, forced/SDH, switching, denial, stale responses and disposal passed');
} finally {
  await browser?.close();
  rmSync(root, { recursive: true, force: true });
}
