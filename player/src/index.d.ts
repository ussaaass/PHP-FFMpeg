export function attachMotionPreview(host: HTMLElement, video: HTMLVideoElement,
  load: (signal: AbortSignal) => Promise<Blob>): () => void;

export interface StoryboardIndex {
  durationMs: number;
  width: number;
  height: number;
  cues: Array<{ startMs: number; endMs: number; sheet: string; x: number; y: number }>;
}

/** Dispose on source change or authorization expiry. */
export function attachStoryboard(bar: HTMLElement, canvas: HTMLCanvasElement, index: StoryboardIndex,
  loadSheet: (name: string, signal: AbortSignal) => Promise<Blob>, maxPages?: number): () => void;

export interface VodAacTiming {
  sampleRate: number;
  primingSamples: number;
  validSamples: number;
  paddingSamples: number;
  lastSequence: number;
}

export interface ExternalSubtitleTrack {
  id: string;
  language: string;
  label: string;
  forced: boolean;
  sdh: boolean;
  cueCount: number;
}

export function attachSubtitles(video: HTMLVideoElement, tracks: readonly ExternalSubtitleTrack[],
  load: (id: string, signal: AbortSignal) => Promise<string>): {
    select(id: string | null): Promise<void>;
    dispose(): void;
  };

export function vodAacConfig(Hls: typeof import('hls.js').default, selection: {
  tracks: readonly VodAacTiming[];
  audioOnly?: boolean;
}, config?: Partial<import('hls.js').HlsConfig>): Partial<import('hls.js').HlsConfig>;

export function clearVodAacConfig(Hls: typeof import('hls.js').default, timing: {
  sampleRate: number;
  primingSamples: number;
  validSamples: number;
}, config?: Partial<import('hls.js').HlsConfig>): Partial<import('hls.js').HlsConfig>;

export const PlaybackProfile: Readonly<{
  CTR_HMAC_V2: 'phpffmpeg-ctr-hmac-v2';
}>;

export const RequestPurpose: Readonly<{
  KEY: 'key';
  HLS: 'hls';
  SEGMENT: 'segment';
}>;

export const HttpCredentials: Readonly<{
  OMIT: 'omit';
  SAME_ORIGIN: 'same-origin';
  INCLUDE: 'include';
}>;

export const KeyRequestTimeout: Readonly<{
  DEFAULT_MILLISECONDS: 10000;
  MAXIMUM_MILLISECONDS: 120000;
}>;

export const MediaUnitBuffer: Readonly<{
  DEFAULT_MAX_INCOMPLETE_BYTES: 16777216;
  MAXIMUM_INCOMPLETE_BYTES: 33554432;
  DEFAULT_MAX_INIT_BYTES: 16777216;
  DEFAULT_MAX_SEGMENT_BYTES: 67108864;
  MAXIMUM_SEGMENT_BYTES: 134217728;
}>;

export const PlayerErrorCode: Readonly<{
  RUNTIME_UNSUPPORTED: 'PLAYER_RUNTIME_UNSUPPORTED';
  CODEC_UNSUPPORTED: 'PLAYER_CODEC_UNSUPPORTED';
  MEDIA_ABORTED: 'PLAYER_MEDIA_ABORTED';
  MEDIA_NETWORK: 'PLAYER_MEDIA_NETWORK';
  MEDIA_DECODE: 'PLAYER_MEDIA_DECODE';
  MEDIA_SOURCE_UNSUPPORTED: 'PLAYER_MEDIA_SOURCE_UNSUPPORTED';
  KEY_FETCH_FAILED: 'PLAYER_KEY_FETCH_FAILED';
  KEY_TIMEOUT: 'PLAYER_KEY_TIMEOUT';
  KEY_FORMAT_INVALID: 'PLAYER_KEY_FORMAT_INVALID';
  PLAYBACK_INFO_INVALID: 'PLAYER_PLAYBACK_INFO_INVALID';
  PLAYBACK_CANCELLED: 'PLAYER_PLAYBACK_CANCELLED';
  PLAYLIST_LOAD_FAILED: 'PLAYER_PLAYLIST_LOAD_FAILED';
  MSE_APPEND_FAILED: 'PLAYER_MSE_APPEND_FAILED';
  SEGMENT_AUTHORIZATION_FAILED: 'PLAYER_SEGMENT_AUTHORIZATION_FAILED';
  SEGMENT_RANGE_INVALID: 'PLAYER_SEGMENT_RANGE_INVALID';
  SEGMENT_VERSION_MISMATCH: 'PLAYER_SEGMENT_VERSION_MISMATCH';
  SEGMENT_NETWORK_FAILED: 'PLAYER_SEGMENT_NETWORK_FAILED';
  RECORD_AUTH_FAILED: 'PLAYER_RECORD_AUTH_FAILED';
  MP4_INVALID: 'PLAYER_MP4_INVALID';
  MEDIA_UNIT_CAPACITY_EXCEEDED: 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED';
}>;

export type PlaybackProfileValue = typeof PlaybackProfile[keyof typeof PlaybackProfile];
export type RequestPurposeValue = typeof RequestPurpose[keyof typeof RequestPurpose];

export interface PlaybackInfo {
  profile: PlaybackProfileValue;
  /** Canonical unsigned 64-bit decimal string. */
  assetId: string;
  keyId: number;
  keyUri: string;
  masterPlaylistUri: string;
  versionId: string;
}

export interface PlayerRequestContext {
  url: string;
  purpose: RequestPurposeValue;
  context?: unknown;
  signal?: AbortSignal;
}

export interface PlayerLevel {
  index: number;
  width: number;
  height: number;
  bitrate: number;
  videoCodec?: string;
  audioCodec?: string;
}

export interface PlaybackMetrics {
  startedAt: number;
  levelSwitches: number;
  automaticLevelSwitches: number;
  manualLevelSwitches: number;
  rebufferCount: number;
  rebufferMilliseconds: number;
  bufferedSegments: number;
  fatalErrors: number;
  nativeErrors: number;
  recoveryAttempts: number;
  recoveries: number;
  completed: boolean;
  elapsedMilliseconds: number;
}

export interface PlayerErrorDetail {
  source: string;
  code?: string;
  type?: string;
  details?: string;
  codec?: string;
  error?: string;
  fatal?: boolean;
  mediaCode?: number;
  level?: number;
  position?: number;
  manual?: boolean;
  outcome?: 'exhausted' | 'reset-failed' | 'play-rejected';
}

export type QoETerminal = 'ended' | 'error' | 'replaced' | 'destroy' | 'overflow';
export type QoEPauseSource = 'user' | 'host' | 'recovery' | 'seek' | 'unknown';
export type QoEKind = QoETerminal | 'load' | 'ready' | 'intent' | 'resolved' | 'rejected' | 'play' | 'playing'
  | 'waiting' | 'stalled' | 'pauseRequest' | 'pause' | 'hide' | 'show' | 'freeze' | 'resume' | 'progress'
  | 'advance' | 'frame' | 'seek' | 'superseded' | 'seeking' | 'seeked' | 'select' | 'plan' | 'request'
  | 'buffered' | 'activeFragment' | 'audioRequest' | 'audioSwitched' | 'warning' | 'recovery' | 'recovered';

/** ms and submittedMs are monotonic milliseconds since load; pts and target are media seconds. */
export type QoEFact = Readonly<{
  type: 'qoe'; version: 1; instance: number; generation: number; seq: number; ms: number; kind: QoEKind;
  hidden?: boolean | null; rvfc?: boolean | null; auto?: boolean | null; source?: QoEPauseSource;
  intent?: number | null; seek?: number | null; target?: number | null; pts?: number | null;
  submittedMs?: number | null; level?: number | null; track?: number | null; ahead?: number | null;
}>;

export type QoESnapshot = Readonly<{
  version: 1; instance: number; generation: number; seq: number; lastMs: number; partial: boolean;
  state: QoETerminal | 'hidden' | 'recovery' | 'seeking' | 'paused' | 'waiting' | 'playing' | 'unknown';
  terminal: QoETerminal | null; budget?: 'rate' | 'generation';
  hidden: boolean | null; frozen: boolean; rvfc: boolean | null; paused: boolean | null; pauseSource: QoEPauseSource | null;
  recovering: boolean; waiting: boolean; waits: number; stalled: number;
  lastPts: number | null; ahead: number | null;
  firstPlayingMs: number | null; firstAdvanceMs: number | null; screenDisplayMs: null;
  firstFrame: Readonly<{ pts: number; submittedMs: number; arrivalMs: number }> | null;
  seek: Readonly<{ id: number; target: number | null; requestedMs: number | null; seekingMs: number | null;
    settledMs: number | null; advanceMs: number | null }> | null;
  selected: number | null; automatic: boolean | null; planned: number | null; requested: number | null;
  buffered: number | null; activeFragment: number | null; presented: null;
  audioSelected: null; audioRequested: number | null; audioSwitched: number | null;
  delivery: Readonly<{ lost: number; errors: number; pending: number; inFlight: number }>;
}>;

export interface HlsCtrPlayerOptions {
  /** Experimental local V2 facts. true: snapshot only. Separate from legacy onEvent. */
  qoe?: boolean | { onEvent: (fact: QoEFact) => void | Promise<void> };
  /** Prefer a playable variant before the first request. Manual selection persists until setLevel(-1) or fallback. */
  initialVariant?: { codec: 'hevc' | 'h264'; height?: number; manual?: boolean };
  requestOptions?: (context: PlayerRequestContext) => RequestInit | undefined;
  hlsConfig?: Record<string, unknown>;
  allowInsecureHttp?: boolean;
  keyRequestTimeoutMilliseconds?: number;
  /** Maximum incomplete MP4 moof/mdat plaintext bytes buffered per request (default 16 MiB, max 32 MiB). */
  maxIncompleteMediaUnitBytes?: number;
  /**
   * Maximum total decrypted plaintext bytes buffered per HLS segment in whole-segment
   * compatibility mode when `onProgress` is absent (default 64 MiB, max 128 MiB).
   * Independent from `maxIncompleteMediaUnitBytes`.
   */
  maxBufferedSegmentBytes?: number;
  /** Synchronous callback returning a stable session-scoped object identity without altering request URLs. */
  resolveMediaObjectId?: (url: string) => string;
  onError?: (error: PlayerErrorDetail) => void;
  onEvent?: (event: Record<string, unknown>) => void;
}

export class HlsCtrPlayerError extends Error {
  code: string;
}

export function validatePlaybackInfo(value: unknown, options?: { allowInsecureHttp?: boolean }): PlaybackInfo;

export class HlsCtrPlayer {
  constructor(video: HTMLMediaElement, options?: HlsCtrPlayerOptions);
  static isSupported(): boolean;
  /** Fetches the Key exactly once before requesting the master playlist. */
  load(playbackInfo: PlaybackInfo): Promise<PlaybackInfo>;
  play(): Promise<void>;
  pause(source?: 'host' | 'user'): void;
  getLevels(): PlayerLevel[];
  setLevel(level: number): void;
  seek(seconds: number): void;
  getMetrics(): PlaybackMetrics;
  getQoE(): QoESnapshot | null;
  destroy(): void;
}
