// Shared verbatim with the test worker. Never accept this clear profile in production.
export function readDescriptor(bytes, expectedVersion) {
  const check = (ok, reason) => { if (!ok) throw Error(reason); };
  const tuple = (v, n) => Array.isArray(v) && v.length === n;
  const positive = v => Number.isSafeInteger(v) && v > 0;
  const id = v => typeof v === 'string' && v.length > 0;
  const utf8 = new TextDecoder('utf-8', { fatal: true });
  check(bytes.length >= 4 && bytes.length <= 4194304, 'size');
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const end = 4 + view.getUint32(0, true);
  const units = (bytes.length - end) / 4;
  check(end <= 2097156 && positive(units) && units <= 500000, 'size');
  const header = JSON.parse(utf8.decode(bytes.subarray(4, end)));
  check(tuple(header, 5) && header[0] === 'ump-clear-lab' && header[1] === 1, 'profile');
  const [, , version, rows, custom] = header;
  check(id(version) && version === expectedVersion, 'version');
  check(Array.isArray(rows) && rows.length && rows.length <= 64, 'tracks');
  let remaining = 256;
  function value(v, depth) {
    if (!Array.isArray(v)) {
      check(v === null || typeof v === 'boolean' || (typeof v === 'string' && v.isWellFormed()) ||
        (Number.isFinite(v) && Math.abs(v) <= Number.MAX_SAFE_INTEGER), 'value');
      return v;
    }
    check(depth <= 8 && tuple(v, 2) && ['map', 'list'].includes(v[0]) && Array.isArray(v[1]), 'container');
    remaining -= v[1].length;
    check(remaining >= 0, 'entries');
    if (v[0] === 'list') return Object.freeze(v[1].map(item => value(item, depth + 1)));
    const map = Object.create(null);
    for (const pair of v[1]) {
      check(tuple(pair, 2) && typeof pair[0] === 'string' && pair[0].isWellFormed(), 'key');
      check(!Object.hasOwn(map, pair[0]), 'duplicate');
      map[pair[0]] = value(pair[1], depth + 1);
    }
    return Object.freeze(map);
  }
  check(Array.isArray(custom) && custom[0] === 'map', 'root');
  const kv = value(custom, 1);
  check(new TextEncoder().encode(JSON.stringify(custom)).length <= 65536, 'kv bytes');
  const objects = new Set(), tracks = new Map();
  let cursor = 0;
  for (const row of rows) {
    check(tuple(row, 6), 'track');
    const [name, first, timescale, durationTicks, trim, groups] = row;
    check(id(name) && !tracks.has(name) && Number.isSafeInteger(first) && first >= 0, 'identity');
    check(positive(timescale) && positive(durationTicks) && Array.isArray(groups), 'timing');
    check(trim === null || (tuple(trim, 3) && trim[0] === timescale && trim.every(n => Number.isSafeInteger(n) && n >= 0)), 'trim');
    const ids = [], lengths = [], offsets = [];
    for (const group of groups) {
      check(tuple(group, 3), 'group');
      const [object, total, count] = group;
      check(id(object) && !objects.has(object), 'object');
      objects.add(object);
      check(positive(total) && positive(count) && cursor + count <= units, 'bounds');
      let offset = 0;
      for (let i = 0; i < count; i++) {
        const length = view.getUint32(end + 4 * cursor++, true);
        check(length && offset + length <= total, 'length');
        ids.push(object);
        lengths.push(length);
        offsets.push(offset);
        offset += length;
      }
      check(offset === total, 'coverage');
    }
    check(ids.length >= 2 && Number.isSafeInteger(first + (ids.length - 2)), 'sequence');
    tracks.set(name, { first, timescale, durationTicks, trim, ids, lengths: Uint32Array.from(lengths), offsets: Float64Array.from(offsets) });
  }
  check(cursor === units, 'trailing');
  return { version, tracks, custom: kv };
}
