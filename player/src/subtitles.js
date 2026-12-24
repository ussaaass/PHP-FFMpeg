/** Load only the selected external WebVTT track. The host owns authorization and forced-track policy. */
export function attachSubtitles(video, tracks, load) {
  if (!Array.isArray(tracks) || typeof load !== 'function') throw new TypeError('Invalid subtitle configuration');
  const catalog = new Map();
  for (const { id, language, label, forced, sdh, cueCount } of tracks) {
    if (typeof id !== 'string' || !/^[a-zA-Z0-9_-]{1,64}$/.test(id) || catalog.has(id)
      || typeof language !== 'string' || language.length > 63 || !/^[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*$/.test(language)
      || typeof label !== 'string' || !label.trim() || /[\x00-\x1f\x7f]/.test(label)
      || typeof forced !== 'boolean' || typeof sdh !== 'boolean'
      || !Number.isInteger(cueCount) || cueCount < 1 || cueCount > 50000) throw new TypeError('Invalid subtitle track');
    catalog.set(id, { language, label, sdh, cueCount });
  }
  let current, disposed = false;

  function clear() {
    if (!current) return;
    const { controller, element, url } = current;
    current = undefined;
    controller.abort();
    element.track.mode = 'disabled';
    element.remove();
    if (url) URL.revokeObjectURL(url);
  }

  async function select(id) {
    if (disposed) throw new Error('Subtitle binding disposed');
    if (id !== null && !catalog.has(id)) throw new TypeError('Unknown subtitle track');
    clear();
    if (id === null) return;
    const { language, label, sdh, cueCount } = catalog.get(id);
    const element = document.createElement('track');
    element.kind = sdh ? 'captions' : 'subtitles';
    element.srclang = language;
    element.label = label;
    const controller = new AbortController();
    const { signal } = controller;
    const request = current = { element, controller };
    const cancelled = new Promise(resolve => signal.addEventListener('abort', () => resolve(null), { once: true }));
    try {
      const text = await Promise.race([load(id, signal), cancelled]);
      if (signal.aborted) return;
      if (typeof text !== 'string' || !text.startsWith('WEBVTT\n\n')) throw new Error();
      const ready = new Promise((resolve, reject) => {
        element.addEventListener('load', resolve, { once: true, signal });
        element.addEventListener('error', reject, { once: true, signal });
      });
      request.url = URL.createObjectURL(new Blob([text], { type: 'text/vtt' }));
      element.src = request.url;
      video.append(element);
      element.track.mode = 'hidden';
      await Promise.race([ready, cancelled]);
      if (signal.aborted) return;
      if (element.track.cues?.length !== cueCount) throw new Error();
      element.track.mode = 'showing';
    } catch {
      if (signal.aborted) return;
      clear();
      throw new Error('Subtitle load failed');
    }
  }

  return { select, dispose() { disposed = true; clear(); } };
}
