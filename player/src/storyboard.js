// The application authorizes each sheet. Never infer public URLs from media URLs.
export function attachStoryboard(bar, canvas, index, loadSheet, maxPages = 2) {
  const { width, height, durationMs, cues } = index;
  if (!Number.isInteger(maxPages) || maxPages < 1 || maxPages > 8 || typeof loadSheet !== 'function'
    || width !== 160 || height !== 90 || !Number.isSafeInteger(durationMs) || durationMs < 1
    || !Array.isArray(cues) || !cues.length || cues.at(-1).endMs !== durationMs) throw new TypeError('Invalid storyboard');
  let end = 0;
  const frames = cues.map(({ startMs, endMs, sheet, x, y }) => {
    if (startMs !== end || !Number.isSafeInteger(endMs) || endMs <= startMs
      || typeof sheet !== 'string' || !/^sheet-\d{5}\.(jpg|webp)$/.test(sheet)
      || !Number.isSafeInteger(x) || !Number.isSafeInteger(y) || x < 0 || y < 0 || x % width || y % height) {
      throw new TypeError('Invalid storyboard cue');
    }
    end = endMs;
    return { endMs, sheet, x, y };
  });
  const ctx = canvas.getContext('2d');
  canvas.width = width;
  canvas.height = height;
  canvas.hidden = true;
  const pages = new Map();
  const events = new AbortController();
  let pending, current;

  function clear() {
    current = undefined;
    canvas.hidden = true;
    ctx.clearRect(0, 0, width, height);
    pending?.abort();
    pending = undefined;
  }

  function draw(image) {
    const { x, y } = current;
    if (x + width > image.width || y + height > image.height) return;
    ctx.drawImage(image, x, y, width, height, 0, 0, width, height);
    canvas.hidden = false;
  }

  async function show(event) {
    if (!event.isPrimary) return;
    const rect = bar.getBoundingClientRect();
    if (!rect.width) return clear();
    const time = Math.max(0, Math.min(durationMs - 1, Math.floor((event.clientX - rect.left) / rect.width * durationMs)));
    let low = 0, high = frames.length - 1;
    while (low < high) {
      const mid = Math.floor((low + high) / 2);
      if (frames[mid].endMs <= time) low = mid + 1;
      else high = mid;
    }
    const frame = frames[low];
    if (frame === current) return;
    if (pending && current.sheet === frame.sheet) {
      current = frame;
      return;
    }
    clear();
    current = frame;
    const name = frame.sheet;
    if (pages.has(name)) {
      const image = pages.get(name);
      pages.delete(name);
      pages.set(name, image);
      return draw(image);
    }
    const request = new AbortController();
    pending = request;
    try {
      const blob = await loadSheet(name, request.signal);
      if (request.signal.aborted) return;
      const image = await createImageBitmap(blob);
      if (request.signal.aborted) return image.close();
      if (pages.size === maxPages) {
        const oldest = pages.keys().next().value;
        pages.get(oldest).close();
        pages.delete(oldest);
      }
      pages.set(name, image);
      pending = undefined;
      draw(image);
    } catch {
      if (!request.signal.aborted) {
        clear();
        bar.dispatchEvent(new Event('storyboarderror'));
      }
    }
  }

  const options = { signal: events.signal };
  for (const type of ['pointerdown', 'pointermove']) bar.addEventListener(type, show, options);
  for (const type of ['pointercancel', 'pointerleave', 'pointerup']) bar.addEventListener(type, clear, options);
  return () => {
    events.abort();
    clear();
    for (const image of pages.values()) image.close();
    pages.clear();
  };
}
