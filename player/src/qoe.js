// Only scalar fields listed for the specific event can cross the host boundary.
const fields = {
  load: ['hidden', 'rvfc'], ready: [], intent: ['intent'], resolved: ['intent'], rejected: ['intent'],
  play: [], playing: [], waiting: [], stalled: [], pauseRequest: ['source'], pause: ['source'],
  hide: [], show: [], freeze: [], resume: [], progress: ['pts', 'ahead'], advance: ['pts', 'seek', 'ahead'],
  frame: ['pts', 'submittedMs', 'seek'], seek: ['seek', 'target'], superseded: ['seek'],
  seeking: ['seek', 'target'], seeked: ['seek', 'pts'], select: ['level', 'auto'], plan: ['level', 'auto'],
  request: ['level'], buffered: ['level'], activeFragment: ['level'], audioRequest: ['track'], audioSwitched: ['track'],
  warning: [], recovery: [], recovered: ['pts'], ended: [], error: [], replaced: [], destroy: [], overflow: [],
};
const terminals = new Set(['ended', 'error', 'replaced', 'destroy', 'overflow']);
const sources = new Set(['user', 'host', 'recovery', 'seek', 'unknown']);
const number = value => Number.isFinite(value) && value >= 0 && value <= Number.MAX_SAFE_INTEGER ? value : null;

function scalar(key, value) {
  if (key === 'source') return sources.has(value) ? value : 'unknown';
  if (['auto', 'rvfc', 'hidden'].includes(key)) return typeof value === 'boolean' ? value : null;
  if (['level', 'track', 'intent', 'seek'].includes(key) && !Number.isSafeInteger(value)) return null;
  return number(value);
}

export class Facts {
  constructor(instance, generation, deliver, clock = () => performance.now()) {
    this.clock = clock;
    this.origin = clock();
    this.deliver = deliver;
    this.recent = [];
    this.delivery = { lost: 0, errors: 0, pending: 0, inFlight: 0 };
    this.data = {
      version: 1, instance, generation, seq: 0, lastMs: 0, terminal: null, partial: false,
      hidden: null, frozen: false, paused: null, waiting: false, recovering: false,
      waits: 0, stalled: 0, firstPlayingMs: null, firstAdvanceMs: null, firstFrame: null,
      screenDisplayMs: null, lastPts: null, ahead: null, pauseSource: null, seek: null, selected: null, automatic: null,
      planned: null, requested: null, buffered: null, activeFragment: null, presented: null,
      audioSelected: null, audioRequested: null, audioSwitched: null,
    };
  }

  record(kind, values = {}) {
    const d = this.data;
    if (d.terminal || !Object.hasOwn(fields, kind)) return;
    const ms = number(this.clock() - this.origin);
    if (ms === null || ms < d.lastMs) { d.partial = true; return; }
    while (this.recent.length && ms - this.recent[0] >= 1000) this.recent.shift();
    // Reserve the last slot for a diagnostic, including it in both hard limits.
    if (!terminals.has(kind) && (this.recent.length >= 511 || d.seq >= 99999)) {
      kind = 'overflow';
      d.partial = true;
      d.budget = d.seq >= 99999 ? 'generation' : 'rate';
    }
    this.recent.push(ms);
    const fact = { type: 'qoe', version: 1, instance: d.instance, generation: d.generation, seq: ++d.seq, ms, kind };
    for (const key of fields[kind]) fact[key] = scalar(key, values[key]);
    d.lastMs = ms;
    if (kind === 'advance' || kind === 'progress') { d.lastPts = fact.pts; d.ahead = fact.ahead; }
    switch (kind) {
      case 'load': d.hidden = fact.hidden; d.rvfc = fact.rvfc; break;
      case 'hide': case 'show': d.hidden = kind === 'hide'; d.waiting = false; break;
      case 'freeze': case 'resume': d.frozen = kind === 'freeze'; d.waiting = false; break;
      case 'playing': d.firstPlayingMs ??= ms; d.paused = d.waiting = false; break;
      case 'play': d.paused = false; break;
      case 'waiting':
        if (!d.waiting && !d.paused && !d.hidden && !d.frozen && !d.recovering && !this.seeking) {
          d.waiting = true; d.waits++;
        }
        break;
      case 'stalled': d.stalled++; break;
      case 'pause': d.pauseSource = fact.source; d.paused = true; d.waiting = false; break;
      case 'recovery': case 'recovered':
        // A pipeline reset can hide either DOM seek event. Never infer settlement.
        this.seeking = this.awaitingSeek = false;
        d.recovering = kind === 'recovery'; d.waiting = false; break;
      case 'seek': case 'seeking':
        this.seeking = kind === 'seeking';
        this.awaitingSeek = kind === 'seek' && this.ready && !d.recovering;
        d.waiting = false;
        if (d.seek?.id !== fact.seek) d.seek = { id: fact.seek, target: fact.target, requestedMs: null, seekingMs: null, settledMs: null, advanceMs: null };
        if (kind === 'seek') d.seek.requestedMs = ms;
        else d.seek.seekingMs = ms;
        break;
      case 'seeked': this.seeking = false; if (d.seek) d.seek.settledMs = ms; break;
      case 'advance':
        d.waiting = false; d.firstAdvanceMs ??= ms;
        if (d.seek?.settledMs != null && d.seek.id === fact.seek) d.seek.advanceMs ??= ms;
        break;
      case 'frame':
        if (fact.submittedMs !== null && fact.submittedMs <= ms && fact.pts !== null) {
          d.firstFrame ??= { pts: fact.pts, submittedMs: fact.submittedMs, arrivalMs: ms };
        }
        break;
      case 'select': d.selected = fact.level; d.automatic = fact.auto; break;
      case 'plan': d.planned = fact.level; break;
      case 'request': d.requested = fact.level; break;
      case 'buffered': d.buffered = fact.level; break;
      case 'activeFragment': d.activeFragment = fact.level; break;
      case 'audioRequest': d.audioRequested = fact.track; break;
      case 'audioSwitched': d.audioSwitched = fact.track; break;
    }
    if (terminals.has(kind)) {
      d.terminal = kind;
      this.cleanup?.();
      this.recent.length = 0;
    }
    this.deliver(fact, this.delivery);
  }

  snapshot() {
    const { pending, inFlight, lost, errors } = this.delivery;
    const d = this.data;
    const state = d.terminal ?? (d.hidden || d.frozen ? 'hidden' : d.recovering ? 'recovery' : this.seeking ? 'seeking'
      : d.paused ? 'paused' : d.waiting ? 'waiting' : d.paused === false && d.firstPlayingMs !== null ? 'playing' : 'unknown');
    return { ...d, state, seek: d.seek && { ...d.seek }, firstFrame: d.firstFrame && { ...d.firstFrame },
      partial: d.partial || lost > 0 || errors > 0, delivery: { pending, inFlight, lost, errors } };
  }
}
