import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
import { buildFixtures } from './ump-clear-fixtures.mjs';

const root = mkdtempSync(join(tmpdir(), 'vod-sdk-'));
try {
  const { indexes } = buildFixtures(root);
  const input = JSON.stringify(indexes.get('single'));
  if (process.argv.includes('--timeline')) {
    const compare = fileURLToPath(new URL('./vod-timeline.php', import.meta.url));
    console.log(execFileSync('php', [compare], { input, cwd: root, encoding: 'utf8' }).trim());
  } else checkLayouts(input, root, indexes.get('single').tracks);
} finally { rmSync(root, { recursive: true, force: true }); }

function checkLayouts(input, root, tracks) {
  const script = fileURLToPath(new URL('./vod-sdk.php', import.meta.url));
  const reader = fileURLToPath(new URL('./vod-read.php', import.meta.url));
  for (const layout of ['single', 'separate', 'grouped', 'bytes']) {
    for (const joinInit of [true, false]) {
      const result = JSON.parse(execFileSync('php', [script, layout, String(+joinInit)], { input, cwd: root }));
      const restored = JSON.parse(execFileSync('php', [reader], { input: JSON.stringify(result.index) }));
      const { all, audio } = result;
      assert.deepEqual(restored, JSON.parse(JSON.stringify({ all, audio }).replaceAll('?epoch=2', '?epoch=3')));
      const stream = JSON.parse(execFileSync('php', [script, layout, String(+joinInit), 'stream'], { input, cwd: root }));
      assert.deepEqual(stream, result);
      const native = JSON.parse(execFileSync('php', [script, layout, String(+joinInit)], {
        input: JSON.stringify({ ...JSON.parse(input), nativeTiming: true }), cwd: root }));
      assert.deepEqual(native, result);
      assert.equal(result.index.joinInit, joinInit);
      assert.equal(result.index.layout, layout);
      assert.equal(result.index.profile, 'clear');
      assert.doesNotMatch(result.audio.master, /RESOLUTION|avc1|hvc1/);
      assert.match(result.all.master, /hvc1.*mp4a/);
      assert.equal(result.all.master.match(/#EXT-X-MEDIA:/g).length, 2);
      for (const expected of tracks) {
        const track = result.index.tracks[expected.trackId];
        assert.equal(track.durationTicks, expected.durationTicks);
        assert.equal(track.segments.length, expected.segments.length);
        assert.deepEqual(track.segments.map(s => s.durationTicks), expected.segments.map(s => s.durationTicks));
        const list = result.all.media[expected.trackId] ?? result.audio.media[expected.trackId];
        assert.match(list, /#EXT-X-ENDLIST\n$/);
        assert.match(list, /#EXT-X-MEDIA-SEQUENCE:65536\n/);
        assert.match(list, /\?epoch=2/);
        assert.equal(track.init.objectId === track.segments[0].objectId, joinInit);
        const groups = new Set(track.segments.map(s => s.objectId));
        if (layout === 'single') assert.equal(groups.size, 1);
        if (layout === 'separate') assert.equal(groups.size, track.segments.length);
        if (layout === 'grouped') assert.equal(groups.size, Math.ceil(track.segments.length / 2));
        for (const unit of [track.init, ...track.segments]) {
          const size = result.index.objects[unit.objectId];
          if (layout === 'bytes' && size > result.index.limit) assert.equal(size, unit.lengthBytes);
          if (size > unit.lengthBytes) assert.ok(list.includes(`${unit.lengthBytes}@${unit.offsetBytes}`));
        }
      }
      console.log(layout, joinInit, Object.keys(result.index.objects).length, 'objects checked');
    }
  }
}
