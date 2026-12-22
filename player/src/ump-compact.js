function check(ok) {
  if (!ok) throw Error('Invalid compact descriptor');
}

function custom(root) {
  let remaining = 256;
  function read(value, depth) {
    if (!Array.isArray(value)) {
      check(value === null || typeof value === 'boolean' || (typeof value === 'string' && value.isWellFormed()) ||
        (Number.isFinite(value) && Math.abs(value) <= Number.MAX_SAFE_INTEGER));
      return value;
    }
    const [kind, items] = value;
    check(depth <= 8 && value.length === 2 && Array.isArray(items) && (remaining -= items.length) >= 0);
    if (kind === 'list') return Object.freeze(items.map(item => read(item, depth + 1)));
    check(kind === 'map');
    const map = Object.create(null);
    for (const pair of items) {
      check(Array.isArray(pair) && pair.length === 2 && typeof pair[0] === 'string' && pair[0].isWellFormed() && !Object.hasOwn(map, pair[0]));
      map[pair[0]] = read(pair[1], depth + 1);
    }
    return Object.freeze(map);
  }
  check(Array.isArray(root) && root[0] === 'map');
  const result = read(root, 1);
  check(new TextEncoder().encode(JSON.stringify(root)).length <= 65536);
  return result;
}

// Only called on authenticated revision 2 payloads. Keep nonce and tag as views.
export function readCompact(bytes, profile, version) {
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  let cursor = 4 + view.getUint32(0, true);
  const units = (bytes.length - cursor) / 52;
  check(Number.isInteger(units) && units >= 2 && units <= 50000);
  const header = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(bytes.subarray(4, cursor)));
  check(Array.isArray(header) && header.length === 4 && header[0] === profile && header[1] === version);
  const tracks = header[2], seen = new Set(), mapping = [];
  check(Array.isArray(tracks) && tracks.length > 0 && tracks.length <= 64);
  for (const track of tracks) {
    check(Array.isArray(track) && track.length === 3);
    const [id, first, counts] = track;
    check(typeof id === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(id) && !seen.has(id));
    seen.add(id);
    check(Number.isSafeInteger(first) && first >= 0 && Array.isArray(counts));
    let n = 0;
    for (const [group, count] of counts.entries()) {
      check(Number.isSafeInteger(count) && count > 0 && count <= units - mapping.length);
      const object = `${version}/${id}/${group}.m4s`;
      const start = mapping.length;
      let offset = 0;
      for (let i = 0; i < count; i++, n++, cursor += 52) {
        const length = view.getUint32(cursor, true);
        const sequence = n ? first + (n - 1) : null;
        check(length > 0 && length <= (n ? 67108864 : 1048576) && (!n || Number.isSafeInteger(sequence)));
        mapping.push([id, sequence, object, offset, length, 0, bytes.subarray(cursor + 4, cursor + 20), bytes.subarray(cursor + 20, cursor + 52)]);
        offset += length;
      }
      for (let i = start; i < mapping.length; i++) mapping[i][5] = offset;
    }
    check(n >= 2);
  }
  check(cursor === bytes.length);
  return { profile, version, mapping, custom: custom(header[3]) };
}
