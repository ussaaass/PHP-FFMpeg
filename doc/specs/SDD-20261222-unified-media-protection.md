# SDD：统一媒体保护与等长交付
# SDD: Unified media protection and length-preserving delivery

> 状态：Review。创建日期：2026-12-22。起草：Codex。审批：维护者，待确认。关联 Issue / PR：无。
> Status: Review. Created: 2026-12-22. Drafted by Codex. Maintainer approval pending. Related issue / PR: none.
> 基线：[v2.0.0-rc.1](https://github.com/ussaaass/PHP-FFMpeg/tree/81130239caf51e9b862050cadf8dadbf5af78211)。本文确定评审范围和验收条件，未批准线格式、公开 API、版本号或施工。
> Baseline: [v2.0.0-rc.1](https://github.com/ussaaass/PHP-FFMpeg/tree/81130239caf51e9b862050cadf8dadbf5af78211). This review defines scope and acceptance criteria. Wire format, public API, version number and implementation remain unapproved.

## 1. 背景与问题
## 1. Background and problem

[旧设计](SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md)记录了 V1 逐片 JSON 与逐片取钥的请求成本。[冻结 V2](CTR-HMAC-RECORD-FORMAT-V2.md)通过内嵌前导和认证记录解决该问题，但改变了媒体长度，且要求真实视频短边。独立 AAC 没有该属性。
The [prior design](SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md) records the cost of V1 per-segment JSON and key requests. [Frozen V2](CTR-HMAC-RECORD-FORMAT-V2.md) embeds preambles and authenticated records, changing media lengths and requiring a real video short edge. Standalone AAC has no such attribute.
本提案将保护信息集中到一个加密且经过认证的 `meta.bin`。文件数量按作品的不可变发布版本计算。与[增量交付草案](SDD-20261222-vod-tracks-grouping-incremental.md)共同评审；该草案负责轨道、时间轴、分组及发布，本规格负责保护与播放器边界。
This proposal consolidates protection metadata in one encrypted, authenticated `meta.bin` per immutable release of a work. Review it alongside the [incremental delivery draft](SDD-20261222-vod-tracks-grouping-incremental.md), which covers tracks, timing, grouping and publication. This specification covers protection and player boundaries.

## 2. 目标与范围
## 2. Goals and scope

- UMP-01：相同物理布局下，受保护媒体对象、init 与每个逻辑分片的字节长度分别等于明文基线，所有起点和结束位置不变。`meta.bin` 的存储与流量单独统计。合并 init 或重新分组属于布局变更，先生成对应明文基线。
- UMP-01: For an identical physical layout, protected objects, init and each logical segment individually match clear byte lengths and retain every start and end position. Measure `meta.bin` storage and traffic separately. Joining init or regrouping changes layout; establish the matching clear baseline first.
- UMP-02：视频、多语言共享 AAC、纯音频共用一套保护接口和一个资产级主密钥入口。调用方无需为每轨配置密钥或为音频虚构像素。保留 HLS 原生字节范围语义。
- UMP-02: Video, multilingual shared AAC and audio-only works share a protection interface and one asset master-key entry point. Callers need neither per-track keys nor fabricated audio dimensions. Preserve native HLS byte-range semantics.
- UMP-03：插件负责接入播放器，Worker 负责验证与解密。应用无需重写请求、计算加密附加偏移或处理每片密钥。等长不保证密文能被普通 MP4 解析器或原生 HLS 直接播放。
- UMP-03: The plugin integrates with the player; the worker verifies and decrypts. Applications need no request rewriting, extra encryption offset calculations or per-segment key handling. Equal length does not imply that ordinary MP4 parsers or native HLS can play ciphertext directly.
不含 DRM、终端防复制、直播、业务授权、具体存储厂商或自动迁移。首个候选集成为 hls.js 1.7.3，其他播放器需独立验收。
DRM, endpoint copy prevention, live delivery, business authorization, storage vendors and automatic migration are out of scope. The first candidate integration is hls.js 1.7.3. Other players require separate acceptance.

## 3. 用户场景
## 3. User scenarios

同一版本包含 H.264、HEVC 多档视频和双语 AAC。用户首播、切档、切语种、跨组拖动并断网恢复，所有请求共享同一个已验证的版本上下文。纯音频作品通过同一插件挂载到 `HTMLAudioElement`，不依赖视频帧事件。
One version contains multiple H.264 and HEVC variants and bilingual AAC. Startup, variant changes, language switches, cross-group seeks and network recovery share one verified version context. Audio-only works use the same plugin with `HTMLAudioElement` and do not depend on video frame events.
生产方在转码期间上传已完成的媒体对象，最后生成 `meta.bin`。调用方可使用独立的结构化索引动态生成清单和签名地址，无需在线服务读取主密钥来生成 M3U8。
Producers upload completed media during transcoding and finalize `meta.bin` last. Callers can render playlists and signed URLs from a separate structured index without requiring the online playlist service to access the master key.

## 4. 需求与错误处理
## 4. Requirements and errors

- UMP-04：可信播放信息指定版本、保护格式、描述文件位置、清单入口及取钥方式。允许并行加载密钥与 `meta.bin`。同一会话同一版本合并并发初始化；无故障冷启动只获取各一次。正常切轨、拖动和续读不得追加取钥或描述文件请求。失败重试、授权续期与版本切换单列统计。
- UMP-04: Trusted playback information selects the version, protection profile, metadata location, playlist entry and key provider. Fetch the key and `meta.bin` concurrently when possible. Coalesce initialization per session and version. A fault-free cold start fetches each once. Normal switches, seeks and resumes add no key or metadata requests. Count retries, authorization renewal and version changes separately.
- UMP-05：状态为未初始化、加载中、就绪、失败或已销毁。仅在描述文件完成认证、版本匹配且结构合法后进入就绪。换版本或销毁时取消在途工作，释放 Worker 和敏感引用，丢弃旧会话迟到的回调。
- UMP-05: States are idle, loading, ready, failed and destroyed. Readiness requires authenticated, version-matched and structurally valid metadata. On version change or disposal cancel outstanding work, release workers and sensitive references, and discard callbacks from prior sessions.
- UMP-06：错误密钥、损坏的描述文件、错版、错轨、错片、截断、重复或被替换的媒体必须拒绝。验证描述文件不能替代媒体认证。每个待交付单元认证成功前，不得从成功或进度回调向解析器、MSE 或应用释放其明文。未知格式和认证错误不得回退明文或猜测旧格式。
- UMP-06: Reject wrong keys, damaged metadata, version, track or segment mismatches, truncation, duplication and substitution. Metadata verification cannot replace media authentication. Until a delivery unit authenticates, neither success nor progress callbacks may release its plaintext to the parser, MSE or application. Never fall back to clear data or guess a legacy profile on unknown formats or authentication errors.
- UMP-07：区分可重试网络错误、Range 或版本不一致、认证失败、资源超限和主动取消。认证失败终止当前会话，不自动重试。对外仅提供阶段与稳定错误类别；不回传密钥、解密内容、KV 值、签名 URL 或原始日志。
- UMP-07: Distinguish retryable transport errors, range or version mismatches, authentication failure, resource limits and cancellation. Authentication failure terminates the session without automatic retry. Expose only stage and stable error category. Exclude keys, decrypted data, KV values, signed URLs and raw logs.

## 5. 接口与兼容性
## 5. Interfaces and compatibility

候选 PHP 接口接收已封闭的 init 和分片、轨道信息、布局、主密钥提供者、可选 KV 与输出接收端。返回媒体索引、对象完成状态及描述文件引用。支持有序字节或封闭对象交付。保持旧封装器签名、默认值和返回结构；不向旧调用隐式切换格式。
The candidate PHP interface accepts closed init and segments, track information, layout, a master-key provider, optional KV and a sink. Return a media index, object completion states and a metadata reference. Support ordered bytes or sealed objects. Preserve legacy packager signatures, defaults and results. Never implicitly change the format of legacy calls.
候选浏览器接口提供初始化、hls.js 配置、只读已验证 KV、错误事件和销毁。新播放器按显式格式选择旧 V2 或新路径。旧播放器继续接收旧版本清单，不承诺读取新格式。V2 固定向量、Record、HKDF、HMAC、Worker 核心与旧对象原样保留。
The candidate browser interface provides initialization, hls.js configuration, verified read-only KV, errors and disposal. New players explicitly select legacy V2 or the new path. Old players continue receiving legacy manifests with no promise of new-format support. Preserve V2 vectors, records, HKDF, HMAC, worker core and existing objects unchanged.

## 6. 设计方案
## 6. Proposed design

### 6.1 描述文件与索引
### 6.1 Metadata and index

三个逻辑区域：系统格式及版本、播放所需的媒体映射与保护信息、调用方 `custom`。最终序列化和安全封装待评审。打包端完整 `MediaIndex` 与播放器映射从同一次封装生成，核对轨道、init、序号、对象标识、偏移和长度；不要求复制全部后台索引。签名查询参数可变，不能用作稳定身份。
Three logical sections cover format and version, playback mappings and protection metadata, and caller `custom` data. Serialization and security framing await review. Generate the complete packaging `MediaIndex` and playback mapping together. Cross-check track, init, sequence, object identity, offset and length without requiring a full copy of the backend index. Mutable signed query parameters cannot serve as stable identities.
`custom` 仅允许字符串键和可跨语言表示的值：UTF-8 文本、布尔、空值、安全整数、有限浮点、列表和映射。大整数用十进制字符串。拒绝重复键、非法编码、可执行对象、越界大小或深度及系统字段覆盖。禁止合并进播放器配置。播放端可见的 KV 不得存放服务凭据。
Allow only string keys in `custom` and interoperable values: UTF-8 text, booleans, null, safe integers, finite floats, lists and maps. Use decimal strings for large integers. Reject duplicate keys, invalid encodings, executable objects, size or depth violations and system overrides. Never merge KV into player configuration. Player-visible KV must not contain service credentials.

### 6.2 安全评审边界
### 6.2 Security review boundary

见[安全规格草案](SDD-20261222-ump-security.md)，其中区分已验证的 V2 入口、候选新路径与待签署的独立评审。
See the [draft security specification](SDD-20261222-ump-security.md) for the verified V2 entry point, proposed new path and outstanding independent review.

同一资产主密钥是调用方契约，不要求各用途直接复用原始密钥字节。候选 CTR 媒体方案必须通过独立评审，说明用途隔离、跨轨道和重打包的唯一性、描述文件及媒体认证、可信版本来源、换钥、错误拒绝和跨语言验证。未确定算法组合、字段位置、认证粒度或新格式标识。
One asset master key is the caller contract. It does not require direct reuse of raw key bytes across purposes. The candidate CTR media design requires independent review of purpose separation, uniqueness across tracks and repackaging, metadata and media authentication, trusted version source, key rotation, failure handling and cross-language verification. Algorithm composition, field placement, authentication granularity and new profile identifier are undecided.
等长、单描述文件、随机访问和完整性必须同时通过验收。无法同时满足时停止推进并提交取舍，不得削弱认证。描述文件认证不能保证业务授权或阻止整个旧版本回放；应用必须提供可信的预期版本及授权策略。
Equal lengths, one metadata file, random access and integrity must pass together. Stop and present tradeoffs if they cannot coexist; never weaken authentication. Metadata authentication alone cannot establish authorization or prevent replay of an entire old version. Applications supply the trusted expected version and authorization policy.

### 6.3 播放与交付
### 6.3 Playback and delivery

参考[现有集成](../../player/src/index.js)和[范围校验](../../player/src/v2-fragment-loader.js)。优先评估用 `fLoader` 包装默认 Loader，保留 `progressive:false`。复用请求调度、取消、统计和 ABR；验证 init、主轨和备用音轨的回调顺序。插件仍需接触媒体字节，不要求应用安装全局网络拦截器。
See the [existing integration](../../player/src/index.js) and [range checks](../../player/src/v2-fragment-loader.js). First evaluate wrapping the default loader through `fLoader` with `progressive:false`. Reuse scheduling, cancellation, statistics and ABR. Verify callback order for init, main and alternate audio. The plugin still handles media bytes without requiring application-wide network interception.
有界范围按明文基线请求，校验 206、Content-Range、响应长度、无内容变换、强 ETag 和对象总长。分组切换时按对象隔离状态。完整性验证与 HTTP 版本检查分别执行。若默认 Loader 无法满足恢复或资源限制，记录差距再决定适配范围。
Use clear-layout bounds for range requests. Validate 206, Content-Range, response length, unchanged representation, strong ETag and total object size. Isolate state per object across groups. Keep integrity verification separate from HTTP version checks. Document any recovery or resource-limit gaps in the default loader before choosing adapter scope.
限流与取消遵循增量交付草案。全部轨道封闭、索引核对、媒体与 `meta.bin` 上传确认后才能发布版本。任何失败均不得暴露半成品；调用方负责存储清理、签名和指针切换。播放期间不提供逐片元数据端点。
Follow the incremental delivery draft for backpressure and cancellation. Publish only after all tracks close, the index reconciles and uploads of media and `meta.bin` are acknowledged. No failure may expose partial output. Callers handle storage cleanup, signing and pointer changes. No per-segment metadata endpoint is required during playback.

## 7. 验收标准
## 7. Acceptance criteria

1. 对独立分片、每轨单文件、按片数及目标字节分组分别验证独立和合并 init。逐对象、逐范围长度差与偏移差均为零；解密回读逐字节一致。相同布局下无需改写 `EXT-X-MAP` 和 `EXT-X-BYTERANGE` 的范围数值。
   Test separate and joined init for individual files, single-file tracks, count groups and byte-target groups. Require zero length and offset deltas for each object and range, plus byte-exact decrypted readback. For identical layouts require unchanged numeric ranges in `EXT-X-MAP` and `EXT-X-BYTERANGE`.
2. 使用 3.2 秒、25 FPS、GOP 80、AAC-LC 48 kHz，以及两秒与 44.1 kHz 对照。验证纯音频、双语共享音轨、切档、首尾样本、延迟与填充、尾片和自然结束。无故障会话只取一次主密钥和一次描述文件。
   Use 3.2 seconds, 25 FPS, GOP 80 and AAC-LC 48 kHz plus two-second and 44.1 kHz controls. Verify audio-only, shared bilingual tracks, switching, edge samples, delay, padding, final segment and natural ending. A fault-free session fetches one master key and one metadata file.
3. 注入错误密钥、旧版描述文件、同序号错轨、截断与损坏、错误范围、整对象 200、ETag 变化和销毁后回调。拒绝不匹配的单元，统计其向下游交付的明文字节必须为零。合法重复拖动仍可重读同一片。
   Inject wrong keys, stale metadata, same-sequence wrong tracks, truncation, corruption, incorrect ranges, full-object 200 for a bounded request, ETag changes and late callbacks. Reject mismatched units with zero plaintext bytes delivered downstream. Legitimate repeated seeks must still reload the same segment.
4. 验证 PHP 到 JS 的 KV 往返、空值与多语言、容量边界和非法输入。验证慢消费、取消、上传失败、换版和回退；旧 V2 两种布局及原播放器回归必须通过。
   Test PHP-to-JS KV round trips, null and multilingual values, limits and invalid input. Test slow consumers, cancellation, upload failure, version changes and rollback. Both legacy V2 layouts and original player regressions must pass.

## 8. 验证计划
## 8. Verification plan

第一步，批准后仅用合成明文和模拟接收端建立基线：真实 FFmpeg 生成同布局样本；由 hls.js 测量 Range 请求、双轨回调、取消与拖动。先证明插件数据路径和索引一致性，不将模拟结果当作加密验收。
First, after approval, use synthetic clear media and mock sinks for the baseline. Generate matching layouts with real FFmpeg and measure hls.js range requests, dual-track callbacks, cancellation and seeking. Establish plugin data flow and index consistency. Mock results do not count as protection acceptance.
第二步，测量短片和两小时、六视频加三音轨场景。3.2 秒目标下估算 20250 个媒体单元，实际以索引为准。记录描述文件字节数、请求数、冷暖启动首帧、验证耗时、Worker 峰值内存、拖动恢复、下载及回源放大。与相同明文和 RC 对照；设定预算后再批准编码格式。
Second, measure short clips and a two-hour case with six video and three audio tracks. At a 3.2 s target estimate 20250 media units; use actual index counts. Record metadata bytes, requests, cold and warm first frame, verification time, peak worker memory, seek recovery, download and origin amplification. Compare with matching clear media and RC. Set budgets before approving serialization.
第三步，安全规格单独获批后执行 PHPUnit、跨语言向量、Worker、Loader、浏览器实播及故障注入。生产 CDN、跨域响应头、真机与 HEVC 支持设备另行授权验证；缺失条件标记未测。
Third, after separate security specification approval, run PHPUnit, cross-language vectors, worker, loader, browser playback and failure injection tests. Production CDN, cross-origin headers, physical devices and HEVC-capable hardware require separately authorized checks. Mark missing coverage untested.

## 9. 风险与回滚
## 9. Risks and rollback

单描述文件集中故障风险，体积随轨道数和时长增长。先升级播放器，再按能力开放新版本。故障时停止发布并切回已验证的旧版本指针；保留旧对象与会话至过期。无旧版本时明确不可播放，禁止隐式降级。
One metadata file concentrates failure risk and grows with track count and duration. Upgrade players before enabling new versions by capability. On failure stop publication and switch to a verified prior version pointer. Retain old objects and sessions until expiry. Without a prior version report unavailability and never silently downgrade.

## 10. 待决问题
## 10. Open questions

审批前须确定：可信版本如何提供；认证和续读的最小独立单元；KV 与文件大小、深度、启动时间和内存上限；默认 Loader 的恢复能力；新旧播放器协商及回退测试。若容量超标，先评审精简映射的代价，不自行改成逐片请求。
Before approval decide how to supply trusted versions, the smallest independent authentication and resume unit, KV and file size, depth, startup and memory limits, default loader recovery, and negotiation and rollback tests. If budgets fail, review mapping reductions before considering any change to the no-per-segment-request rule.

## 11. 实施记录
## 11. Implementation notes

2026-12-22：建立双语评审基线。仅核对 RC 和 hls.js 集成入口，所有新方案实验待执行。未修改冻结协议、生产代码或发布版本。
2026-12-22: established the bilingual review baseline. Only RC and hls.js integration points have been inspected. All new experiments are pending. Frozen protocols, production code and published versions remain unchanged.

2026-12-22：实验保护核心以 AES-256-CTR 保持单元等长，以 HMAC-SHA-256 绑定版本、轨道、单元类型、序号、对象和范围，以 AES-256-GCM 封装映射与 `custom`。PHP 与 JS 向量通过。实验 Worker 仅由[浏览器测试](../../player/test/ump-protected.mjs)在内存中构建，默认播放器不导出实验接口。格式未注册，仍待独立安全评审。
2026-12-22: the experiment preserves unit lengths with AES-256-CTR, binds release, track, kind, sequence, object and range with HMAC-SHA-256, and wraps the mapping and `custom` with AES-256-GCM. PHP and JS vectors pass. Only the [browser test](../../player/test/ump-protected.mjs) bundles the experimental Worker in memory. The default player exports no experimental protection API. The profile remains unregistered pending independent security review.

### 11.1 第一阶段：本地明文基线
### 11.1 Phase one: local clear-media baseline

2026-12-22，macOS、FFmpeg/FFprobe 9.1、Chrome 159.0.8154.113、hls.js 1.7.3。安装播放器依赖后从仓库根运行下列命令。需要 `libx264`、AAC、可用的 Chrome 或 Chromium，可通过 `CHROME_PATH` 指定。测试仅监听本机回环地址，结束后清理临时媒体。
2026-12-22, macOS, FFmpeg/FFprobe 9.1, Chrome 159.0.8154.113 and hls.js 1.7.3. Run from the repository root with player dependencies installed. Requires `libx264`, AAC and Chrome or Chromium, optionally selected via `CHROME_PATH`. The test listens on loopback only and removes temporary media on exit.

```sh
npm --prefix player run test:ump-clear
```

[样本与索引](../../player/test/ump-clear-fixtures.mjs)生成 10.36 秒合成源，检查单轨包时间连续性与每片首包关键帧标记。分别构造独立文件、单文件和每组两片的明文对象；按对象和范围回读每个 init 与媒体单元，与原始字节对比。索引中的 `packetTicks` 表示包跨度，不代表已扣除延迟与填充的呈现时长。
The [fixture and index builder](../../player/test/ump-clear-fixtures.mjs) generates 10.36 s synthetic sources and checks per-track packet continuity and first-packet key flags. It builds clear individual files, single files and two-segment groups, then reads each init and media range back against the original bytes. Index `packetTicks` measures packet span, without claiming a presentation duration corrected for delay and padding.

- 25 FPS、GOP 80 的 H.264 视频为 80、80、80、19 帧，尾片 0.76 秒。两条 48 kHz AAC-LC 测试音分别为 440 和 880 Hz，均为 150、150、150、37 包。两轨尾片 `EXTINF` 均为 0.781333 秒，包跨度总计 10.389333 秒。前 3 片对齐不能推导出尾片对齐。
- H.264 at 25 FPS and GOP 80 yielded 80, 80, 80 and 19 frames with a 0.76 s tail. The two 48 kHz AAC-LC tones at 440 and 880 Hz each yielded 150, 150, 150 and 37 packets. Both had a final `EXTINF` of 0.781333 s and total packet span of 10.389333 s. Alignment of the first three segments does not establish tail alignment.
- [浏览器实验](../../player/test/ump-clear-browser.mjs)以 `fLoader` 包装默认 XHR Loader，保持 `progressive:false`。仅统计底层进度回调；成功回调先核对范围，再经独立 Worker 往返并与样本摘要比对，最后交付一次。摘要仅用于测试字节一致性，不提供安全认证。
- The [browser experiment](../../player/test/ump-clear-browser.mjs) wraps the default XHR loader via `fLoader` with `progressive:false`. It only counts underlying progress callbacks. On success it checks the range, round-trips bytes through a separate worker, compares the fixture digest and delivers once. The digest tests byte equality only and provides no security authentication.
- 六个场景通过。分组视频切换双音轨、单文件纯音频、独立文件 44.1 kHz 两秒目标纯音频均完成 7.5、1.2、8.5 秒跳转，落点后继续推进并自然结束。前两项结束于 10.389333 秒，对照结束于 10.402538 秒。销毁后迟到的 Worker 结果、错误整对象 200、长度正确但范围偏移一字节的 206 均交付零个单元。
- Six scenarios passed. Grouped video with audio switching, single-file audio and separate-file 44.1 kHz audio targeting two seconds all sought to 7.5, 1.2 and 8.5 s, advanced after landing and reached natural end. The first two ended at 10.389333 s and the control at 10.402538 s. A late worker result after disposal, a full-object 200 and a correct-length 206 shifted by one byte each delivered zero units.

仍待验证：实播结束容差为 100 毫秒，不能据此认定采样精确。下一步用首尾脉冲、编辑列表与解码后样本比对定位时间差。未覆盖真实保护格式、`meta.bin`、HEVC、多档共享、目标字节分组、网络续传、生产 CDN 或真机。此实验在当前研究工作区运行，未独立安装 RC 或修改其运行时代码。
Still pending: the browser end tolerance is 100 ms and cannot establish sample accuracy. Next compare edge impulses, edit lists and decoded samples to locate timing differences. The new protection format, `meta.bin`, HEVC, shared audio across variants, byte-target grouping, network resume, production CDNs and physical devices remain untested. This ran in the current research checkout without a separate RC installation or changes to its runtime code.

### 11.2 AAC 采样对照、共享音轨与字节分组
### 11.2 AAC sample controls, shared audio and byte groups

2026-12-22：沿用 11.1 的命令和环境，新增 `libx265` 依赖。[首尾脉冲实验](../../player/test/ump-aac-timing.mjs)将相同的单声道 PCM 分别编码为 M4A 和 HLS fMP4。FFmpeg 9.1 解码 M4A 得到原始采样数，两个脉冲均无偏移，`elst.media_time` 为 1024。HLS init 的该值为零，两个脉冲均后移 1024 个采样。
2026-12-22: use the command and environment in 11.1 with `libx265` added. The [edge pulse test](../../player/test/ump-aac-timing.mjs) encodes identical mono PCM as M4A and HLS fMP4. FFmpeg 9.1 decoded M4A to the original sample count with neither pulse displaced and `elst.media_time` of 1024. HLS init had a zero value and both decoded pulses shifted by 1024 samples.

48 kHz：源 497280，HLS 解码 498688，前置 1024，尾部 384，多 29.333 毫秒。44.1 kHz：源 456876，HLS 解码 458752，前置 1024，尾部 852，多 42.540 毫秒。用已知源长度与实测偏移离线裁剪 PCM 后，长度和两个峰位均匹配。此结果仅适用于该样本和编码路径，不能硬编码或仅靠修改 `EXTINF` 推断浏览器裁剪成功。
At 48 kHz: 497280 source samples, 498688 decoded from HLS, 1024 leading and 384 trailing, adding 29.333 ms. At 44.1 kHz: 456876 source samples, 458752 decoded from HLS, 1024 leading and 852 trailing, adding 42.540 ms. Offline PCM trimming using known source length and measured displacement restored the length and both peak positions. These observations are specific to the fixture and encoding path. Do not hardcode them or infer successful browser trimming from `EXTINF` edits alone.

明文分组按轨计入 init。预算恰好容纳 init 和两片时首组装满；实播预算减少一字节，第二片移到下一对象。另测仅含 init 的首组与超限单片独占。Chrome 八个场景通过，含原六项及两项字节分组实播：H.264 切换第二音轨后从 320×180 切到 640×360，另一个 HEVC 清单复用相同的两个 AAC 地址。两者均完成拖动并结束于 10.389333 秒。无 HEVC MSE 支持时单列跳过。
Clear byte budgets include init per track. An exact fit holds init and two segments; reducing the playback budget by one byte moves the second segment to the next object. Also tested init alone and an oversized segment in its own group. Chrome passed eight scenarios, the six earlier cases and two byte-group playback cases: H.264 switched to the second audio track then from 320×180 to 640×360, and a separate HEVC manifest reused both AAC URLs. Both completed seeks and ended at 10.389333 s. Report HEVC playback separately as skipped when unsupported by MSE.

索引设计应区分包跨度、有效呈现采样数与裁剪依据。浏览器采样级裁剪、同会话跨编码切换及加密交付仍未验证。实验仅针对本地合成样本，未更改播放器生产路径。
Index design should distinguish packet span, valid presentation sample count and trim evidence. Sample-accurate browser trimming, in-session codec switching and protected delivery remain unverified. Tests use local synthetic media only and leave production playback unchanged.

### 11.3 浏览器 AAC 呈现时间对照
### 11.3 Browser AAC presentation controls

2026-12-22：沿用 11.1 命令和 11.2 环境。[样本](../../player/test/ump-aac-timing.mjs)在首尾脉冲之间增加第 3 秒的参考脉冲。每种采样率下六组 hls.js 实播复用同一明文单文件和 BYTERANGE 清单。[浏览器实验](../../player/test/ump-aac-browser.mjs)在相同采样率下用 AudioWorklet 测量峰间隔，结束后继续采集 200 毫秒。时间轴起点、时长、播放终点和缓冲终点允许一个采样的误差，两段间隔要求完全一致。
2026-12-22: use the command in 11.1 and environment in 11.2. The [fixture](../../player/test/ump-aac-timing.mjs) adds a reference pulse at three seconds between the edge pulses. Six hls.js playback cases per rate reuse the same clear single file and BYTERANGE playlist. The [browser experiment](../../player/test/ump-aac-browser.mjs) measures peak intervals with a matching-rate AudioWorklet and continues collecting for 200 ms after playback ends. Allow one sample of error for buffered start, duration, playback end and buffered end. Both intervals must match exactly.

原样播放和只裁尾均保留两段间隔，但时长偏长。仅在 `BUFFER_CREATED` 设置负偏移，结束时偏移回到零；再设置 `appendWindowEnd` 为 10.36 秒虽使终点正确，却未检测到尾脉冲。只裁尾并设置 `startPosition` 时第一段间隔缩短 511 个采样。保留这些反例，`REJECT` 表示候选未满足要求。
Raw playback and tail-only clipping preserved both intervals but ran long. A negative offset set only on `BUFFER_CREATED` returned to zero by playback end. Also setting `appendWindowEnd` to 10.36 s gave the right end time but no detected final pulse. Tail clipping with `startPosition` shortened the first interval by 511 samples. Retain these counterexamples; `REJECT` identifies a candidate missing the requirements.

hls.js 1.7.3 的 `BaseStreamController` 从 `initPTS` 计算偏移，`BufferController` 在追加前重新应用。测试子类在分发 `BUFFER_APPENDING` 前从每次有限音频偏移减去实测延迟秒数，并将窗口终点设为有效采样数除以采样率。两种采样率均从零缓冲到 10.36 秒并自然结束。48 kHz 间隔为 143744、353023 个采样；44.1 kHz 为 132044、324319。默认测试强制检查该路径。
In hls.js 1.7.3, `BaseStreamController` derives the offset from `initPTS` and `BufferController` reapplies it before append. Before dispatching `BUFFER_APPENDING`, a test subclass subtracts the measured delay in seconds from each finite audio offset and sets the window end to valid sample count divided by rate. Both rates buffered from zero to 10.36 s and ended naturally. Intervals were 143744 and 353023 samples at 48 kHz, 132044 and 324319 at 44.1 kHz. The default test enforces this path.

Chrome 整文件 `decodeAudioData` 分别返回 498304 和 457900 个采样，已比 FFmpeg 回读少掉尾部填充。离线跳过前置延迟后按源长度渲染，三个峰位准确。不能对不同解码路径盲目重复裁剪。实时峰间隔不证明绝对输出延迟或逐样本一致性。仅验证本机纯音频连续播放，未验证修正后的拖动、切轨、音画同步、其他浏览器或保护格式。覆写事件分发仅用于实验，插件接口待评审。
Chrome whole-file `decodeAudioData` returned 498304 and 457900 samples, already shorter than FFmpeg readback by the trailing padding. Offline rendering for the source length after skipping priming restored all three peak positions. Avoid double trimming across decoder paths. Real-time peak intervals cannot establish absolute output latency or sample-by-sample equality. Only continuous local audio-only playback was checked; corrected seeks, switching, A/V sync, other browsers and protected media remain unverified. Overriding event dispatch is experimental; the plugin interface awaits review.

### 11.4 索引重建与纯音频拖动
### 11.4 Index reconstruction and audio-only seeks

2026-12-22：[MediaIndex 研究契约与结果](SDD-20261222-vod-tracks-grouping-incremental.md)接入原命令，新增 64 位 PHP CLI 依赖。原八组场景使用索引重建的基线清单回归通过。另两组按字节分组的纯音频使用有效呈现时长清单和索引提供的延迟，复用 11.3 的逐片修正。48 kHz 与 44.1 kHz 均跳转至 7.5、1.2、8.5 秒，落点后继续播放，收到尾片并自然结束于 10.36 秒。未测拖动后脉冲间隔、强制未缓存续读或修正后的音画同步。此处 JSON 体积仅代表完整后台索引。
2026-12-22: integrated the [MediaIndex research contract and results](SDD-20261222-vod-tracks-grouping-incremental.md) with the existing command, adding a 64-bit PHP CLI dependency. The eight original cases passed using reconstructed baseline playlists. Two additional byte-grouped audio-only cases used presentation-duration playlists and indexed delay with the per-append correction from 11.3. Both 48 kHz and 44.1 kHz sought to 7.5, 1.2 and 8.5 s, progressed after landing, received the final segment and ended naturally at 10.36 s. Post-seek pulse spacing, forced uncached resume and corrected A/V sync were not tested. JSON sizes here describe only the full backend index.

### 11.5 播放映射容量与初始化实验
### 11.5 Playback mapping size and initialization experiment

2026-12-22，macOS、Node 26.15.0、64 位 PHP 8.5.13、Chrome 159.0.8154.113。安装播放器依赖后在仓库根运行下列命令。仅使用回环服务；PHP 子进程内存上限为 512 MiB，不改全局配置。
2026-12-22, macOS, Node 26.15.0, 64-bit PHP 8.5.13 and Chrome 159.0.8154.113. Run from the repository root with player dependencies installed. Loopback only; a 512 MiB limit applies to the PHP subprocess without changing global configuration.

```sh
npm --prefix player run test:ump-meta
```

[模拟器](../../player/test/ump-meta-fixtures.mjs)使用固定种子的变长字节数和 3.2 秒时长，通过 11.4 的 PHP 原型生成完整索引。六视频、三音频，短例每轨四片，长例两小时每轨 2250 片，共 20250 个媒体单元和 9 个 init。长度模拟不产生媒体，裁剪量设零。长例每组 100 片时每轨 23 个对象。短标识为 `o` 加十进制序号，另以 36 个 ASCII 字符对照。
The [simulator](../../player/test/ump-meta-fixtures.mjs) uses seeded variable byte lengths and 3.2 s durations to build a full index via the PHP prototype in 11.4. Six video and three audio tracks have four segments each in the short case or 2250 each over two hours, totaling 20250 media units and nine init units in the long case. No media is generated; trim is zero. Groups of 100 yield 23 objects per long track. Short IDs are `o` plus a decimal ordinal; the control uses 36 ASCII characters.

完整 JSON 保留后台索引。精简 JSON 仅含版本、轨道标识、首序号、时基、有效长度、裁剪量、按轨连续对象组及单元长度。每组记录对象标识、总长和单元数。二进制对照保留 JSON 头，以小端 32 位无符号整数记录头长和各单元长度。两种精简表示都在初始化时重建对象内偏移，支持超过 4 GiB 的安全整数偏移，单元长度限于 32 位。该映射依赖无空洞、按序封装和清单提供时间定位，不能单独生成清单。
Full JSON preserves the backend index. Compact JSON carries only version, track IDs, first sequences, timescales, valid durations, trims, contiguous object groups per track and unit lengths. Each group holds object ID, total size and unit count. The binary control keeps a JSON header and uses little-endian unsigned 32-bit header and unit lengths. Both compact forms rebuild object-relative offsets at startup, supporting safe integer offsets beyond 4 GiB with 32-bit unit lengths. This mapping relies on contiguous ordered packaging and playlist timing and cannot render playlists alone.

[基准](../../player/test/ump-meta-benchmark.mjs)逐单元核对对象、偏移和长度，并拒绝错版、截断、二进制尾随数据及长度合计不符。每种表示轮换顺序，预热一次，再取九个新 Worker 的中位数。就绪时间含本机脚本加载、一次无缓存映射请求、解析建表和消息返回。内存为独立页面运行相同解码器时 V8 已用堆加后备存储相对基线的增量，三次取中位数；回收前为采样值，非峰值或 Worker 进程内存。
The [benchmark](../../player/test/ump-meta-benchmark.mjs) checks every object's identity, offset and length per unit and rejects stale versions, truncation, trailing binary bytes and inconsistent length totals. Rotate format order, warm up once and take medians over nine new workers per format. Readiness includes local script loading, one uncached mapping request, decoding, table construction and message delivery. Memory is the baseline-relative change in V8 used heap plus backing storage for the same decoder in a separate page, median of three. Before-GC values are samples, not peak or worker process memory.

以下为每组 100 片的两小时实测。时间单位为毫秒，大小单位为字节。
Measured two-hour results with 100 segments per group follow. Times are milliseconds and sizes are bytes.

| 表示 / Format | 大小 / Size | 就绪 / Ready | 解析建表 / Decode | 万次查找 / 10k reads | 回收前 / Before GC | 回收后 / Retained |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Full JSON | 4794942 | 11.195 | 4.390 | 0.520 | 11601122 | 1287482 |
| Compact JSON | 148077 | 4.155 | 1.280 | 0.560 | 913463 | 398998 |
| Binary | 86372 | 3.870 | 1.060 | 0.665 | 568789 | 399078 |

其他布局按完整 JSON、精简 JSON、二进制顺序列出字节数：短例每两片分组为 11979、1479、1356；长例每轨单文件为 4784552、143846、82141；长例独立对象为 5553336、538631、476926；独立对象使用 36 字符标识时为 6791096、1157511、1095806。对象数量和标识长度可比长度表的编码选择影响更大。
Other sizes in bytes, ordered full JSON, compact JSON and binary: short two-segment groups 11979, 1479, 1356; long single-file tracks 4784552, 143846, 82141; long separate objects 5553336, 538631, 476926; separate objects with 36-character IDs 6791096, 1157511, 1095806. Object counts and ID lengths can matter more than the length table encoding.

建议保留后台完整索引，优先评审精简映射。以上均为未压缩明文基线，不含自定义 KV、保护信息或安全封装。若每单元另存 N 字节，长例净增 `20259 × N` 字节；例如 16 字节增加 324144 字节，仅作容量敏感性估算。尚未确定 `meta.bin` 格式、认证粒度或性能预算，未测实际网络、首帧、移动设备或 CDN。不得用本地就绪时间替代这些指标。
Keep the complete backend index and prioritize review of the compact mapping. These uncompressed clear baselines exclude custom KV, protection information and security framing. Adding N bytes per unit costs `20259 × N` extra bytes in the long case; 16 bytes adds 324144 bytes as a size sensitivity estimate only. The `meta.bin` format, authentication granularity and performance budgets remain open. Real networks, first frame, mobile devices and CDNs were not measured. Local readiness cannot stand in for those metrics.

### 11.6 最小播放描述与扩展边界
### 11.6 Minimal playback descriptor and extension boundaries

2026-12-22：以下为明文互操作实验 `ump-clear-lab`，仅定义候选逻辑内容。禁止生产播放器接受此实验标识。新保护格式仍待独立批准，不能根据扩展名推断协议。旧 V2 不读取此文件。
2026-12-22: `ump-clear-lab` is a clear interoperability experiment defining candidate logical content only. Production players must reject this experimental identifier. A new protection profile still needs separate approval. Never infer the protocol from a filename. Legacy V2 does not read this file.

1. 系统区只保留实验标识、结构修订号和发布版本。预期版本由外部传入，未知修订或版本不符即失败。密钥、授权、地址解析、完整媒体属性和发布状态留在外部。保护参数及认证数据的必需集合待安全评审。
   The system section holds only the experiment ID, schema revision and release version. An external expected version is required. Reject unknown revisions or version mismatches. Keys, authorization, URI resolution, complete media attributes and publication state stay outside. Required protection parameters and authentication data await security review.
2. 每轨依次记录稳定轨道标识、首序号、时基、有效呈现长度、可空音频裁剪信息和连续对象组。裁剪信息为采样率、前置和尾部采样数。每组为对象标识、总字节数、单元数。首单元为 init，后续按序号连续递增。按轨按组累加长度，仅在换对象时重置偏移。组不共用对象，轨道不依赖语言、分辨率或文件名。清单到轨道、对象的可信关联仍需评审。
   Each track lists stable track ID, first sequence, timescale, valid presentation length, nullable audio trim and contiguous object groups. Trim holds sample rate, priming and padding samples. Each group carries an object ID, byte total and unit count. Init comes first and media sequences advance continuously. Accumulate lengths per track and group, resetting offsets only on object changes. Groups do not share objects and tracks are independent of language, resolution and filename. Trusted playlist-to-track and object association remains under review.
3. 实验字节顺序为小端无符号 32 位头长、UTF-8 JSON 元组 `[标识, 修订, 版本, 轨道列表, custom]`、小端无符号 32 位单元长度表。偏移及累计值必须为安全整数。文件暂限 4 MiB，头 2 MiB，最多 64 轨、500000 单元。先验证边界再建表，拒绝尾随字节。新字段须更新修订并显式协商，不按缺省值猜测语义。
   Experimental byte order: unsigned little-endian 32-bit header length, UTF-8 JSON tuple `[identifier, revision, version, tracks, custom]`, then unsigned little-endian 32-bit unit lengths. Offsets and sums must be safe integers. Trial limits are 4 MiB per file, 2 MiB per header, 64 tracks and 500000 units. Check bounds before building tables and reject trailing bytes. New fields require explicit revision negotiation; do not guess semantics from defaults.
4. `custom` 默认为空映射。实验用 `["map", 键值对列表]` 和 `["list", 值列表]` 区分空映射与空列表，将重复键保留至校验。根映射深度为一，暂限八层、累计 256 个条目（含列表元素）、编码后 64 KiB。键按原始字符串比较。允许空值、布尔、UTF-8 文本、有限浮点和安全整数；大整数用字符串。任何同名业务键仅属于 `custom`，不参与系统字段或播放器配置合并。
   `custom` defaults to an empty map. Use `["map", pairs]` and `["list", values]` to distinguish empty containers and preserve duplicate keys until validation. Count the root map as depth one. Trial limits are eight levels, 256 total entries including list items and 64 KiB encoded. Compare keys as exact strings. Allow null, booleans, UTF-8 text, finite floats and safe integers; encode larger integers as strings. Identically named business keys stay inside `custom` and never merge into system fields or player configuration.

### 11.7 互操作结果与安全评审门槛
### 11.7 Interoperability results and security review gates

2026-12-22：运行 `npm --prefix player run test:ump-contract`。[PHP 写入器](../../player/test/ump-meta-write.php)只接受实验中已验证、封闭的明文索引。[JS 读取器](../../player/test/ump-meta-read.mjs)按预期版本重建映射，返回冻结的 KV 和无原型映射。[测试](../../player/test/ump-meta-contract.mjs)逐项比对轨道计时和单元范围。空 KV 时，短例 821 字节；两小时每组 100 片、每轨单文件、36 字符标识独立分片分别为 85837、81606、1095271 字节。每个长例核对 20259 个单元。
2026-12-22: run `npm --prefix player run test:ump-contract`. The [PHP writer](../../player/test/ump-meta-write.php) consumes only validated sealed clear fixture indexes. The [JS reader](../../player/test/ump-meta-read.mjs) checks the expected version and reconstructs mappings with frozen KV and prototype-free maps. [Tests](../../player/test/ump-meta-contract.mjs) compare track timing and every unit range. With empty KV the short case uses 821 bytes. Two-hour cases with groups of 100, single files per track and separate objects with 36-character IDs use 85837, 81606 and 1095271 bytes respectively. Each long case checks 20259 units.

两端共同拒绝七组 KV 错误，读取端另拒绝十一组错误。验证了多语文本、空容器、大整数文本、同名字段隔离以及容量、深度和条目数边界。当前只接受绝对值不大于 JS 最大安全整数的数值。浮点文本重编码在容量边界的差异、跨平台大整数及非可信输入的资源压力尚待验证。
Both sides reject seven KV error cases and the reader rejects eleven additional cases. Tests cover multilingual text, empty containers, decimal strings for large integers, namespace isolation and size, depth and entry boundaries. Numeric magnitude currently cannot exceed the JS maximum safe integer. Float reserialization near the byte limit, cross-platform large integers and resource pressure from untrusted input still require tests.

本轮为设计自查。结构正确、范围覆盖和版本相等只说明输入一致性。实验没有密钥或认证能力，不能证明来源、内容真实性或防止完整旧版回放。以下为独立安全评审前的准入条件，均未通过生产验收：
This is a design self-review. Structural validity, range coverage and version equality establish input consistency only. The experiment has no keys or authentication and cannot establish origin, authenticity or protection against whole-release replay. The following conditions await independent security review and production acceptance:

1. 可信播放信息选择预期发布版本、保护格式及授权密钥来源；对象关联使用稳定身份。更新签名地址不得改变身份，换版时丢弃旧会话结果。拒绝未知格式，不自动探测或降级到明文。
   Trusted playback information selects the expected release, protection profile and authorized key source. Use stable object identities across signed URL renewals. Discard stale session results after version changes. Reject unknown profiles without guessing or falling back to clear data.
2. 以单一资产主密钥为外部契约，独立审查用途隔离、跨轨道和重打包唯一性、密钥轮换与撤销。描述文件整体必须保密且认证，成功前不得公开 KV 或使用其映射。单独认证媒体，并关联预期版本、轨道、init 或分片身份和范围。错误密钥、替换、重排或截断必须在释放相关明文前失败。
   Retain one external asset master key and independently review purpose separation, uniqueness across tracks and repackaging, rotation and revocation. Require confidentiality and authentication of the whole descriptor before exposing KV or trusting mappings. Authenticate media separately against the expected release, track, init or segment identity and range. Wrong keys, substitution, reordering and truncation must fail before releasing affected plaintext.
3. 候选验收单元为完整 init 或完整逻辑分片，适合现有非渐进加载。仅整对象验证无法满足组内独立拖动。只验证下载的一段不能认定整个单元有效。断点恢复时应在同一对象版本下收齐单元再交付，限制内存并验证取消和迟到回调。需要更细粒度恢复时重新评审容量与认证成本。
   Candidate acceptance units are complete init or logical segments, matching current non-progressive loading. Object-only verification cannot serve independent seeks within a group. Verifying a downloaded portion cannot establish validity of the entire unit. Resume within the same object version and collect the complete unit before delivery, with memory bounds and tests for cancellation and late callbacks. Reassess storage and authentication costs if finer recovery is required.
4. 审批前仍需独立评审算法组合、密钥生命周期、可信关联、资源上限及固定跨语言向量。实测同布局长度与范围零差异、错误单元零明文交付、旧 V2 两种布局回归、CDN 版本一致性和发布回退后才能开放。未获批准不得注册新生产格式。
   Independent review of algorithm composition, key lifecycle, trusted associations, resource limits and fixed cross-language vectors is pending. Require measured zero length and range deltas for matching layouts, zero plaintext delivery on failed units, both legacy V2 layout regressions, CDN version consistency and publication rollback before rollout. Do not register a production profile without approval.

### 11.8 限速下载与首帧
### 11.8 Throttled downloads and first frame

2026-12-22：在仓库根运行 `npm --prefix player run test:ump-startup`。[启动实验](../../player/test/ump-meta-startup.mjs)复用 11.4 的真实 FFmpeg 短片及 11.7 的 PHP 描述文件。Chrome 159.0.8154.113 通过 CDP 对回环请求限速。每组轮换顺序，取三个新页面的中位数，共 24 次。预载页面和 hls.js 后开始计时。页面创建 Blob Worker，同时无缓存下载一次明文描述文件，转移缓冲区给 Worker，待其解析并返回预期单元数后才启动 hls.js。基线直接启动播放。
2026-12-22: run `npm --prefix player run test:ump-startup` from the repository root. The [startup experiment](../../player/test/ump-meta-startup.mjs) reuses the real FFmpeg clip from 11.4 and PHP descriptors from 11.7. Chrome 159.0.8154.113 throttles loopback requests via CDP. Rotate case order and take medians over three fresh pages per case, 24 trials total. Timing starts after loading the page and hls.js. The page creates a Blob worker, fetches one uncached clear descriptor in parallel and transfers its buffer to the worker. Start hls.js only after the worker decodes and returns the expected unit count. The baseline starts playback immediately.

每列时间从同一起点算起，单位为毫秒。首帧取 `requestVideoFrameCallback` 的首次回调，检查宽度 320 和至少两次媒体 206。所有组播放同一条 180p H.264 视频轨道。短例为实际六轨索引；长例仅模拟两小时九轨映射的前置成本，不使用模拟范围请求短片。
Times are cumulative milliseconds from the same start. Measure the first `requestVideoFrameCallback`, checking width 320 and at least two media 206 responses. All cases play the same 180p H.264 video track. The short descriptor comes from the actual six-track index. Long cases model only the prerequisite cost of a two-hour nine-track mapping. Synthetic ranges are never used to fetch the clip.

| 下行与延迟 / Mbps, ms | 描述 / Descriptor | 字节 / Bytes | 下载 / Download | 就绪 / Ready | 首帧 / Frame |
| --- | --- | ---: | ---: | ---: | ---: |
| 10, 40 | Baseline | 0 | 0 | 0 | 251 |
| 10, 40 | Short | 660 | 44 | 44 | 314 |
| 10, 40 | Grouped 100 | 85837 | 115 | 118 | 378 |
| 10, 40 | Separate 36 | 1095271 | 931 | 946 | 1214 |
| 2, 100 | Baseline | 0 | 0 | 0 | 747 |
| 2, 100 | Short | 660 | 106 | 107 | 864 |
| 2, 100 | Grouped 100 | 85837 | 449 | 455 | 1195 |
| 2, 100 | Separate 36 | 1095271 | 4501 | 4517 | 5284 |

慢速组的两种长例首帧中位数相对基线增加 448 和 4537 毫秒。两例同时改变对象数和标识长度，不能单独归因。建议优先评审紧凑标识与有限分组。未包含密钥请求、认证数据、解密、音轨、真实移动网络、设备或 CDN；未评估与清单并行加载。结果不能作为生产启动预算。
On the slower link the two long cases increased median first-frame time by 448 and 4537 ms over baseline. Both object count and ID length changed, so their effects cannot be isolated. Prioritize compact IDs and bounded grouping for review. Key requests, authentication data, decryption, audio, real mobile networks, devices and CDNs are excluded. Parallel playlist loading remains untested. These results do not establish a production startup budget.

### 11.9 描述与清单并行初始化
### 11.9 Parallel descriptor and playlist initialization

2026-12-22：从仓库根执行 `npm --prefix player run test:ump-parallel`。[实验](../../player/test/ump-parallel-startup.mjs)复用 11.8 的 85837 字节明文模拟描述及限速环境，改为真实短片主清单、180p 视频及中文 AAC。三组均重新测量，不与 11.8 的单视频直接入口比较。可信测试端预先提供候选地址和清单摘要。描述仅模拟前置成本，不能用于定位短片。
2026-12-22: run `npm --prefix player run test:ump-parallel` from the repository root. The [experiment](../../player/test/ump-parallel-startup.mjs) reuses the 85837-byte simulated clear descriptor and throttling from 11.8 with a real short master playlist, 180p video and Chinese AAC. All three cases were measured anew and are not directly comparable to the video-only entry in 11.8. The trusted harness provides candidate URLs and playlist digests in advance. The descriptor models prerequisite cost only and cannot locate the clip.

A 先等描述就绪，再取主清单，最后并行取两条子清单。B 同时取描述和主清单，两者完成后并行取子清单。C 四项同时取。各组在 Worker 完成描述检查且所选清单摘要匹配后，通过 `pLoader` 复用文本，保留原生媒体请求。初次实验相对地址未命中绝对地址缓存，四项请求后无媒体请求并超时。现等待 `MEDIA_ATTACHED`，将地址解析为完整 URL 后精确匹配，保留查询参数。
A waits for the descriptor, then fetches the master, then both child playlists in parallel. B starts descriptor and master together and waits for both before fetching the children in parallel. C starts all four together. After worker descriptor checks and selected playlist digest checks, `pLoader` reuses text while retaining native media requests. Initial relative URLs missed absolute cache keys, timing out after four requests without media. The test now waits for `MEDIA_ATTACHED` and resolves URLs before exact matching, preserving query strings.

Chrome 159.0.8154.113，按 ABC、BCA、CAB 轮换。每格为三个新页面从同一起点到描述就绪、所选清单全部就绪、首帧回调的累计毫秒中位数。
Chrome 159.0.8154.113, rotating ABC, BCA and CAB. Each cell reports median cumulative milliseconds over three fresh pages from a common start to descriptor readiness, all selected playlists ready and first frame callback.

| 下行与延迟 / Mbps, ms | A | B | C |
| --- | ---: | ---: | ---: |
| 10, 40 | 115 / 206 / 434 | 117 / 162 / 388 | 122 / 123 / 348 |
| 2, 100 | 457 / 684 / 1516 | 463 / 583 / 1416 | 481 / 481 / 1305 |

18 次正常启动均为四个前置请求，响应正文合计 87029 字节，不计 HTTP 头和媒体。首帧前观察到六至八个媒体请求，两轨各至少两个 206。慢速组另测六例：C 误选英文清单后补取中文，增加一次请求和 419 字节，没有英文媒体请求。主清单摘要失败时 B、C 分别观察到一、三次取消，数量随完成顺序变化。描述错版时 A、B、C 各已下载一、二、四份正文。五次失败均无媒体请求。取消前已传输的部分字节未计量。
All 18 successful starts used four prerequisite requests totaling 87029 body bytes excluding HTTP headers and media. Six to eight media requests were observed by first frame with at least two 206 responses per track. Six additional slow-link cases: C fetched Chinese after incorrectly prefetching English, costing one request and 419 bytes without English media requests. Master digest failure saw one and three aborts for B and C respectively, dependent on completion order. On descriptor version mismatch A, B and C had downloaded one, two and four bodies respectively. All five failures made zero media requests. Partial bytes transferred before cancellation were not measured.

建议在首选轨道和授权地址已确定时评审 C，选择不确定时评审 B。长片清单、实际密钥及认证、预测失误概率、动态 ABR 与移动网络仍待验证。实验使用固定选择和页面预取，不批准生产加载接口。
Consider C when preferred tracks and authorized URLs are known and B when selection is uncertain. Long playlists, actual keys and authentication, prediction error rates, dynamic ABR and mobile networks remain unverified. This fixed-selection page prefetch experiment does not approve a production loader interface.

### 11.10 音画标记与相对漂移
### 11.10 Audio/video markers and relative drift

2026-12-22：从仓库根执行 `npm --prefix player run test:ump-sync`。[同步实验](../../player/test/ump-av-sync.mjs)生成 42.36 秒、25 FPS、GOP 80 的 H.264 两档和 HEVC 一档，共用两条 48 kHz AAC-LC。每轨 14 片，按两片一组。首秒起每两秒叠加三帧白块及同一时刻的脉冲，尾片另加 42.2 秒标记。第二音轨在每个脉冲后 120 毫秒追加一个脉冲。两条音轨独立回读均测得前置 1024、有效 2033280、尾部 384 个采样。使用有效呈现时长清单与 11.3 的逐片修正。
2026-12-22: run `npm --prefix player run test:ump-sync` from the repository root. The [sync experiment](../../player/test/ump-av-sync.mjs) generates 42.36 s at 25 FPS, GOP 80, with two H.264 levels and one HEVC level sharing two 48 kHz AAC-LC tracks. Each track has 14 segments grouped in pairs. Starting at 1 s, a three-frame white patch and simultaneous pulse recur every two seconds, with an extra marker at 42.2 s. The second track adds another pulse 120 ms after each marker. Independent decoding of both tracks measured 1024 priming, 2033280 valid and 384 padding samples. Use presentation-duration playlists and the per-append correction from 11.3.

画面按 `requestVideoFrameCallback` 和画布像素检测白块前沿。AudioWorklet 记录脉冲的采样位置，通过 `getOutputTimestamp()` 映射至页面时钟，减去画面 `expectedDisplayTime`，正值表示音频估计较晚。另用 `AudioContext.currentTime` 与消息到达时间估算渲染图时刻。两种估算均受浏览器调度影响。相对变化以各页首个标记为参照，实验容差为一帧（40 毫秒）。
Detect the leading edge of the patch with `requestVideoFrameCallback` and canvas pixels. An AudioWorklet records pulse sample positions. Map them to page time via `getOutputTimestamp()` and subtract video `expectedDisplayTime`; positive values mean estimated late audio. Separately estimate graph timing from `AudioContext.currentTime` and message arrival. Browser scheduling affects both estimates. Relative changes use the first marker on each page as reference with an experimental tolerance of one frame (40 ms).

反例：使用原始清单并在 3.5 秒设置 `currentLevel` 立即切档，首次 H.264 测试仅捕获七个预期画面标记中的六个，缺 5 秒标记。输出估算晚 170 至 184 毫秒，超出原定 80 毫秒绝对目标。切换为 `nextLevel` 后捕获了 5 秒标记，当时画面仍宽 320 像素。该对照未确定漏标原因。后续分别检查渲染图绝对偏差和输出估算相对变化；保留绝对输出延迟为未决项。
Counterexample: with original playlists and an immediate `currentLevel` change at 3.5 s, the first H.264 trial captured six of seven expected visual markers, missing 5 s. Estimated output was 170 to 184 ms late, exceeding the initial 80 ms absolute target. With `nextLevel` the 5 s marker was captured, still at 320 pixels wide. This comparison does not establish the cause of the missing marker. Subsequent trials check absolute graph offset and relative output changes separately. Absolute output latency remains open.

Chrome 159.0.8154.113、hls.js 1.7.3 最终一次运行：两组交互均在 1.5 秒切换音轨，首标单脉冲，后七标均为双脉冲。H.264 在 3.5 秒请求下一档，7 秒标记已从 320 变为 640 像素宽，早于 7.5 秒首次拖动。两组依次跳至 20、8、40 秒，均观察到目标音视频组 3、1、6 的 206 响应。三页均自然结束，播放位置和两条缓冲的末端均为 42.36 秒。
Final run in Chrome 159.0.8154.113 with hls.js 1.7.3: both interactive cases switched audio at 1.5 s, with one pulse at the first marker and pairs at the next seven. H.264 requested the next level at 3.5 s. Width changed from 320 to 640 pixels by the 7 s marker before the first seek at 7.5 s. Both cases sought to 20, 8 and 40 s in order and saw 206 responses for audio and video groups 3, 1 and 6. All three pages ended naturally with playback and both buffer endpoints at 42.36 s.

| 场景 / Case | 画面与脉冲 / Flashes and pulses | 渲染图偏差 / Graph ms | 输出估算 / Output ms | 相对首标最大变化 / Max change from first ms |
| --- | ---: | ---: | ---: | ---: |
| H.264 交互 / Interactive | 8 / 15 | -5…4 | 175…184 | 7 |
| HEVC 交互 / Interactive | 8 / 15 | -3…8 | 176…187 | 11 |
| H.264 连播 / Continuous | 22 / 22 | -25…-13 | 154…162 | 6 |

连播末标相对首标变化为 -6 毫秒。输出估算仍超出绝对目标；未用外部仪器测量扬声器与屏幕，不能据此补偿媒体时间戳。仅覆盖短时明文、本机浏览器与手动选档。小时级漂移、自动 ABR、真机和受保护播放仍待验证。
Continuous playback ended with a -6 ms change from the first marker to the last. Estimated output still exceeded the absolute target. No external speaker/display measurement was made; these estimates do not justify timestamp compensation. Coverage is limited to short clear playback, a local browser and manual level selection. Hour-scale drift, automatic ABR, devices and protected playback remain unverified.

### 11.11 播放路径、自动选档与缓冲恢复
### 11.11 Playback paths, automatic level selection and buffer recovery

2026-12-22：仓库根执行 `npm --prefix player run test:ump-playback`。沿用 11.10 的 Chrome、hls.js 与本地明文样本。[实验入口](../../player/test/ump-av-sync.mjs)通过 `bufferController` 配置继承默认控制器，在 `super` 注册监听器前订阅 `BUFFER_APPENDING`，对音频事件的有限偏移减去实测延迟，在 `BUFFER_CREATED` 设置音频初始偏移与窗口终点。无需覆写 `Hls.trigger()`，仍依赖构造顺序、共享可写事件和偏移语义。版本升级必须复验，不能宣称为稳定的公开计时接口。
2026-12-22: run `npm --prefix player run test:ump-playback` from the repository root using the Chrome, hls.js and local clear fixtures of 11.10. The [experiment](../../player/test/ump-av-sync.mjs) extends the default controller via `bufferController`, subscribing to `BUFFER_APPENDING` before `super` registers its listener. Subtract measured delay from finite audio offsets and set initial audio offset and window end at `BUFFER_CREATED`. This avoids overriding `Hls.trigger()` but depends on construction order, mutable shared events and offset semantics. Retest upgrades; this is not a stable public timing interface.

两个 42.36 秒固定 180p 对照页均用 hls.js 与 MSE。原生输出页不创建 AudioContext，另一页经过 AudioWorklet。以回调时 `currentTime` 减画面 `mediaTime`，再加预期显示时刻与回调时刻之差，估算显示时媒体时钟差。原生页为 0 至 4 毫秒，经过 Web Audio 为 -13 至 -2 毫秒。各观察到 22 个画面标记、14 次偏移修正、零中途等待。原生页无法观测音频脉冲，不将时钟差当作物理音画差。
Both 42.36 s fixed 180p controls use hls.js and MSE. Native output creates no AudioContext; the other page uses an AudioWorklet. Estimate media clock difference at display by subtracting frame `mediaTime` from callback `currentTime` and adding expected display time minus callback time. Native output measured 0 to 4 ms and Web Audio -13 to -2 ms. Each saw 22 visual markers, 14 offset corrections and no mid-playback waits. Native audio pulses are unobservable here. Clock difference cannot establish physical sync.

固定档 Web Audio 页 22 个脉冲的渲染图偏差为 3 至 12 毫秒，输出估算晚 182 至 190 毫秒，首尾变化 -6 毫秒。浏览器报告 `baseLatency` 约 5.81 毫秒，`outputLatency` 为 168 毫秒。量级相近不足以证明归因。保留绝对目标未通过的结论，不引入固定补偿。
The fixed-level Web Audio page captured 22 pulses with graph offsets of 3 to 12 ms, estimated output 182 to 190 ms late and a -6 ms endpoint change. Reported `baseLatency` was about 5.81 ms and `outputLatency` 168 ms. Similar magnitude cannot establish causality. The absolute target remains unmet. Do not apply fixed compensation.

自动选档从第零档启动，未设置手动档。将第二组的首个视频请求延迟 5.2 秒，观察到 320 和 640 像素画面，在 6.378667 秒出现 `waiting` 后恢复。22 对标记全部捕获，输出估算相对首标变化 -19 至 1 毫秒。三页播放及两轨缓冲均结束于 42.36 秒。本例验证一次自动升档和断供恢复，未验证带宽驱动的反复降档、恢复耗时上限或跨设备表现。
Automatic selection started at level zero without setting a manual level. Delaying the first video request for the second group by 5.2 s yielded both 320 and 640 pixel frames and a `waiting` event at 6.378667 s followed by recovery. All 22 marker pairs were captured with relative output changes of -19 to 1 ms. Playback and both buffers ended at 42.36 s on all three pages. This covers one automatic upshift and starvation recovery. Repeated bandwidth-driven downshifts, recovery deadlines and cross-device behavior remain untested.

122.36 秒 H.264 180p 连播：每轨 39 片，AAC 有效 5873280 个采样。捕获 62 对标记，39 次偏移修正，无中途等待，播放与两轨缓冲均结束于 122.36 秒。渲染图偏差 2 至 11 毫秒，输出估算晚 181 至 189 毫秒，相对首标变化 -6 至 2 毫秒，末标变化 -2 毫秒。这些偏差为单次观测值，命令校验标记、修正、终点及自动切档恢复，不以输出延迟判定成功。两小时实播与外部测量见[综合评审](SDD-20261222-vod-sdk-review.md)阶段 D。
Continuous H.264 180p playback for 122.36 s: 39 segments per track and 5873280 valid AAC samples. Captured 62 marker pairs and 39 offset corrections with no mid-playback waits. Playback and both buffers ended at 122.36 s. Graph offset was 2 to 11 ms, estimated output 181 to 189 ms late, change from first marker -6 to 2 ms and final change -2 ms. These offsets are single-run observations. The command checks markers, correction, endpoints and automatic switching with recovery, without gating success on output delay. For two-hour playback and external measurement see stage D of the [integrated review](SDD-20261222-vod-sdk-review.md).
