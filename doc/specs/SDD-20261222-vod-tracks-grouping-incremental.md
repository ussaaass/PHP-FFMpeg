# 点播独立音轨、有限分组与增量交付
# Separate VOD audio, bounded groups and incremental delivery

状态：Draft，2026-12-22。待维护者确认。仅静态审查，以下接口、格式和验收场景均为提案。基线 [v2.0.0-rc.1](https://github.com/ussaaass/PHP-FFMpeg/tree/81130239caf51e9b862050cadf8dadbf5af78211)。
Status: Draft, 2026-12-22. Awaiting maintainer review. Static inspection only; interfaces, formats and acceptance cases below are proposals. Baseline: [v2.0.0-rc.1](https://github.com/ussaaass/PHP-FFMpeg/tree/81130239caf51e9b862050cadf8dadbf5af78211).

2026-12-22 评审更新：下文音频伴随格式及音频单独审批顺序保留为早期备选。当前优先按[统一媒体保护规格](SDD-20261222-unified-media-protection.md)评估音视频共用保护接口和每版本一份 `meta.bin`。V2 序号上限仅适用于对应旧布局。轨道、计时、分组与增量交付需求继续有效；实施分支应携带两份规格。
Review update, 2026-12-22: the audio companion format and separate audio approval sequence below remain historical alternatives. Prioritize the [unified media protection specification](SDD-20261222-unified-media-protection.md) for one protection interface across tracks and one `meta.bin` per version. V2 sequence limits apply only to the respective legacy layouts. Track, timing, grouping and incremental delivery requirements remain in scope; carry both specifications into the implementation branch.

## 恢复点与范围
## Checkpoint and scope

F01 保留在 `research/f01-runtime-capabilities` 的 `7d2be7cc`，[CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51057958437) 通过。状态仍为 Research，下一步评审能力模型、缓存与跨版本实验。该原型不是本方案的依赖。
F01 remains at `7d2be7cc` on `research/f01-runtime-capabilities` with passing [CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51057958437). It remains in Research pending capability model, caching and cross-version review. This work has no dependency on that prototype.
确认后从 RC 标签建立独立开发线，仅带入本规格及相应索引行。与 F10、F24、F25 部分重叠，不整体启动这些项目。保留既有签名、路径、返回结构、默认布局与旧标签。不含直播、存储厂商 SDK、业务授权、调度或数据库。
After approval, branch from the RC tag and carry over only this specification and its index row. Partial overlap with F10, F24 and F25 does not activate their entire scope. Preserve existing signatures, paths, results, default layout and tags. Exclude live streaming, vendor SDKs, business authorization, scheduling and databases.

## RC 实现与协议边界
## RC implementation and protocol boundaries

- [WorkflowRunner](../../src/FFMpeg/Format/Hls/Workflow/WorkflowRunner.php) 的 `verify` 要求视频、最多一条内嵌音轨；`buildArguments` 按档映射音频。`gopFrames`、`-hls_time`、`validatePlaylists` 分别假定两秒、两秒及 2.1 秒上限。`execute` 等待进程结束，旧加密分支走 V1；不能将其当作 V2 流式入口。
- [WorkflowRunner](../../src/FFMpeg/Format/Hls/Workflow/WorkflowRunner.php) `verify` requires video and at most one embedded audio track; `buildArguments` maps audio per variant. `gopFrames`, `-hls_time` and `validatePlaylists` assume two seconds, two seconds and a 2.1 s ceiling respectively. `execute` waits for process termination and its legacy encryption branch uses V1. It cannot serve as a streaming V2 entry point.
- [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 按视频编码与短边去重，[init 校验](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php)要求恰好一条视频。多文件复制明文 init，媒体序号最大 65535；单文件预读完整清单，以独立加密单元串接 init 和媒体，用 `ftell` 计算范围，init 占 65535，媒体最大 65534。保留两者区别。
- [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) deduplicates by video codec and short edge. [Init validation](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) requires exactly one video track. Multi-file copies clear init and allows media up to 65535. Single-file pre-reads the playlist, concatenates independently protected init and media units and measures ranges with `ftell`; init uses 65535 and media ends at 65534. Preserve both behaviors.
- [冻结格式 §§3、10](CTR-HMAC-RECORD-FORMAT-V2.md)规定短边是实际视频像素，保留位为零。[PHP](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/Encryptor.php)、[Loader](../../player/src/v2-fragment-loader.js) 与 [Worker](../../player/src/v2-record-worker.js) 均拒绝零短边。音频不能借用某档尺寸、虚构像素、复用语言码或占用保留位。即使字节宽度相同，改变字段含义也会破坏契约。
- [Frozen format §§3 and 10](CTR-HMAC-RECORD-FORMAT-V2.md) require actual video pixels and zero reserved bytes. [PHP](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/Encryptor.php), [loader](../../player/src/v2-fragment-loader.js) and [worker](../../player/src/v2-record-worker.js) reject a zero edge. Audio cannot borrow a variant dimension, fabricate pixels, substitute a language code or consume reserved bits. Reinterpreting a field breaks the contract even at equal width.
- 建议视频保持 V2，音频另提显式版本化的伴随格式，覆盖 init 和媒体；新会话描述按轨声明格式、资产、密钥标识及稳定轨道身份，绑定预期轨道、单元类型及序号。须单独评审线格式、身份绑定、版本协商、独立测试向量和旧客户端拒绝路径。本文不批准新协议或修改现有 Record、HKDF、HMAC、固定向量及 Worker 核心。
- Keep video on V2. Propose a separately versioned companion format for audio init and media. A new session descriptor declares per-track format, asset, key ID and stable track identity; bind the expected track, unit kind and sequence. Require separate review of the wire format, identity binding, negotiation, independent vectors and rejection by legacy clients. This draft authorizes no new protocol or changes to existing records, HKDF, HMAC, fixed vectors or worker core.
- [播放信息](../../player/src/playback-info.js)仅接受 V2。新播放器继续读旧产物；旧播放器仅分发旧清单，禁止猜测格式或静默回退明文。若要求旧客户端直接播放独立加密音频，先阻塞此项；可先验证明文音频和现有内嵌音频，二者均不算独立加密交付。
- [Playback information](../../player/src/playback-info.js) accepts V2 only. New players must retain legacy playback. Serve legacy manifests to old players; never guess formats or silently fall back to clear audio. If legacy players must play new protected audio directly, block that scope. Clear audio trials and current embedded audio do not count as protected standalone delivery.

## 统一索引与时间轴
## Common index and timeline

新增可选、独立版本的 `MediaIndex`，静态和动态 M3U8 共用一个生成器。索引不含密钥、签名 URL 或本机路径；调用方按对象标识解析 URI。旧产物无需补索引或迁移。
Add an optional, independently versioned `MediaIndex` with one renderer for static and dynamic M3U8. Exclude keys, signed URLs and local paths. Callers resolve object IDs to URIs. Legacy output requires no index or migration.

| 层级 / Level | 候选字段 / Proposed fields |
| --- | --- |
| 版本 / Version | `schemaVersion, versionId, layout, state, tracks, variants, objects` |
| 轨道 / Track | `trackId, kind, codec, profile, groupId, language, name, default, channels, sampleRate, timescale, startTicks, durationTicks, primingSamples, paddingSamples, init, segments` |
| 变体 / Variant | `videoTrackId, audioGroupId, codecs, bandwidth, resolution, frameRate` |
| 初始化与分片 / Init and segment | `objectId, offsetBytes, lengthBytes, encrypted, sequence, decodeStartTicks, presentationStartTicks, durationTicks, independent` |
| 物理对象 / Physical object | `objectId, lengthBytes, state, versionValidator` |

每轨 `trackId` 独立于 MP4 内部编号与语言。init 用独立类型，缺省时间字段不填。时基为 `1/timescale`，使用整数与有理数换算；超出 JS 安全整数的字段用规范十进制字符串，无法精确请求的范围拒绝。偏移相对对象起点，使用半开区间，长度计入全部实际存储开销；整对象、明文 init 同样可表达。分片序号按轨连续，禁止按组重置。
Each `trackId` is independent of language and MP4 track number. Type init separately and omit inapplicable times. Use integer ticks at `1/timescale` and rational conversions. Serialize values beyond JS safe integers as canonical decimal strings and reject inexact range requests. Use object-relative half-open intervals and actual stored lengths including overhead. Represent whole objects and clear init as well. Sequence numbers advance per track without group resets.
分片目标时长作为选项统一驱动 GOP、关键帧时间表、切片与校验，旧入口默认两秒。25 FPS 下 3.2 秒对应 80 帧，48 kHz 下对应 153600 个采样，即每帧 1024 个采样时为 150 个 AAC 帧。该等式不含编码延迟，也不保证首尾片长度。非整比用绝对目标时间取最近合法边界，禁止逐片累加舍入误差。
Use one target duration for GOP, keyframe schedule, segmentation and validation. Legacy entry points default to two seconds. At 25 FPS, 3.2 s spans 80 frames; at 48 kHz it spans 153600 samples or 150 AAC frames of 1024 samples each. This excludes encoder delay and does not determine edge segment lengths. Round absolute targets to valid boundaries for fractional ratios without accumulating per-segment rounding errors.
从 `mdhd`、`tfdt`、`trun` 及 `tfhd/trex` 默认值还原样本时间，结合合成偏移、编辑列表与编码器裁剪信息计算呈现区间。保留原始解码长度，只扣一次 priming/padding；缺证据时标为未知，严格模式拒绝承诺精确时长。尾片待结束信号确认；`EXTINF` 取实际呈现区间，`TARGETDURATION` 按实际最大片长向上取整并满足关联列表约束。
Recover sample timing from `mdhd`, `tfdt`, `trun` and `tfhd/trex` defaults. Account for composition offsets, edits and encoder trim metadata. Preserve decode length and apply priming/padding once. Mark missing evidence unknown; refuse exact duration in strict mode. Finalize the tail at end of input. Derive `EXTINF` from presentation intervals and ceil the maximum actual duration for `TARGETDURATION`, respecting related playlist constraints.

## 独立与纯音频
## Separate and audio-only delivery

独立校验 `soun`、`mp4a` 和 AudioSpecificConfig 的 AAC-LC 类型、采样率、声道及片段轨道归属。每种音频 rendition 只编码打包一次。视频输出去除内嵌音频，H.264 与 HEVC 各档通过 `AUDIO` 指向同一组 `EXT-X-MEDIA:TYPE=AUDIO`，名称唯一、默认项至多一个，声明语言、自动选择和声道。`CODECS` 包含可用组合，带宽计入可选音频峰值。按呈现时间对齐，禁止依赖音视频片数相等。
Validate `soun`, `mp4a`, AAC-LC AudioSpecificConfig, rate, channels and fragment track ownership separately. Encode and package each audio rendition once. Remove embedded audio from video variants. Point H.264 and HEVC variants via `AUDIO` to one `EXT-X-MEDIA:TYPE=AUDIO` group with unique names, at most one default, language, autoselect and channels. Include selectable codecs and budget for peak audio bandwidth. Align by presentation time without requiring equal segment counts.
纯音频可直接使用媒体清单，或由主清单指向实际音频变体，不填虚构分辨率、帧率或视频编码。播放器验证 `HTMLAudioElement`、主流和备用音轨加载、切语种、跳转、恢复与结束事件；保留 `progressive:false`，使用真实音频时间推进判断恢复。
Audio-only playback accepts a media playlist or a master referencing real audio variants. Omit fictitious resolution, frame rate and video codecs. Verify `HTMLAudioElement`, main and alternate loads, language changes, seeks, recovery and ending. Preserve `progressive:false` and assess recovery using audio time progression.

## 分组与增量交付
## Grouping and incremental delivery

新增按轨 `grouped` 布局，指定正整数片数或目标密文字节数，二选一。首对象放加密 init，计入字节预算但不计片数；后续对象从偏移零开始，沿用同一 MAP。按片数到限即封闭；按字节在追加前用有界暂存测量完整加密单元，预计超限先封组。单片超限独占一组并报告；必要时允许仅含 init 的首对象。所有范围显式 `length@offset`，组路径含不可变版本、轨道及组号。不得重置 65534 上限或拆开逻辑片。
Add per-track `grouped` layout with either a positive segment count or target ciphertext bytes. Include protected init in the first object's byte budget but exclude it from segment count. Later objects start at offset zero and reuse the same MAP. Close at the count limit. For byte grouping measure a whole protected unit in bounded staging and close before overflow. Report an oversized segment in its own group; allow an init-only first object when needed. Emit explicit `length@offset`. Include immutable version, track and group in paths. Never reset the 65534 limit or split a logical segment.
每个范围仍是完整独立单元。Loader 按稳定物理对象标识隔离强 ETag 与总长，验证 206、Content-Range、identity 和请求边界。仅从该单元已验证位置续读，换对象清零局部偏移。单元认证不证明整组完整；另核对可信索引的覆盖、顺序、对象长度和上传校验结果，ETag 只用于版本一致性。
Each range remains a complete independent unit. Scope strong ETags and total lengths by stable physical object ID. Validate 206, Content-Range, identity encoding and bounds. Resume only at verified positions within that unit and reset local offsets across objects. Unit authentication alone cannot establish group completeness. Check coverage, order, object size and upload checksums against trusted metadata; use ETags only for version consistency.
候选会话：`open → pushInit(track) → pushSegment(track, sequence, stream, timing)* → finishTrack → finish`，任意未完成阶段可 `abort`。只接收已封闭、可验证的完整片，拒绝半写、缺片、重复、错轨和时间倒退。首版从临时文件原子改名或显式完成通知接入，不能以文件出现、大小暂稳或最终 VOD 清单作为实时信号。结束时与进程退出状态和最终清单对账。
Candidate session: `open → pushInit(track) → pushSegment(track, sequence, stream, timing)* → finishTrack → finish`, with `abort` before completion. Only accept verifiable closed fragments. Reject incomplete, missing, duplicate, misrouted or regressing input. Start with atomic rename or explicit completion notifications. File presence, stable size and final VOD playlists are unsuitable readiness signals. Reconcile process exit and final playlist at completion.
复用 `encryptStream`，通过计数输出适配非 seekable 目标。调用方选择有序字节流或封闭对象，按对象确认接收；单文件要提前上传须选择流。分开记录已写、已封闭、已上传、可发布。上传分块与媒体分组独立，由调用方合并字节并处理 Multipart 最小块、重试及终止。重传保留原字节，重新打包使用新对象版本。
Reuse `encryptStream` with counted output for non-seekable sinks. Callers choose ordered bytes or closed objects and acknowledge per object. Early single-file upload requires streaming. Distinguish written, sealed, uploaded and publishable states. Upload parts are independent of media groups. Callers aggregate bytes, handle multipart minimums, retries and aborts. Retransmit identical bytes; repackaging uses a new object version.
限制在途字节、对象数、单片暂存及未处理明文磁盘。显式返回已接收或未接收并等待就绪，禁止重复消费；生产端不可暂停时达到硬限即取消。取消、超时、进程或上传失败触发幂等中止、清理自有暂存和通知调用方回收未发布版本。全部轨道结束、上传确认和索引校验完成后才允许切换版本；保留旧会话。提前上传不开放未完成 VOD 播放。
Bound in-flight bytes, objects, per-unit staging and pending clear disk usage. Signal acceptance or refusal explicitly and wait for readiness without consuming twice. Cancel at hard limits when producers cannot pause. Cancellation, timeout, process or upload failure aborts idempotently, cleans owned staging and notifies callers to reclaim unpublished versions. Switch only after all tracks finish, uploads succeed and the index validates. Retain old sessions. Early upload does not expose unfinished VOD.

## 分阶段验收
## Phased acceptance

1. 基线与计时（中）：锁定旧双布局、旧 PHP 调用、固定向量、旧播放器样本；用真实 FFmpeg 验证 3.2 秒场景及 2 秒、非整比帧率、44.1 kHz 对照。用首尾脉冲、短于一片、非整片及长片核对解码采样、实际首尾与漂移。同步提交独立音频格式提案供单独批准。
   Baseline and timing (M): pin both layouts, legacy PHP calls, vectors and player fixtures. Test the 3.2 s case with real FFmpeg against 2 s, fractional rates and 44.1 kHz. Check decoded samples, endpoints and drift with edge impulses, sub-segment, partial-tail and long inputs. Submit the audio format separately for approval.
2. 索引与视频分组（中）：先用离线输入验证索引重建清单、逐范围解密与明文逐字节一致。覆盖每组一片、恰满、超大、非零起始序号、上限和溢出。浏览器跨组连续播放、双向拖动、断网续读；拒绝错 ETag、错误范围、截断、替换与乱序。
   Index and video grouping (M): start offline. Regenerate playlists and compare each decoded range byte-for-byte to clear input. Exercise single-segment groups, exact fit, oversize, nonzero start, sequence limits and overflow. Test browser continuity, bidirectional seeks and resumed reads across groups. Reject wrong ETags, ranges, truncation, substitution and reordering.
3. 增量会话（大）：用本地假接收端及真实 FFmpeg 证明长片首批密文在进程结束前交付，记录首字节时间、峰值内存与临时盘。注入慢消费、短写、失败、取消、重复确认及进程异常；不得发布半成品。与离线结果比较解密后内容和时间轴，不要求随机密文相同。
   Incremental sessions (L): use a local fake sink and real FFmpeg to show early ciphertext before a long encode exits. Record time to first byte, peak memory and disk. Inject slow consumers, short writes, failures, cancellation, duplicate acknowledgments and process errors. Never publish partial data. Compare decoded content and timing with offline output, not randomized bytes.
4. 音频（大）：明文时间轴实验可与第 2 步并行。独立格式获批后先交付纯音频，再测双语共享、双编码多档切换、错轨拒绝、拖动、续传和自然结束。PHPUnit、Worker、Loader、浏览器实播和旧产物回归均须通过。区分浏览器真实解码、平台不支持和跳过，HEVC 需有支持设备的实播记录。
   Audio (L): clear timing trials can parallel step 2. After format approval deliver audio-only first, then bilingual sharing, multi-level dual-codec switching, wrong-track rejection, seeks, resume and natural endings. Require PHPUnit, worker, loader, browser playback and legacy regressions. Distinguish real decoding, unsupported platforms and skips; require actual HEVC playback on capable devices.
5. 发布门槛：同步 PHP 示例、播放器类型、Worker 与部署版本要求、索引规范、兼容矩阵、失败证据及变更日志。先升级播放器再开放新清单；回退时切回旧版本指针。任何协议、真机或远端存储未验项均单列，不沿用 RC 结论。
   Release gate: update PHP examples, player types, worker deployment requirements, index specification, compatibility matrix, failure evidence and changelog. Upgrade players before enabling new manifests and revert by selecting the old version. Track unverified protocol, device and storage cases explicitly without inheriting RC results.

## MediaIndex 研究契约与实验记录
## MediaIndex research contract and results

2026-12-22，`draft-1` 仅用于[PHP 原型](../../player/test/ump-media-index.php)与[JS 互操作实验](../../player/test/ump-media-index.mjs)。本节细化前文候选字段，未批准公开 API 或存储格式。每种布局独立生成一份完整索引；`meta.bin` 的播放映射、序列化及认证另行评审。
2026-12-22: `draft-1` is confined to the [PHP prototype](../../player/test/ump-media-index.php) and [JS interoperability test](../../player/test/ump-media-index.mjs). This section refines the proposed fields above without approving a public API or persistence format. Each layout produces a separate full index. The playback mapping, serialization and authentication of `meta.bin` require separate review.

1. `schemaVersion` 标识结构，`versionId` 标识不可变发布版本。`state=sealed` 仅说明本地封装结束，不能推断上传成功。读取时由调用方提供预期版本和独立的 `objectId → URI` 表；索引不持有地址或密钥。身份以版本为作用域。
   `schemaVersion` identifies the structure and `versionId` the immutable release. `state=sealed` means only that local packaging finished, with no implication of successful upload. Readers provide an expected version and a separate `objectId → URI` map. The index holds no addresses or keys. Identities are scoped to a version.
2. `tracks` 记录 `trackId, kind, codec, timescale, packetTicks, durationTicks, init, segments`。音频补充 `sampleRate, primingSamples, paddingSamples, trimSource`；共享组增加 `groupId, language, name, default`。`variants` 通过 `videoTrackId, audioGroupId` 引用视频与音频组，并给出 `codecs, resolution, bandwidth`。独立音频可直接取轨道清单。
   `tracks` carry `trackId, kind, codec, timescale, packetTicks, durationTicks, init, segments`. Audio adds `sampleRate, primingSamples, paddingSamples, trimSource`; shared groups add `groupId, language, name, default`. `variants` reference video and audio groups via `videoTrackId, audioGroupId` and supply `codecs, resolution, bandwidth`. Standalone audio can use the track playlist directly.
3. `objects` 保存唯一 `objectId` 与实际 `lengthBytes`。`init` 和 `media` 单元均含 `type, objectId, offsetBytes, lengthBytes, encrypted`。仅媒体含连续 `sequence` 与时间字段。按轨按序覆盖每个对象的 `[0, lengthBytes)`，无空洞、重叠、跨轨复用或返回旧组。四种布局为 `separate, single, grouped, bytes`，后两者分别按片数和字节预算分组。
   `objects` store unique `objectId` and actual `lengthBytes`. Both `init` and `media` units include `type, objectId, offsetBytes, lengthBytes, encrypted`. Only media carries contiguous `sequence` and timing fields. In track order cover each object's `[0, lengthBytes)` without gaps, overlaps, cross-track object reuse or reopening prior groups. Layouts are `separate, single, grouped, bytes`, the last two grouping by segment count and byte budget respectively.
4. `startTicks, packetTicks` 为 FFprobe 包起点与跨度；`playlistTicks` 保存原始 `EXTINF` 换算值，仅作对照。将包区间相对首包归零后与有效采样区间求交，再平移至呈现零点，得到 `presentationStartTicks, durationTicks`。音频时基等于采样率时，轨道包跨度等于前置、有效和尾部采样数之和。裁剪只发生在轨道边界。清单从整数时长输出六位小数，目标时长取所有轨道最大片长的上整。
   `startTicks, packetTicks` are the FFprobe packet start and span; `playlistTicks` converts the original `EXTINF` for control runs only. Normalize packet intervals to the first packet, intersect with the valid sample interval and shift to presentation zero to obtain `presentationStartTicks, durationTicks`. When the audio timescale equals sample rate, the track packet span equals priming plus valid plus trailing samples. Trim only at track boundaries. Render six decimal places from integer durations and round up the longest segment across tracks for the target duration.

从仓库根运行 `npm --prefix player run test:ump-clear`。沿用[统一保护实验](SDD-20261222-unified-media-protection.md)环境，另需 64 位 PHP CLI（实测 8.5.13）。每次通过标准输入输出传输 JSON。首个 PHP 进程从封装事实构建索引，后续独立进程只凭索引、版本、地址表和计时模式生成媒体清单。JS 从索引选取变体生成主清单；独立的原始样本摘要用于核对浏览器回读。
Run `npm --prefix player run test:ump-clear` from the repository root. Use the [unified protection experiment](SDD-20261222-unified-media-protection.md) environment plus 64-bit PHP CLI (tested on 8.5.13). Exchange JSON over standard input and output. The first PHP process builds the index from packaging facts. Independent processes then render media playlists using only the index, version, URI map and timing mode. JS selects variants from the index to render master playlists. Independent source digests check browser readback.

六轨各 10.36 秒，每布局共 6 个 init 和 26 个媒体片。独立文件、每轨单文件、每两片分组、字节分组依次为 32、6、13、19 个对象，紧凑 JSON 分别为 9258、8269、8537、8757 字节。逐范围明文回读一致；替换地址前缀保持范围和时间不变。15 个反例被拒绝，覆盖错误结构版本、发布版本、对象、范围、精度、序号、时间、裁剪、关联和缺失地址。起始序号 65536 的清单重建通过，不改变旧 V2 上限。
Six tracks of 10.36 s each yielded 6 init and 26 media units per layout. Individual, single-file, two-segment and byte-budget layouts used 32, 6, 13 and 19 objects and 9258, 8269, 8537 and 8757 compact JSON bytes respectively. Clear range readback matched byte for byte. URI prefix changes preserved ranges and timing. Fifteen negative cases rejected wrong schema or release versions, object, range, precision, sequence, timing, trim and reference errors and missing URIs. Rendering with initial sequence 65536 passed without changing legacy V2 limits.

限制：仅针对受控明文、无 B 帧、无时间断点的输入。有效长度来自已知合成源，延迟来自同采样率对照实验，`synthetic-control` 不可用于任意用户媒体。严格模式仅接受安全整数与有证据的裁剪。超大整数文本、通用 BMFF 时序解析、非可信输入完整校验、发布确认及受保护字节仍待验证。
Limits: controlled clear input with no B-frames or discontinuities only. Valid length comes from the known synthetic source and delay from a matched-rate control. `synthetic-control` must not be applied to arbitrary user media. Strict validation accepts only safe integers and evidenced trimming. Large decimal strings, general BMFF timing, comprehensive untrusted-input validation, publication acknowledgments and protected bytes remain unverified.

## 增量交付与回执实验
## Incremental delivery and receipt experiment

2026-12-22：仓库根运行 `npm --prefix player run test:ump-incremental`。[测试驱动](../../player/test/ump-incremental.mjs)通过标准输入逐行发送完成通知，[PHP 原型](../../player/test/ump-incremental.php)按轨顺序读取已封闭的明文文件。每个会话对应一个隔离版本。仅使用本地合成媒体、临时文件和模拟回执，无真实存储服务或公开 API。
2026-12-22: run `npm --prefix player run test:ump-incremental` from the repository root. The [driver](../../player/test/ump-incremental.mjs) sends completion notifications line by line on standard input. The [PHP prototype](../../player/test/ump-incremental.php) reads closed clear files one track at a time. Each session represents an isolated version. Only local synthetic media, temporary files and simulated receipts are used, without a storage service or public API.

真实转码：FFmpeg 以两倍读取速率生成 8 秒 320×180 H.264，25 FPS、GOP 80、目标 3.2 秒。`temp_file` 使媒体片写完后才改为最终文件名。目录事件仅触发按序检查，首片就绪后读取 init。逐片 FFprobe 取得包时间。在仅送入首片且 FFmpeg 尚未退出时收到单文件布局的分块确认。退出后核对三片文件名、顺序、逐片 `EXTINF`、结束标记、退出状态和最终对象摘要。该运行使用已知源时长与时基。
Live encoding: FFmpeg reads at twice real time to generate 8 s of 320×180 H.264 at 25 FPS, GOP 80 and a 3.2 s target. With `temp_file`, media segments receive final names only after completion. Directory events only trigger ordered checks. Read init once the first segment is ready. FFprobe supplies packet timing per segment. A single-file part acknowledgement arrived after feeding only the first segment and before FFmpeg exited. Reconcile three filenames, order, per-segment `EXTINF`, end marker, exit status and final object digest. This run assumes a known source duration and timescale.

四布局对照：复用六轨静态样本的轨道属性、计时和完成长度，不输入静态对象标识、偏移或组号。PHP 独立决定封组并复用索引构造及校验。按片数每两片封闭；按字节的每轨预算为 init 与前两片总长减一。各布局的完整索引深度相等，70 个重组对象的 SHA-256 均与静态输出相同。另测仅含 init 的首组及超大片独占组。
Four-layout control: reuse track attributes, timing and completed sizes from the six-track static fixture without supplying static object IDs, offsets or group numbers. PHP determines group boundaries independently and reuses index construction and validation. Close count groups every two segments. The per-track byte budget is init plus the first two segments minus one byte. All full indexes matched by deep equality and SHA-256 matched static output for all 70 reassembled objects. Additional cases covered an init-only first group and a standalone oversized segment.

| 布局 / Layout | 对象 / Objects | 上传块 / Parts | 满队列等待 / Queue waits | 封闭前块确认 / Part acknowledgements before seal |
| --- | ---: | ---: | ---: | ---: |
| separate | 32 | 190 | 188 | 146 |
| single | 6 | 173 | 171 | 161 |
| grouped | 13 | 178 | 176 | 153 |
| bytes | 19 | 180 | 178 | 146 |

上传模拟器以 16 KiB 为块，尾块允许不足，块可跨逻辑片但不跨对象。最多两个待确认块和一个组装缓冲，入队前满则同步完成一块，交替选择新旧块模拟乱序。每种布局模拟一次写入成功但回执丢失，在同一位置重写相同字节。单元输入上限 4 MiB。这里只限制上传队列中的媒体数据；索引、测试样本、进程总内存及编码端磁盘不受此上限约束。块大小仅为实验参数，未验证 S3 限制、真实并发、网络超时、崩溃恢复或不可暂停生产端的磁盘配额。
The simulator uses 16 KiB parts with a possibly shorter final part. Parts may span logical segments within one object. At most two pending parts and one assembly buffer are held. A full queue completes one part synchronously before enqueueing, alternating newer and older parts to simulate reordering. Each layout loses one acknowledgement after a successful write and retries identical bytes at the same offset. Input units are capped at 4 MiB. The bound covers only queued media, excluding indexes, fixtures, total process memory and encoder disk. Part size is experimental. S3 limits, real concurrency, network timeouts, crash recovery and non-pausable producer disk quotas remain untested.

17 个反例均返回 `aborted`，覆盖完成通知、缺 init、错轨、序号重复或缺失、缺尾片、时间倒退、长度、超限、输入提前结束、编码失败、取消、重试耗尽、回执缺失或错误、尾片时长不符及非法变体。中止路径重复清理两次。`sealed` 仅代表封装完成，`publishable` 还要求编码成功、索引合法、接收端重组长度与全套摘要回执一致。未实际切换发布指针，明文摘要仅用于测试比对。
All 17 negative cases returned `aborted`, covering incomplete notification, missing init, wrong track, duplicate or missing sequence, missing tail, regressing time, length, oversize input, premature EOF, encoder failure, cancellation, retry exhaustion, missing or wrong receipt, tail duration mismatch and invalid variant. Abort runs cleanup twice. `sealed` means packaging is complete. `publishable` additionally requires encoder success, a valid index, correct reassembled sizes and a complete matching set of digest receipts. No release pointer is switched. Clear digests are test comparisons only.
