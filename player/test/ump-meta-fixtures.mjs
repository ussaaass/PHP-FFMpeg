import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// Synthetic size model only. No encoded bytes, credentials or protection fields.
export function makeIndex(count, groupSize, idWidth) {
  const layout = groupSize === 1 ? 'separate' : groupSize === count ? 'single' : 'grouped';
  const facts = { layout, versionId: `simulation-${count}-${groupSize}`, tracks: [], variants: [], objects: [] };
  let seed = 123;
  const rates = [1200, 3500, 8400, 900, 2400, 6000, 96, 128, 192];
  for (const [i, kbps] of rates.entries()) {
    const audio = i >= 6;
    const trackId = `t${i}`;
    const codec = audio ? 'mp4a.40.2' : i < 3 ? 'avc1.640028' : 'hvc1.1.6.L120.90';
    const timescale = audio ? 48000 : 90000;
    const step = timescale * 16 / 5;
    let object;
    const unit = (type, lengthBytes, next) => {
      if (next) {
        object = { objectId: `o${facts.objects.length}`.padEnd(idWidth, 'x'), lengthBytes: 0 };
        facts.objects.push(object);
      }
      const offsetBytes = object.lengthBytes;
      object.lengthBytes += lengthBytes;
      return { type, objectId: object.objectId, offsetBytes, lengthBytes, encrypted: false };
    };
    const init = unit('init', audio ? 765 : 1040, true);
    const segments = Array.from({ length: count }, (_, sequence) => {
      seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
      const length = Math.round(kbps * 400 * (0.75 + 0.5 * seed / 2 ** 32));
      const next = layout === 'separate' || (sequence > 0 && sequence % groupSize === 0);
      return { ...unit('media', length, next), sequence, startTicks: sequence * step,
        packetTicks: step, playlistTicks: step };
    });
    const track = { trackId, kind: audio ? 'audio' : 'video', codec, timescale, durationTicks: count * step, init, segments };
    if (audio) {
      Object.assign(track, { sampleRate: timescale, primingSamples: 0, trimSource: 'synthetic-control',
        groupId: 'a', language: ['zh', 'en', 'ja'][i - 6], name: trackId, default: i === 6 });
    } else {
      facts.variants.push({ videoTrackId: trackId, audioGroupId: 'a', codecs: `${codec},mp4a.40.2`,
        bandwidth: kbps * 1000, resolution: ['854x480', '1280x720', '1920x1080'][i % 3] });
    }
    facts.tracks.push(track);
  }
  const script = fileURLToPath(new URL('./ump-media-index.php', import.meta.url));
  const bytes = execFileSync('php', ['-d', 'memory_limit=512M', script], {
    input: JSON.stringify({ facts }), maxBuffer: 32 * 1024 * 1024,
  });
  const index = JSON.parse(bytes);
  if (layout === 'single' && count === 2250) assert.ok(index.tracks[2].segments.at(-1).offsetBytes > 2 ** 32);
  return index;
}

export function representations(index) {
  const sizes = new Map(index.objects.map(o => [o.objectId, o.lengthBytes]));
  const lengths = [];
  const tracks = index.tracks.map(track => {
    const groups = [];
    for (const u of [track.init, ...track.segments]) {
      if (groups.at(-1)?.[0] !== u.objectId) groups.push([u.objectId, sizes.get(u.objectId), 0]);
      groups.at(-1)[2]++;
      assert.ok(u.lengthBytes > 0 && u.lengthBytes <= 0xffffffff);
      lengths.push(u.lengthBytes);
    }
    return { trackId: track.trackId, first: track.segments[0].sequence, groups, timescale: track.timescale,
      durationTicks: track.durationTicks, primingSamples: track.primingSamples, paddingSamples: track.paddingSamples };
  });
  const mapping = { versionId: index.versionId, tracks };
  const header = Buffer.from(JSON.stringify(mapping));
  const binary = Buffer.alloc(4 + header.length + 4 * lengths.length);
  binary.writeUInt32LE(header.length);
  header.copy(binary, 4);
  lengths.forEach((n, i) => binary.writeUInt32LE(n, 4 + header.length + 4 * i));
  return { full: Buffer.from(JSON.stringify(index)), compact: Buffer.from(JSON.stringify({ ...mapping, lengths })), binary };
}

// Shared by Node's exhaustive readback and the isolated Chrome worker.
export function decode(bytes, format, version) {
  const decoder = new TextDecoder('utf-8', { fatal: true });
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const binary = format === 'binary';
  const end = binary ? 4 + view.getUint32(0, true) : bytes.length;
  if (end > bytes.length) throw Error('header');
  const data = JSON.parse(decoder.decode(bytes.subarray(binary ? 4 : 0, end)));
  if (data.versionId !== version) throw Error('version');
  const timing = t => ({ timescale: t.timescale, durationTicks: t.durationTicks,
    primingSamples: t.primingSamples, paddingSamples: t.paddingSamples });
  if (format === 'full') return data.tracks.map(t => ({ id: t.trackId, first: t.segments[0].sequence,
    ...timing(t), units: [t.init, ...t.segments] }));
  let cursor = 0;
  const tracks = data.tracks.map(t => {
    const ids = [], offsets = [], lengths = [];
    for (const [id, size, count] of t.groups) {
      let offset = 0;
      for (let i = 0; i < count; i++) {
        const length = binary ? view.getUint32(end + 4 * cursor, true) : data.lengths[cursor];
        if (!Number.isInteger(length) || length < 1 || length > 0xffffffff || !Number.isSafeInteger(offset + length)) throw Error('length');
        ids.push(id);
        offsets.push(offset);
        lengths.push(length);
        offset += length;
        cursor++;
      }
      if (offset !== size) throw Error('coverage');
    }
    return { id: t.trackId, first: t.first, ...timing(t), ids, offsets: Float64Array.from(offsets), lengths: Uint32Array.from(lengths) };
  });
  if (binary ? end + 4 * cursor !== bytes.length : cursor !== data.lengths.length) throw Error('trailing');
  return tracks;
}

export function lookup(track, sequence) {
  const i = sequence === null ? 0 : sequence - track.first + 1;
  if (sequence !== null && (!Number.isSafeInteger(i) || i < 1)) throw Error('sequence');
  if (track.units) return track.units[i];
  if (i < track.ids.length) return { objectId: track.ids[i], offsetBytes: track.offsets[i], lengthBytes: track.lengths[i] };
}
