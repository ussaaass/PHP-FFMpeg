# SDD：CTR-HMAC V2 单文件 EXT-X-BYTERANGE 打包与播放
# SDD: CTR-HMAC V2 single-file EXT-X-BYTERANGE packaging and playback

> 状态：B47–B58 本地回归通过，真机与生产验收待完成
> Status: B47–B58 Local Regression Passed / Physical Device and Production Acceptance Pending
> 创建日期：2026-12-20  
> Created: 2026-12-20  
> 负责人：ussaaass  
> Owner: ussaaass  
> 关联文档：[SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md](SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md) · [SDD-20261031-codec-dimension-in-object-path.md](SDD-20261031-codec-dimension-in-object-path.md)  
> Related docs: [SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md](SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md) · [SDD-20261031-codec-dimension-in-object-path.md](SDD-20261031-codec-dimension-in-object-path.md)

> **强制规则：每一行有实际含义的中文内容，下一行必须提供意思一致的英文。**
> **Mandatory: Every meaningful Chinese line must be followed by an English line with the same meaning.**

## 1. 背景与问题
## 1. Background and problem

CTR-HMAC V2 已消除 V1 的逐片 JSON sidecar，使每个密文对象可以独立解析和通过 HTTP Range 续传。
CTR-HMAC V2 has already eliminated V1's per-segment JSON sidecars so each ciphertext object can be parsed independently and resumed via HTTP Range.

然而，当前 `MediaPlaylistPackager` 仍为每个逻辑分片生成一个独立的 `.m4s` 文件，并将 `#EXT-X-MAP` 指向的 `init.mp4` 明文拷贝为独立文件。
However, `MediaPlaylistPackager` still emits a separate `.m4s` file for every logical segment and copies the `init.mp4` referenced by `#EXT-X-MAP` as a separate plaintext file.

对于长视频或多档码率（例如 2 小时、4 秒一片、4 档码率），这会产生约 7,200 个细碎对象，增加对象存储（RustFS / S3 / OSS）的上传、列举、删除与 CDN 索引开销。
For long videos or multi-rendition ladders (e.g., 2 hours, 4-second segments, 4 renditions), this produces roughly 7,200 small objects, increasing upload, listing, deletion, and CDN indexing overhead on object storage (RustFS / S3 / OSS).

同时，由于解密完全在喂给 MSE 之前的 Web Worker 中完成，不再依赖标准 HLS 的 `EXT-X-KEY`，因此 `init` 与所有媒体分片可以统一加密并拼接进同一个物理文件。
At the same time, because decryption runs entirely in a Web Worker upstream of MSE rather than relying on standard HLS `EXT-X-KEY`, both `init` and all media segments can be encrypted uniformly and concatenated into a single physical file.

## 2. 目标与范围
## 2. Goals and scope

### 目标
### Goals

- **GOAL-1：** 每档码率仅产出 1 个加密后的单文件（如 `stream.m4s`，同时包含加密的 `init` 与所有加密媒体分片）和 1 个 media playlist（`.m3u8`）。
- **GOAL-1:** Each rendition emits only 1 encrypted single file (e.g., `stream.m4s`, containing both the encrypted `init` and all encrypted media segments) and 1 media playlist (`.m3u8`).

- **GOAL-2：** 保持现有 CTR-HMAC V2 字节记录格式（`PFFHLS2\n` preamble、AES-CTR、逐条 HMAC-SHA-256 与 `FINAL` 标记）不变，不重写加密算法与 Worker 核心。
- **GOAL-2:** Preserve the existing CTR-HMAC V2 record format (`PFFHLS2\n` preamble, AES-CTR, per-record HMAC-SHA-256, and `FINAL` flag) without rewriting the cipher or Worker core.

- **GOAL-3：** 播放器通过 hls.js 的闭合 HTTP `Range` 请求按 `#EXT-X-BYTERANGE` 区间拉取、校验、解密并播放 `init` 与任意分片，保持 Seek、ABR 与断点续传能力。
- **GOAL-3:** The player fetches, authenticates, decrypts, and plays `init` and arbitrary segments via bounded HTTP `Range` requests matching `#EXT-X-BYTERANGE`, preserving seeking, ABR, and Range resumption.

- **GOAL-4：** 以 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) 迁移后的契约为统一基线，保留多文件 V2 作为默认布局，新增显式单文件布局入口（`packageSingleFile()` 与 `packageSingleFileRenditions()`）。
- **GOAL-4:** Treat the migrated contract of the [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) as the baseline, keep multi-file V2 as the default layout, and add explicit single-file entry points (`packageSingleFile()` and `packageSingleFileRenditions()`).

- **GOAL-5（高码率有界流式播放 — B10）：** 采用转码细分与 Loader 有界缓冲协同方案：转码层将内部 MP4 `moof`/`mdat` 目标时长初定为 `500 ms`（保持 HLS 逻辑分片时长、HTTP 请求粒度与 V2 Record 格式不变）；Loader 未完成媒体单元缓冲上限初定默认 `16 MiB`、最大可配置 `32 MiB`（禁止无界增长），并消除 `concat()` / `slice()` 对未完成数据的反复复制。
- **GOAL-5 (Bounded high-bitrate streaming — B10):** Combine transcoder fragmentation with bounded loader buffering: target internal MP4 `moof`/`mdat` fragments of `500 ms` (keeping HLS logical segment duration, HTTP request granularity, and V2 record format unchanged); set the loader's incomplete-media-unit buffer cap to a default of `16 MiB` and configurable maximum of `32 MiB` (never unbounded), and eliminate repeated `concat()` / `slice()` copies of incomplete media data.

- 不在首版接入 `WorkflowRunner` / `WorkflowVerifier`（当前 `WorkflowRunner` 仍引用 V1，V2 接入单独规划）。
- Integrating `WorkflowRunner` / `WorkflowVerifier` in this first version (`WorkflowRunner` still references V1; V2 integration is planned separately).

### 不在本次范围
### Out of scope

- 不恢复、兼容或迁移已废弃的 CTR-HMAC V1。
- Restoring, supporting, or migrating the deprecated CTR-HMAC V1.

- 不支持直播 / 滑窗 playlist（仅限以 `#EXT-X-ENDLIST` 结束的 VOD playlist）。
- Live or sliding-window playlists (only VOD playlists ending in `#EXT-X-ENDLIST` are supported).

- 不在本次修改 CTR-HMAC V2 密钥派生算法（HKDF）或记录最大长度（65,536 字节）。
- Changing the CTR-HMAC V2 key derivation (HKDF) or maximum record length (65,536 bytes).

- 不接管外部 CDN 的部署与计费策略（仅记录 CDN 需支持的 Range / 分片缓存要求）。
- Managing external CDN deployment or billing configuration (only documenting required Range / slice-caching behavior).

## 3. 用户场景
## 3. User scenarios

开发者或后台转码流程通过 `MediaPlaylistPackager` 打包完成后的本地 fMP4 VOD playlist，选择单文件 `BYTERANGE` 模式，将每档码率的 `stream.m4s` 与 `index.m3u8` 上传至对象存储/CDN。
A developer or backend transcoding job packages a completed local fMP4 VOD playlist with `MediaPlaylistPackager` in single-file `BYTERANGE` mode and uploads each rendition's `stream.m4s` and `index.m3u8` to object storage/CDN.

观众在浏览器播放器打开 `master.m3u8` 后，播放器先取回会话密钥，再按 `#EXT-X-MAP` 的 `BYTERANGE` 发起闭合 `Range` 请求解密 `init` 段（`ftyp`/`moov`）送入 MSE，随后按需拉取任意分片区间完成起播、拖动 Seek 与清晰度切换。
When a viewer opens `master.m3u8` in the browser player, the player fetches the session key once, issues a bounded `Range` request matching `#EXT-X-MAP`'s `BYTERANGE` to decrypt the `init` segment (`ftyp`/`moov`) into MSE, and then fetches arbitrary segment ranges on demand for startup, seeking, and quality switching.

## 4. 需求与预期行为
## 4. Requirements and expected behavior

- **REQ-1（物理布局与对象路径）：** 单文件模式下，每档码率的所有加密逻辑对象（`init` 与全部媒体分片）按播放顺序首尾拼接写入同一个不可变对象文件（`stream.m4s`）。未签名对象路径统一采用方案 A：`/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/stream.m4s`，便于按发布版本 `versionId` 前缀定位回滚与清理（`videoCodec` 仅接受小写白名单字面量 `h264` 与 `hevc`，不得推断或做大小写归一化）。`#EXT-X-MAP` 与所有媒体行必须输出同一根相对路径 URI（以 `/` 开头），确保从嵌套 playlist 解析与签名后仍指向同一物理对象。
- **REQ-1 (Physical layout and object path):** In single-file mode, all encrypted logical objects for a rendition (`init` and every media segment) are concatenated sequentially into one immutable file (`stream.m4s`). The unsigned object path uses Option A: `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/stream.m4s` so a release can be located by `versionId` prefix for rollback and cleanup (`videoCodec` accepts only lowercase literals `h264` and `hevc`, with no inference or case normalization). `#EXT-X-MAP` and all media lines must emit the same root-relative URI (starting with `/`) so both resolve to the same physical object after signing from nested playlists.

- **REQ-1a（HEVC `hvc1` 三层责任边界 — C7）：** **多文件 V2 与单文件 V2 统一强制 `hvc1`，均拒绝 `hev1`**，两种布局共用同一套媒体封装校验规则。按三层分工确保 Apple / Safari / iOS 等遵循 ISO/HLS 规范的播放器兼容：(1) 转码层负责生成合规的 `hvc1` 媒体；(2) 打包层校验实际 `init` 视频轨 sample entry 与显式 `videoCodec` 一致性（拒绝 `hev1` 或声明不匹配，**不允许静默改写标签，不允许推断或默认 codec**）；(3) master playlist 生成方核对完整 `CODECS` 字符串。该约束仅限 V2 打包契约，不扩大至通用 FFmpeg 及其他非 V2 输出；且 `hvc1` 标签本身不能保证原生 HLS 支持自定义密文。
- **REQ-1a (HEVC `hvc1` three-layer ownership — C7):** **Both multi-file V2 and single-file V2 enforce `hvc1` and reject `hev1`**, sharing the same media-container validation rules. Three layers enforce compatibility with Apple / Safari / iOS and strict ISO/HLS players: (1) the transcoder emits compliant `hvc1` media; (2) the packager validates that the actual `init` video-track sample entry matches the explicit `videoCodec` (rejecting `hev1` or mismatched declarations, with **no silent tag rewriting, no inference, and no default codec**); (3) the master playlist generator checks the full `CODECS` string. This constraint applies solely to V2 packaging contracts and does not extend to general FFmpeg or non-V2 outputs. Tagging alone does not give native HLS support for custom ciphertext.

- **REQ-2（独立密文单元）：** `init` 段与每个媒体分片均须封装为各自独立的 CTR-HMAC V2 密文对象单元（各自拥有独立的 `PFFHLS2\n` preamble、随机 `contentId`/`baseCounter`、连续记录序号和末尾带 HMAC 的 `FINAL` 标记），使每个 `BYTERANGE` 区间均可单独拉取、独立验签解密。
- **REQ-2 (Self-contained ciphertext units):** Both the `init` segment and each media segment must be encoded as self-contained CTR-HMAC V2 ciphertext units (each with its own `PFFHLS2\n` preamble, random `contentId`/`baseCounter`, contiguous record sequence, and HMAC-authenticated `FINAL` flag) so every `BYTERANGE` slice can be fetched, verified, and decrypted independently.

- **REQ-3（精确密文偏移）：** 打包器输出的 `#EXT-X-MAP:URI="<rootRelative>",BYTERANGE="<len>@0"` 与每条 `#EXT-X-BYTERANGE:<len>@<offset>` 必须使用**加密封装后**的真实字节长度与从 0 开始的偏移量；相邻区间严格连续、无空洞、无重叠，末区间满足 `lastOffset + lastLength === fileSize`（最后一个字节的含端点偏移为 `fileSize - 1`）。输出清单的 `EXT-X-VERSION` 至少为 `7`（若源清单更高则保留更高版本）。
- **REQ-3 (Exact ciphertext offsets):** The emitted `#EXT-X-MAP:URI="<rootRelative>",BYTERANGE="<len>@0"` and each `#EXT-X-BYTERANGE:<len>@<offset>` must specify the **post-encryption** byte length and 0-based offset; adjacent ranges must be strictly contiguous with no gaps or overlaps, and the last slice must satisfy `lastOffset + lastLength === fileSize` (the inclusive last-byte offset is `fileSize - 1`). Emitted playlists must have `EXT-X-VERSION` of at least `7` (preserving higher versions from the source).

- **REQ-4（区间识别、闭合 Range 加载与续传）：** hls.js `1.7.3` 默认设置 `rangeStart = rangeEnd = 0`，因此仅当两者均缺失或均为 `0` 时走多文件模式；仅当两者均为安全整数且 `0 <= rangeStart < rangeEnd` 时走单文件模式；单边缺失、负数、非零等值、逆序或不安全整数必须在发请求前拒绝。单文件模式下区分物理总长 `objectLength`、逻辑长度 `sliceLength = rangeEnd - rangeStart` 与本次响应长度 `sliceLength - verifiedOffset`（`verifiedOffset` 相对本区间，`stats.total` 使用 `sliceLength`）。首次请求发 `Range: bytes=<rangeStart>-<rangeEnd - 1>`（无 `If-Range`），续传发 `Range: bytes=<rangeStart + verifiedOffset>-<rangeEnd - 1>` 与 `If-Range: <etag>`；会话内按不可变对象标识校验跨区间的强 `ETag` 与 `objectLength`（切档时按对象隔离）。网络中断在重试预算内续传，重试耗尽或完整性检查失败时终止；单文件区间必须按 V2 处理，不得回退到明文响应分支。
- **REQ-4 (Range detection, bounded loading, and resumption):** hls.js `1.7.3` defaults to `rangeStart = rangeEnd = 0`, so treat both absent or `0/0` as multi-file; enter single-file mode only when both are safe integers with `0 <= rangeStart < rangeEnd`; reject a missing endpoint, negative values, equal nonzero endpoints, reversed bounds, or unsafe integers before fetching. In single-file mode, distinguish physical `objectLength`, logical `sliceLength = rangeEnd - rangeStart`, and response length `sliceLength - verifiedOffset` (`verifiedOffset` is relative to the slice and `stats.total` uses `sliceLength`). The initial request sends `Range: bytes=<rangeStart>-<rangeEnd - 1>` (no `If-Range`), and resumptions send `Range: bytes=<rangeStart + verifiedOffset>-<rangeEnd - 1>` with `If-Range: <etag>`. Validate strong `ETag` and `objectLength` across slices per immutable object within the playback session, isolating objects on rendition switches. Resume interrupted transfers within the retry budget and fail on exhausted retries or integrity errors; single-file ranges require V2 and must not fall back to clear responses.

- **REQ-5（加密 `init` 段解析与回调、媒体双模式交付 — B34）：** 统一以 `context.frag?.sn === 'initSegment'` 识别 `init` 请求。对于 `init` 段，须在整段 HMAC 验签、`FINAL`、长度及 `ftyp`/`moov` 检查全部完成后，通过 **`onSuccess.data` 一次性返回完整明文**，不得经 `onProgress` 输出，也不得复用媒体分片“成功回调返回空缓冲区”的行为；对于媒体分片，提供两种显式契约并保持 `moof`/`mdat`/`styp`/`sidx` 严格校验：① **渐进模式**（调用方传入 `callbacks.onProgress`）逐个完整单元即时输出，仅受 `maxIncompleteMediaUnitBytes` 约束未完成余量；② **整片兼容模式**（`HlsCtrPlayer` 因 `hls.js 1.7.3` 多 `moof` 渐进解复用缺陷默认设置 `progressive: false`，`callbacks.onProgress` 缺失）仍按 record 流式验签解密并以 `maxIncompleteMediaUnitBytes` 约束未完成余量，但对完整媒体单元启用**独立的 `maxBufferedSegmentBytes` 容量预算**（默认 `64 MiB`、最大 `128 MiB`，累积前检查，超限以 `PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED` 中止），完成后释放分块引用并通过 `onSuccess.data` 一次返回。
- **REQ-5 (Encrypted `init` parsing, callbacks, and dual media delivery modes — B34):** Identify `init` requests strictly by `context.frag?.sn === 'initSegment'`. For `init`, after full HMAC authentication, `FINAL`, length, and `ftyp`/`moov` validation, return all plaintext once in **`onSuccess.data`** — never via `onProgress` and never reusing the media path's empty success buffer. For media segments, enforce strict `moof`/`mdat`/`styp`/`sidx` validation across two explicit contracts: (1) **progressive mode** (when `callbacks.onProgress` is supplied) emits each completed unit immediately with `maxIncompleteMediaUnitBytes` capping only the incomplete remainder; (2) **whole-segment compatibility mode** (`HlsCtrPlayer` defaults to `progressive: false` to avoid `hls.js 1.7.3`'s multi-`moof` progressive demuxing bug, omitting `callbacks.onProgress`) still streams record authentication/decryption with `maxIncompleteMediaUnitBytes` bounding the incomplete remainder, while enforcing an **independent `maxBufferedSegmentBytes` budget** (`64 MiB` default, `128 MiB` max, checked before accumulation and failing closed with `PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED`), clearing chunk references during assembly and returning once in `onSuccess.data`.

- **REQ-6（源清单序号与 `init` 隔离 — 方案 A）：** 保持现有 `Encryptor` 的 `0..65535` 范围与 V2 preamble 不变；规定加密 `init` 段固定占用 `segmentSequence = 65535`。保留源清单 `EXT-X-MEDIA-SEQUENCE`（缺省为 `0`），要求非空且 `0 <= first <= first + count - 1 <= 65534`（单档最多 65,535 个媒体分片，超过时快速失败），确保 `init` 与任何媒体分片都不会复用同一个 `(shortEdgePixels, segmentSequence)`。
- **REQ-6 (Source numbering and `init` isolation — Option A):** Keep `Encryptor`'s existing `0..65535` range and V2 preamble unchanged; reserve `segmentSequence = 65535` exclusively for the encrypted `init` segment. Preserve source `EXT-X-MEDIA-SEQUENCE` (defaulting to `0`), require a nonempty playlist, and enforce `0 <= first <= first + count - 1 <= 65534` (at most 65,535 media segments per rendition, failing fast if exceeded), ensuring `init` never shares `(shortEdgePixels, segmentSequence)` with any media segment.

- **REQ-7（高码率 MP4 单元与有界缓冲 — B10）：** 转码层以 `500 ms` 为初始内部 `moof`/`mdat` 目标时长，保持 HLS 逻辑分片时长、HTTP 请求粒度与 V2 Record 格式不变；须核实实际产物的 `moof`/`mdat` 分布，不得仅凭 FFmpeg 参数判断。Loader 未完成媒体单元缓冲上限初定默认 `16 MiB`、最大可配置 `32 MiB`，禁止无界增长，并须消除 `concat()` / `slice()` 对未完成明文的反复整段复制；上述数值作为初始工程参数，经真实高码率 H.264/HEVC 验收后定稿。
- **REQ-7 (High-bitrate MP4 units and bounded buffering — B10):** The transcoder targets `500 ms` internal `moof`/`mdat` fragments initially while keeping HLS logical segment duration, HTTP request granularity, and V2 record format unchanged; actual output `moof`/`mdat` distribution must be inspected rather than assumed from FFmpeg flags. The loader caps incomplete media-unit buffering at an initial default of `16 MiB` and configurable maximum of `32 MiB` (never unbounded) and eliminates repeated full-buffer `concat()` / `slice()` copies of incomplete plaintext. These values are initial engineering parameters to be finalized after real high-bitrate H.264/HEVC acceptance.

### 错误与边界情况
### Errors and edge cases

- 源 playlist 缺少 `#EXT-X-ENDLIST`、缺少 `#EXT-X-MAP`、存在多个或位于首片之后的 `#EXT-X-MAP`、已包含媒体或 MAP `BYTERANGE`、为空，或 `first + count - 1 > 65534` 时，打包器须快速失败并清理临时 `.staging-*` 目录。
- If the source playlist lacks `#EXT-X-ENDLIST`, lacks `#EXT-X-MAP`, contains multiple or late `#EXT-X-MAP` lines, already contains media or MAP `BYTERANGE` tags, is empty, or has `first + count - 1 > 65534`, the packager must fail fast and clean up the temporary `.staging-*` directory.

- 运行环境与大文件：单文件模式要求 **64 位 PHP** 并检查 `ftell()` 失败返回值，避免超过 2 GiB / 4 GiB 时溢出。
- Runtime and large files: Single-file mode requires **64-bit PHP** and checks `ftell()` failures to prevent overflow across 2 GiB / 4 GiB offsets.

- 服务端对闭合 `Range` 请求返回非 `206`（如忽略 Range 返回整文件 `200`）、`416`、不匹配的 `Content-Range`、弱/缺失/变化的 `ETag` 或非 `identity` `Content-Encoding` 时，播放器须 fail closed，不得把未校验字节喂给 MSE。
- If the server responds to a bounded `Range` request with a non-`206` status (e.g., ignoring Range and returning full `200`), `416`, a mismatched `Content-Range`, a weak/missing/changed `ETag`, or non-`identity` `Content-Encoding`, the player must fail closed and never append unverified bytes to MSE.

- 中断与完整性错误（B6）：区分三种结果——(1) 响应头合法但读取中断或提前 EOF 时，在满足续传条件且预算未耗尽时恢复续传（成功输出过的数据不得重复输出）；(2) 状态码、区间、对象版本（强 `ETag`/`objectLength`）或 HMAC/box 完整性错误立即终止；(3) 重试预算耗尽、无法恢复或收齐声明长度仍缺 `FINAL`（或 `FINAL` 后仍有多余字节）时最终失败并报错中止。未完成媒体单元余量超过配置的缓冲上限时，按有界策略失败中止，不得无界增长内存。
- Interruption and integrity errors (B6): Distinguish three outcomes: (1) on an interrupted read or early EOF after valid headers, resume when eligible and within budget (never re-emitting already-delivered data); (2) terminate immediately on status, range, object-version (strong `ETag`/`objectLength`), or HMAC/box integrity errors; (3) fail finally when the retry budget is exhausted, recovery is impossible, or the declared length arrives without `FINAL` (or with trailing bytes after `FINAL`). If an incomplete media-unit remainder exceeds the configured buffer cap, fail closed rather than growing memory unboundedly.

## 5. API 与兼容性
## 5. API and compatibility

- `MediaPlaylistPackager`：以 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) 迁移后的 `package()` / `packageRenditions()`（多文件默认布局）为统一基线，新增以下两个单文件入口（B18 逐行双语排版）：
- `MediaPlaylistPackager`: Use the migrated `package()` / `packageRenditions()` (default multi-file layout) from the [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) as the baseline, and add the following two single-file entry points (B18 line-by-line bilingual layout):

  - `packageSingleFile(string $sourcePlaylist, string $outputRoot, string $versionId, string $videoCodec, int $shortEdgePixels, KeyMaterial $keyMaterial): array`（返回 `playlist` 与单个物理 `objects` 条目，同样校验 `ftell()` / 物理大小并原子 `rename()` 发布）。
  - `packageSingleFile(string $sourcePlaylist, string $outputRoot, string $versionId, string $videoCodec, int $shortEdgePixels, KeyMaterial $keyMaterial): array` (returns `playlist` and one physical `objects` entry, with the same `ftell()` / physical size checks and atomic `rename()` publication).

  - `packageSingleFileRenditions(array $renditions, string $outputRoot, string $versionId, KeyMaterial $keyMaterial): array`（先完成全部 `(videoCodec, shortEdgePixels)` 复合键预检，再直接流式写入统一暂存根避免二次复制大文件，整批失败清理并一次原子 `rename()` 发布；返回 `playlists: [videoCodec => [shortEdgePixels => playlistPath]]` 与每档 1 条的 `objects` 列表）。
  - `packageSingleFileRenditions(array $renditions, string $outputRoot, string $versionId, KeyMaterial $keyMaterial): array` (runs full `(videoCodec, shortEdgePixels)` composite-key preflight first, streams directly into one shared staging root to avoid a second copy of large files, cleans up the batch on failure, and publishes once via atomic `rename()`; returns `playlists: [videoCodec => [shortEdgePixels => playlistPath]]` and one `objects` entry per rendition).

- `HlsCtrPlayerOptions` 新增公开配置（B14）：`maxIncompleteMediaUnitBytes?: number`（字节，默认 `16,777,216` = `16 MiB`，最大 `33,554,432` = `32 MiB`，仅接受正安全整数；非法值或超限在构造阶段抛出 `RangeError`，不静默截断；按播放器实例隔离，多文件与单文件 V2 共用）。同步更新 `player/src/index.d.ts`、运行时校验、Loader 传参与文档。
- `HlsCtrPlayerOptions` adds public option (B14): `maxIncompleteMediaUnitBytes?: number` (bytes, default `16,777,216` = `16 MiB`, maximum `33,554,432` = `32 MiB`, positive safe integers only; invalid or out-of-range values throw `RangeError` at construction without silent clamping; isolated per player instance and shared by multi-file and single-file V2). Update `player/src/index.d.ts`, runtime validation, loader wiring, and docs together.

- `HlsCtrPlayerOptions` 新增物理对象标识回调（B16）：`resolveMediaObjectId?: (url: string) => string`。默认标识为不含查询参数的规范化 URL（`origin + pathname`），适用于查询参数不参与对象/版本选择的不可变路径；若查询参数参与实际对象选择，宿主须返回区分版本的稳定 `objectId` 或保留身份参数；不同 CDN 域名默认隔离，宿主可显式声明等价。`objectId` 仅用于会话内状态管理，不改变实际请求 URL；回调抛错或返回空/非字符串时 fail closed 报错中止，不静默回退到文件名。
- `HlsCtrPlayerOptions` adds physical object identity callback (B16): `resolveMediaObjectId?: (url: string) => string`. The default identity is the normalized URL without query parameters (`origin + pathname`), valid when query parameters do not select the object or version. When query parameters participate in object selection, the host must return a version-distinguishing stable `objectId` or preserve identity parameters. Different CDN hosts are isolated by default unless the host explicitly declares equivalence. `objectId` is used solely for session state and never modifies the request URL; if the callback throws or returns an empty/non-string value, fail closed without falling back to a filename.

- `V2CtrFragmentLoader`：兼容无 `rangeStart`/`rangeEnd`（或 `0/0`）的多文件请求和带闭合 `rangeStart`/`rangeEnd` 的单文件请求。
- `V2CtrFragmentLoader`: Remain compatible with both multi-file requests (no `rangeStart`/`rangeEnd` or `0/0`) and single-file requests (bounded `rangeStart`/`rangeEnd`).

- `WorkflowRunner` / `WorkflowVerifier`：首版**明确排除**（当前 `WorkflowRunner` 仍引用 V1），后续随 V2 接入单独规划。
- `WorkflowRunner` / `WorkflowVerifier`: Explicitly **excluded** from this first version (`WorkflowRunner` still references V1); V2 integration will be planned separately.

- 部署与 CDN/CORS 契约：发布须使用新 `versionId` 并保留旧对象至会话与缓存过期；大文件须使用分片上传；CDN 须支持最大对象限制、Range 回源 / Slice Caching 与 CORS（允许请求头 `Range`、`If-Range`，暴露响应头 `ETag`、`Content-Range`、`Content-Encoding`）。
- Deployment and CDN/CORS contract: Publish under a new `versionId` and retain old objects until sessions and caches expire; upload large files via multipart upload; CDN must support the object size limit, origin Range fetch / slice caching, and CORS (allowing `Range` and `If-Range` request headers and exposing `ETag`, `Content-Range`, and `Content-Encoding` response headers).

- 环境兼容：保持 PHP `>= 8.0`（已测至 `8.5`）、Symfony `5.4–8.0` 与现有浏览器 MSE/Web Worker 支持范围不变。
- Environment compatibility: Keep PHP `>= 8.0` (tested through `8.5`), Symfony `5.4–8.0`, and existing browser MSE/Web Worker support unchanged.

## 6. 设计方案
## 6. Design

### 打包流程（PHP）
### Packaging flow (PHP)

1. 先对全部输入做参数合法性（`versionId`、`videoCodec`、短边像素）与 `(videoCodec, shortEdgePixels)` 复合键去重预检（B17）；在读取清单或创建暂存目录前失败，保证零写入。
1. Validate all arguments (`versionId`, `videoCodec`, short-edge pixels) and deduplicate `(videoCodec, shortEdgePixels)` composite keys first (B17); fail before reading playlists or creating staging directories to guarantee zero writes.

2. 读取全部源 VOD playlist，校验唯一且位于首片之前的 `#EXT-X-MAP`、`EXT-X-MEDIA-SEQUENCE` 边界（`0..65534`）、拒绝源 `BYTERANGE`、确认源文件存在并校验 `init` 视频轨 sample entry（`h264 → avc1`、`hevc → hvc1`）。
2. Read all source VOD playlists, validate a single `#EXT-X-MAP` before the first segment and `EXT-X-MEDIA-SEQUENCE` bounds (`0..65534`), reject source `BYTERANGE`, confirm source files exist, and validate `init` video-track sample entries (`h264 → avc1`, `hevc → hvc1`).

3. 预检通过后创建唯一共享暂存根 `.staging-*`；单档与多档均直接以 `xb` 模式打开各档最终相对路径下的 `stream.m4s`，维护 `$offset = 0`。
3. After preflight passes, create one shared `.staging-*` root; both single- and multi-rendition modes open `stream.m4s` directly at each rendition's final relative path with `xb` mode, tracking `$offset = 0`.

4. 将 `init`（固定 `segmentSequence = 65535`）与各媒体分片依次经 `Encryptor::encryptStream()` 流式加密追加写入 `stream.m4s`（校验每次 `ftell()` 非 `false`），输出 `#EXT-X-MAP:URI="<rootRelative>",BYTERANGE="<initLength>@0"` 及连续 `#EXT-X-BYTERANGE:<segLength>@<offset>`（如 `/media/000000000000002a/7/release-1/h264/720/stream.m4s`）。
4. Stream-encrypt `init` (fixed `segmentSequence = 65535`) and each media segment sequentially into `stream.m4s` via `Encryptor::encryptStream()` (checking `ftell() !== false`), emitting `#EXT-X-MAP:URI="<rootRelative>",BYTERANGE="<initLength>@0"` and contiguous `#EXT-X-BYTERANGE:<segLength>@<offset>` (e.g., `/media/000000000000002a/7/release-1/h264/720/stream.m4s`).

5. 逐档核对 `ftell()`、物理文件实际大小与末区间排他终点（`lastOffset + lastLength === fileSize`），写完全部 `.m3u8` 后执行一次原子 `rename()` 发布；任何中途失败均清理整个暂存根（B12、B17）。
5. Per rendition, verify `ftell()`, physical file size, and the final exclusive endpoint (`lastOffset + lastLength === fileSize`). After writing all `.m3u8` files, publish once via atomic `rename()`, cleaning up the entire staging root on any failure (B12, B17).

### 播放加载流程（JS / Worker）
### Playback loading flow (JS / Worker)

1. 在 `V2CtrFragmentLoader::load()` 中检查 `context.rangeStart` 与 `context.rangeEnd`：两者缺失或 `0/0` 时走多文件模式；仅当均为安全整数且 `0 <= rangeStart < rangeEnd` 时进入闭合区间模式（hls.js 定义 `rangeEnd` 为排他上界，`inclusiveEnd = rangeEnd - 1`，逻辑长度 `sliceLength = rangeEnd - rangeStart`）；畸形区间发请求前直接拒绝。
1. In `V2CtrFragmentLoader::load()`, inspect `context.rangeStart` and `context.rangeEnd`: treat both absent or `0/0` as multi-file; enter bounded-range mode only for safe integers with `0 <= rangeStart < rangeEnd` (hls.js defines `rangeEnd` as exclusive, so `inclusiveEnd = rangeEnd - 1` and `sliceLength = rangeEnd - rangeStart`); reject malformed bounds before fetching.

2. 初始请求发送 `Range: bytes=<rangeStart>-<inclusiveEnd>`（无 `If-Range`）；断点续传发送 `Range: bytes=<rangeStart + verifiedOffset>-<inclusiveEnd>` 与 `If-Range: <etag>`。
2. Initial request sends `Range: bytes=<rangeStart>-<inclusiveEnd>` (without `If-Range`); resumption sends `Range: bytes=<rangeStart + verifiedOffset>-<inclusiveEnd>` with `If-Range: <etag>`.

3. 会话级版本状态与校验（B11）：播放会话按不可变物理对象标识维护强 `ETag` 与物理总长 `objectLength`（切档隔离，新 `load()` 与 `destroy()` 释放）；区间起止、续传偏移 `verifiedOffset`、解析余量与取消信号仍归单次请求链所有。校验 `206` 响应的 `Content-Range: bytes <start>-<end>/<objectLength>`：要求 `start === rangeStart + verifiedOffset`、`end === inclusiveEnd`、`objectLength` 与会话内记录一致、`Content-Length === sliceLength - verifiedOffset`、`ETag` 强且未变化。
3. Session-scoped version state and validation (B11): The playback session tracks strong `ETag` and physical `objectLength` per immutable physical object (isolated per rendition and cleared on new `load()` or `destroy()`); slice bounds, `verifiedOffset`, parser remainder, and abort signals stay local to one request chain. Validate the `206` response's `Content-Range: bytes <start>-<end>/<objectLength>`: require `start === rangeStart + verifiedOffset`, `end === inclusiveEnd`, `objectLength` matching the session record, `Content-Length === sliceLength - verifiedOffset`, and an unchanged strong `ETag`.

4. 解密与有界缓冲（B3、B10、B34）：当 `context.frag?.sn === 'initSegment'` 时，整段校验 HMAC、`FINAL`、长度与 `ftyp`/`moov` 完整性后，通过 `onSuccess.data` 一次返回完整明文（不走 `onProgress`，独立受 `DEFAULT_MAX_INIT_BYTES = 16 MiB` 约束）；媒体分片使用分段队列 `ByteChunkQueue` 消除对未完成明文的反复 `concat()`/`slice()` 复制，余量上限 `maxIncompleteMediaUnitBytes` 默认 `16 MiB`、最大可配置 `32 MiB`。传入 `callbacks.onProgress` 时逐单元渐进输出；缺失 `callbacks.onProgress`（`HlsCtrPlayer` 默认 `progressive: false` 兼容模式）时使用独立的 `maxBufferedSegmentBytes`（默认 `64 MiB`、最大 `128 MiB`）在累积前检查整片明文总量，超限报 `PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED`，并在拼接期间置空分块引用后经 `onSuccess.data` 一次返回。
4. Decryption and bounded buffering (B3, B10, B34): When `context.frag?.sn === 'initSegment'`, validate full HMAC, `FINAL`, length, and `ftyp`/`moov` completeness, then return all plaintext once in `onSuccess.data` (never via `onProgress`, bounded independently by `DEFAULT_MAX_INIT_BYTES = 16 MiB`). Media segments use `ByteChunkQueue` to eliminate repeated `concat()`/`slice()` copies of incomplete plaintext, with `maxIncompleteMediaUnitBytes` defaulting to `16 MiB` (max `32 MiB`). When `callbacks.onProgress` is supplied, completed units emit progressively; when omitted (`HlsCtrPlayer`'s default `progressive: false` compatibility mode), an independent `maxBufferedSegmentBytes` cap (default `64 MiB`, max `128 MiB`) is checked before accumulation (throwing `PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED` on overflow), chunk references are cleared during assembly, and the assembled segment returns once in `onSuccess.data`.

### 取舍说明
### Trade-offs

- **为何保留每个逻辑分片独立的 `PFFHLS2\n` 头与 `FINAL`**：每个逻辑单元的封装开销为 `40 + 56 × recordCount` 字节（只有 1 条记录时才是 96 字节），对既有 V2 媒体单元而言，拼接本身不增加额外封装开销，同时换来了零协议改动、单段完全自包含、可独立 Seek / 续传 / 验签的工程收益。
- **Why keep per-segment `PFFHLS2\n` preamble and `FINAL`:** Framing costs `40 + 56 × recordCount` bytes per logical unit (96 bytes only for a single record). Concatenation itself adds no framing to existing V2 media units while avoiding any wire-format change and keeping every segment self-contained for independent seeking, resumption, and authentication.

## 7. 验收标准
## 7. Acceptance criteria

- [ ] 单文件打包后每档码率仅产出 1 个 `stream.m4s` 与 1 个 `.m3u8`；不存在明文 `init.mp4` 或逐片 `.m4s` / `.json`。
- [ ] Single-file packaging emits only 1 `stream.m4s` and 1 `.m3u8` per rendition, with no plaintext `init.mp4`, per-segment `.m4s`, or `.json` files.

- [ ] `.m3u8` 中 `EXT-X-MAP` 与全部 `EXT-X-BYTERANGE` 区间严格连续、无重叠、无空洞，且末区间满足 `lastOffset + lastLength === fileSize`（含端点末字节为 `fileSize - 1`；例：总长 1,200、末段 `200@1000` 时 HTTP 请求 `bytes=1000-1199`）。
- [ ] All `EXT-X-MAP` and `EXT-X-BYTERANGE` intervals in `.m3u8` are strictly contiguous with no gaps or overlaps, and the last slice satisfies `lastOffset + lastLength === fileSize` (inclusive last byte `fileSize - 1`; e.g., for a 1,200-byte file ending in `200@1000`, HTTP requests `bytes=1000-1199`).

- [ ] 多文件 V2 与单文件 V2 均强制 `hevc` 为 `hvc1`、拒绝 `hev1` 及声明不匹配（不静默改写标签，不推断或默认 codec）。
- [ ] Both multi-file V2 and single-file V2 enforce `hvc1` for `hevc` and reject `hev1` or mismatched declarations (no silent tag rewriting, no inference, no default codec).

- [ ] 真实高码率 H.264/HEVC 转码产物已核实实际 `moof`/`mdat` 分布（非仅看 FFmpeg 参数），且默认 `16 MiB` / 最大 `32 MiB` 有界缓冲通过首帧、Seek、ABR、播放至结束与峰值内存验收；多档打包未发生 `stream.m4s` 二次合并复制（B12）；验收服务器按区间流式读取且未整文件 `readFile()`（B13）。
- [ ] Real high-bitrate H.264/HEVC outputs have verified actual `moof`/`mdat` distributions (not just FFmpeg flags), and bounded buffering (`16 MiB` default / `32 MiB` max) passes first frame, seek, ABR, play-to-end, and peak-memory acceptance; multi-rendition packaging avoids merge copies of `stream.m4s` (B12); the acceptance server streams requested ranges without full-file `readFile()` (B13).

- [ ] 每个区间（含 `init`）均可独立用 `V2CtrFragmentLoader` / Worker 校验 HMAC、验证 `FINAL` 并解密还原出与源字节逐字节一致的明文。
- [ ] Every range (including `init`) can be independently authenticated (HMAC + `FINAL`) and decrypted by `V2CtrFragmentLoader` / Worker to match the source bytes identically.

- [ ] 浏览器（H.264、ABR、Seek、弱网 Range 续传）与 RustFS 验收通过，且服务端返回错误 `200`/`416`/错 `ETag`/篡改字节时均 fail closed。
- [ ] Browser acceptance (H.264, ABR, seeking, poor-network Range resumption) and RustFS acceptance pass, and the player fails closed on erroneous `200`/`416`, changed `ETag`, or tampered bytes.

- [ ] 现有多文件 V2 单元测试与回归测试全部保持通过。
- [ ] All existing multi-file V2 unit and regression tests continue to pass.

## 8. 验证计划
## 8. Verification plan

- **PHP 单元测试**：新增 `MediaPlaylistPackager` 单文件与多档测试（偏移连续性、加密 `init`、`EXT-X-MEDIA-SEQUENCE` 起始 17 与 65534/65535 边界、`hvc1` 正例与 `hev1` 拒绝、重复复合键零写入、跨 2 GiB/4 GiB 偏移处理与 `ftell()` 失败处理）。
- **PHP unit tests:** Add single-file and multi-rendition tests for `MediaPlaylistPackager` (offset contiguity, encrypted `init`, `EXT-X-MEDIA-SEQUENCE` start 17 and 65534/65535 boundaries, valid `hvc1` vs rejected `hev1`, zero writes on duplicate composite keys, 2 GiB/4 GiB offset handling and `ftell()` failures).

- **500 ms 验收媒体生成入口（B15）**：独立于 Workflow 与 `package-fixtures.php`，在验收阶段补充可复现的 FFmpeg 生成脚本/命令，并记录 FFmpeg 版本、源样本与输出路径；核实实际 playlist 所引用的每档分片的 `moof`/`mdat` 数量、内部时长分布和最大媒体单元字节数（`500 ms` 仅为转码目标，打包器不因外部输入是 700 ms 或 1s 而拒绝打包）。
- **500 ms acceptance media generator (B15):** Separate from Workflow and `package-fixtures.php`, add a reproducible FFmpeg command/script for acceptance media, recording FFmpeg version, source sample, and output paths. Inspect `moof`/`mdat` count, internal duration distribution, and max unit bytes across actual playlist references (`500 ms` is a transcoding target; the packager does not reject external inputs measuring 700 ms or 1 s).

- **Player / JS 互操作与浏览器测试**：更新 `player/test/v2-loader-interop.mjs` 与 `player/test/v2-browser.mjs`（不再把 MAP 改写为明文 init，并改用预生成元数据 + 按 Range 流式读取，断开即停读，避免整文件 `readFile()` — B13），覆盖：同一 URI 的 init/首片/中间片/末片、旧多文件首请求无 Range、`0/1024` 发送 `bytes=0-1023`、首次闭合请求无 `If-Range`、非零起点连续两次续传、并发双 Loader 跨区间版本变化（B11）、`resolveMediaObjectId` 签名刷新/异常/非法返回值与不同 CDN 隔离（B16）、`maxIncompleteMediaUnitBytes` 默认/最大/超限 `RangeError`/双实例隔离（B14）、Seek 取消旧请求、ABR 切档重新加载 init、4/8/16 MB 单元及多单元对照（B10）、跨域 RustFS；分别报告真实浏览器、RustFS 直连、CDN 代理与生产 CDN 结果，未执行环境标明未验证。
- **Player / JS interop and browser tests:** Update `player/test/v2-loader-interop.mjs` and `player/test/v2-browser.mjs` (removing plaintext init rewriting and switching to precomputed metadata + streaming range reads that abort on disconnect without full-file `readFile()` — B13) to cover: init/first/middle/last slices on one URI, legacy multi-file initial request without Range, `0/1024` sending `bytes=0-1023`, initial bounded request without `If-Range`, two successive resumptions from a nonzero slice start, concurrent two-loader cross-slice version changes (B11), `resolveMediaObjectId` signature refresh/throw/invalid return/CDN isolation (B16), `maxIncompleteMediaUnitBytes` default/max/overflow `RangeError`/multi-instance isolation (B14), seek cancellation, init reload on ABR switch, 4/8/16 MB single- vs multi-unit cases (B10), and cross-origin RustFS. Report real browsers, direct RustFS, CDN surrogate, and production CDN separately, marking untested environments as unverified.

## 9. 风险与回滚
## 9. Risks and rollback

- **风险 1（CDN Range 回源）**：若上游 CDN 未开启分片缓存（Slice Caching），单次 Seek 可能触发大文件整包回源。缓解：文档明确要求生产 CDN 开启 Range 回源 / Slice Caching，并验证首播与 Seek 延迟。
- **Risk 1 (CDN origin Range fetch):** If the CDN does not enable slice caching, a single seek may trigger a full-file origin fetch. Mitigation: document slice caching / Range origin fetch as a production prerequisite and measure startup and seek latency.

- **风险 2（`init` 与分片序列碰撞）**：已通过 REQ-6（方案 A：`init` 固定 `65535`，媒体分片 `0..65534`）消除；打包器与测试须强制断言边界。
- **Risk 2 (`init` and segment sequence collision):** Resolved by REQ-6 (Option A: `init` fixed at `65535`, media segments `0..65534`); packager and tests enforce the boundary.

- **回滚**：在单文件模式成为默认前，保留多文件 V2 打包与加载路径；出现问题时只需切换回多文件输出重新打包即可，无需改动底层密钥或 V2 加密格式。
- **Rollback:** Keep the multi-file V2 packaging and loading paths active until single-file mode becomes the default; if issues occur, switch back to multi-file output and repackage without changing keys or the V2 cipher format.

## 10. 待决问题
## 10. Open questions

- [x] **`init` 段的 `segmentSequence` 分配方案（已拍板：方案 A）**：保持 `Encryptor` 现有 `0..65535` 范围和 V2 preamble 不变，`init` 固定占用 `segmentSequence = 65535`，媒体分片使用 `0..65534`。
- [x] **`segmentSequence` allocation for the `init` segment (Decided: Option A):** Keep `Encryptor`'s existing `0..65535` range and V2 preamble unchanged; reserve `segmentSequence = 65535` for `init` and use `0..65534` for media segments.

- [x] **在 `packageSingleFile()` 与 `packageSingleFileRenditions()` 对象路径中加入 `videoCodec` 维度（已拍板：选项 A）**：采用 `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/stream.m4s`（`videoCodec` 仅接受小写 `h264`/`hevc`），同时明确 `hvc1` 三层责任边界。
- [x] **Include `videoCodec` in `packageSingleFile()` and `packageSingleFileRenditions()` object paths (Decided: Option A):** Use `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/stream.m4s` (`videoCodec` restricted to lowercase `h264`/`hevc`), with three-layer `hvc1` ownership.

- [x] **单文件 API 命名（已拍板）**：基于 Codec SDD 基线，新增 `MediaPlaylistPackager::packageSingleFile()` 与 `packageSingleFileRenditions()`，保留多文件默认布局。
- [x] **Single-file API naming (Decided):** On top of the codec SDD baseline, add `MediaPlaylistPackager::packageSingleFile()` and `packageSingleFileRenditions()`, keeping multi-file as the default layout.

- [x] **hls.js `rangeStart` / `rangeEnd` 开闭语义（已核实）**：hls.js（`1.7.3`）定义 `rangeStart` 为含（inclusive）、`rangeEnd` 为不含（exclusive），发 HTTP `Range` 时结束字节为 `rangeEnd - 1`；实施测试时同步覆盖 `EXT-X-MAP` 的 `init` 标识字段。
- [x] **hls.js `rangeStart` / `rangeEnd` inclusivity (Verified):** hls.js (`1.7.3`) defines `rangeStart` as inclusive and `rangeEnd` as exclusive, so the HTTP `Range` end byte is `rangeEnd - 1`; implementation tests will also verify the `EXT-X-MAP` `init` marker field.

- [x] **高码率 MP4 单元与有界缓冲策略（已拍板：B10）**：转码层目标 `500 ms` 内部 `moof`/`mdat`（保持 HLS 分片时长、HTTP 粒度、V2 Record 不变）+ Loader 默认 `16 MiB` / 最大 `32 MiB` 有界缓冲（消除反复 `concat()`/`slice()` 复制）。**状态**：设计已确认；参数待真实高码率产物与浏览器验收后定稿。
- [x] **High-bitrate MP4 unit and bounded buffer policy (Decided: B10):** Transcoder targets `500 ms` internal `moof`/`mdat` (keeping HLS segment duration, HTTP granularity, and V2 record format unchanged) plus a loader buffer cap of `16 MiB` default / `32 MiB` max (eliminating repeated `concat()`/`slice()` copies). **Status:** Design confirmed; parameters to be finalized after real high-bitrate and browser acceptance.

- [x] **HEVC `hvc1` 策略（已拍板：C7）**：多文件 V2 与单文件 V2 统一强制 `hvc1`、拒绝 `hev1`，仅限 V2 打包契约，不扩大至通用 FFmpeg 及非 V2 输出。
- [x] **HEVC `hvc1` policy (Decided: C7):** Both multi-file V2 and single-file V2 enforce `hvc1` and reject `hev1`, scoped strictly to V2 packaging contracts and not general FFmpeg or non-V2 outputs.

- [x] **公开缓冲上限配置（已拍板：B14）**：`maxIncompleteMediaUnitBytes?: number`（字节，默认 `16 MiB`，最大 `32 MiB`，正安全整数，非法/超限构造抛 `RangeError`，按实例隔离）。
- [x] **Public buffer cap option (Decided: B14):** `maxIncompleteMediaUnitBytes?: number` (bytes, default `16 MiB`, max `32 MiB`, positive safe integers only, invalid/out-of-range throws `RangeError` at construction, per-instance isolation).

- [x] **跨 Loader 物理对象标识（已拍板：B16）**：默认 `origin + pathname`，并提供同步 `resolveMediaObjectId?: (url: string) => string` 回调（仅用于会话状态，不改请求 URL；回调异常或非法返回 fail closed）。
- [x] **Physical object identity across loaders (Decided: B16):** Default `origin + pathname` with synchronous `resolveMediaObjectId?: (url: string) => string` callback (session state only, never modifies request URL; throws/invalid returns fail closed).

## 11. 实施记录
## 11. Implementation notes

**当前状态（严格区分三态）：**
**Current status (three distinct states):**
- **设计已确认**：全部决策（含方案 A、`init=65535`、`packageSingleFile()` + `packageSingleFileRenditions()`、`B10`、`C7`、`B14`、`B16`、`C12`）均已写入正文并完成四轮复核收口。
- **Design confirmed:** All decisions (Option A, `init=65535`, `packageSingleFile()` + `packageSingleFileRenditions()`, `B10`, `C7`, `B14`, `B16`, and `C12`) are incorporated into the body after four review rounds.
- **代码已实现**：**阶段 2（PHP 打包侧，提交 `d7e236b`）、阶段 3（Player JS / Loader / 类型侧，提交 `ee4283c`）、`B13` 流式 Range 验收服务（`player/test/streaming-range-server.mjs` + `v2-browser.mjs`）及 `B15` 500 ms 媒体生成脚本（`experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh`）均已完成**。
- **Implemented in code:** **Phase 2 (PHP packager, commit `d7e236b`), Phase 3 (player JS / loader / types, commit `ee4283c`), `B13` streaming Range acceptance server (`player/test/streaming-range-server.mjs` + `v2-browser.mjs`), and `B15` 500 ms media generator script (`experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh`) are complete**.
- **测试已通过**：**部分通过**——PHP 侧 `CtrHmacV2Test.php`（`OK (10 tests, 106 assertions)`）；JS 侧 `npm run check`、`test:v2-loader`、`test:v2-worker`、`test:playback-info`、`test:playback-session`、`test:error-classification` 全部通过；`test/v2-streaming-range-test.mjs` 通过（>4 GiB 稀疏文件首/中/末闭合 Range 无 `If-Range`、两次续传、失配/越界 `416`、并发取消隔离及 `bytesRead === sliceLength`）。本机已安装 **FFmpeg `9.1`** 并实测打包 10s 1080p 测试源的 5 档媒体（`h264/360/720/1080` + `hevc(hvc1)/720/1080`，含独立 AAC 音轨）：`packageSingleFileRenditions()` 产出 **2 组 / 5 对象**、`packageRenditions()` 产出 **2 组 / 15 对象**，真实 `avc1`/`hvc1` `init.mp4` 均通过 `InitVideoCodecValidator`。**实测发现（B15）**：FFmpeg `9.1` 对 `-f hls` 直接传 `-frag_duration 500000` 会静默忽略（实测 `moofCount=1`，`h264-1080` 单片 `maxMoofMdatBytes=2,228,510`）；传 `-hls_segment_options frag_duration=500000:...` 则会把第 0 片冲刷进 `init.mp4`（`1.9 MB`、`seg-00000.m4s` 仅 `24 B`）；两步 `-f mp4` → `-c copy -f hls` 也会重新合并回 `moofCount=1`。后续 500 ms 细分需改为「输出 500 ms fragmented MP4 后按 `moof`/`mdat` 组切分」。Docker Chromium 浏览器播放、RustFS 直连、CDN 代理与生产 CDN 验收**尚未执行**。
- **Tests passed:** **Partial** — PHP `CtrHmacV2Test.php` (`OK (10 tests, 106 assertions)`); JS `npm run check`, `test:v2-loader`, `test:v2-worker`, `test:playback-info`, `test:playback-session`, and `test:error-classification` all passed; `test/v2-streaming-range-test.mjs` passed (>4 GiB sparse file head/mid/tail bounded ranges without `If-Range`, two resumptions, mismatch/OOB `416`, concurrent abort isolation, and `bytesRead === sliceLength`). **FFmpeg `9.1`** was installed locally and used to generate and package a 10 s 1080p 5-rendition test ladder (`h264/360/720/1080` + `hevc(hvc1)/720/1080` with independent AAC audio): `packageSingleFileRenditions()` produced **2 groups / 5 objects** and `packageRenditions()` produced **2 groups / 15 objects**, with real `avc1`/`hvc1` `init.mp4` passing `InitVideoCodecValidator`. **Measured finding (B15):** on FFmpeg `9.1`, passing `-frag_duration 500000` directly to `-f hls` is silently ignored (`moofCount=1`, `h264-1080` `maxMoofMdatBytes=2,228,510`); passing `-hls_segment_options frag_duration=500000:...` flushes segment 0 into `init.mp4` (`1.9 MB`, `seg-00000.m4s` only `24 B`); and two-step `-f mp4` → `-c copy -f hls` re-coalesces back to `moofCount=1`. Real 500 ms HLS segmentation should emit a 500 ms fragmented MP4 and group `moof`/`mdat` pairs into HLS segments. Docker Chromium playback, direct RustFS, CDN surrogate, and production CDN acceptance have **not yet been run**.

## 12. 联合复评意见（2026-12-20，待维护者处理）
## 12. Joint review (2026-12-20, pending maintainer response)

建议保留独立 V2 单元拼接、`packageSingleFile()` 和 init 序号 `65535`。以下是静态评审意见，供下一轮修订，不替代第 10 节决策或运行验收。
Keep concatenated independent V2 units, `packageSingleFile()`, and init sequence `65535`. These static review comments are for the next revision and do not supersede §10 decisions or runtime acceptance.

### 12.1 实施前阻塞项
### 12.1 Implementation blockers

- [x] **B1 · P0 · 兼容性基线与多档发布（GOAL-4、§5、§10）** — 已合入正文（以 Codec SDD 为基线，同步规划 `packageSingleFile()` 与 `packageSingleFileRenditions()`）。
- [x] **B1 · P0 · Compatibility and multi-rendition publication (GOAL-4, §5, §10)** — Incorporated into body (codec SDD baseline, adding both `packageSingleFile()` and `packageSingleFileRenditions()`).

- [x] **B2 · P0 · 区间识别（REQ-4、§5、§6）** — 已合入正文（`0/0` 或缺失走多文件，`0 <= start < end` 安全整数走单文件，畸形区间发请求前拒绝）。
- [x] **B2 · P0 · Range detection (REQ-4, §5, §6)** — Incorporated into body (`0/0` or absent uses multi-file, safe integers with `0 <= start < end` use single-file, malformed bounds rejected pre-fetch).

- [x] **B3 · P0 · init 回调（REQ-5、§6）** — 已合入正文（移除 `context.part`，以 `context.frag?.sn === 'initSegment'` 识别并通过 `onSuccess.data` 一次返回）。
- [x] **B3 · P0 · Init callback (REQ-5, §6)** — Incorporated into body (removed `context.part`; use `context.frag?.sn === 'initSegment'` and return once in `onSuccess.data`).

### 12.2 需补充的打包与播放契约
### 12.2 Packaging and playback contracts to complete

- [x] **B4 · P1 · 对象 URI 与 HEVC（REQ-1、REQ-1a、§6）** — 已合入正文（选项 A 路径顺序、根相对路径与 `hvc1` 三层责任）。
- [x] **B4 · P1 · Object URI and HEVC (REQ-1, REQ-1a, §6)** — Incorporated into body (Option A path order, root-relative URIs, and three-layer `hvc1` ownership).

- [x] **B5 · P1 · 源清单与序号（REQ-6、§6、§9）** — 已合入正文（保留 `EXT-X-MEDIA-SEQUENCE`、`0..65534`、拒绝已有 `BYTERANGE`、`EXT-X-VERSION >= 7`）。
- [x] **B5 · P1 · Source playlists and numbering (REQ-6, §6, §9)** — Incorporated into body (preserve `EXT-X-MEDIA-SEQUENCE`, `0..65534`, reject source `BYTERANGE`, `EXT-X-VERSION >= 7`).

- [x] **B6 · P1 · 长度、续传与版本（REQ-4、§6）** — 已合入正文（区分 `objectLength`/`sliceLength`、会话内强 `ETag` 校验与预算内续传）。
- [x] **B6 · P1 · Lengths, resumption, and versioning (REQ-4, §6)** — Incorporated into body (separate `objectLength`/`sliceLength`, per-object strong `ETag`, resume within budget).

- [x] **B7 · P1 · 大文件与部署（§5、§6、§9）** — 已合入正文（64 位 PHP、`ftell()` 失败处理、共享暂存根、CDN/CORS、首版排除 `WorkflowRunner`）。
- [x] **B7 · P1 · Large files and deployment (§5, §6, §9)** — Incorporated into body (64-bit PHP, `ftell()` errors, shared staging root, CDN/CORS, `WorkflowRunner` excluded initially).

### 12.3 验收与勘误
### 12.3 Acceptance and corrections

- [x] **B8 · P1 · 端到端验收（§7、§8）** — 已合入第 8 节验证计划。
- [x] **B8 · P1 · End-to-end acceptance (§7, §8)** — Incorporated into §8 verification plan.

- [x] **B9 · P2 · 计算口径（§6、§7）** — 已合入正文（`40 + 56 × recordCount`、`lastOffset + lastLength === fileSize`）。
- [x] **B9 · P2 · Accounting (§6, §7)** — Incorporated into body (`40 + 56 × recordCount`, `lastOffset + lastLength === fileSize`).

## 13. 第三轮复核：上一轮落实情况与源码差距（2026-12-20）
## 13. Third review: follow-up status and implementation gaps (2026-12-20)

复核基线：当前工作区的两份 `Review` 文档，源码 `a9b6745`。保留第 12 节原始勾选记录。“已落实”表示正文已明确要求，不表示代码或验收已完成。本轮证据为静态源码核对和一次 Node 解析器最小实验；未执行完整 PHPUnit、真实视频浏览器、RustFS 或生产 CDN 验收。
Baseline: both working-tree SDDs in `Review`, with source at `a9b6745`. The original §12 checkmarks are preserved. “Incorporated” means the body specifies a requirement, not that implementation or acceptance is complete. Evidence consists of static source inspection and a minimal Node parser experiment. The full PHPUnit suite, real-video browser playback, RustFS, and production CDN acceptance were not run.

**结论：** 建议保留第 10 节决策。B1、B2、B3、B5、B7 的设计已落实，B8 已纳入计划，B4、B6、B9 仍需统一正文。另有四个实施问题：单个 MP4 媒体单元的缓冲上限、跨 Loader 状态、多档写入成本和验收服务器整文件读取。优先处理 B10，再用真实转码产物验证目标码率。
**Conclusion:** Retain the §10 decisions. B1, B2, B3, B5, and B7 are incorporated in the design; B8 is planned; B4, B6, and B9 still need textual reconciliation. Four implementation issues remain: buffering one MP4 media unit, state across loaders, multi-rendition write costs, and whole-file reads in the test server. Prioritize B10, then verify target bitrates with actual transcoder output.

### 13.1 逐项核对 B1 至 B9
### 13.1 Verification of B1 through B9

**B1 · 设计已落实（GOAL-4、§5、§10）。** 以 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) 迁移后的 API 为基线，多文件默认，新增 `packageSingleFile()` 与 `packageSingleFileRenditions()`，每档仅一个物理对象条目。当前 [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 尚无这两个入口。多档返回值应按复合键叶子数而非 codec 分组数验收，参见 Codec §13.2 C8。
**B1 · Design incorporated (GOAL-4, §5, §10).** Use the migrated [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) API as the baseline, default to multi-file, and add `packageSingleFile()` and `packageSingleFileRenditions()` with one physical object entry per rendition. Neither entry exists in the current [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php). Count composite-key leaves rather than codec groups in multi-rendition acceptance; see codec §13.2 C8.

**B2 · 设计已落实（REQ-4、§5、§6）。** hls.js 1.7.3 的 `0/0` 与两端均缺失走多文件，安全整数 `0 <= start < end` 走单文件，非法组合发请求前拒绝。当前 [Loader](../../player/src/v2-fragment-loader.js) 只在续传时自行设置开放尾 Range。测试须观察最终发出的请求头，包括合并宿主 `requestOptions` 后的结果，并断言畸形参数触发零次 fetch。
**B2 · Design incorporated (REQ-4, §5, §6).** Treat hls.js 1.7.3’s `0/0` and two absent bounds as multi-file, accept safe integers satisfying `0 <= start < end` for single-file, and reject malformed combinations before fetching. The current [loader](../../player/src/v2-fragment-loader.js) sets its own open-ended Range only on resumption. Inspect the final outgoing headers after merging host `requestOptions`, and assert zero fetches for malformed inputs.

**B3 · 设计已落实（REQ-5、§6）。** `frag.sn === 'initSegment'` 是识别依据。当前媒体路径在 `onProgress` 输出完整单元，`onSuccess` 返回空缓冲区；单文件 init 必须另走整段验证并返回完整数据的路径。验收应断言 init 成功一次、进度输出零次、字节与源一致，失败时两种数据回调均不输出；同时保留多文件明文 init 的回归用例。
**B3 · Design incorporated (REQ-5, §6).** Identify init by `frag.sn === 'initSegment'`. The current media path emits complete units via `onProgress` and returns an empty buffer via `onSuccess`. Single-file init requires separate whole-unit verification and a full payload. Assert one successful init callback, zero progress emissions, and source-identical bytes; on failure neither callback may emit data. Retain a legacy plaintext init regression case.

**B4 · 基本落实，示例仍有歧义（REQ-1、REQ-1a、§6）。** 正文已采用版本优先路径和 `hvc1` 三层职责，打包步骤 3 仍写 `<relative>`。建议改为 `<rootRelative>`，示例使用 `/media/000000000000002a/7/release-1/h264/720/stream.m4s`。从嵌套 playlist 解析 MAP 和媒体行，经过发布层签名后应仍定位同一对象。HEVC 前置条件与多文件适用范围见 Codec §13.2 C7。
**B4 · Mostly incorporated; the example is ambiguous (REQ-1, REQ-1a, §6).** The body adopts version-first paths and three-layer `hvc1` ownership, but packaging step 3 still says `<relative>`. Use `<rootRelative>` and illustrate it with `/media/000000000000002a/7/release-1/h264/720/stream.m4s`. Resolve MAP and media lines from a nested playlist and verify that publication-time signing still identifies the same object. See codec §13.2 C7 for HEVC prerequisites and multi-file scope.

**B5 · 设计已落实（REQ-3、REQ-6、§9）。** 保留源 `EXT-X-MEDIA-SEQUENCE`、单文件 init 固定 `65535`、输出版本至少 7、拒绝已有区间或错误 MAP。现有 [PHP 边界测试](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 对多文件允许首片 `65535`；不要将新限制施加给旧布局。补测单文件起始 17 时 65,518 片通过、65,519 片失败，起始 65534 时仅 1 片通过，起始 65535 时 1 片也失败。
**B5 · Design incorporated (REQ-3, REQ-6, §9).** Preserve source `EXT-X-MEDIA-SEQUENCE`, reserve `65535` for single-file init, emit version 7 or higher, and reject pre-existing ranges or invalid MAP placement. Existing [PHP boundary tests](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) allow a multi-file first sequence of `65535`; do not apply the new limit to the legacy layout. For single-file, test 65,518 versus 65,519 segments starting at 17, only one segment allowed at 65534, and even one rejected at 65535.

**B6 · 部分落实（REQ-4、§4 错误处理、§6）。** 已区分物理、逻辑和响应长度，但“返回的数据不足须报错中止”与预算内续传仍有冲突。建议区分三种结果：响应头合法但读取中断或提前 EOF 时，在满足续传条件且有预算时恢复；状态码、区间、对象版本或完整性错误立即终止；预算耗尽、无法恢复或收齐声明长度仍缺 `FINAL` 时最终失败。成功的数据不得重复输出。会话状态归属见 B11。
**B6 · Partial (REQ-4, §4 errors, §6).** Physical, logical, and response lengths are distinct, but mandatory failure on insufficient data still conflicts with budgeted resumption. Separate three outcomes: resume an interrupted read or early EOF after valid headers when eligible and within budget; terminate immediately on status, range, object-version, or integrity errors; fail finally when the budget is exhausted, recovery is impossible, or the declared length arrives without `FINAL`. Never emit successful data twice. See B11 for session ownership.

**B7 · 设计已落实（§4、§5）。** 已要求 64 位 PHP、检查 `ftell()`、共享暂存根、分片上传、CORS 和版本保留，并明确首版排除 Workflow。验收须分别覆盖大绝对偏移、单个媒体单元大小和进程峰值内存；仅验证文件超过 4 GiB，不能证明其中每个单元均可播放。
**B7 · Design incorporated (§4, §5).** The text requires 64-bit PHP, `ftell()` checks, a shared staging root, multipart uploads, CORS, and version retention, and excludes Workflow initially. Test large absolute offsets, individual media unit sizes, and process peak memory separately. A file exceeding 4 GiB does not establish that every unit within it is playable.

**B8 · 已纳入计划，尚无本功能的端到端通过证据（§8）。** [互操作测试](../../player/test/v2-loader-interop.mjs) 和[浏览器服务](../../player/test/v2-browser.mjs) 仍匹配开放尾 Range。服务还将 MAP 改写为独立 init。保留旧多文件场景，另建单文件场景；分别报告真实浏览器、RustFS 直连、CDN 代理与生产 CDN 的结果，未执行的环境标明未验证。
**B8 · Planned; no end-to-end pass for this feature yet (§8).** The [interop test](../../player/test/v2-loader-interop.mjs) and [browser server](../../player/test/v2-browser.mjs) still match open-ended ranges. The server also rewrites MAP to a separate init. Preserve the legacy case and add a distinct single-file case. Report real browsers, direct RustFS, CDN surrogate, and production CDN separately, marking untested environments as unverified.

**B9 · 部分落实（REQ-3、§6、§7）。** §6 的开销 `40 + 56 × recordCount` 已正确；REQ-3 也已使用排他终点，但 §7 中英文仍称最后一个字节偏移等于文件大小。例：总长 1,200，末段 `200@1000`，HTTP 请求是 `bytes=1000-1199`，最后字节为 1,199，排他终点才是 1,200。建议 §7 直接采用 `lastOffset + lastLength === fileSize`。
**B9 · Partial (REQ-3, §6, §7).** The §6 overhead `40 + 56 × recordCount` and the exclusive end in REQ-3 are correct, but both languages in §7 still equate the last byte offset with file size. For a 1,200-byte file ending in `200@1000`, HTTP requests `bytes=1000-1199`; the last byte is 1,199 and only the exclusive end is 1,200. Use `lastOffset + lastLength === fileSize` directly in §7.

### 13.2 B10 · P0 · 高码率播放前须验证 2 MiB 缓冲上限
### 13.2 B10 · P0 · Verify the 2 MiB buffer limit before high-bitrate acceptance

**源码事实。** [v2-fragment-loader.js](../../player/src/v2-fragment-loader.js) 的 `parseMediaFragments()` 等到完整 `moof` 和对应 `mdat` 后才返回媒体单元。每条记录处理完后，调用方先输出完整单元，再检查 `pendingClear.length > 2 * 1024 * 1024`，超限抛出 `Incomplete MP4 fragment exceeded the 2 MiB streaming limit`。上限针对解析后未完成的明文余量，不是物理文件、HTTP 响应、整条 HLS 分片或每个已完成单元的固定大小上限。
**Source behavior.** In [v2-fragment-loader.js](../../player/src/v2-fragment-loader.js), `parseMediaFragments()` waits for a complete `moof` and matching `mdat`. After each record the caller emits complete units, then checks `pendingClear.length > 2 * 1024 * 1024` and throws `Incomplete MP4 fragment exceeded the 2 MiB streaming limit` on overflow. This bounds the incomplete plaintext remainder after parsing, not the physical file, HTTP response, whole HLS segment, or every completed unit by size alone.

**为何影响两种布局。** 一个 HLS 区间可含多组 MP4 媒体单元，记录边界又可以穿过任意 box。按 8 Mbps、4 秒粗算，一个分片约为 4,000,000 字节；若只有一组很大的 `moof/mdat`，其未完成余量可能先超限。相同总字节数拆成多组较小单元则可能正常输出。码率只能估算总量，必须检查实际转码产物的 box 分布和峰值，不能仅凭分辨率或 codec 判定失败。
**Why both layouts are affected.** One HLS slice can contain multiple MP4 media units, and record boundaries may cross any box. At 8 Mbps for four seconds, a segment is roughly 4,000,000 bytes. With a single large `moof/mdat` pair, the incomplete remainder may exceed the cap before completion. Several smaller pairs of the same total size can succeed. Bitrate only estimates the total; inspect actual box distributions and peaks rather than predicting failure from resolution or codec alone.

**已执行的最小复现。** 在 Node 中提取当前 `parseMediaFragments()`，构造总长 4,000,000 字节的两组对照输入。每个单元由 8 字节空 `moof` 和填满剩余长度的 `mdat` 组成，使用大端 32 位 box 长度。每次追加 65,536 字节，末次取余数，拼接上次 remainder 后调用原解析函数，累计输出数量并按调用方的同一条件检查余量，首次超限即停。
**Minimal reproduction executed.** Extract the current `parseMediaFragments()` in Node and construct two inputs of 4,000,000 bytes each. Each unit contains an empty eight-byte `moof` and an `mdat` filling the rest, with big-endian 32-bit box sizes. Append 65,536 bytes at a time, taking the remainder on the last iteration. Prepend the previous remainder, call the original parser, count emitted units, and apply the caller’s exact remainder check, stopping at the first overflow.

- **实验 A：** 1 组 4,000,000 字节。第 33 次输入后输出 0 组，余量 2,162,688 字节，大于 2,097,152，满足 Loader 的报错条件。
- **Case A:** One 4,000,000-byte pair. After input 33, zero pairs emitted and 2,162,688 bytes remained, exceeding 2,097,152 and satisfying the loader’s error condition.
- **实验 B：** 2 组各 2,000,000 字节。累计输出 2 组，最终余量 0，未触发限制。
- **Case B:** Two 2,000,000-byte pairs. Both emitted, final remainder zero, and the limit was never triggered.

**证据边界。** 模拟 box 仅用于验证长度和缓冲行为，不是可解码视频。实验未经过网络、Worker、完整 Loader 或 MSE，因此证明的是源代码条件可触发，不是某条真实 HEVC 视频已经播放失败。
**Evidence boundary.** Synthetic boxes exercise lengths and buffering only; they are not decodable video. The experiment did not run through the network, Worker, complete loader, or MSE. It demonstrates a reachable source condition, not a playback failure for a specific real HEVC video.

- [ ] **B10 关闭条件：** 明确支持的最大媒体单元、未完成明文预算和超限行为。评估转码时细分 MP4 单元或调整有界缓冲策略，不直接移除上限。加入恰好 2 MiB、下一条记录仍未完成、跨界时刚好完成、4/8/16 MB 单元与等总长多单元用例。对两种布局的真实高码率 H.264/HEVC 记录最大 `moof/mdat`、峰值余量、进程峰值内存、首帧、Seek 和播放至结束结果。
- [ ] **B10 closure:** Specify the supported media unit size, incomplete plaintext budget, and overflow behavior. Evaluate smaller MP4 units at transcode time or a revised bounded buffer policy rather than simply removing the cap. Test exactly 2 MiB, an incomplete next record boundary, completion on the crossing record, 4/8/16 MB units, and multiple units of equal total size. For real high-bitrate H.264/HEVC in both layouts, record maximum `moof/mdat` size, peak remainder, process peak memory, first frame, seek, and playback to completion.

### 13.3 B11 至 B13：实施与验收差距
### 13.3 B11 through B13: implementation and acceptance gaps

**B11 · P1 · 对象版本状态不能只放在一次加载中。** [播放器入口](../../player/src/index.js) 的 `fLoader` 从当前会话构造 Loader；[加载器](../../player/src/v2-fragment-loader.js) 的 `etag`、`totalLength` 和 `verifiedOffset` 是一次加载内的局部变量。一个实例的续传校验无法覆盖另一个实例加载的 init、媒体或 Seek 区间。建议会话持有按不可变物理对象区分的强 ETag 和 `objectLength`，区间起止、续传偏移、解析余量和取消信号仍归单次请求链所有。
**B11 · P1 · Object versions must outlive a single load.** The `fLoader` in the [player entry](../../player/src/index.js) constructs loaders from the active session; `etag`, `totalLength`, and `verifiedOffset` in the [loader](../../player/src/v2-fragment-loader.js) are local to one load. Resumption checks in one instance cannot cover init, media, or seek slices in another. Keep strong ETag and `objectLength` per immutable physical object in the session; keep slice bounds, resume offset, parser remainder, and cancellation signal local to one request chain.

- [ ] **B11 关闭条件：** 定义对象标识来源和签名更新时的比较规则，不要求播放器解析 codec 路径。用两个 Loader 并发读取同一对象，响应顺序互换时仍须发现 ETag 或总长变化；不同档位允许不同值。Seek 后旧请求不得再输出或覆盖新状态；切回同一对象仍检查原版本；新 `load()` 与 `destroy()` 释放旧会话状态。
- [ ] **B11 closure:** Define the source of object identity and comparison rules across signature refreshes without requiring codec path parsing. With two loaders reading the same object concurrently, detect a changed ETag or total length in either response order; allow different values for different renditions. A cancelled pre-seek request must not emit or overwrite new state. Check the original version on switching back. Release old session state on a new `load()` or `destroy()`.

**B12 · P1 · 多档打包避免二次复制。** 现有 `MediaPlaylistPackager::packageRenditions()` 逐档调用 `package()`，再由 `mergeDirectory()` 使用 `stream_copy_to_stream()` 将临时产物复制进发布根。流式复制限制了内存，却仍要完整读写一次大对象。建议共享源清单解析、复合键预检、对象路径和发布清理，单文件逐档直接写入同一个 staging 根下各自的最终相对路径，整批成功后仅发布一次。
**B12 · P1 · Avoid a second copy when packaging renditions.** The existing `MediaPlaylistPackager::packageRenditions()` calls `package()` per rendition, then `mergeDirectory()` uses `stream_copy_to_stream()` to copy staged artifacts into the release root. Streaming bounds memory but still reads and writes the entire large object again. Share playlist parsing, composite-key preflight, path construction, publication, and cleanup. Write each single-file rendition directly to its final relative path in one staging root and publish once after the entire batch succeeds.

- [ ] **B12 关闭条件：** 验证尾部重复键在写入前失败、第二档中途失败不发布第一档、既有发布目录不被覆盖、成功返回的路径均指向最终目录。记录大文件批次的临时空间峰值和实际复制字节，确认没有为合并再复制 `stream.m4s`。本地目录 `rename()` 与远端分片上传后的版本切换分别验收。
- [ ] **B12 closure:** Verify that a trailing duplicate fails before writes, failure midway through rendition two does not publish rendition one, existing release directories remain intact, and returned paths point to the final directory. Record peak temporary space and copied bytes for a large batch to verify no merge copy of `stream.m4s`. Test local directory `rename()` separately from remote release switching after multipart upload.

**B13 · P1 · 验收服务器不能每次整文件读取。** `player/test/v2-browser.mjs` 的 `/media/` 分支先 `readFile()` 读取整个对象并计算摘要，再解析 Range，且当前仅接受开放尾续传。对数 GiB 文件，即使请求几 KiB，也会先承担整文件读取和内存成本，无法用于评估随机 Seek。建议预先准备稳定的对象元数据，按请求区间流式读取，断开后停止读取；不要每次重新计算整文件摘要。
**B13 · P1 · Avoid whole-file reads per acceptance request.** The `/media/` handler in `player/test/v2-browser.mjs` uses `readFile()` and hashes the entire object before parsing Range, currently accepting only open-ended resumption. Even a few KiB requested from a multi-GiB file incurs full-file reads and memory cost, distorting random seek measurements. Prepare stable object metadata in advance, stream only the requested interval, stop reading on disconnect, and avoid recomputing a full-file digest per request.

- [ ] **B13 关闭条件：** 对超过 4 GiB 的对象请求首段、中间段和末段，验证首次闭合请求无 `If-Range`、两次续传起点准确、尾端不变。并发读取不同区间并取消其中一个，确认另一请求正常完成。分别记录客户端接收字节、服务端实际读取字节、CDN 回源字节与峰值内存；浏览器收到 `206` 不能单独证明源站没有整包读取。
- [ ] **B13 closure:** Request first, middle, and final slices of an object larger than 4 GiB. Verify the initial bounded request omits `If-Range`, two resumptions start at the correct offsets, and the end stays fixed. Read distinct ranges concurrently and cancel one without affecting the other. Record client bytes received, actual server bytes read, CDN origin bytes, and peak memory separately. A browser `206` alone does not establish bounded origin reads.

## 14. 第四轮复核：源码入口与实施条件（2026-12-20）
## 14. Fourth review: source entry points and implementation criteria (2026-12-20)

复核基线为当前 `Review` 正文和源码 `a9b6745`。B1 至 B13 的主要要求已进入正文或验证计划。保留 B10 协同方案和 C7 双布局 HEVC 决策；`500 ms`、`16 MiB`、`32 MiB` 仍是待实测的初始参数。以下为静态源码核对及实施建议，不代表已经改动代码或通过浏览器、RustFS、CDN 验收。共用 init 测试数据和 AVC 支持范围见 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §14。
This review compares the current `Review` text with source at `a9b6745`. The main B1 through B13 requirements are in the body or verification plan. Retain B10’s combined approach and C7’s HEVC policy for both layouts; `500 ms`, `16 MiB`, and `32 MiB` remain initial values pending measurement. The following static findings and implementation proposals do not indicate code changes or passing browser, RustFS, or CDN acceptance. See §14 of the [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) for shared init fixtures and AVC support.

### 14.1 B14 · P1 · 有界缓冲缺少公开配置契约
### 14.1 B14 · P1 · Bounded buffering lacks a public configuration contract

**源码与影响。** [HlsCtrPlayer](../../player/src/index.js) 构造时已校验 `keyRequestTimeoutMilliseconds`，并在 `fLoader` 构造器中向每个加载实例传参。[HlsCtrPlayerOptions](../../player/src/index.d.ts) 是独立的公开类型声明。[V2CtrFragmentLoader](../../player/src/v2-fragment-loader.js) 当前直接比较 `pendingClear.length > 2 * 1024 * 1024`。仅修改比较常量不会提供 §4 所说的可配置上限；只改运行时代码也会使 TypeScript 调用方缺少类型支持。
**Source and impact.** [HlsCtrPlayer](../../player/src/index.js) already validates `keyRequestTimeoutMilliseconds` during construction and passes options to each loader through the `fLoader` constructor. [HlsCtrPlayerOptions](../../player/src/index.d.ts) is a separate public declaration. [V2CtrFragmentLoader](../../player/src/v2-fragment-loader.js) currently compares `pendingClear.length > 2 * 1024 * 1024` directly. Changing only the constant would not expose the configurable cap in §4, and changing only runtime code would omit TypeScript support.

**建议补入 §5。** 暂拟播放器实例选项 `maxIncompleteMediaUnitBytes?: number`，单位为字节，省略时为 `16,777,216`，最大 `33,554,432`，仅接受正安全整数。构造时拒绝零、负数、小数、非有限数、字符串和超上限值，不静默截断。两种 V2 布局共用此设置，实例间互不影响。该名称与输入校验细节待维护者确认。
**Proposed addition to §5.** Consider a per-player option `maxIncompleteMediaUnitBytes?: number` in bytes, defaulting to `16,777,216` when omitted, with a maximum of `33,554,432`. Accept only positive safe integers. Reject zero, negatives, fractions, nonfinite numbers, strings, and values over the maximum at construction without silently clamping. Apply it to both V2 layouts and isolate player instances. The name and validation details await maintainer confirmation.

- [ ] **B14 关闭条件：** 公开声明、运行时校验、Loader 传参与使用说明一致。测试默认值、最大值、上限加一、两个不同配置的实例以及切档后新建 Loader。按 §13.2 验证“解析后未完成余量恰好达限”“超过上限仍未完成”“本次跨界但已形成完整单元”三种情况。单独记录进程峰值内存；该配置不等于 Worker、网络响应、完整 init 和 MSE 的合计预算。
- [ ] **B14 closure:** Align the public declaration, runtime validation, loader wiring, and usage documentation. Test defaults, maximum, maximum plus one, two differently configured players, and new loaders after switching renditions. Following §13.2, test incomplete remainder exactly at the limit, still incomplete above it, and a unit completed by the input that crosses the threshold. Measure process peak memory separately; this setting is not a combined budget for the Worker, network responses, complete init, and MSE.

### 14.2 B15 · P1 · 指定生成 500 ms 验收媒体的入口
### 14.2 B15 · P1 · Assign ownership for generating 500 ms acceptance media

**源码与影响。** [package-fixtures.php](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) 从 `hls-ctr-progressive-demo/output` 读取已有的 `abrt-*.m3u8` 和 `hevc-crf-32.m3u8`。脚本调用打包器，不负责转码。[演示服务](../../experiments/hls-ctr-progressive-demo/server.mjs) 第 184 至 189 行虽使用 `-frag_duration 500000`，该命令输出的是独立的 `fragmented.mp4`。这条命令不能证明上述 HLS 清单引用的 H.264 和 HEVC 分片也按 500 ms 细分。首版又明确排除 Workflow，因此要指定实际生成这些清单及分片的入口。
**Source and impact.** [package-fixtures.php](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) consumes existing `abrt-*.m3u8` and `hevc-crf-32.m3u8` files from `hls-ctr-progressive-demo/output`. It packages rather than transcodes. Although lines 184 through 189 of the [demo server](../../experiments/hls-ctr-progressive-demo/server.mjs) use `-frag_duration 500000`, that command writes a separate `fragmented.mp4`. It cannot establish 500 ms fragmentation in H.264 and HEVC segments referenced by those HLS playlists. Since Workflow is initially excluded, identify the actual producer of these playlists and segments.

- [ ] **B15 关闭条件：** 在 §8 写明可复现的媒体生成命令或脚本、FFmpeg 版本、源样本和输出路径。沿实际 playlist 引用检查每档的 HLS 时长、每片 `moof/mdat` 数量、内部时长分布和最大媒体单元字节数。验证关键帧与跨档 HLS 边界仍对齐，内部细分没有增加每片的常规 HTTP 请求数。`500 ms` 是转码目标，不应仅因外部输入实测为 700 ms 或 1 秒就拒绝打包；按封装规则与实际缓冲预算验收。
- [ ] **B15 closure:** Document the reproducible media-generation command or script, FFmpeg version, source sample, and output paths in §8. Follow the actual playlist references per rendition and inspect HLS duration, `moof/mdat` count per segment, internal duration distribution, and maximum unit bytes. Verify aligned keyframes and HLS boundaries across renditions and unchanged normal HTTP request counts per segment. `500 ms` is a transcoding target; do not reject external input solely because it measures 700 ms or one second. Evaluate container rules and actual buffering requirements.

### 14.3 B16 · P1 · 明确跨 Loader 的物理对象标识
### 14.3 B16 · P1 · Specify physical object identity across loaders

**源码与影响。** §6 已明确版本信息由会话持有，但未指定对象标识来源。[播放器入口](../../player/src/index.js) 的 `onKeyReady` 建立会话，`fLoader` 从会话构造加载器；当前 `etag` 和 `totalLength` 只在单次加载中保存。仅按文件名 `stream.m4s` 建索引会合并不同档位；按完整签名 URL 建索引则可能在同一对象刷新签名后丢失版本关联。不能假定所有查询参数都只用于签名，也不能要求播放器拆解 codec 目录。
**Source and impact.** §6 assigns version state to the session but does not define the source of object identity. In the [player entry](../../player/src/index.js), `onKeyReady` creates the session and `fLoader` constructs loaders from it; `etag` and `totalLength` currently live within a single load. Indexing by `stream.m4s` alone merges distinct renditions; indexing by the complete signed URL may lose continuity after signature refresh. Do not assume every query parameter is a signature or require the player to parse codec directories.

- [ ] **B16 关闭条件：** 在 §5 明确默认标识、宿主提供稳定标识的入口，以及签名刷新或 CDN 域名切换时何时视为同一对象。将对象标识与实际请求 URL 分开，保留请求的查询参数。测试同一对象刷新签名、不同档位同名文件、不同发布、同一实例重新加载及并发响应顺序互换。切回旧档仍应核对原版本，已取消请求不能污染新会话；无法确认两个地址等价时不得仅凭同名合并状态。
- [ ] **B16 closure:** Define the default identity, how the host supplies a stable identity, and equivalence rules for refreshed signatures and CDN host changes in §5. Keep identity separate from the actual request URL and preserve its query parameters. Test signature refresh, identical filenames across renditions, distinct releases, player reuse, and reversed concurrent response order. Returning to a rendition must retain version checks, cancelled requests must not affect a new session, and unconfirmed aliases must not share state based on filename alone.

### 14.4 B17 · P1 · 对齐打包步骤与原子发布范围
### 14.4 B17 · P1 · Align packaging order and atomic publication scope

**源码与影响。** [MediaPlaylistPackager::packageRenditions()](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 现有流程先建立暂存目录，再在循环内检查短边并逐档调用 `package()`。§6 的步骤 1 至 4 已读取媒体并写入目标，步骤 5 才描述多档预检，而且最终大小校验及发布只写在多档步骤中。照此顺序实现可能破坏 Codec §7 的零写入要求，也会遗漏单档发布条件。
**Source and impact.** The existing [MediaPlaylistPackager::packageRenditions()](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) creates staging directories before checking short edges in a loop and calling `package()` per rendition. Steps 1 through 4 in §6 already read media and write output before step 5 describes batch preflight. Final size validation and publication appear only in that batch step. Implementing this order risks violating the zero-write rule in codec §7 and omitting single-rendition publication requirements.

- [ ] **B17 关闭条件：** 建议顺序为：先对全部输入做参数及复合键预检，再读取清单并验证源文件，然后创建共享暂存根、逐档写入、逐档核对 `ftell()`、文件实际大小与末区间排他终点，写完所有清单才执行一次本地原子发布。单档同样要校验和发布。覆盖首项缺失且尾项重复、第二档写入失败、单档大小不符、既有目标目录与发布失败清理；不得覆盖旧发布或留下部分可见产物。
- [ ] **B17 closure:** Validate all arguments and composite keys before reading playlists and checking source files. Then create a shared staging root, write renditions, and compare `ftell()`, physical size, and the final exclusive endpoint per rendition. Publish locally in one atomic operation only after writing all playlists. Apply the same validation and publication to single renditions. Cover a missing first source plus a trailing duplicate, second-rendition write failure, single-rendition size mismatch, existing target directories, and cleanup after publication failure. Preserve prior releases and expose no partial output.

- [ ] **B18 · P2 · 双语排版。** §5 目前先列出中文打包器说明及两条方法签名，再统一列英文。下次编辑正文时，请将说明、`packageSingleFile()` 和 `packageSingleFileRenditions()` 各自的英文紧跟相应中文，并保持返回结构与发布语义逐行一致。
- [ ] **B18 · P2 · Bilingual formatting.** §5 currently groups the Chinese packager introduction and both method signatures before their English equivalents. On the next body edit, pair the introduction, `packageSingleFile()`, and `packageSingleFileRenditions()` individually with their English lines, keeping return structures and publication semantics aligned.

## 15. 三次提交联合代码评审（2026-12-20）
## 15. Joint code review of three commits (2026-12-20)

范围：`726d5a6`（codec）、`d7e236b`（PHP 单文件）、`ee4283c`（播放器）。行号以 `ee4283c` 为准，不评价此后并行更新的验收服务和生成脚本。共享暂存根直写、连续区间、闭合 Range、会话级对象表、分块明文队列和 init 独立回调已实现。下列问题影响输入、异常路径或跨端一致性。共用 init 校验和旧浏览器目录问题见 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §15 C14 至 C17。
Scope: `726d5a6` (codec), `d7e236b` (PHP single-file), and `ee4283c` (player). Line references are at `ee4283c`; later parallel changes to the acceptance server and generator are outside this review. Direct shared staging, contiguous slices, bounded Range, session object state, chunked plaintext buffering, and separate init delivery are implemented. Findings below concern inputs, error paths, or cross-component consistency. See [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §15 C14 through C17 for shared init validation and legacy browser paths.

### 15.1 复核方法与证据范围
### 15.1 Review method and evidence boundaries

独立复跑：PHP 8.5.13、PHPUnit 11.5.57，借用工作区 Composer 加载器指向本仓 `src/FFMpeg`，[CtrHmacV2Test](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 通过 10 项、106 个断言。播放器 `npm run check`、`test:v2-loader`、`test:v2-worker`、`test:playback-info`、`test:playback-session`、`test:error-classification` 均通过。没有执行全项目 PHPUnit、真实视频浏览器、RustFS 或生产 CDN 验收。
Independent rerun: PHP 8.5.13 and PHPUnit 11.5.57, using the workspace Composer loader mapped to this repository’s `src/FFMpeg`. [CtrHmacV2Test](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) passed 10 tests and 106 assertions. Player `npm run check`, `test:v2-loader`, `test:v2-worker`, `test:playback-info`, `test:playback-session`, and `test:error-classification` passed. Full-project PHPUnit, real-video browser, RustFS, and production CDN acceptance were not run.

补充实验：用 [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 的 `packageSingleFile()` 生成 `assetId=42`、`keyId=7`、`v1/h264/720`、首序号 17 的临时产物。合成 init 为 128 字节；媒体为一个空 `moof` 加一个含 130,000 字节载荷的 `mdat`。从生成的清单读取实际 MAP 和媒体区间，用 Node 模拟 HTTP，复用 [Loader 互操作测试](../../player/test/v2-loader-interop.mjs) 的 Worker 桥和实际 [Loader](../../player/src/v2-fragment-loader.js)。正常 init 一次成功、返回 128 字节、零次进度回调。以下结果验证打包、传输及回调行为，不代表合成 MP4 可解码，也不测量真实网络流量。
Additional experiment: use `packageSingleFile()` in [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) to produce temporary output for `assetId=42`, `keyId=7`, `v1/h264/720`, starting at 17. The synthetic init was 128 bytes; media contained an empty `moof` followed by an `mdat` with a 130,000-byte payload. Read the actual MAP and media ranges from the generated playlist, mock HTTP in Node, and reuse the [loader interop test](../../player/test/v2-loader-interop.mjs) Worker bridge with the real [loader](../../player/src/v2-fragment-loader.js). Normal init succeeded once with 128 bytes and no progress callbacks. Results cover packaging, transfer, and callbacks, not synthetic MP4 decodability or real network traffic.

### 15.2 PHP 输入与发布顺序
### 15.2 PHP inputs and publication order

**B19 · P1 · 不合法的起始序号被当作缺省值或由最后一项覆盖（已复现）。** `packageSingleFileIntoStage()` 第 351 至 355 行只匹配纯数字，未匹配的标签在第 390 行原样保留。写入 `#EXT-X-MEDIA-SEQUENCE:-1` 时，输出仍有 `-1`，但首个媒体单元前导序号为 0；连续写入 17、19 两个标签时，输出保留两项，实际首序号为 19。第 399 行的边界检查只检查解析后的整数，不能发现上述矛盾。首片之后出现的序号也会追溯改变前面的分片编号。
**B19 · P1 · Invalid starting sequences default silently or are overwritten by the final tag (reproduced).** `packageSingleFileIntoStage()` lines 351 to 355 match digits only, while line 390 preserves unmatched tags verbatim. With `#EXT-X-MEDIA-SEQUENCE:-1`, the output still says `-1` but the first media preamble contains 0. With consecutive tags 17 and 19, both survive and the first encoded sequence is 19. The bounds check at line 399 only checks the parsed integer and misses both discrepancies. A sequence tag after the first media URI can also retroactively renumber earlier segments.

- [ ] **B19 关闭条件：** 区分“标签缺省”和“标签存在但无效”，只在缺省时使用 0。拒绝负值、空值、非十进制、重复及首片之后的声明。除校验最后序号外，逐片比对输出清单推导值与前导值，覆盖 0、17、65534 单片及增加一片溢出。多文件保留独立的 65535 边界。
- [ ] **B19 closure:** Distinguish absence from invalid syntax and default to 0 only when absent. Reject negative, empty, nondecimal, duplicate, and late declarations. In addition to checking the last sequence, compare each playlist-derived number with its preamble. Cover 0, 17, one segment at 65534, and overflow with one more segment. Retain the distinct multi-file upper limit of 65535.

**B20 · P2 · 复合键预检已完成，但源文件预检晚于暂存和前档写入（静态核对）。** §6 步骤 2 要求全部源先验证。两个单文件入口第 198 至 205、254 至 274 行先建目录，再逐档调用 `packageSingleFileIntoStage()` 读取清单和验证 init。若最后一档缺文件或实际为 `hev1`，前面的长视频可能已全部写完。当前异常清理可以避免正常失败时发布半批次，但不能避免无效 I/O。
**B20 · P2 · Key preflight is implemented, but source checks follow staging and earlier writes (static inspection).** Step 2 in §6 requires validation of all sources first. Both single-file entry points at lines 198 to 205 and 254 to 274 create staging before calling `packageSingleFileIntoStage()` per rendition to read playlists and validate init. If the last source is missing or contains `hev1`, earlier long renditions may already have been fully written. Exception cleanup normally prevents partial publication but cannot recover wasted I/O.

- [ ] **B20 关闭条件：** 保持复合键预检第一，再为所有档生成经校验的清单与源路径计划，最后建暂存根并逐档流式写入。用末档缺失或错误 init 验证首档没有开始写入，另测写入中途失败后的清理。仅断言最终目录为空不能区分这两条路径。
- [ ] **B20 closure:** Keep key preflight first, prepare validated playlists and source paths for every rendition, then create staging and stream the outputs. Verify that a missing or invalid last init prevents any first-rendition write. Separately test cleanup after a mid-write failure. An empty final directory alone cannot distinguish these paths.

### 15.3 Loader 区间与媒体对应关系
### 15.3 Loader range and media correspondence

**B21 · P1 · 取错完整区间仍能输出另一片媒体（已复现，建议补充消费端契约）。** 第 440 至 446、550 至 557 行检查资产、key 和部分前导字段，未比较前导第 20 至 21 字节的序号与 `frag.sn`。让请求上下文为 18，返回清单中第 17 片的完整合法区间，实测一次 `onProgress` 后成功，成功数据长度为 0。区间长度和同一对象版本均正确，仍不能证明这是目标时间位置的媒体。第 521 行事件使用请求序号，排查时也看不出差异。
**B21 · P1 · A complete but incorrect slice can emit another segment (reproduced; proposed consumer contract).** Lines 440 to 446 and 550 to 557 check asset, key, and some preamble fields but do not compare bytes 20 to 21 with `frag.sn`. With context 18 and the complete valid range for segment 17, one `onProgress` was followed by success with zero payload bytes. Correct range length and a matching object version do not establish the intended timeline position. The event at line 521 also reports the requested sequence, obscuring the mismatch.

- [ ] **B21 关闭条件：** 对本 SDD 保留源序号的单文件 VOD，在任何输出前核对 init 的 65535 和媒体的实际 `frag.sn`，不将此规则误用于旧明文 MAP。测试正常非零起点、交换两个完整媒体区间、错误 init 序号和边界。修正 JS 测试的 `makeObject()`：当前 init 和媒体都用序号 0；至少保留一组直接消费 PHP 产物的跨语言回归。
- [ ] **B21 closure:** For the single-file VOD contract preserving source numbering, check init 65535 and the actual media `frag.sn` before any output. Do not apply this to legacy plaintext MAPs. Test a nonzero start, two swapped whole media slices, wrong init numbering, and boundaries. Correct the JS test’s `makeObject()`, which currently uses sequence 0 for both init and media. Keep at least one cross-language regression consuming PHP output directly.

**B22 · P1 · 前 8 字节内提前 EOF 不走续传（已复现）。** 第 417 至 419 行必须凑齐 magic 才设置 `mode`，第 495 行却先于短响应处理抛错。保持 206、强 ETag、总长和响应头正确，首次响应只交付 4 字节即 EOF，实测只有 1 次请求并报 `Truncated or unsupported media object preamble`；改为 8 字节则共 2 次请求、输出 1 个媒体单元并成功。第 334 行还把 fetch 异常的内部重试限制在已经进入续传的请求。
**B22 · P1 · Early EOF before eight bytes skips resumption (reproduced).** Lines 417 to 419 need the entire magic before setting `mode`, but line 495 throws before short-response handling. With correct 206 headers, strong ETag, and total length, EOF after four bytes produced one request and `Truncated or unsupported media object preamble`. With eight bytes, two requests produced one media unit and success. Line 334 also restricts internal fetch-error retries to requests already resuming.

- [ ] **B22 关闭条件：** 在确认头部且区间未收齐时，先区分短读和真正格式错误。尚无完整前导时丢弃残留嗅探字节，从逻辑偏移 0 恢复，保持原排他终点并消耗预算。测试 0、1、7、8、39、40 字节中断、预算耗尽及主动 abort。另明确首次无响应头的失败由 Loader 或 hls.js 哪一层重试，避免两层叠加。
- [ ] **B22 closure:** After valid headers, distinguish short reads from actual format errors before rejecting an incomplete slice. Without a complete preamble, discard residual sniff bytes and resume at logical offset 0 with the original exclusive end and a bounded budget. Test interruption after 0, 1, 7, 8, 39, and 40 bytes, exhausted retries, and explicit abort. Specify whether the loader or hls.js owns initial failures before response headers to avoid stacked retries.

**B23 · P1 · 拒绝响应后未主动取消响应体（模拟流已复现）。** 第 340 至 368 行在取得 reader 前直接抛错；第 484 至 486 行仅在 `transportInterrupted` 时取消 reader。第 264 行错误处理只清理 Worker，设置 `completed` 后 `destroy()` 不再触发底层 abort。让模拟流保持打开，分别返回忽略 Range 的 200、以及导致媒体缓冲超限的 206，报错并销毁后两次 `cancel()` 计数均为 0。对于大对象，客户端无法保证及时停读；这不是实测下载了整个对象。
**B23 · P1 · Rejected responses are not actively cancelled (reproduced with mock streams).** Lines 340 to 368 throw before acquiring a reader; lines 484 to 486 cancel the reader only on `transportInterrupted`. The error path at line 264 cleans up the Worker and sets `completed`, after which `destroy()` does not abort the transport. With open mock streams, a 200 ignoring Range and a 206 exceeding the media buffer limit both recorded zero `cancel()` calls after error and destruction. Prompt termination of large transfers is not guaranteed; this does not demonstrate a full object download.

- [ ] **B23 关闭条件：** 响应头拒绝时取消尚未锁定的 body，读取中失败则取消 reader 或等效中止；保留原错误码，避免额外触发 `onAbort` 或 `onSuccess`。以可观察取消的流覆盖 200、错误区间、版本变化、解析失败、超限和 Seek；真实服务按请求记录停止读取位置，验证并发区间互不干扰。
- [ ] **B23 closure:** Cancel an unlocked body on header rejection and the reader or equivalent transport on processing failure. Preserve the original error without additional `onAbort` or `onSuccess`. Use cancellation-observable streams for 200, incorrect ranges, changed versions, parse failure, overflow, and seeking. Measure the actual server stop position per request and verify concurrent slices are independent.

### 15.4 版本、内存与错误分类
### 15.4 Versions, memory, and error classification

- [ ] **B24 · P2 · 强 ETag 语法校验不足（已复现）。** 第 11 至 13 行 `strongEtag()` 只排除空字符串与 `W/` 前缀。提供未加引号的 `ETag: bad`，单文件 init 仍一次成功并返回 128 字节。该值会进入会话版本表并用于 `If-Range`。按 HTTP entity-tag 语法接受单个带引号的强标签，拒绝裸值、弱标签和多个标签，保留合法带引号的对象存储 multipart 标签。无效值不得写入会话表；验证首次与续传请求。
- [ ] **B24 · P2 · Strong ETag syntax is insufficiently checked (reproduced).** `strongEtag()` at lines 11 to 13 excludes only empty strings and `W/` prefixes. With unquoted `ETag: bad`, single-file init still succeeded once and returned 128 bytes. This value enters the session version map and can be used in `If-Range`. Require a single quoted strong HTTP entity-tag, rejecting bare values, weak tags, and lists while retaining valid quoted multipart storage tags. Invalid values must not enter session state. Test initial requests and resumptions.

- [ ] **B25 · P1 · 媒体余量配置同时限制完整 init（已复现）。** [公开类型](../../player/src/index.d.ts) 第 90 行和 REQ-7 描述未完成的 `moof/mdat` 余量；Loader 第 464 至 468 行却用同一值限制整个 init。合法配置 64 字节会使 128 字节 init 在任何媒体加载前失败。建议单独定义完整 init 的有界预算并对齐打包、类型及使用说明；若决定共用，明确此行为及最小可用条件。分开测试 init、完整媒体单元与解析后未完成余量的等限和超限，不能只测配置数字是否合法。
- [ ] **B25 · P1 · The media remainder option also limits complete init (reproduced).** Line 90 of the [public types](../../player/src/index.d.ts) and REQ-7 describe incomplete `moof/mdat` bytes, but loader lines 464 to 468 use the same limit for the entire init. A valid 64-byte option rejects a 128-byte init before media loading. Specify a separate bounded init budget aligned with packaging, types, and documentation, or explicitly document shared limits and minimum usable settings. Exercise exact and over-limit cases for init, completed units, and post-parse remainders separately, beyond numeric option validation.

- [ ] **B26 · P2 · 本地格式或容量错误被归为网络故障（已复现）。** 第 271 至 276 行依赖英文消息正则。缺少 `ftyp`、128 字节 init 超过 64 字节限制、未完成的媒体单元超过同一限制，三种情况均返回 `PLAYER_SEGMENT_NETWORK_FAILED`。重复请求无法修复这些错误。建议在抛错处赋稳定错误码，用 `PLAYER_MP4_INVALID` 表示容器错误，明确容量错误类别并同步[错误分类](../../player/src/error-classification.js)与类型。通过真实 Loader 回调断言宿主收到的类别、只触发一次失败、没有错误的成功事件，并区分传输中断。
- [ ] **B26 · P2 · Local format or capacity failures appear as network errors (reproduced).** Lines 271 to 276 use English message patterns. Missing `ftyp`, a 128-byte init exceeding 64 bytes, and an incomplete media unit exceeding the same limit all returned `PLAYER_SEGMENT_NETWORK_FAILED`. Repeating the request cannot fix these conditions. Assign stable codes at the throw sites, use `PLAYER_MP4_INVALID` for container errors, and specify a capacity category reflected in [error classification](../../player/src/error-classification.js) and types. Exercise actual loader callbacks to verify the host category, one failure only, no erroneous success event, and a distinct transport-interruption path.

**后续验收记录要求。** 以上实验使用串行模拟请求，不能代替双 Loader 并发、真实 hls.js 调度、Seek 取消、混合 master、4 GiB 以上回源及高码率内存实测。建议先固化 B19、B21 至 B26 的最小回归，再以实际 PHP 发布目录执行浏览器验收，按环境记录命令、产物版本、结果和未测范围。
**Follow-up evidence.** These serial mock requests do not establish concurrent loader behavior, actual hls.js scheduling, seek cancellation, mixed-master playback, origin access above 4 GiB, or high-bitrate memory usage. Retain minimal regressions for B19 and B21 through B26, then run browser acceptance against actual PHP release directories. Record commands, artifact versions, outcomes, and untested scope by environment.

## 16. 修复与真实产物复核：5a23f2f（2026-12-20）
## 16. Fix and real-artifact verification: 5a23f2f (2026-12-20)

**§15 跟进。** B19、B20 的 [PHP 预检](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 已区分缺省与非法序号，并在暂存前生成全部源计划。B21 至 B25 的 [Loader](../../player/src/v2-fragment-loader.js) 已核对单文件 init 与整数媒体序号、恢复 4 字节早停、主动取消被拒响应、收紧强 ETag，并给 init 独立的 16 MiB 上限。B26 已有独立错误码，宿主分类见 B30。以上为代码复核及原复现路径的修复情况，不代表 §15 的每个边界均已实测。
**§15 follow-up.** For B19 and B20, [PHP preflight](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) now distinguishes absent and invalid sequences and prepares all source plans before staging. For B21 through B25 the [loader](../../player/src/v2-fragment-loader.js) checks single-file init and integer media sequences, recovers after four-byte EOF, cancels rejected responses, tightens strong ETag checks, and provides a separate 16 MiB init limit. B26 has dedicated codes; see B30 for host classification. This covers code inspection and the original failure paths, not every boundary in §15.

**独立复跑。** `CtrHmacV2Test.php` 通过 10 项、121 个断言，播放器 `npm run test:v2-loader` 和 `node test/v2-streaming-range-test.mjs` 均通过。另用 FFmpeg 9.1 生成 8 秒、320×180、30 fps 的 `testsrc2` 加 440 Hz 正弦音轨，编码为 H.264/AAC 后运行[五档生成脚本](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh)。直接调用两种批量入口，同一资产 42、key 7、版本 `v1`：单文件 5 个对象，多文件 10 个对象。按输出清单读取各区间，用 Node 模拟 206 和现有 Worker 桥，5 个 init 与 10 个媒体分片的 Loader 输出均与对应源文件逐字节相等。未运行真实浏览器、MSE、RustFS 或 CDN；这不是 500 ms 时长或解码验收。
**Independent rerun.** `CtrHmacV2Test.php` passed 10 tests and 121 assertions. Player `npm run test:v2-loader` and `node test/v2-streaming-range-test.mjs` passed. FFmpeg 9.1 generated eight seconds of 320×180, 30 fps `testsrc2` with a 440 Hz sine track, encoded as H.264/AAC and fed to the [five-rendition generator](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh). Direct batch calls for asset 42, key 7, version `v1` produced five single-file and ten multi-file objects. Reading the output ranges with mocked Node 206 responses and the existing Worker bridge, loader output matched all five source inits and ten media segments byte for byte. Real browsers, MSE, RustFS, and CDN were not run. This does not establish 500 ms duration or decodability.

### 16.1 B27 · P1 · 4 秒 HLS 与 500 ms 内部单元均未达标（B15）
### 16.1 B27 · P1 · Both four-second HLS and 500 ms internal targets missed (B15)

第 52、74 行固定 `-g 96` 而未固定帧率，30 fps 时一个 GOP 为 3.2 秒。实测五档首片 `EXTINF` 都是 6.4 秒，第二片四档为 1.6 秒、HEVC 1080 为 1.733333 秒。10 片全部 `moofCount=1`，H.264 1080 首片媒体单元为 3,217,353 字节。§11 已记录 `-f hls` 忽略直接传入的 `-frag_duration`；此处另确认 HLS 层本身也受帧率影响。第 91 至 111 行仅报告计数和最大字节数，未验证内部时长，异常 box 还会直接跳出循环并继续输出报告。
Lines 52 and 74 fix `-g 96` without fixing the frame rate, giving a 3.2-second GOP at 30 fps. All five first `EXTINF` values were 6.4 seconds. Four final segments were 1.6 seconds and HEVC 1080 was 1.733333 seconds. All ten had `moofCount=1`; the first H.264 1080 media unit was 3,217,353 bytes. §11 already records that `-f hls` ignores the direct `-frag_duration` option. This run additionally confirms frame-rate dependence at the HLS layer. Lines 91 to 111 report counts and peak bytes without checking internal duration; invalid boxes can stop parsing yet still yield a report.

- [ ] **B27 关闭条件：** 用统一时间基准对齐各档随机访问点，按媒体时间组织 HLS 段；另从视频轨解码时间和样本时长验证内部单元，不能按所有音视频 `moof` 总数估算。覆盖 24、30、30000/1001 fps，区分尾段和完整段，明确帧级容差。报告缺失、解析中断或目标未满足时令验收失败；区分“能生成五档”和“达到细分目标”。
- [ ] **B27 closure:** Align random-access points across renditions on a common timeline and group HLS segments by media time. Verify internal units from video decode times and sample durations, not combined audio/video `moof` counts. Cover 24, 30, and 30000/1001 fps, separating final partial segments from full segments with explicit frame tolerances. Fail acceptance on missing results, incomplete parsing, or missed targets. Distinguish five-rendition generation from fragmentation compliance.

### 16.2 B13 验收数据与 B26 错误分类
### 16.2 B13 acceptance metrics and B26 error classification

- [ ] **B28 · P1 · 并发测试未证明提前停读。** [稀疏文件测试](../../player/test/v2-streaming-range-test.mjs) 第 91 至 106 行请求 65,536 字节，收到响应后才中止。临时观测 `reads`：该次 `206` 起点 2,147,495,993、终点 2,147,561,528，`bytesRead=65536`，已读完整段，测试仍通过。它验证的是另一请求不受影响，不能据此判定停读失败或成功。建议使用明显大于预读量的区间与可控分块，在首块后取消，等待文件流关闭并断言读取量小于请求长度且不再增长，同时核对另一请求的完整内容。
- [ ] **B28 · P1 · Concurrency test does not establish early stop.** The [sparse-file test](../../player/test/v2-streaming-range-test.mjs) lines 91 to 106 request 65,536 bytes and abort after receiving the response. Temporary observation of `reads` showed a `206` from 2,147,495,993 through 2,147,561,528 with `bytesRead=65536`. The full slice was read and the test passed. It establishes isolation, not whether early stopping works. Use a range much larger than read-ahead and controlled chunks. Cancel after the first chunk, wait for file stream closure, verify that bytes read stay below the requested length and stop growing, and compare the other response in full.

- [ ] **B29 · P1 · 浏览器并发读数可能归到错误请求。** [浏览器服务](../../player/test/v2-browser.mjs) 第 46 行请求到达时入队，第 145 行异步完成时却写 `requests[requests.length - 1]`。若 A 先开始、B 后开始、A 先结束，A 的读数会写到 B，随后又被覆盖。应在入队时捕获本次记录或唯一编号，关联区间、状态、取消及读数，按相反完成顺序测试不同长度的并发请求。[流式服务](../../player/test/streaming-range-server.mjs) 第 123 至 142 行统计的是 `data` 事件字节，不等同于客户端收到的字节或 CDN 回源量，报告中须区分。
- [ ] **B29 · P1 · Concurrent browser reads can be attributed to the wrong request.** The [browser server](../../player/test/v2-browser.mjs) enqueues on arrival at line 46 but writes `requests[requests.length - 1]` on asynchronous completion at line 145. If A starts before B and finishes while B is active, A’s count is written to B and later overwritten. Capture each record or ID at arrival and associate bounds, status, cancellation, and bytes with it. Test unequal concurrent ranges in both completion orders. The [streaming server](../../player/test/streaming-range-server.mjs) lines 123 to 142 count `data` event bytes, not client receipt or CDN origin traffic; report these separately.

- [ ] **B30 · P2 · 容量错误码已正确，来源仍归入通用 HLS。** 调用 [classifyHlsError](../../player/src/error-classification.js) 第 8 至 16 行，传入 `response.text = 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED: limit'`，实测返回 `source: 'hls'`。建议与 `PLAYER_MP4_INVALID` 一致归入 `segment`，同时覆盖 init 和媒体超限时宿主收到的 `source` 与 `code`，不能只断言 Loader 的错误字符串。
- [ ] **B30 · P2 · Capacity code is correct but the source still defaults to generic HLS.** Calling [classifyHlsError](../../player/src/error-classification.js) lines 8 to 16 with `response.text = 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED: limit'` returned `source: 'hls'`. Classify it as `segment` like `PLAYER_MP4_INVALID`, and verify both host-visible `source` and `code` for init and media overflow rather than checking only loader error text.

## 17. 修复复核：b1220d5 与 9da722d（2026-12-20）
## 17. Fix verification: b1220d5 and 9da722d (2026-12-20)

**B28 至 B30 原问题已处理。** [Range 测试](../../player/test/v2-streaming-range-test.mjs) 改为 32 MiB 请求，首块后取消并断言服务端读量小于请求长度，另一路尾段仍完整，复跑通过。[浏览器服务](../../player/test/v2-browser.mjs) 已捕获各请求自己的记录，B29 为静态核对。[容量错误分类](../../player/src/error-classification.js) 已归入 `segment`，`npm run test:error-classification` 通过。B28 仍建议用流关闭通知代替固定等待 100 ms，并核对首块非空，避免把测试主动抛出的异常当作取消证据。
**The original B28 through B30 issues were addressed.** The [range test](../../player/test/v2-streaming-range-test.mjs) now aborts a 32 MiB request after the first chunk and asserts a smaller server read while the parallel tail completes. It passed on rerun. The [browser server](../../player/test/v2-browser.mjs) captures each request’s own record, verified statically for B29. [Capacity errors](../../player/src/error-classification.js) now map to `segment`, and `npm run test:error-classification` passed. For B28, prefer a stream-close notification over a fixed 100 ms delay and verify a nonempty first chunk rather than using an exception thrown by the test itself as cancellation evidence.

### 17.1 B31 · P1 · 切片器按时间而非随机访问点切段（B27 部分落实）
### 17.1 B31 · P1 · Time-based cuts do not guarantee random access (B27 partial)

**对照实验。** FFmpeg 9.1，分别将 8 秒 320×180、30 fps、带 AAC 的 `testsrc2` 与 9 秒 320×240、25 fps、无音频的 `testsrc2` 编成 H.264 输入，运行[生成脚本](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh)。两次均输出五档且报告通过。对每片单独拼接本档 `init.mp4` 和该片 `.m4s`，用 `ffprobe -select_streams v:0 -show_entries packet=flags,dts_time` 检查首个视频包，不借用前片。
**Controlled comparison.** With FFmpeg 9.1, encode two H.264 `testsrc2` inputs: eight seconds at 320×180, 30 fps with AAC, and nine seconds at 320×240, 25 fps without audio. Run the [generator](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh). Both runs produced five renditions and reported success. For each segment separately, concatenate its rendition’s `init.mp4` and that `.m4s`, then inspect the first video packet via `ffprobe -select_streams v:0 -show_entries packet=flags,dts_time` without earlier media.

- **30 fps：** 五档各两片，均为 4 秒、8 个视频 `moof`、最大内部时长 500 ms。首包 DTS 为 0 和 4 秒，全部有关键帧标记。第 16 节的 6.4 秒和单 `moof` 问题在此样本上已修复。
- **30 fps:** All five renditions had two four-second segments each, eight video `moof` boxes per segment, and a maximum internal duration of 500 ms. First packets at DTS 0 and 4 seconds were all marked as keyframes. The 6.4-second and single-`moof` problems from §16 are resolved for this sample.
- **25 fps：** 五档各三片，首包 DTS 均为 0、4.16、8.32 秒，标记依次为 `K__`、`___`、`___`。共 10 个非首片没有以关键帧开始。[打包脚本](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) 第 74 行仍无条件声明 `#EXT-X-INDEPENDENT-SEGMENTS`。这与从该片直接起播、Seek 或切档所需的独立访问条件不符；本轮未在浏览器中测量实际卡顿。
- **25 fps:** Each rendition had three segments with first-packet DTS 0, 4.16, and 8.32 seconds and flags `K__`, `___`, and `___`. All ten noninitial segments lacked a leading keyframe. The [packager](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) still unconditionally declares `#EXT-X-INDEPENDENT-SEGMENTS` at line 74. This contradicts independent access for startup, seeking, or switching at that segment. Actual browser stalls were not measured.

**原因与影响。** 25 fps 的 500 ms 对应 12.5 帧，13 帧单元为 520 ms，8 个单元已到 4.16 秒。强制每 4 秒生成关键帧不会自动让新的 `moof` 也在该帧起始。[切片器](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php) 第 213、226 行跳过样本标记，第 256 至 264 行只按 `tfdt` 差值切分。4.16 秒通过了第 331 行的 250 ms 容差，后续还会以偏移后的实际起点重新计时。第 334 行的 750 ms 上限相对 500 ms 允许增加 50%，与注释的 20% 不一致。
**Cause and impact.** At 25 fps, 500 ms spans 12.5 frames. A 13-frame unit lasts 520 ms, so eight units reach 4.16 seconds. Forcing a keyframe every four seconds does not automatically start a new `moof` at that frame. The [slicer](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php) skips sample flags at lines 213 and 226 and cuts only by `tfdt` differences at lines 256 to 264. A 4.16-second segment passes the 250 ms tolerance at line 331, then timing restarts from the shifted boundary. The 750 ms cap at line 334 allows 50% above 500 ms, not the commented 20%.

- [ ] **B31 关闭条件：** 让目标关键帧同时成为内部单元起点，按共同的绝对时间轴选择各档同步样本边界。若无法满足，验收失败并报告档位、片号、首包时间与标记，禁止无条件声明独立分片。补测 24、25、30、30000/1001 fps，逐片验证首包和独立解码、跨档时间对齐及长片累计偏移。尾片可短，但首包仍须可独立访问。相关 master 元数据见 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §17。
- [ ] **B31 closure:** Make target keyframes internal unit boundaries and select sync samples against a common absolute timeline across renditions. If this fails, report the rendition, segment, first timestamp, and flags and do not unconditionally declare independence. Cover 24, 25, 30, and 30000/1001 fps; check every first packet, standalone decoding, rendition alignment, and accumulated drift on long inputs. A short final segment still needs independent access. See [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §17 for master metadata.

- [ ] **B32 · P2 · 切片器整文件驻留内存（静态核对）。** 第 34 行一次读取完整 `frag.mp4`，第 170、232 行再将所有媒体单元复制保存到 `$units`，第 300 行还会拼接当前输出段。长视频的内存用量随整个文件增长；4 GiB 稀疏文件的 HTTP 测试没有覆盖此脚本。建议仅保留 box 偏移与时间信息、按范围写出；若只支持短样本，则在读取前明确输入上限。用不同时长的同码率样本记录峰值内存，检查写入返回值，防止输出不完整却报告成功。
- [ ] **B32 · P2 · The slicer holds the full file in memory (static inspection).** Line 34 reads all of `frag.mp4`, lines 170 and 232 copy and retain the media units in `$units`, and line 300 assembles the current output segment. Memory scales with the entire input. The 4 GiB sparse HTTP test does not exercise this script. Retain box offsets and timing and stream ranges to output, or enforce a documented short-fixture size limit before reading. Compare peak memory across durations at the same bitrate and check write results so incomplete outputs cannot report success.

## 18. 修复复核：02535a6（2026-12-20）
## 18. Fix verification: 02535a6 (2026-12-20)

**B31 原复现已修复。** [生成器](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh) 已启用 `+frag_keyframe`。复跑 §17 两组输入，逐片仅拼接本档 init 与当前媒体，用 `ffprobe` 检查首个视频包并以 `ffmpeg -v error -xerror -i pipe:0 -f null -` 独立解码。25 fps 五档首包 DTS 均为 0、4、8 秒，30 fps 五档均为 0、4 秒；25 片全部标记 `K__` 且独立解码通过。尚未覆盖 24、30000/1001 fps 或真实浏览器切档。master 问题见 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §18。
**Original B31 reproduction fixed.** The [generator](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh) enables `+frag_keyframe`. Repeating both §17 inputs, concatenate only each rendition’s init and the current segment, inspect the first video packet with `ffprobe`, and decode separately with `ffmpeg -v error -xerror -i pipe:0 -f null -`. First DTS values across all five renditions were 0, 4 and 8 seconds at 25 fps and 0 and 4 seconds at 30 fps. All 25 segments started with `K__` and decoded independently. Neither 24 nor 30000/1001 fps nor real browser switching was tested. See [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §18 for master findings.

**B32 媒体整文件复制已消除。** [切片器](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php) 的 `streamRangeToFile()` 按 64 KiB 复制并检查短写。48 秒、4,447,630 字节的 fMP4 在 PHP `memory_limit=4M` 下生成 12 片。仍保留随 box 和单元数量增长的索引，且第 483 至 484 行未检查清单与报告写入结果；该实验不能证明长视频恒定内存或写满磁盘时能正确失败。
**B32 whole-media copying removed.** The [slicer](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php) uses `streamRangeToFile()` with 64 KiB chunks and short-write handling. A 48-second, 4,447,630-byte fMP4 produced 12 segments under PHP `memory_limit=4M`. Index storage still grows with box and unit counts, and lines 483 to 484 do not check playlist and report writes. This experiment does not establish constant memory for long videos or proper failure on a full disk.

- [ ] **B33 · P1 · 超长末片绕过 4 秒验收（直接调用切片器复现）。** 将 §17 的 9 秒 25 fps 输入用 `-c:v libx264 -g 999 -sc_threshold 0 -movflags +frag_keyframe+empty_moov+separate_moof+default_base_moof -frag_duration 500000` 编码，使用默认 4 秒目标切片。因缺少后续同步点，仅输出 1 片，`targetDuration=9`、`allIndependent=true`、`failed=false`，退出码 0。第 468 行对末片跳过全部时长检查，唯一一片也被豁免；第 481 行再按实测最大值改写目标时长。应只豁免末片的下限，超出目标加容差时报告缺失的同步边界并非零退出。覆盖正常短片、4+1 秒、单片 9 秒及正常首片后接超长尾片，保留同步点检查，不要强行从非关键帧切开。
- [ ] **B33 · P1 · Oversized final segment bypasses four-second acceptance (direct slicer reproduction).** Encode the nine-second 25 fps input from §17 with `-c:v libx264 -g 999 -sc_threshold 0 -movflags +frag_keyframe+empty_moov+separate_moof+default_base_moof -frag_duration 500000` and slice at the default four-second target. Without later sync points the only segment yielded `targetDuration=9`, `allIndependent=true`, `failed=false` and exit code 0. Line 468 skips all duration checks for the final segment, including a sole segment. Line 481 then sets the target from the measured maximum. Exempt only the lower bound for tails, report missing sync boundaries above target plus tolerance and exit nonzero. Cover normal short inputs, 4+1 seconds, nine seconds unsplit and a long tail after a normal segment. Keep sync checks rather than cutting at a non-keyframe.

## 19. 修复复核：b094b20（2026-12-20）
## 19. Fix verification: b094b20 (2026-12-20)

**B33 原反例已修复。** 用 §18 的 9 秒长 GOP 文件复跑[切片器](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php)，现报告缺失同步边界、`failed=true`、退出码 2。播放器 `npm run check`、`npm run test:v2-loader` 和两种布局的浏览器脚本通过；选档、Seek 和回退的证据范围见 [Codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §19。
**Original B33 case fixed.** Rerunning the [slicer](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php) on the nine-second long-GOP input from §18 now reports a missing sync boundary, `failed=true` and exit code 2. Player `npm run check`, `npm run test:v2-loader` and browser runs for both layouts passed. See [codec SDD](SDD-20261031-codec-dimension-in-object-path.md) §19 for selection, seek and fallback evidence.

- [ ] **B34 · P1 · 默认改为整片交付，完整媒体没有独立容量上限。** [播放器](../../player/src/index.js) 第 37 至 42 行为兼容 hls.js 多 `moof` 播放，默认 `progressive:false`，单文件浏览器观测与之相符。与 REQ-5 和 §6 所述的媒体渐进输出不同，[Loader](../../player/src/v2-fragment-loader.js) 第 313、502 至 510、558 至 563 行在没有 `onProgress` 时保留所有完整单元，结束时再申请等长连续数组复制。`maxIncompleteMediaUnitBytes` 只限制未完成余量。即使每个单元都很小，首批媒体也须等整片完成，合并时分块与整片副本同时存在。此影响覆盖两种布局，规模随单个 HLS 分片增长，并非缓存整部影片。
- [ ] **B34 · P1 · Default delivery now buffers a whole segment without a separate capacity limit.** For hls.js multi-`moof` compatibility the [player](../../player/src/index.js) lines 37 to 42 defaults to `progressive:false`, also observed in the single-file browser run. Unlike progressive media delivery in REQ-5 and §6, the [loader](../../player/src/v2-fragment-loader.js) lines 313, 502 to 510 and 558 to 563 retains all completed units without `onProgress`, then allocates an equally sized contiguous copy. `maxIncompleteMediaUnitBytes` limits only the incomplete remainder. Even small units cannot reach the consumer until segment completion, and both copies coexist during assembly. This affects both layouts and scales with one HLS segment, not the entire movie.

**B34 实测与关闭条件。** 用 30 fps 单文件 H.264 1080 首片、模拟 206 和现有 Worker 桥，余量上限设为 512 KiB。无进度回调时 `onSuccess.data` 为 1,988,835 字节；提供回调时输出 16 次、成功数据 0 字节，两组均与源逐字节一致。该对照验证交付差异，未测浏览器内存峰值。明确兼容模式与渐进模式的默认契约，同步 REQ-5、公开配置与文档。整片模式需独立预算，在累积前检查并按容量错误中止，避免直接复用余量参数。两种布局补测等限、超限、多小单元、取消与续传；用限速实测首批交付、峰值内存和多 `moof` 播放连续性，再决定默认策略。
**B34 evidence and closure.** With the first 30 fps single-file H.264 1080 segment, mocked 206 responses, the existing Worker bridge and a 512 KiB remainder limit, `onSuccess.data` contained 1,988,835 bytes without progress callbacks. With a callback there were 16 deliveries and zero success bytes. Both matched the source byte for byte. This measures delivery behavior, not browser peak memory. Specify the default contract for compatibility and progressive modes and align REQ-5, public options and documentation. Budget full segments separately, check before accumulation and stop with a capacity error rather than reusing the remainder limit. Test exact limits, overflow, many small units, cancellation and resumption for both layouts. Measure throttled first delivery, peak memory and multi-`moof` playback continuity before settling the default.

## 20. B35 · V2 点播预加载与历史缓冲策略（2026-12-20）
## 20. B35 · V2 VOD preloading and back-buffer policy (2026-12-20)

- [ ] **B35 · 待实施与验收。** 为单文件和多文件共用的 [HlsCtrPlayer](../../player/src/index.js) 评估中等缓冲默认值，减少跳转后未播放的数据量和长期播放内存，同时保留弱网降档、恢复升档和短时断网的缓冲余量。基线 `f7b3902` 已实现 B34 的独立整片预算；本节记录本地实验和候选策略，尚未修改播放器默认值。
- [ ] **B35 · Pending implementation and acceptance.** Evaluate moderate buffer defaults in [HlsCtrPlayer](../../player/src/index.js) for both layouts to reduce unplayed data after seeks and long-session memory while retaining room for ABR downshifts, recovery and short outages. Baseline `f7b3902` implements B34’s independent whole-segment budget. This section records local experiments and a candidate policy. Player defaults have not changed.

### 20.1 候选配置与边界
### 20.1 Candidate configuration and scope

按 `maxBufferLength`（秒）、`maxMaxBufferLength`（秒）、`maxBufferSize`（字节）、`backBufferLength`（秒）的顺序，hls.js 1.7.3 基线为 `30 / 600 / 60_000_000 / Infinity`，候选中等组为 **`16 / 24 / 4_000_000 / 30`**，短缓冲对照为 `6 / 12 / 2_000_000 / 15`。在 `new Hls()` 的 `options.hlsConfig` 展开前设置候选值，允许宿主通过现有 [HlsCtrPlayerOptions.hlsConfig](../../player/src/index.d.ts) 逐项覆盖。保持 `progressive` 交付契约及 REQ-5 的未完成单元、完整分片、init 三项明文预算独立。
In order of `maxBufferLength` (seconds), `maxMaxBufferLength` (seconds), `maxBufferSize` (bytes) and `backBufferLength` (seconds), the hls.js 1.7.3 baseline is `30 / 600 / 60_000_000 / Infinity`, the moderate candidate is **`16 / 24 / 4_000_000 / 30`**, and the short control is `6 / 12 / 2_000_000 / 15`. Set candidate values before spreading `options.hlsConfig` in `new Hls()` so hosts can override individual fields through [HlsCtrPlayerOptions.hlsConfig](../../player/src/index.d.ts). Keep the `progressive` delivery contract and REQ-5 plaintext limits for incomplete units, whole segments and init independent.

已知档位码率时，hls.js 的 `getMaxBufferLength()` 目标为 `min(maxMaxBufferLength, max(maxBufferLength, 8 * maxBufferSize / levelBitrate))`。因此只改 `maxBufferLength` 无法限制低码率预读。分片粒度、追加与清理时机会影响实际范围；以上参数不是内存硬上限，也不保证片尾恰好保留 30 秒。
With a known level bitrate, hls.js `getMaxBufferLength()` targets `min(maxMaxBufferLength, max(maxBufferLength, 8 * maxBufferSize / levelBitrate))`. Lowering `maxBufferLength` alone therefore does not bound low-bitrate preloading. Segment boundaries, append timing and eviction affect actual ranges. These settings neither cap process memory nor guarantee exactly 30 seconds retained at playback end.

### 20.2 本地对照结果
### 20.2 Local comparisons

Chrome `159.0.8154.110`，本地 HTTP，原片 720p、25 fps、AAC，截取 30 分钟，五档 V2 加密媒体，每档 451 片，1080p 为上采样。基于[混合 master 浏览器测试](../../player/test/v2-mixed-master-browser.mjs)的临时探针采样；以下为单次观测，不作为跨设备固定阈值。
Chrome `159.0.8154.110` over local HTTP, using a 30-minute excerpt of a 720p, 25 fps AAC source with five V2 encrypted renditions and 451 segments each. The 1080p variants were upscaled. Temporary probes extended the [mixed-master browser test](../../player/test/v2-mixed-master-browser.mjs). These are individual observations, not fixed cross-device thresholds.

- **预加载。** 单文件 H.264 720p 播放 5 秒暂停，再依次跳到 900、60、1500 秒，每次稳定 3 秒。基线、仅改 `maxBufferLength: 6`、中等、短缓冲在暂停时分别向前缓冲约 199、199、19、7 秒。到最后一次跳转，[本地服务](../../player/test/streaming-range-server.mjs)累计读取 127.76、128.04、15.19、9.07 MiB。中等组比基线少约 88.1%，仅针对该跳转序列；服务端读取量不等同于 CDN 计费流量或完整观看节省量。
- **Preloading.** Pause single-file H.264 720p after five seconds, then seek to 900, 60 and 1500 seconds, allowing three seconds to settle at each point. Baseline, `maxBufferLength: 6` alone, moderate and short buffered about 199, 199, 19 and 7 seconds ahead at pause. Cumulative [local server](../../player/test/streaming-range-server.mjs) reads after the final seek were 127.76, 128.04, 15.19 and 9.07 MiB. Moderate reduced reads by about 88.1% for this sequence only. Server reads do not measure CDN billing or full-view savings.

- **弱网与断流。** 单文件自动选档，模拟延迟 60 ms，依次限速 12、1.1、12 Mbps，持续 10、35、30 秒。三组均从 1080p 降至 360p。恢复窗口结束时基线仍显示 360p（已请求 1080p），中等与短缓冲显示 720p；卡顿分别为 0、0、0.89 秒。观察到非致命 `bufferAppendNoProgress`，需复查。另在两种布局的 H.264 720p 播放第 3 秒断网 12 秒，中等组均无卡顿，短缓冲均卡顿约 3.1 秒后自动恢复。独立的连续两次截断响应实验使用短缓冲，两种布局均携带 `If-Range` 续传并恢复播放。
- **Weak links and interruptions.** Single-file automatic selection with 60 ms simulated latency and 12, 1.1 and 12 Mbps for 10, 35 and 30 seconds respectively. All profiles dropped from 1080p to 360p. At the end of recovery the baseline still displayed 360p despite requesting 1080p; moderate and short displayed 720p. Stalls were 0, 0 and 0.89 seconds respectively. Nonfatal `bufferAppendNoProgress` needs follow-up. Separately, taking both layouts offline for 12 seconds at playback second three on H.264 720p caused no stalls with moderate buffering and about 3.1 seconds with short buffering before automatic recovery. A separate double-truncation test used short buffering; both layouts resumed with `If-Range` and continued playback.

- **长期内存。** H.264 720p 以 1 倍速连续播放至结束，每 30 秒采样，共 61 点。单文件基线、多文件基线、单文件中等组的渲染进程 RSS 采样峰值分别为 876.77、884.48、651.52 MiB，片尾历史缓冲分别为 605.55、605.55、52.12 秒，掉帧分别为 1、0、1，均无卡顿或致命错误。单文件中等组采样峰值降低约 25.7%，两组完整播放读取量相同。RSS 包含页面以外的运行开销，采样不能排除瞬时峰值或证明不存在泄漏。多文件中等组尚未完成长期对照。
- **Long-session memory.** H.264 720p played continuously to completion at 1x, sampled every 30 seconds for 61 observations. Single-file baseline, multi-file baseline and single-file moderate had sampled renderer RSS peaks of 876.77, 884.48 and 651.52 MiB, retained 605.55, 605.55 and 52.12 seconds at the end, and dropped 1, 0 and 1 frames respectively, with no stalls or fatal errors. Single-file moderate reduced sampled peak RSS by about 25.7% with identical full-playback read volume. RSS includes runtime overhead beyond the page. Sampling cannot exclude transient peaks or prove absence of leaks. Multi-file moderate long-session comparison remains open.

### 20.3 关闭条件
### 20.3 Acceptance criteria

- [ ] 固化可复跑的基线与候选对照，核对实际生效的四项配置、宿主单项覆盖及恢复旧值。浏览器脚本已有显式 `maxBufferLength: 6`，默认值用例须移除该覆盖。同步播放器使用说明，明确单位、适用布局和回退方法。
- [ ] Automate baseline and candidate comparisons, checking all four effective settings, individual host overrides and restoration of previous values. Remove the browser script’s explicit `maxBufferLength: 6` override in default-value cases. Document units, applicable layouts and rollback in player usage guidance.
- [ ] 两种布局复跑暂停、跨片跳转、弱网降升档、断网和连续截断。记录实际播放档与请求档、首帧、卡顿、取消及读取量；确认候选组减少跳转预读、恢复后实际升档、无致命错误，核实非致命追加事件对播放连续性的影响。
- [ ] Repeat pause, cross-segment seeks, ABR degradation and recovery, outages and repeated truncations on both layouts. Record displayed and requested levels, first frame, stalls, cancellations and bytes read. Verify reduced seek preloading, actual upshift after recovery and no fatal errors; investigate nonfatal append events for playback impact.
- [ ] 补齐多文件中等组 30 分钟连续播放，复测两种布局的 RSS、JS 堆、回看范围、掉帧与销毁后回收。确定生产默认值前，补充原生高码率 1080p、Safari/iOS 和真实 CDN 对照，记录环境、样本、命令、结果及最终取舍。
- [ ] Complete the 30-minute multi-file moderate run and recheck RSS, JS heap, back buffer, dropped frames and post-destroy reclamation on both layouts. Before finalizing production defaults, compare native high-bitrate 1080p, Safari/iOS and a real CDN. Record environments, samples, commands, outcomes and the final decision.

## 21. B36 · 前端快速起播（Fast Moov，2026-12-20）
## 21. B36 · Fast startup in the browser (Fast Moov, 2026-12-20)

- [ ] **起播契约。** 单文件 V2 将独立加密的 fMP4 init（明文含 `ftyp`、`moov`）放在偏移 0，由 `EXT-X-MAP` 声明精确区间；多文件沿用独立 `init.mp4`。前端按播放列表获取 init 和起播分片，无需扫描文件尾、下载整个单文件对象或重排 MP4。普通非分片 MP4 的 `-movflags +faststart` 属于封装阶段，不对 V2 密文执行。
- [ ] **Startup contract.** Place the independently encrypted fMP4 init (containing `ftyp` and `moov` in plaintext) at offset zero in single-file V2 and declare its exact range in `EXT-X-MAP`. Multi-file keeps a separate `init.mp4`. The client obtains init and the starting segment from the playlist without scanning the tail, downloading the entire single-file object or rearranging MP4 boxes. `-movflags +faststart` applies when muxing ordinary non-fragmented MP4, never to V2 ciphertext.

按 REQ-5，[V2 Loader](../../player/src/v2-fragment-loader.js) 完整验证加密 init 后一次性交付，先初始化解码器再追加媒体。允许并行预取；默认整片模式可等待首个完整逻辑分片，不得依赖第二片返回。B35 的预读目标不作为起播门槛。
Under REQ-5 the [V2 Loader](../../player/src/v2-fragment-loader.js) delivers encrypted init in one response after full verification. Initialize the decoder before appending media. Parallel prefetch is allowed. Default whole-segment mode may wait for the first complete logical segment but must not depend on the second response. B35 preload targets are not startup thresholds.

**本地验证。** 在第 20 节单文件样本上临时拦住各档第二片及后续响应。Chrome 的 `requestVideoFrameCallback` 分别确认 H.264 和 HEVC 720p 首帧。目标档仅收到 init 与首片的两个 206 响应；两次指定档位前还请求了 H.264 360p 的 init 与首片，不能据此声称总共只有两次请求。
**Local evidence.** Withhold responses from the second segment onward for every rendition of the single-file sample in section 20. Chrome’s `requestVideoFrameCallback` confirmed a 720p frame for both H.264 and HEVC. Each target rendition received only two 206 responses, for init and the first segment. Both runs also requested H.264 360p init and its first segment before switching, so total requests exceeded two.

- [ ] **验收。** 在[浏览器测试](../../player/test/v2-mixed-master-browser.mjs)固化上述拦截对照，覆盖两种布局、自动与指定档位、冷启动及非零起播点。核对单文件闭合 Range 与 206、实际首帧档位和时间戳，记录首帧耗时、跨档额外读取及取消；加密 init 验证失败时不得追加该档媒体。
- [ ] **Acceptance.** Automate the response gate in the [browser test](../../player/test/v2-mixed-master-browser.mjs) for both layouts, automatic and explicit selection, cold starts and nonzero start positions. Check bounded single-file ranges and 206 responses, actual first-frame level and timestamp. Record time to first frame, extra reads across levels and cancellations. Never append media for a rendition whose encrypted init failed verification.

## 22. B37–B40 · 媒体源、RustFS 直连与大对象验收
## 22. B37–B40 · Media sources, direct RustFS delivery and large objects

**B37 · 已修复，移动真机待抽验。** [播放器](../../player/src/index.js)在 `MANIFEST_PARSED` 按 hls.js 1.7.3 的 `preferManagedMediaSource` 选择能力检测接口。标准 MSE 不存在时使用 `Hls.getMediaSource()`，避免直接访问未定义的 `MediaSource`。两种布局的[浏览器回归](../../player/test/v2-mixed-master-browser.mjs)均覆盖 AVC、HEVC、禁止 HEVC 和仅暴露 MMS 名称且禁止 HEVC，8/8 正常 Seek 并播完，无内部异常。最后一项在 Chrome 中重命名 API，只验证接口选择；[WebKit MMS](https://webkit.org/blog/14735/webkit-features-in-safari-17-1/) 的资源回收、AirPlay 和后台行为仍需真机验证。
**B37 · Fixed, mobile sampling pending.** At `MANIFEST_PARSED` the [player](../../player/src/index.js) follows hls.js 1.7.3’s `preferManagedMediaSource` setting, using `Hls.getMediaSource()` when standard MSE is absent to avoid referencing an undefined `MediaSource`. The [browser suite](../../player/test/v2-mixed-master-browser.mjs) covers AVC, HEVC, HEVC disabled and MMS-only naming with HEVC disabled on both layouts. All eight completed seeks and playback without internal exceptions. The Chrome alias checks API selection only; [WebKit MMS](https://webkit.org/blog/14735/webkit-features-in-safari-17-1/) eviction, AirPlay and background behavior require device checks.

**B38 · RustFS 直连跨域，开发桶已验。** 私有对象用预签名 GET；保留签名 Host 和查询参数。按[部署来源](https://docs.rustfs.com/en/administration/cors)配置 CORS，允许 GET、HEAD 及 `Range`、`If-Range`，向 JS 暴露 `ETag`、`Content-Range`、`Content-Encoding`、`Accept-Ranges`。核对 OPTIONS、206、`Content-Length`、强 ETag、区间与总长，禁止媒体传输压缩。开发桶 `resources` 原规则已允许请求，仅补充后三个响应头；实测预检 200、闭合区间与续传字节正确。生产按实际来源收窄权限，不照搬开发通配符。直连不代表边缘缓存命中。
**B38 · Direct RustFS CORS verified on the development bucket.** Use presigned GET for private objects, preserving the signed host and query. Configure [allowed origins](https://docs.rustfs.com/en/administration/cors), GET, HEAD, `Range` and `If-Range`; expose `ETag`, `Content-Range`, `Content-Encoding` and `Accept-Ranges` to JS. Verify OPTIONS, 206, `Content-Length`, strong ETag, bounds and total length. Disable media transfer compression. Existing `resources` rules permitted requests; only the last three exposed headers were added. Preflight returned 200 and bounded reads and resumption matched expected bytes. Restrict production origins instead of copying development wildcards. Direct delivery does not establish edge cache hits.

**B39 · 保留客户端版本检查。** 隔离的 RustFS 1.0.4 对匹配和不匹配的 `If-Range` 都返回 206，后者未按 [RFC 9110 §13.1.5](https://www.rfc-editor.org/rfc/rfc9110.html#section-13.1.5) 忽略 Range。维持不可变发布和 [Loader](../../player/src/v2-fragment-loader.js) 的强 ETag、总长及续传区间检查，版本变化须停止交付。升级存储后复跑两种条件及越界 416。
**B39 · Retain client-side version checks.** Isolated RustFS 1.0.4 returned 206 for both matching and mismatched `If-Range`; the latter did not ignore Range as specified by [RFC 9110 §13.1.5](https://www.rfc-editor.org/rfc/rfc9110.html#section-13.1.5). Keep immutable publication and [Loader](../../player/src/v2-fragment-loader.js) checks for strong ETag, total length and resumed range. Stop delivery on version change. Recheck both conditions and out-of-bounds 416 after upgrades.

**B40 · 大对象实测通过，待固化回归。** 重复打包 1080p AVC 素材得到 5,573,010,892 字节单对象，64 次随机读取逐字节匹配。Chrome 从偏移 4,644,175,982 起读首片，模拟中断后从 4,644,372,798 续传，AVC、HEVC 直连跳转至片尾均成功。另用 33 GiB 拼接对象逐字节核对跨 2、4、8、16、32 GiB 的 64 KiB 区间。拼接对象仅测存储寻址，重复素材不证明连续长片时间轴正确。
**B40 · Large-object checks passed; automation pending.** Repackaging repeated 1080p AVC yielded a 5,573,010,892-byte object. All 64 random reads matched byte for byte. Chrome fetched its starting segment at 4,644,175,982 and resumed at 4,644,372,798 after an injected interruption. Direct AVC and HEVC seeks to the end succeeded. A separate 33 GiB composite verified 64 KiB reads spanning 2, 4, 8, 16 and 32 GiB byte for byte. The composite tests storage addressing only; repeated input does not validate a continuous long-form timeline.

### 22.1 Chrome Android 支持依据与抽验策略
### 22.1 Chrome Android support evidence and sampling

依据 [MDN BCD 8.1.14](https://unpkg.com/@mdn/browser-compat-data@8.1.14/data.json) 的 `chrome_android`：无前缀 MSE 31、`Response.body` 43、`AbortController` 与 `MediaCapabilities.decodingInfo` 66、BigInt 67、模块 Worker 80。当前 [V2 Loader](../../player/src/v2-fragment-loader.js) 必需模块 Worker，[Worker](../../player/src/v2-record-worker.js) 使用 BigInt 和安全上下文的 Web Crypto；[构建目标](../../player/scripts/build.mjs) 为 ES2022。80 仅是已知必要条件，不承诺该版本能运行整包。[Google 当前系统要求](https://support.google.com/chrome/a/answer/7100626)为 Android 10+。Chrome iOS 和嵌入式 WebView 单独评估。
According to `chrome_android` in [MDN BCD 8.1.14](https://unpkg.com/@mdn/browser-compat-data@8.1.14/data.json): unprefixed MSE 31, `Response.body` 43, `AbortController` and `MediaCapabilities.decodingInfo` 66, BigInt 67 and module Workers 80. The [V2 Loader](../../player/src/v2-fragment-loader.js) requires module Workers; the [Worker](../../player/src/v2-record-worker.js) uses BigInt and secure-context Web Crypto. The [build target](../../player/scripts/build.mjs) is ES2022. Version 80 is a necessary lower bound, not a guarantee for the bundle. [Google’s current OS requirement](https://support.google.com/chrome/a/answer/7100626) is Android 10+. Evaluate Chrome iOS and embedded WebView separately.

- [ ] 按能力而非 UA 放行：HTTPS 下验证模块 Worker、Web Crypto、流式读取、`Hls.isSupported()` 及实际 `avc1` / `hvc1` 和 AAC 参数。按 [Android 编码规格](https://developer.android.com/media/platform/supported-formats)与 [Chromium 解码判定](https://chromium.googlesource.com/chromium/src/+/main/media/base/supported_types.cc)，不按版本保证 HEVC 或 AVC High Profile；优先保证可用的 AVC 回退。可用时用 `decodingInfo({type: 'media-source', ...})` 辅助评估流畅度与功耗。原生 HLS 不能替代 V2 Worker。按低内存 AVC、HEVC 硬解两类抽验当前稳定版与业务最旧目标版，记录首帧、Seek、后台恢复、掉帧及错误；其余版本结合能力模拟和运行指标覆盖。
- [ ] Gate on capabilities rather than UA: verify module Workers, Web Crypto, streaming reads, `Hls.isSupported()` and actual `avc1` / `hvc1` and AAC parameters over HTTPS. Per [Android formats](https://developer.android.com/media/platform/supported-formats) and [Chromium decoder checks](https://chromium.googlesource.com/chromium/src/+/main/media/base/supported_types.cc), do not promise HEVC or AVC High Profile by version; maintain a playable AVC fallback. Where available, use `decodingInfo({type: 'media-source', ...})` to estimate smoothness and power efficiency. Native HLS cannot substitute for the V2 Worker. Sample low-memory AVC and hardware HEVC devices on current stable and the oldest targeted releases. Record first frame, seeks, background recovery, dropped frames and errors; cover remaining versions through simulation and runtime metrics.

## 23. B41–B45 · 播放器运行时能力检测、自动降级与异常恢复（2026-12-21）
## 23. B41–B45 · Runtime capabilities, automatic fallback and playback recovery (2026-12-21)

**复现基线。** 使用第 20 节的 30 分钟单文件五档混合 master、Chrome 159、hls.js 1.7.3 和 B35 中等缓冲候选值。在[混合 master 浏览器测试](../../player/test/v2-mixed-master-browser.mjs)上用临时探针运行 15 个场景。除另有说明，HEVC 对照以 `startLevel: 4` 从本样本的 HEVC 1080p 起播，随后保持自动选档。用媒体请求记录下载档，用 `LEVEL_SWITCHED` 和 `requestVideoFrameCallback` 核对实际档位及帧尺寸。时间是本机观测值，不是验收阈值。模拟能力、掉帧计数及 MSE 故障不等于真机硬件测试。
**Reproduction baseline.** Temporary probes extended the [mixed-master browser test](../../player/test/v2-mixed-master-browser.mjs) for 15 scenarios using the 30-minute single-file five-level master from section 20, Chrome 159, hls.js 1.7.3 and B35 moderate settings. Unless noted, HEVC comparisons started at this fixture’s HEVC 1080p (`startLevel: 4`) with automatic selection thereafter. Track downloads via media requests and verify active levels and frame dimensions via `LEVEL_SWITCHED` and `requestVideoFrameCallback`. Timings are local observations, not acceptance thresholds. Simulated capabilities, frame counters and MSE faults do not constitute hardware tests.

### 23.1 B41 · P1 · 原生媒体错误未上报
### 23.1 B41 · P1 · Missing native media error reporting

**已复现。** [HlsCtrPlayer](../../player/src/index.js) 的 `videoEventHandlers` 仅注册 `playing`、`waiting`、`ended`。让 HEVC 能力查询返回支持、流畅且节能；首帧后播放约 1 秒，在 `MediaSource.readyState === 'open'` 且所有 SourceBuffer 均未更新时调用 `endOfStream('decode')`。两次均触发原生 `MEDIA_ERR_DECODE`（3）。长对照从启动起观察约 35 秒，播放停在 1.01 秒，末帧时间 1.00 秒，`getMetrics()` 仍为 `fatalErrors: 0`、`rebufferCount: 0`、`completed: false`。该路径未收到对应的 hls.js 错误，单靠其回调会漏报。
**Reproduced.** `videoEventHandlers` in [HlsCtrPlayer](../../player/src/index.js) registers only `playing`, `waiting` and `ended`. Report HEVC as supported, smooth and efficient. About one second into playback, with an open MediaSource and no updating SourceBuffers, call `endOfStream('decode')`. Both runs raised native `MEDIA_ERR_DECODE` (3). Over about 35 seconds from startup, playback stopped at 1.01 seconds with the last frame at 1.00 second. `getMetrics()` still reported `fatalErrors: 0`, `rebufferCount: 0` and `completed: false`. No corresponding hls.js error reached the handler on this path.

- [ ] **关闭条件。** 监听原生 `error`，区分主动中止、网络、解码和不支持的资源；按[错误分类](../../player/src/error-classification.js)脱敏并同步[公开类型](../../player/src/index.d.ts)。记录错误码、档位、时间点和恢复结果。原生与 hls.js 重复通知同一故障时去重，恢复成功不计终止失败，最终失败只上报并计数一次。覆盖换源及 `destroy()` 后旧事件，不把解码错误当作普通卡顿。
- [ ] **Acceptance.** Listen for native `error`, distinguishing intentional aborts, network errors, decode failures and unsupported sources. Apply [diagnostic redaction](../../player/src/error-classification.js) and align [public types](../../player/src/index.d.ts). Record code, level, position and recovery outcome. Deduplicate native and hls.js notifications of the same incident. Do not count a recovered event as terminal; report and count terminal failure once. Test stale events after source changes and `destroy()`. Do not classify decode failure as ordinary buffering.

### 23.2 B42 · P1 · 解码失败后未恢复播放
### 23.2 B42 · P1 · Playback does not recover from decode failure

**已复现。** B41 故障发生后，两次观察均未请求 AVC 或恢复出画。能力查询通过不能保证实际解码成功。建议在[播放器](../../player/src/index.js)协调 hls.js 自带的 `recoverMediaError()`，同一故障只允许一次管线恢复；失败或短期复发时，在当前播放会话排除失败的 HEVC 编码族并尝试一次可用 AVC 档。与 hls.js 已发起的恢复互斥，避免重复重建。不要用此流程处理验签、对象版本或鉴权错误。
**Reproduced.** Neither B41 run requested AVC or resumed rendering. A positive capability result cannot guarantee decoding. In the [player](../../player/src/index.js), coordinate with hls.js `recoverMediaError()` and allow one pipeline recovery per incident. On failure or rapid recurrence, exclude the failed HEVC family for this session and try one available AVC alternative. Avoid rebuilding concurrently with hls.js recovery. Do not route authentication, object-version or authorization errors through decode recovery.

- [ ] **关闭条件。** 为恢复设超时和总次数上限，保留播放位置与用户暂停意图，明确手动锁档回退通知。用新帧和时间推进确认恢复，不能只看请求成功。两种布局覆盖一次恢复成功、持续失败转 AVC、无可用 AVC、回退也失败、恢复中暂停、换源和销毁；终止后不再重试，旧会话不得干扰新会话。
- [ ] **Acceptance.** Bound recovery time and total attempts, preserve position and user pause intent, and signal fallback from a manual selection. Confirm new frames and advancing playback, not just successful requests. Test both layouts for successful first recovery, persistent failure switching to AVC, no AVC, failed fallback, pause, source change and destruction during recovery. Stop retrying after terminal failure and isolate stale sessions.

### 23.3 B43 · P2 · 掉帧限档与恢复策略
### 23.3 B43 · P2 · Frame-drop caps and recovery policy

**策略待定。** 通过 `hlsConfig` 启用 `capLevelOnFPSDrop`、`capLevelToPlayerSize`，采样周期 `fpsDroppedMonitoringPeriod: 5000`，阈值 `fpsDroppedMonitoringThreshold: 0.2`。模拟 `getVideoPlaybackQuality()` 每 25 帧掉 10 帧。关闭掉帧限档时 AVC 1080p 保持约 22 秒；开启后从 HEVC 1080p 开始，约 12.1 秒切 AVC 1080p、16.1 秒切 HEVC 720p。按索引降一级不保证降低分辨率或解码成本。另一组仅前 10 秒掉帧，AVC 1080p 降至 HEVC 720p，至 43.9 秒仍未解除限制；未证明永久锁档。
**Policy pending.** Enable `capLevelOnFPSDrop` and `capLevelToPlayerSize` through `hlsConfig` with `fpsDroppedMonitoringPeriod: 5000` and `fpsDroppedMonitoringThreshold: 0.2`. Simulate 10 drops per 25 frames via `getVideoPlaybackQuality()`. With FPS capping off, AVC 1080p persisted for about 22 seconds. With it on, HEVC 1080p switched to AVC 1080p at about 12.1 seconds and HEVC 720p at 16.1 seconds. One index step need not reduce resolution or decoding cost. With drops only in the first 10 seconds, AVC 1080p fell to HEVC 720p and remained capped at 43.9 seconds. This does not establish a permanent cap.

- [ ] **关闭条件。** 保持默认关闭，先比较持续与短时掉帧、恢复后的冷却与试升档策略。记录 `FPS_DROP_LEVEL_CAPPING`、`autoLevelCapping`、实际编码、帧尺寸及掉帧率；验证不会反复跨编码振荡、覆盖手动选择或误解除其他限档，再决定是否启用。
- [ ] **Acceptance.** Keep disabled by default while comparing sustained and transient drops, cooldown and controlled upshifts. Record `FPS_DROP_LEVEL_CAPPING`, `autoLevelCapping`, actual codec, frame dimensions and drop rate. Check for codec oscillation, unintended manual overrides and removal of unrelated caps before enabling.

### 23.4 B44 · P2 · 播放器尺寸与 DPR 自适应
### 23.4 B44 · P2 · Player size and DPR adaptation

**候选配置。** 设置 `capLevelToPlayerSize: true`，依次切换 320×180、854×480、1920×1080 全屏及原小窗，每步跳至未缓冲位置。DPR 1 实际为 `360→720→1080→360`，DPR 2 为 `360→1080→1080→360`。无 Seek 对照中，约 2.7 秒进入全屏、8.1 秒显示 1080p，24.7 秒退出、36.1 秒显示 360p。无卡顿或致命错误，出现一次非致命 `bufferAppendNoProgress`。限档变化与实际画面切换存在缓冲延迟。
**Candidate setting.** With `capLevelToPlayerSize: true`, resize from 320×180 to 854×480, enter 1920×1080 fullscreen, then return to the small window, seeking outside the buffer at each step. Actual heights were `360→720→1080→360` at DPR 1 and `360→1080→1080→360` at DPR 2. Without seeks, fullscreen began at about 2.7 seconds, 1080p appeared at 8.1 seconds, fullscreen ended at 24.7 seconds and 360p appeared at 36.1 seconds. No stalls or fatal errors occurred; one nonfatal `bufferAppendNoProgress` was observed. Buffered content delays visible changes after cap updates.

- [ ] **关闭条件。** 在两种布局复测窗口变化、横竖屏、全屏进退、不同 DPR、手动锁档及恢复自动选档。分别断言上限、请求档和实际出画，核对 B35 缓冲与 B43 限制的交互，保留宿主显式覆盖。真机抽验后再决定默认值。
- [ ] **Acceptance.** Test resizing, orientation, fullscreen transitions, DPR, manual selection and return to auto on both layouts. Assert caps, requested levels and displayed frames separately. Check interactions with B35 buffering and B43 caps and retain explicit host overrides. Sample real devices before changing defaults.

### 23.5 B45 · P2 · MediaCapabilities 自动化回归
### 23.5 B45 · P2 · Automated MediaCapabilities regression coverage

**对照结果。** 复用 hls.js 的 `useMediaCapabilities: true`。MSE 直接拒绝 HEVC 时只请求 AVC。MSE 放行但 `decodingInfo()` 异步返回 HEVC 不支持时，已请求 HEVC 1080p，随后转 AVC。仅 HEVC 1080p 的 `smooth: false` 时约 8.1 秒切 HEVC 720p；全部 HEVC 不流畅时约 8.1 秒切 AVC 360p，随后请求 AVC 1080p。仅 `powerEfficient: false` 时约 11 秒内保持 HEVC 1080p。不能把能效低等同于解码不支持，也不能将同步过滤的零请求断言套到异步预测场景。
**Comparisons.** Reuse hls.js `useMediaCapabilities: true`. MSE rejection of HEVC produced only AVC requests. When MSE allowed HEVC but asynchronous `decodingInfo()` rejected it, HEVC 1080p had already been requested before fallback to AVC. With `smooth: false` only for HEVC 1080p, playback switched to HEVC 720p at about 8.1 seconds. With all HEVC levels non-smooth it switched to AVC 360p at about 8.1 seconds and subsequently requested AVC 1080p. With only `powerEfficient: false`, HEVC 1080p persisted for about 11 seconds. Low efficiency is not lack of support. The synchronous filter’s zero-request assertion does not apply to asynchronous prediction.

- [ ] **关闭条件。** 将上述临时探针固化到[浏览器回归](../../player/test/v2-mixed-master-browser.mjs)，保留正常对照，补测 API 缺失、查询拒绝与延迟返回。按实际 codec、分辨率定位档位，避免依赖固定索引；断言探针确实触发、自动选档有效、画面持续推进、无意外致命错误。两种布局输出可复跑命令、依赖版本、能力输入、请求及切档记录，按第 22.1 节抽验移动设备。
- [ ] **Acceptance.** Integrate these temporary probes into the [browser suite](../../player/test/v2-mixed-master-browser.mjs) with a positive control, absent API, rejected query and delayed response. Identify levels by codec and dimensions rather than fixed indices. Verify probe invocation where applicable, automatic selection, advancing frames and no unexpected fatal errors. Record rerun commands, dependency versions, capability inputs, requests and switches for both layouts. Sample mobile devices per section 22.1.

## 24. 实施与复验（2026-12-21）
## 24. Implementation and verification (2026-12-21)

本节更新 §13 至 §23 的历史结论。单文件仍为推荐方向，默认保留多文件。两种布局共用 hls.js 1.7.3、`progressive: false` 和相同的 V2 协议。下文的本地通过不代表生产或真机验收。
This section updates the historical findings in §§13–23. Single-file remains the recommended direction; multi-file remains the default. Both layouts use hls.js 1.7.3, `progressive: false` and the same V2 protocol. Local passes below do not constitute production or physical-device acceptance.

### 24.1 打包、容量与存储
### 24.1 Packaging, capacity and storage

在仓库根目录执行下列命令。`LADDER` 为 §20 的 30 分钟五档明文输出；`OBJECT` 为大于 4 GiB 的本地测试密文文件。`AUTOLOAD` 指向含 AWS SDK for PHP 的 Composer 加载器。RustFS 脚本只用本地镜像，新建回环端口、临时凭据、容器、匿名卷和测试桶，退出时删除容器与卷。预留至少约 40 GiB Docker 空间。可用 `V2_RUSTFS_IMAGE` 指定本地镜像 ID。
Run these commands from the repository root. `LADDER` is the 30-minute five-rendition clear output in §20; `OBJECT` is a local encrypted test file larger than 4 GiB. `AUTOLOAD` points to a Composer loader with the AWS SDK for PHP. The RustFS script uses a local image only, creates a loopback port, temporary credentials, container, anonymous volume and test bucket, then removes the container and volume on exit. Reserve at least about 40 GiB of Docker storage. Set `V2_RUSTFS_IMAGE` to select a local image ID.

```sh
tools=experiments/hls-ctr-v2-acceptance
node "$tools/verify-frame-rates.mjs"
node "$tools/verify-slicer.mjs" "$LADDER/h264-1080"
php "$tools/verify-staging.php" "$LADDER"
V2_LARGE=1 npm --prefix player run test:v2-loader
V2_LARGE=1 npm --prefix player run test:v2-range
V2_LARGE=1 bash "$tools/verify-rustfs.sh" "$AUTOLOAD" "$OBJECT"
```

- [x] B12、B17、B20：[PHPUnit](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 共 10 项、130 个断言，含第二档写入中失败、旧发布保护。[独立进程测试](../../experiments/hls-ctr-v2-acceptance/verify-staging.php) 注入单档大小不符和发布失败，均无残留；五档发布前暂存文件共 2,259,765,648 字节，发布后 inode 一致，合并复制 0 字节，PHP 分配峰值 8 MiB。此处测量逻辑文件大小，不含文件系统元数据。
- [x] B12, B17, B20: [PHPUnit](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) passed 10 tests and 130 assertions including failure while writing rendition two and preservation of an existing release. The [isolated process test](../../experiments/hls-ctr-v2-acceptance/verify-staging.php) injected single-file size and publication failures without residue. Staged files totaled 2,259,765,648 bytes before publication, with matching inodes afterward, zero merge-copy bytes and 8 MiB peak PHP allocation. Logical sizes exclude filesystem metadata.
- [x] B15、B27、B31、B32、B33：24、25、30、30000/1001 fps 的合成素材各五档三片，60 片分别附 init 后独立解码通过，首包为关键帧。前三组 DTS 为 0、4、8 秒，末组为 0、4.004、8.008 秒。将 928,013,038 字节的 AVC 1080p 样本重新切片，451 片与 init 逐字节一致，PHP 分配峰值 14 MiB；元数据仍随 box 数量增长。
- [x] B15, B27, B31, B32, B33: Synthetic inputs at 24, 25, 30 and 30000/1001 fps produced three segments at each of five levels. All 60 decoded independently with init and began with key packets. DTS was 0, 4, 8 seconds for the first three rates and 0, 4.004, 8.008 for the last. Re-slicing 928,013,038 bytes of AVC 1080p matched all 451 segments and init byte for byte, with 14 MiB peak PHP allocation. Metadata still scales with box count.
- [x] B10、B14、B25、B34：[Loader](../../player/test/v2-loader-interop.mjs) 两种布局验证 2 MiB 余量达到上限、下一条 64 KiB 记录刚好补齐、仍缺一字节时拒绝。显式大样本验证 64 MiB 完整分片等限通过、预算少一字节失败。余量、整片和 init 分别计量；不等同于进程内存峰值。
- [x] B10, B14, B25, B34: The [loader tests](../../player/test/v2-loader-interop.mjs) cover a 2 MiB remainder, completion by the next 64 KiB record and rejection when one byte is still missing in both layouts. The opt-in 64 MiB segment passes at the exact limit and fails with a budget one byte smaller. Remainder, segment and init budgets are separate, not process memory ceilings.
- [x] B13、B28、B29、B40：[稀疏文件测试](../../player/test/v2-streaming-range-test.mjs) 按区间等待文件流关闭，确认首块非空、取消后提前停读、并发请求内容正确。隔离 RustFS 再次分片上传 5,573,010,892 字节，64 次随机读取、416 和 33 GiB 拼接对象跨 2、4、8、16、32 GiB 的 64 KiB 对照通过，耗时 128.54 秒。§22 的浏览器直连为此前独立实验，拼接对象不验证连续时间轴。
- [x] B13, B28, B29, B40: The [sparse test](../../player/test/v2-streaming-range-test.mjs) waits for file stream closure by range, verifies a nonempty first chunk, early stop after cancellation and correct concurrent content. An isolated RustFS rerun uploaded 5,573,010,892 bytes via multipart and passed 64 random reads, 416 and 64 KiB checks across 2, 4, 8, 16 and 32 GiB on a 33 GiB composite in 128.54 seconds. Direct browser access in §22 was a separate earlier experiment; the composite does not validate a continuous timeline.

### 24.2 播放器契约与对照
### 24.2 Player contract and comparisons

复跑见 [README](../../player/README.md#reproducing-acceptance) 和[运行时矩阵](../../player/test/v2-runtime.mjs)。使用 Node 26.15.0、Playwright Core 1.63.0、Chrome 159.0.8154.110 及 §20 样本。逐布局设置 `V2_MIXED_ROOT` 和不同的 `V2_MIXED_REPORT`。`all` 不含独立的长时内存及暂停跳转组。
See the [README](../../player/README.md#reproducing-acceptance) and [runtime matrix](../../player/test/v2-runtime.mjs) for reproduction. Runs used Node 26.15.0, Playwright Core 1.63.0, Chrome 159.0.8154.110 and the §20 sample. Set `V2_MIXED_ROOT` and distinct `V2_MIXED_REPORT` paths per layout. `all` excludes the separate long-session memory and paused seek comparisons.

- B35：采用 §20 中等组 `16 / 24 / 4_000_000 / 30`，宿主可逐项覆盖。`seeks,seeks-legacy` 暂停并跳转 900、60、1500 秒，单文件累计读取从 133,971,066 降至 15,643,360 字节，多文件从 133,969,635 降至 15,641,929 字节，均减少约 88.3%。这是本地播放器默认值，生产调优仍需高码率原片、真机和 CDN 对照。
- B35: Adopt the moderate §20 settings `16 / 24 / 4_000_000 / 30`, individually overridable. In `seeks,seeks-legacy`, pausing and seeking to 900, 60 and 1500 seconds reduced cumulative reads from 133,971,066 to 15,643,360 bytes for single-file and from 133,969,635 to 15,641,929 for multi-file, about 88.3% in both. These are local player defaults; production tuning still requires native high-bitrate, physical-device and CDN comparisons.
- B36、B37：`initialVariant` 在 `MANIFEST_PARSED` 同步匹配编码和高度，`manual: true` 锁档，未命中通知 `initial-variant-unavailable`。原有两种布局共八组 Seek 与自然结束通过，指定 720p 不再预取其他档。仅 MMS 名称为模拟；`isSupported()` 只做环境预检，模块 Worker 与编码仍需实际加载。
- B36, B37: `initialVariant` matches codec and height synchronously at `MANIFEST_PARSED`; `manual: true` locks selection. A miss emits `initial-variant-unavailable`. All eight existing seek and completion scenarios passed across layouts; explicit 720p no longer prefetches other levels. MMS-only naming is simulated. `isSupported()` is a preflight; module Workers and codecs still require actual loading.
- B41、B42：[恢复状态](../../player/src/media-recovery.js) 限于一次 `load()`，按原生错误对象去重。中止非致命，网络和不支持的资源终止；仅解码错误重置一次，HEVC 持续失败或复发时最多再尝试一次 AVC，移除本会话非 AVC 档位，解除手动锁定。每次播放尝试限 10 秒，暂停期间不计时。`media-recovery` 报告原档位、位置、手动状态和动作；新帧与时间推进后发 `media-recovered`，缺帧回调时退至 `timeupdate`。最终失败只累加一次 `fatalErrors`。换源和销毁取消旧任务。
- B41, B42: [Recovery state](../../player/src/media-recovery.js) is scoped to one `load()` and deduplicates native error objects. Abort is nonfatal; network and unsupported-source errors terminate. Only decode failure triggers one reset. Persistent or recurrent HEVC failure gets at most one AVC attempt, removing non-AVC levels for this session and releasing manual lock. Each playing attempt has a 10-second deadline suspended while paused. `media-recovery` reports original level, position, manual state and action; `media-recovered` requires a new frame and progress, falling back to `timeupdate` without frame callbacks. Terminal failure increments `fatalErrors` once. Reload and destruction cancel old work.
- B43、B44：两种布局模拟 500 ms 采样、40% 掉帧、20% 阈值，持续掉帧可连续限档。短时掉帧结束后观察至第 9 秒，再手动试播 HEVC 1080p、恢复自动档，原上限仍有效。尺寸测试按上限、请求和帧分别核对，DPR 1 为 `360→720→1080→360`，DPR 2 为 `360→1080→1080→360`，小窗手动 1080 后回自动 360。两项默认仍关闭；未引入自动解除上限策略。
- B43, B44: Both layouts simulated 500 ms sampling, 40% drops and a 20% threshold. Sustained drops can trigger successive caps. After transient drops, observation continued to second 9 before a manual HEVC 1080p trial and return to automatic selection; the cap remained effective. Size checks verified ceiling, requests and rendered frames separately: `360→720→1080→360` at DPR 1 and `360→1080→1080→360` at DPR 2, then manual 1080 and automatic 360 in the small window. Both options remain off by default; no automatic cap release was added.
- B45：自动档测试直接调用 `play()`，不等异步能力查询可能已经删除的目标索引。覆盖正常、缺失、拒绝、延迟、不支持、不流畅及仅能效低。异步不支持允许在途请求，通过实际 AVC 及连续帧判断；同步 MSE 拒绝才要求 HEVC 零请求。
- B45: Automatic tests call `play()` without waiting for an index asynchronous capability checks may already have removed. Cases cover normal, absent, rejected, delayed, unsupported, non-smooth and low-efficiency-only results. Asynchronous rejection permits in-flight requests and requires actual AVC and advancing frames; only synchronous MSE rejection requires zero HEVC requests.
- B46（本轮发现并修复）：离线时模块 Worker 脚本下载失败曾被误报为永久不支持，缓存耗尽后停播。构造失败仍报 `PLAYER_RUNTIME_UNSUPPORTED`，异步加载失败归入 `PLAYER_SEGMENT_NETWORK_FAILED`，由 hls.js 有限重试。两种布局断网 12 秒后继续出画，零卡顿。连续两次截断在 Worker 各确认两条记录后触发，验证同一强 ETag、相同结束位置及从分片起点加 131,224、262,408 字节续传。
- B46 (found and fixed here): Offline module Worker downloads had been misclassified as permanent incompatibility, stopping playback when the buffer ran out. Construction failure still reports `PLAYER_RUNTIME_UNSUPPORTED`; asynchronous loading failure uses `PLAYER_SEGMENT_NETWORK_FAILED` and bounded hls.js retries. Both layouts continued rendering after 12 seconds offline with zero stalls. Two successive truncations after two Worker-confirmed records each verified the same strong ETag, unchanged end and resumption at segment-relative offsets 131,224 and 262,408 bytes.

### 24.3 复验结果与剩余边界
### 24.3 Results and remaining boundaries

以下按编号汇总当前状态，历史复现和未勾选项保留当时语境。浏览器矩阵单文件 31 项、多文件 30 项通过，另有八项短片自然结束测试。解码故障、掉帧和能力返回值由测试注入，出画和时间推进由 Chrome 实测。
Current status is grouped by ID below. Historical reproductions and unchecked items retain their original context. The browser matrix passed 31 single-file and 30 multi-file cases plus eight short-clip completion tests. Decode faults, dropped frames and capability results were injected; rendering and time progression were measured in Chrome.

- B1–B9：本地通过。覆盖两种布局、区间识别、init 回调、路径与编码、序号、续传、64 位偏移、浏览器端到端和排他终点；B7 的生产部署仍待验。
- B1–B9: Passed locally for both layouts, range detection, init callbacks, paths and codecs, sequences, resumption, 64-bit offsets, browser playback and exclusive ends. Production deployment under B7 remains open.
- B10–B18：本地边界通过。覆盖余量、跨 Loader 版本与物理对象标识、直接暂存、流式服务、公开配置、生成器、原子发布及 §5 双语签名。B10 仍需原生高码率片源对照。
- B10–B18: Local boundaries passed for remainders, cross-loader versions and physical identity, direct staging, streaming delivery, public settings, generation, atomic publication and bilingual signatures in §5. B10 still needs native high-bitrate material.
- B19–B26：本地通过。覆盖非法序号、源预检、错片、前导头提前结束、响应体取消、强 ETag、独立 init 预算与本地错误分类。
- B19–B26: Passed locally for invalid sequences, source preflight, wrong slices, early preamble EOF, body cancellation, strong ETags, separate init budget and local error classification.
- B27–B34：本地通过。覆盖分片与内部单元、并发停读、按请求统计、错误来源、关键帧边界、流式切片和整片预算。[切片复验](../../experiments/hls-ctr-v2-acceptance/verify-slicer.mjs) 还要求拒绝 9 秒超长末片并报告清单和报告写入失败。
- B27–B34: Passed locally for segments and internal units, concurrent cancellation, per-request accounting, error sources, sync boundaries, streaming slicing and the whole-segment budget. The [slicer check](../../experiments/hls-ctr-v2-acceptance/verify-slicer.mjs) also requires rejection of a nine-second tail and detection of playlist and report write failures.
- B35、B36：本地通过。两种布局在 12→1.1→12 Mbps 下均观察到 360→1080→360→720，零卡顿。指定 HEVC、AVC 720p 首帧分别为单文件 77.3、84.2 ms，多文件 74.5、90.0 ms。非零起播首帧媒体时间均为 4.2 秒。尺寸切换与弱网组有非致命 `bufferAppendNoProgress`，随后画面继续推进。
- B35, B36: Passed locally. Both layouts showed 360→1080→360→720 at 12→1.1→12 Mbps without stalls. First frames for explicit HEVC and AVC 720p took 77.3 and 84.2 ms for single-file, 74.5 and 90.0 ms for multi-file. Both nonzero starts rendered at media time 4.2 seconds. Size changes and network shaping produced nonfatal `bufferAppendNoProgress` events followed by advancing frames.
- B35 长测：固定 AVC 720p，四组各采样 61 次，均自然结束，无卡顿或致命错误。旧配置→中等配置，渲染进程 RSS 采样峰值单文件 876.77→651.52 MiB，多文件 884.48→635.27 MiB；JS 堆峰值分别为 4.86→5.13、4.88→4.89 MiB，销毁并 GC 后为 3.98→3.96、3.89→3.93 MiB。片尾缓冲起点分别从 1194.65 秒变为 1748.08、1752.08 秒。单文件两组各掉一帧，多文件均零掉帧。单轮采样不能证明无泄漏。
- B35 long runs: Fixed AVC 720p, 61 samples per run, all four ended naturally without stalls or fatal errors. Baseline→moderate sampled renderer RSS peaks were 876.77→651.52 MiB single-file and 884.48→635.27 MiB multi-file. JS heap peaks were 4.86→5.13 and 4.88→4.89 MiB respectively, falling to 3.98→3.96 and 3.89→3.93 MiB after destruction and GC. Final buffered starts moved from 1194.65 seconds to 1748.08 and 1752.08 seconds respectively. Each single-file run dropped one frame; neither multi-file run dropped any. One run cannot rule out leaks.
- B37–B40：仅 MMS 为模拟，开发 CORS 与隔离存储为实测。B39 保留强 ETag、总长和范围校验。[大偏移用例](../../player/README.md#reproducing-acceptance) 在本地 HTTP 从 4,644,175,982 字节开始，两次续传后验证出画、跳转与自然结束。生产 CDN 回源、切片缓存、对象限制、CORS、版本切换与保留仍待部署验收。
- B37–B40: MMS-only was simulated; development CORS and isolated storage were measured. B39 retains strong ETag, total length and range checks. The [large-offset case](../../player/README.md#reproducing-acceptance) starts at byte 4,644,175,982 over local HTTP and verifies rendering, seeking and natural completion after two resumptions. Production CDN origin requests, slice caching, object limits, CORS, version switching and retention await deployment tests.
- B41–B45：故障注入与桌面浏览器验证通过。终止或换源只结算一次进行中的缓冲等待。B37、B41–B45 仍需按 §22.1 抽验 Android 和 iPhone，覆盖真实硬解失败、功耗、掉帧与全屏行为。
- B41–B45: Fault injection and desktop browser checks passed. Termination or source replacement accounts for active rebuffering once. B37 and B41–B45 still require Android and iPhone sampling per §22.1 for real hardware decode failures, power use, dropped frames and fullscreen behavior.

## 25. 实现审查与修复（2026-12-21）
## 25. Implementation review and fixes (2026-12-21)

§24 记录首轮验收。独立复核后状态改为“实现审查中，待修复”。本节记录补充的反例与验证范围。
Section 24 records the first acceptance run. Independent review changed the status to Implementation Review / Fixes Required. This section records additional counterexamples and verification scope.

- B47：多文件明文 init 声明 1000 字节，仅收到 8 字节或中途取消仍曾回调成功。[Loader](../../player/src/v2-fragment-loader.js) 现在检查流是否正常结束、声明长度、16 MiB 上限及完整的 `ftyp`、`moov`；两种布局的媒体片都要求 V2。
- B47: A clear multi-file init declaring 1,000 bytes could succeed after eight bytes or cancellation. The [loader](../../player/src/v2-fragment-loader.js) now checks clean EOF, declared length, the 16 MiB limit and complete `ftyp` and `moov` boxes. Both layouts require V2 media segments.
- B48：挂起连接曾无限等待。首个非空数据块解除首字节计时；总加载期限覆盖所有续传。超时、取消、失败与成功只交付一种结果。
- B48: A stalled connection could wait indefinitely. The first nonempty chunk clears the first-byte timer; the total deadline covers all resumptions. Timeout, cancellation, failure and success are mutually exclusive.
- B49：已取消请求曾写入旧 ETag。[生命周期测试](../../player/test/v2-loader-lifecycle.mjs) 使用模拟流和时钟，覆盖 B47、B48 以及并发响应顺序互换、取消、强 ETag 与对象长度冲突。
- B49: A cancelled request could store a stale ETag. [Lifecycle tests](../../player/test/v2-loader-lifecycle.mjs) use simulated streams and timers for B47, B48, reversed concurrent responses, cancellation, strong ETag and object length conflicts.
- B50：1335 字节 init 暂存只写入 16 字节时曾发布 112 字节区间。[暂存测试](../../experiments/hls-ctr-v2-acceptance/verify-staging.php) 注入短写、回绕、大小检查和发布失败，均要求清理且不发布；正常五档合计 2,259,765,648 字节，合并复制为零。
- B50: Writing only 16 bytes of a 1,335-byte init previously published a 112-byte range. The [staging test](../../experiments/hls-ctr-v2-acceptance/verify-staging.php) requires cleanup without publication on short write, rewind, size check and publication failures. Five successful renditions totaled 2,259,765,648 bytes with no merge copy.
- B51：[恢复测试](../../player/test/media-recovery.mjs) 在同一轮解码错误处理中跳至 120 秒并暂停，恢复采用新位置和暂停意图，诊断保留原位置。
- B51: The [recovery test](../../player/test/media-recovery.mjs) seeks to 120 seconds and pauses in the decode error turn. Recovery honors both changes while diagnostics retain the original position.
- B52、B53：[互操作测试](../../player/test/v2-loader-interop.mjs) 要求异常媒体 box 返回 `PLAYER_MP4_INVALID`，并对两种布局的 4、8、16 MiB 单元及等长多单元比较默认与 2 MiB 预算。
- B52, B53: [Interop tests](../../player/test/v2-loader-interop.mjs) require `PLAYER_MP4_INVALID` for malformed media boxes and compare default and 2 MiB budgets for 4, 8 and 16 MiB single units and equal-size multi-unit payloads in both layouts.
- B54：[浏览器矩阵](../../player/test/v2-runtime.mjs) 模拟持续和短时掉帧，检查自动档是否单调降档、实际请求、活动编码和出画尺寸，并在手动试升及回归自动后检查限档。
- B54: The [browser matrix](../../player/test/v2-runtime.mjs) simulates sustained and transient drops, checks monotonic automatic downshifts, requests, active codec and rendered dimensions, and checks the cap during a manual probe and after returning to automatic mode.
- B55：拦住第二个及后续媒体响应，关联首帧媒体时间、尺寸、hls.js 活动档编码、对象路径以及 206 区间或多文件序号。自动起播预期仅适用于该五档夹具及能力配置。
- B55: Hold back the second and subsequent media responses and correlate first-frame time and dimensions with the active hls.js codec, object path and 206 range or multi-file sequence. The automatic startup expectation applies only to this five-level fixture and capability configuration.

**本轮复验。** 桌面 Chrome 完整矩阵单文件 31/31、多文件 30/30 通过，另有两种布局共 8 个短片场景自然结束且无致命错误。模拟持续掉帧时两组均为 HEVC 1080p → AVC 1080p → HEVC 720p；短时掉帧后手动选择 HEVC 1080p 生效，恢复自动后均回到 HEVC 720p。非零起播首帧媒体时间分别为 4.16 秒、4.20 秒。
**Regression results.** Desktop Chrome passed 31/31 single-file and 30/30 multi-file cases. Eight additional short-clip cases across both layouts ended naturally without fatal errors. Both layouts switched from HEVC 1080p to AVC 1080p to HEVC 720p under sustained simulated drops. After transient drops, manual HEVC 1080p worked and automatic mode returned to HEVC 720p. First-frame media times for nonzero starts were 4.16 and 4.20 seconds respectively.

本轮通过 [README 中的回归命令](../../player/README.md#reproducing-acceptance) 验证播放器，并通过 PHP 打包单测（10 项、130 个断言）和暂存故障注入。§24 的长时内存与隔离存储结果沿用首轮记录；真机和生产验收边界不变。
The player passed the [README regression commands](../../player/README.md#reproducing-acceptance) for this round, alongside PHP packaging tests (10 tests, 130 assertions) and staging fault injection. Long-run memory and isolated storage results in §24 are from the first round. Physical-device and production checks remain pending.

## 26. 关闭审查跟进（2026-12-21）
## 26. Closure review follow-up (2026-12-21)

- B56：[Loader](../../player/src/v2-fragment-loader.js) 在异步边界检查 `signal.aborted`，避免缺少 `throwIfAborted()` 时在请求前误报网络失败。[生命周期测试](../../player/test/v2-loader-lifecycle.mjs) 覆盖正常读取和请求前取消，桌面 Chrome 模拟缺少该方法并验证出画。
- B56: The [loader](../../player/src/v2-fragment-loader.js) checks `signal.aborted` at asynchronous boundaries to avoid a false network error before fetch when `throwIfAborted()` is unavailable. [Lifecycle tests](../../player/test/v2-loader-lifecycle.mjs) cover successful reads and cancellation before fetch. Desktop Chrome rendered frames with the method removed.
- B57：[播放器](../../player/src/index.js) 在捕获阶段记录解码错误时的播放意图。[恢复逻辑](../../player/src/media-recovery.js) 在原源和错误仍有效时核对暂停状态；暂停时推迟重建以便 hls.js 收到暂停事件，销毁时取消待执行的重建。浏览器在原生错误监听器中直接调用 `video.pause()`，验证暂停保持、显式续播及新帧时间推进。
- B57: The [player](../../player/src/index.js) captures playback intent during decode error capture. [Recovery](../../player/src/media-recovery.js) rechecks pause state while the source and error are still current, defers paused resets so hls.js can observe the pause, and cancels pending resets on disposal. A browser listener calls `video.pause()` directly on native error and verifies that playback stays paused until explicit resume and new frames advance.
- B58：超时回调前写入实际触发的期限，`fragLoadTimeOut` [归类](../../player/src/error-classification.js)为 `segment` / `PLAYER_SEGMENT_NETWORK_FAILED`。hls.js 1.7.3 经 init 和媒体 Promise 重复发送的同一非致命超时对象只上报一次。浏览器在总期限 5000 ms 下拦截一次请求，验证 `Timeout after 500ms` 及重试出画；模拟时钟覆盖正文挂起和续传共用总期限。
- B58: The timeout callback receives the deadline that fired, and `fragLoadTimeOut` [maps](../../player/src/error-classification.js) to `segment` / `PLAYER_SEGMENT_NETWORK_FAILED`. Duplicate nonfatal notifications for the same timeout object from the hls.js 1.7.3 init and media promises are reported once. With a 5,000 ms total budget, the browser holds one request and checks `Timeout after 500ms` and rendering after retry. Mock timers verify the total deadline for stalled bodies and resumptions.

本轮[桌面 Chrome 定向回归](../../player/test/v2-runtime.mjs)单文件 13/13、多文件 12/12。两组均包含 `legacy-signal,native-pause,timeout`、恢复、换源、销毁和连续截断，单文件另测篡改 init。§25 的完整矩阵为前一轮结果。
This round of [targeted desktop Chrome tests](../../player/test/v2-runtime.mjs) passed 13/13 single-file and 12/12 multi-file cases. Both include `legacy-signal,native-pause,timeout`, recovery, reload, destruction and repeated truncation, with tampered init also tested for single-file. The full matrix in §25 is from the previous round.
