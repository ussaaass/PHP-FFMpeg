// Rebuild only the MSE copy. The original sidx and byte ranges refer to stored bytes.
export function trimTail(data, timing) {
  const input = new DataView(data);
  const check = ok => { if (!ok) throw Error('Unsupported or inconsistent AAC tail'); };
  const u32 = i => input.getUint32(i);
  function box(i, name) {
    check(u32(i) >= 8 && i + u32(i) <= data.byteLength &&
      String.fromCharCode(...new Uint8Array(data, i + 4, 4)) === name);
    return i + u32(i);
  }
  const moof = u32(4) === 0x6d6f6f66 ? 0 : box(box(0, 'styp'), 'sidx');
  const mdat = box(moof, 'moof');
  const traf = box(moof + 8, 'mfhd');
  const tfhd = traf + 8, tfdt = box(tfhd, 'tfhd'), trun = box(tfdt, 'tfdt');
  check(box(traf, 'traf') === mdat && box(trun, 'trun') === mdat && box(mdat, 'mdat') === data.byteLength);
  check(u32(tfhd) === 28 && u32(tfdt) === 20 && u32(tfhd + 8) === 0x20038 && u32(tfhd + 16) === 1024 && u32(tfdt + 8) === 0x1000000 &&
    u32(trun + 16) === mdat + 8 - moof);
  // FFmpeg omits the size column when every sample uses the tfhd default (including a one-packet tail).
  const flags = u32(trun + 8);
  check(flags === 1 || flags === 0x201);
  const sizeAt = i => flags === 1 ? u32(tfhd + 20) : u32(trun + 20 + 4 * i);
  const ticks = timing.validSamples + timing.primingSamples - Number(input.getBigUint64(tfdt + 12));
  const total = u32(trun + 12);
  const count = Math.ceil(ticks / 1024);
  check(Number.isSafeInteger(ticks) && count > 0 && count <= total && total <= 65536 && u32(trun) === 20 + (flags === 1 ? 0 : 4 * total));
  if (timing.paddingSamples !== undefined) check(total * 1024 - ticks === timing.paddingSamples);
  const run = trun - moof, end = run + 20 + count * 8;
  let bytes = 0, payload = 0;
  for (let i = 0; i < total; i++) {
    const size = sizeAt(i);
    check(size > 0);
    payload += size;
    if (i < count) bytes += size;
  }
  check(payload === u32(mdat) - 8);
  if (ticks === total * 1024) return data;
  const result = new Uint8Array(end + 8 + bytes);
  result.set(new Uint8Array(data, moof, run + 20));
  result.set(new Uint8Array(data, mdat, 8 + bytes), end);
  const view = new DataView(result.buffer);
  view.setUint32(0, end);
  view.setUint32(traf - moof, end - (traf - moof));
  view.setUint32(run, end - run);
  view.setUint32(run + 8, 0x301);
  view.setUint32(run + 12, count);
  view.setUint32(run + 16, end + 8);
  view.setUint32(end, bytes + 8);
  for (let i = 0; i < count; i++) {
    view.setUint32(run + 20 + 8 * i, Math.min(1024, ticks - i * 1024));
    view.setUint32(run + 24 + 8 * i, sizeAt(i));
  }
  return result.buffer;
}
