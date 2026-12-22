# 点播 SDK 施工前综合评审
# VOD SDK pre-implementation review

状态：Implementing，2026-12-22。起草：Codex。维护者已批准 A 至 E 的施工范围。基线 `v2.0.0-rc.1`（`81130239`）。尚未冻结协议或分配 SDK 版本。
Status: Implementing, 2026-12-22. Drafted by Codex. The maintainer approved implementation scope A through E. Baseline `v2.0.0-rc.1` (`81130239`). No protocol freeze or SDK version assigned.

## 1. 范围和依据
## 1. Scope and evidence

目标是让调用方在转码结束前接收已完成媒体，确认后再发布；按授权选择视频档位和共享音轨，动态生成清单，也支持纯音频。采用[轨道与增量规格](SDD-20261222-vod-tracks-grouping-incremental.md)的时间轴、布局和回执规则，[统一保护规格](SDD-20261222-unified-media-protection.md)的等长目标及[安全草案](SDD-20261222-ump-security.md)的信任边界。旧音频伴随方案、V2 序号限制及旧加密器复用建议不适用于新格式。
Callers receive completed media during encoding and publish only after confirmation. Select authorized video levels and shared audio dynamically or serve audio alone. Use timing, layout and receipt rules from the [track and incremental specification](SDD-20261222-vod-tracks-grouping-incremental.md), length preservation from the [unified protection specification](SDD-20261222-unified-media-protection.md) and trust boundaries from the [security draft](SDD-20261222-ump-security.md). The earlier companion audio proposal, V2 sequence limits and legacy encryptor reuse suggestion do not apply to the new format.

本地明文证据：四布局共 70 个对象与静态输出一致，17 项中止；首片后编码器退出前收到模拟块回执。动态清单四组首帧与 15 项拒绝通过。两小时容量数据来自模拟索引。上述证据不覆盖密文、真实上传、小时级实播或 ISO 全文合规。排除直播、业务授权服务、数据库和厂商 SDK。
Local clear evidence: 70 objects across four layouts matched static output with 17 abort cases. A simulated part receipt arrived after the first segment before encoder exit. Dynamic playlists passed four first-frame and 15 rejection cases. Two-hour capacity measurements used simulated indexes. These results exclude ciphertext, real uploads, hour-scale playback and full ISO conformance. Live streaming, business authorization services, databases and vendor SDKs are out of scope.

## 2. PHP 接口与所有权
## 2. PHP interfaces and ownership

候选签名如下。单会话对应唯一不可变发布，显式选择布局、init 放置、保护策略、轨道声明与资源上限。明文和受保护策略分开创建，缺密钥禁止回退。轨道可交错输入，每轨只有一个有序生产者。
Candidate signatures follow. One session identifies one immutable release with explicit layout, init placement, protection policy, track declarations and resource limits. Construct clear and protected policies separately. Never fall back on missing keys. Tracks may interleave with a single ordered producer per track.

```php
interface VodPackager {
    public function open(ReleasePlan $plan, DeliverySink $sink): PackagingSession;
}
interface PackagingSession {
    public function pushInit(string $track, ClosedUnit $unit): Acceptance;
    public function pushSegment(string $track, int $sequence, ClosedUnit $unit, Timing $timing): Acceptance;
    public function finishTrack(string $track, TrackSummary $summary): void;
    public function finish(EncoderReport $report): ReleaseResult;
    public function abort(): void;
}
interface PlaylistRenderer {
    public function render(MediaIndex $index, Selection $selection, UriResolver $uris): PlaylistSet;
}
```

`ClosedUnit` 提供已封闭的来源与确切长度。`WouldBlock` 必须在读取前返回，等待接收端就绪再重试同一输入；`Accepted` 表示 SDK 已读完或取得独立所有权，调用方可释放输入。读取后失败中止会话，不返回可重试的未消费状态。`Timing` 使用整数时基及包跨度，最终有效采样数与裁剪证据允许到 `finishTrack` 才给出。拒绝缺片、重复、倒退、错轨与无依据的精确裁剪。
`ClosedUnit` provides a closed source and exact length. Return `WouldBlock` before reading; wait for sink readiness and retry the same input. `Accepted` means the SDK finished reading or took independent ownership, so the caller can release its input. Abort on failure after consumption; never report an unconsumed retry. `Timing` carries integer timebase and packet span. Final valid samples and trimming evidence may arrive at `finishTrack`. Reject gaps, duplicates, regressions, wrong tracks and unsupported exact trimming.

`DeliverySink` 二选一：有序流按对象 `begin → write(offset, bytes)* → seal`；封闭对象按 `submit(object, source)`。两者都要按版本、对象、长度与校验结果返回回执。单文件提前上传要求流模式。接收端负责 Multipart 分块、并发、原字节重试及清理。限制在途字节、对象数和暂存磁盘；无法暂停且超限则中止。模拟器的 16 KiB 块和两块队列不作为生产默认值。
Choose one `DeliverySink`: ordered `begin → write(offset, bytes)* → seal` per object or sealed `submit(object, source)`. Both require receipts matching release, object, length and checksum result. Early single-file upload requires streaming. The receiver owns multipart splitting, concurrency, identical-byte retries and cleanup. Bound outstanding bytes, objects and staging disk. Abort on overflow if production cannot pause. The simulator's 16 KiB parts and two-part queue are not production defaults.

`finish` 核对所有轨道、最终清单、编码退出、索引与完整回执，受保护版本还要求描述文件已确认。返回 `ReleaseResult(index, receipts, descriptorRef)` 后调用方才可原子切换发布指针。任一失败保留旧指针；重复 `abort` 安全，回收仅限本次未发布对象。跨进程恢复需单独批准，首版中断后重新封装使用新版本。
`finish` checks all tracks, final playlists, encoder exit, index and complete receipts. Protected releases also require descriptor acknowledgement. Only after `ReleaseResult(index, receipts, descriptorRef)` may the caller atomically switch the release pointer. Preserve the previous pointer on any failure. Repeated `abort` is safe and only unpublished objects from this attempt are eligible for cleanup. Cross-process recovery needs separate approval. Repackaging after interruption uses a new release initially.

## 3. 媒体、清单和保护
## 3. Media, playlists and protection

后台持有独立版本化的 `MediaIndex`，保存版本、稳定轨道和对象 ID、编码信息、时基、实际呈现区间、init、序号和对象内半开范围。渲染器按选择生成 Master 与 Media Playlists，使用显式 `length@offset`，共享音频用 `EXT-X-MEDIA`，纯音频无需虚构视频属性。地址解析只影响 URI。独立、单文件、按片数或目标字节分组都保持逻辑片完整，首组融合 init 时计字节不计片数。
The backend owns an independently versioned `MediaIndex` containing release, stable track and object IDs, codec properties, timebases, actual presentation intervals, init, sequences and half-open object ranges. Render selected master and media playlists with explicit `length@offset`, shared `EXT-X-MEDIA` audio and no invented video properties for audio-only. Resolution changes only URIs. Separate, single-file, count and byte-target layouts preserve whole logical segments. Joined init counts toward first-group bytes but not segment count.

新路径要求 CTR 媒体在相同布局下长度与偏移差均为零，支持独立或融合 init。一份加密认证的 `meta.bin` 覆盖全版本，保存精简映射、保护信息和隔离的只读 `custom`。音视频与描述共用资产级主密钥管理。底层不要求业务资产 ID、密钥编号、短边或语言。算法组合、认证编码、资源上限与跨语言向量须独立评审，禁止将实验描述或摘要当成正式凭证。
New CTR media require zero length and offset deltas under identical layouts, with separate or joined init. One encrypted authenticated `meta.bin` covers the release with compact mappings, protection information and isolated read-only `custom`. Media and descriptor share asset-level master-key management. The lower layer requires no business asset ID, key number, short edge or language. Algorithm composition, authentication encoding, resource limits and cross-language vectors require independent review. Experimental descriptors and digests are not production credentials.

### 3.1 已完成发布的持久化与按需清单
### 3.1 Persisting completed releases and serving playlists on demand

第七轮保留 [MediaIndex](../../src/FFMpeg/Format/Hls/Vod/MediaIndex.php) schema 1。`finish()` 成功后保存 `toJson()` 或原有 `json_encode()` 输出。调用方另存回执、描述引用及修订、密钥引用与发布状态。从可信发布记录独立取得预期版本和保护标识（`clear` 或实验 `UnitProtector::PROFILE`）。此入口只读已完成索引，不能恢复中断的封装会话。
Pass seven retains [MediaIndex](../../src/FFMpeg/Format/Hls/Vod/MediaIndex.php) schema 1. After `finish()` succeeds, store `toJson()` or existing `json_encode()` output. Store receipts, descriptor reference and revision, key reference and publication state separately. Obtain the expected version and profile (`clear` or experimental `UnitProtector::PROFILE`) independently from a trusted publication record. This reads completed indexes only and cannot resume interrupted packaging sessions.

```php
use FFMpeg\Format\Hls\Vod\{MediaIndex, PlaylistRenderer};

$index = MediaIndex::fromJson($json, $expectedVersionId, $expectedProfile);
$renderer = new PlaylistRenderer();
$master = $renderer->renderMaster($index, $selection, $resolve);
$media = $renderer->renderMedia($index, $selection, $trackId, $resolve);
$timing = $renderer->aacTiming($index, $selection);
```

[读回器](../../src/FFMpeg/Format/Hls/Vod/MediaIndexReader.php)默认在解码前限制 `maxBytes` 为 16 MiB，解码后限制 `maxSegments` 为全版本 500000 片，两者可显式调整；实验保护仍限含 init 共 50000 单元。JSON 长度不等于 PHP 内存峰值。检查字段、轨道声明、分组与连续范围、序号、包跨度和裁剪后的呈现区间。仅接受可信来源；PHP `json_decode` 对重复成员保留最后一项，结构检查无法认证来源、发现已覆盖成员或验证远端对象。
The [reader](../../src/FFMpeg/Format/Hls/Vod/MediaIndexReader.php) defaults to `maxBytes` of 16 MiB before decoding and `maxSegments` of 500000 segments per release after decoding. Both are configurable; experimental protection still caps units including init at 50000. JSON size does not bound peak PHP memory. Checks cover fields, track declarations, grouping and contiguous ranges, sequences, packet spans and trimmed presentation intervals. Use trusted sources only. PHP `json_decode` retains the last duplicate member; structural checks cannot authenticate the source, detect overwritten members or verify remote objects.

[渲染器](../../src/FFMpeg/Format/Hls/Vod/PlaylistRenderer.php)保留 `render()`。各入口传入相同的有序授权选轨。主清单只解析 `playlist`，单轨清单每次只为目标轨的每个 `object` 解析一次地址，沿用整组选轨的 `TARGETDURATION`。`aacTiming()` 无音轨时返回 `null`，否则按选轨顺序导出 `tracks` 和 `audioOnly`，拒绝有效时长不等或有补齐但总跨度未对齐 1024 采样的音轨。纯音频顺序须与播放器档位一致。
The [renderer](../../src/FFMpeg/Format/Hls/Vod/PlaylistRenderer.php) retains `render()`. Pass the same ordered authorized selection to each entry point. The master resolves only `playlist` URLs. A media request resolves each `object` of the requested track once and uses the whole selection's `TARGETDURATION`. `aacTiming()` returns `null` without audio, otherwise exporting `tracks` in selection order and `audioOnly`. It rejects unequal effective durations and padded spans not aligned to 1024 samples. Audio-only order must match player levels.

`test:vod-sdk` 核对四种布局和两种 init 放置方式共 134 个对象。[独立 PHP 进程](../../player/test/vod-read.php)仅从索引重新生成主清单和各轨清单，更新 URI 后其余文本及 BYTERANGE 完全一致。`test:ump-protected` 读回两种描述修订对应的索引并验证 512 个密文单元。`test:vod-mixed-aac` 使用 PHP 导出的参数，在 Chrome 和 Safari 的 H.264、HEVC 明密文八组播放中，从 48 kHz 切至 44.1 kHz，播放与音视频缓冲终点均为 7.56 秒。
`test:vod-sdk` checked 134 objects across four layouts and both init placements. A [separate PHP process](../../player/test/vod-read.php) regenerated master and media playlists from the index alone, with identical text and BYTERANGE values apart from refreshed URIs. `test:ump-protected` restored indexes for both descriptor revisions and verified 512 encrypted units. Using PHP-exported timing, `test:vod-mixed-aac` switched from 48 kHz to 44.1 kHz across eight clear and protected H.264 and HEVC cases in Chrome and Safari. Playback and both buffers ended at 7.56 s.

加入 PHP 播放参数校验后的首次复测在第六组 Safari 明文 HEVC 等待结果 30 秒超时，旧测试未记录中间状态，原因未定。[实播测试](../../player/test/ump-switching.mjs)现为各浏览器独立分配回传地址，超时附最近的加载和播放状态。保留原超时与断言后完整复跑八组通过，尚无法排除间歇性失败。
The first rerun after adding PHP playback timing checks timed out waiting 30 seconds for case six, clear HEVC in Safari. The previous test captured no intermediate state, so the cause remains unknown. The [playback test](../../player/test/ump-switching.mjs) now assigns separate callback URLs per browser and reports recent loading and playback state on timeout. All eight cases passed a full rerun with unchanged timeout and assertions. Intermittent failure remains possible.

### 3.2 F2 声明式转码与 F3 共享解码
### 3.2 F2 declarative transcoding and F3 shared decoding

[TranscodePlan](../../src/FFMpeg/Format/Hls/Vod/TranscodePlan.php) 是可变配置，执行前取快照。[VodTranscoder](../../src/FFMpeg/Format/Hls/Vod/VodTranscoder.php) 的 `run` 明文输出；实验保护必须显式调用 `runExperimentalProtected` 并提供 `KeyMaterial`，默认描述修订 1。每次执行使用独立接收端及不可变版本。两者均在核对回执后返回 `finish` 结果，另含 `peakStagingBytes` 和 `encoderProcesses`。存储、密钥分发与切换发布指针由调用方负责。
[TranscodePlan](../../src/FFMpeg/Format/Hls/Vod/TranscodePlan.php) is a mutable builder snapshotted before execution. [VodTranscoder](../../src/FFMpeg/Format/Hls/Vod/VodTranscoder.php) uses `run` for clear output. Experimental protection requires explicit `runExperimentalProtected` and `KeyMaterial`, defaulting to descriptor revision 1. Use a distinct sink and immutable version per run. Both return the receipt-checked `finish` result plus `peakStagingBytes` and `encoderProcesses`. The caller owns storage, key distribution and publication pointer changes.

```php
use FFMpeg\Format\Hls\Vod\{TranscodePlan, VodTranscoder};

$plan = TranscodePlan::create('release-001')->source($localFile)
    ->segmentDuration(3.2)->frameRate(25)
    ->video('high', 'h264', 1080, 5000000)
    ->video('low', 'h264', 360, 700000)
    ->audio('zh', stream: 1, language: 'zh', default: true)
    ->audio('en', stream: 2, language: 'en')
    ->groupBySegments(100)->joinInit();
$runner = new VodTranscoder(sharedDecode: true, threads: 2);
$result = $runner->runExperimentalProtected($plan, $sink, $key, $custom, revision: 2,
    cancelled: $cancelled, progress: $progress, wait: $wait);
$json = $result['index']->toJson();
```

[编译器](../../src/FFMpeg/Format/Hls/Vod/TranscodeCompiler.php)使用 FFprobe 绝对流号，视频默认第一条，音频显式指定，支持纯音频。仅接受可信、不可变的本地文件，选中流须连续、零起点、时长已知且不超过 24 小时，时基 `1/N`，N 最多七位。旋转视频须预先归一化。视频按采样宽高比取最近偶数宽度，目标高度为偶数。使用软件 libx264 或 libx265、8 位 yuv420p、闭合 GOP；从实际 `avcC` 或 `hvcC` 读取编码声明。码率为配置目标，不保证实际峰值。默认按输入平均帧率转恒定帧率，可指定 `frameRate(30000, 1001)`。目标片长默认 4 秒，可设 0.1 至 600 秒，按最近整数帧确定 GOP，限定 1 至 65536 帧。默认 `separate()` 且 init 独立，也可选 `singleFile()`、`groupBySegments()`、`groupByBytes()` 和 `joinInit()`。
The [compiler](../../src/FFMpeg/Format/Hls/Vod/TranscodeCompiler.php) uses absolute FFprobe indices, defaulting to the first video stream with explicit audio selection. Audio-only is supported. Use trusted immutable local files with continuous zero-origin selected streams, known durations up to 24 hours and timebases `1/N` with at most seven digits in N. Normalize rotated video first. Width rounds to the nearest even pixel using sample aspect ratio; target height must be even. Software libx264 or libx265 produces 8-bit yuv420p closed GOPs. Codec declarations come from actual `avcC` or `hvcC`. Configured bitrates are targets without peak guarantees. CFR defaults to the input average rate, overridable with `frameRate(30000, 1001)`. Target fragments default to 4 seconds, configurable from 0.1 to 600 seconds, rounded to the nearest whole GOP frame count within 1 to 65536. Defaults are `separate()` and detached init; alternatives include `singleFile()`, `groupBySegments()`, `groupByBytes()` and `joinInit()`.

AAC-LC 限 FFmpeg 原生 `aac`，每声道前导 1024 采样，默认 48 kHz 双声道 128 kbps，可选 44.1 kHz、单声道和目标码率。按输出视频帧数或首音轨时长换算有效采样，重采样后裁尾，不自动补静音。源时长与目标相差超过 2048 个输出采样或多音轨有效时长无法精确相等时拒绝。最终逐轨核对实际跨度，短尾包已有有效时长，补齐记零。无法从容器元数据确认的源内断点和物理同步仍由调用方验证。
AAC-LC uses FFmpeg native `aac` with 1024 leading samples per channel. Defaults are 48 kHz stereo at 128 kbps with optional 44.1 kHz, mono and configurable bitrate. Compute valid samples from output video frames or the first audio duration, resample and trim the tail without adding silence. Reject source differences above 2048 output samples or unequal effective audio durations across renditions. Verify actual spans per track; shortened final packets already carry valid duration and report zero padding. The caller must verify internal discontinuities and physical sync beyond container metadata.

64 位 POSIX 默认共享解码，一个 FFmpeg 输入，视频先统一帧率再 `split`，每档单独缩放编码，每轨独立 fMP4 管道。`sharedDecode: false` 改为逐轨进程。默认限制 4 个编码进程、每视频编码器 2 线程、每 AAC 编码器 1 线程、合计 64 个配置编码线程、每帧总输出 33554432 像素、共享暂存 64 MiB、协作超时 3600 秒。这些预算不约束解码、滤镜和辅助线程总数或进程 RSS；硬限制由宿主提供。同步探测和接收端回调无法抢占。探测或配置失败不启动交付；编码期间失败中止会话并回收直接子进程。任一轨道背压暂停所有读取，`wait()` 有界等待后重试。`progress(trackId, sequence, lengthBytes)` 只在媒体片被接收后调用，此时可能尚未取得对象回执。
On 64-bit POSIX the default shares decoding with one FFmpeg input, CFR before video `split`, separate scaling and encoding per rendition and an independent fMP4 pipe per track. `sharedDecode: false` uses one process per track. Defaults limit encoding to 4 processes, 2 threads per video encoder, 1 per AAC encoder, 64 configured encoder threads total, 33554432 output pixels per frame, 64 MiB shared staging and a cooperative 3600-second timeout. Decoder, filter and helper thread totals and process RSS require host-level enforcement. Synchronous probes and sink callbacks cannot be preempted. Probe or configuration failure never starts delivery; encoding failure aborts the session and reaps direct children. Backpressure on any track pauses all reads until a bounded `wait()` and retry. `progress(trackId, sequence, lengthBytes)` runs only after media fragment acceptance, potentially before object acknowledgment.

[功能测试](../../tests/FFMpeg/Functional/VodTranscoderTest.php)覆盖 25 FPS、3.2 秒、GOP 80，以及 30000/1001 FPS、2 秒、GOP 60；另验纯音频、进度回调失败、背压期间取消与 PID 回收、暂存和进程预算、超时与异常退出。首测发现并发封组改变对象键顺序，现按 ID 对照对象大小和摘要，逐轨保留分片顺序。异常退出可能先读到 EOF 或先得到失败状态，两种情况都须中止。
[Functional tests](../../tests/FFMpeg/Functional/VodTranscoderTest.php) cover 25 FPS at 3.2 seconds with GOP 80 and 30000/1001 FPS at 2 seconds with GOP 60, plus audio-only, progress callback failure, cancellation and PID reaping under backpressure, staging and process budgets, timeout and abnormal exit. Concurrent sealing changed object key order in the initial test. Compare sizes and digests by ID while preserving segment order per track. EOF or the failed exit status can arrive first; either must abort.

在仓库根运行 `npm --prefix player run test:vod-transcode`。[五轨样本](../../player/test/vod-transcode.php)使用 7.56 秒 720p 输入、H.264 双档、HEVC 单档和双 AAC，每编码器 1 线程。明文逐轨与共享的索引和对象摘要一致。单次本机测量分别为 5/1 个编码进程，耗时 2901/2427 ms，含探测的子进程累计 CPU 5873/4394 ms，暂存峰值 661513/804269 字节，PHP 分配器峰值均为 12 MiB，子进程最大 RSS 107233280/170377216 字节。最大 RSS 不代表同时驻留总量；该样本不能预测生产吞吐。无头 Chrome 159 明密文 H.264 和 HEVC 四组均切换 48 至 44.1 kHz，播放与双缓冲终点均为 7.56 秒。本项不打开 Safari。系统 Safari 测试使用 `open -g` 请求后台打开，后台自动播放仍受浏览器限制。
Run `npm --prefix player run test:vod-transcode` from the repository root. The [five-track fixture](../../player/test/vod-transcode.php) uses 7.56 seconds of 720p input, two H.264 renditions, one HEVC rendition and two AAC tracks at one thread per encoder. Independent and shared clear indexes and object digests matched. One local run used 5/1 encoder processes respectively, taking 2901/2427 ms, with 5873/4394 ms cumulative child CPU including probes, 661513/804269 peak staging bytes, 12 MiB PHP allocator peak each and 107233280/170377216 bytes maximum child RSS. Maximum RSS does not measure aggregate concurrent residency; this sample cannot predict production throughput. All four headless Chrome 159 clear and protected H.264 and HEVC cases switched from 48 to 44.1 kHz and reached 7.56 seconds for playback and both buffers. This test does not open Safari. System Safari tests request background opening with `open -g`; browser background autoplay restrictions still apply.

复测逐轨与共享耗时分别为 2538/2556 ms，子进程累计 CPU 为 5376/4604 ms，暂存峰值与首测相同，四组实播通过。两次共享模式累计 CPU 均下降，墙钟耗时没有稳定优势。默认线程配置另测修订 1：首片接收后连续背压两次，恢复后八片各回调一次，四个媒体对象及描述均已确认。
Independent and shared reruns took 2538/2556 ms with 5376/4604 ms cumulative child CPU, unchanged staging peaks and four successful playback cases. Shared mode reduced cumulative CPU in both runs without a consistent wall-clock advantage. With default threads and revision 1, two consecutive backpressure events after the first fragment still yielded one callback per fragment across eight fragments and acknowledgments for all four media objects and the descriptor.

J1/J2：从仓库根执行 `node player/test/vod-benchmark.mjs`。[基准](../../player/test/vod-benchmark.mjs)针对 10.36 秒、25 FPS、3.2 秒分片的合成输入，编码原高、720p、360p 三档 H.264 和独立 AAC。每档视频 2 个配置线程。[接收端](../../player/test/vod-benchmark.php)按流计算摘要，以读完首个封闭对象为交付点。两次实测中，同一输入的两种模式逐轨索引与对象回执均一致。
J1/J2: run `node player/test/vod-benchmark.mjs` from the repository root. The [benchmark](../../player/test/vod-benchmark.mjs) encodes 10.36 s of synthetic input at 25 FPS with 3.2 s fragments into source-height, 720p and 360p H.264 plus separate AAC, configuring two threads per video encoder. The [sink](../../player/test/vod-benchmark.php) hashes streams and measures delivery after reading the first sealed object. Track indexes and object receipts matched across modes for each input on both runs.

复测按逐轨/共享顺序列数：1080p 总耗时 3529/4331 ms，首对象 163/789 ms，首视频对象 384/1626 ms，子进程累计 CPU 14920/14717 ms，同时 RSS 采样峰值 652032/577840 KiB。2160p 分别为 12160/12266、176/2304、676/4192、38965/34311 ms 和 1703456/1499744 KiB。首测 2160p 总耗时 13043/11843 ms。共享模式降低采样 RSS，但首对象更晚，总耗时优势不稳定。每 100 ms 合计 PHP 直接子进程 RSS，包含探测，可能重复计算共享页或遗漏瞬时峰值。封闭对象暂存逻辑写入与读回各为 10775821 和 25281564 字节（按输入高度顺序）。macOS 块计数为零，无法据此判断物理磁盘流量。
Retest figures in independent/shared order: 1080p elapsed 3529/4331 ms, first object 163/789 ms, first video object 384/1626 ms, cumulative child CPU 14920/14717 ms and sampled simultaneous peak RSS 652032/577840 KiB. For 2160p these were 12160/12266, 176/2304, 676/4192, 38965/34311 ms and 1703456/1499744 KiB. Initial 2160p elapsed times were 13043/11843 ms. Sharing reduced sampled RSS but delayed first delivery, with inconsistent elapsed-time gains. Direct PHP child RSS summed every 100 ms includes probes, may count shared pages repeatedly and may miss transient peaks. Logical sealed-object writes and reads each totaled 10775821 and 25281564 bytes respectively by input height. macOS block counters returned zero and cannot establish physical disk traffic.

### J9 / J4 / J5：首片交付与内存
### J9 / J4 / J5: First delivery and memory

`new VodTranscoder(isolateHighest: true)` 仅与共享解码配合。至少两档视频时，将最高档（同高取声明顺序第一档）单独交给第二个 FFmpeg，余下档位与音频共用第一个进程。需要两份输入解码和至少两个编码进程的预算。单档或纯音频仍为一个进程。默认关闭。所有轨道共用取消、背压、暂存及超时；最高档本身、全轨可用时间和发布时点均无提前保证。
`new VodTranscoder(isolateHighest: true)` requires shared decoding. With at least two video renditions, a second FFmpeg handles the tallest rendition (first declared on ties). Remaining renditions and audio share the first process. Budget for two decodes and at least two encoder processes. Single-video and audio-only plans still use one process. Isolation defaults off. All tracks share cancellation, backpressure, staging and timeout. Earlier availability of the highest rendition, all tracks or publication is not guaranteed.

`memoryStagingBytes` 默认 0，范围为 0 至 `stagingBytes`，按输出轨数向下均分。[管道](../../src/FFMpeg/Format/Hls/Vod/FragmentedMp4Encoder.php)按盒长预留，单元超过本轨额度即在读该盒载荷前将已有前缀转入临时文件。背压重试复用完整单元。`peakStagingBytes` 统计两种暂存的逻辑预留，排除分配器开销、探测、加密、接收端和系统管道。`SealedObjectSink` 仍独立暂存对象。
`memoryStagingBytes` defaults to zero and ranges from zero to `stagingBytes`, divided evenly across output tracks with integer truncation. The [pipe reader](../../src/FFMpeg/Format/Hls/Vod/FragmentedMp4Encoder.php) reserves declared box lengths. When a unit exceeds its track allowance, the existing prefix spills to a temporary file before reading that box payload. Backpressure retries reuse the complete unit. `peakStagingBytes` counts logical reservations for both kinds of staging, excluding allocator overhead, probes, encryption, the sink and system pipes. `SealedObjectSink` still stages objects separately.

[探测](../../src/FFMpeg/Format/Hls/Vod/FragmentProbe.php)依次向 FFprobe 发送 init 和媒体，每次最多 64 KiB。[实验保护](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/UnitProtector.php)分次输入认证前缀和密文，保留原有认证字节顺序及对象增量 SHA-256。仍需整片明文与密文。PHP 8.5 单独保护 16 MiB 单元，重置峰值后 `memory_get_peak_usage()` 从 53627840 降至 36828864 字节。固定向量通过。
The [probe](../../src/FFMpeg/Format/Hls/Vod/FragmentProbe.php) sends init then media to FFprobe in chunks up to 64 KiB. [Experimental protection](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/UnitProtector.php) feeds the authentication prefix and ciphertext separately, preserving authenticated byte order and incremental object SHA-256. Full plaintext and ciphertext units are still required. Protecting a single 16 MiB unit on PHP 8.5 reduced `memory_get_peak_usage()` after peak reset from 53627840 to 36828864 bytes. Fixed vectors passed.

同版基准按共享、隔离最高档、隔离并分配 32 MiB 内存暂存、逐轨顺序：1080p 首视频对象 1374/850/856/438 ms；2160p 首视频对象 4119/870/1283/872 ms，最高档首片接收 4359/4643/4876/4716 ms，总耗时 11642/12201/12140/12552 ms，子进程累计 CPU 33425/36627/36856/39867 ms，子进程同时 RSS 采样峰值 1501632/1609040/1633440/1728384 KiB。四组索引轨道与回执一致。按索引计算两种输入全部单元均可放入每轨 8 MiB 额度，未测物理 I/O。PHP 分配峰值分别为 8 和 12.5 MiB。单次合成样本不能保证吞吐改善。Chrome 159 五轨测试的密文组启用最高档隔离及 1 MiB 内存暂存，明密文 H.264/HEVC 四组切轨后均到 7.56 秒。
Same-build benchmark in shared, isolated highest, isolated with 32 MiB memory staging, and independent order: first video object at 1080p 1374/850/856/438 ms; at 2160p first video object 4119/870/1283/872 ms, first highest-rendition fragment accepted 4359/4643/4876/4716 ms, elapsed 11642/12201/12140/12552 ms, cumulative child CPU 33425/36627/36856/39867 ms and sampled simultaneous child RSS peaks 1501632/1609040/1633440/1728384 KiB. Indexed tracks and receipts matched across all four runs. Based on the indexes, all units for both inputs fit the 8 MiB per-track allowance. Physical I/O was not measured. PHP allocation peaks were 8 and 12.5 MiB respectively. One synthetic sample cannot guarantee throughput gains. The five-track Chrome 159 test enabled isolation and 1 MiB memory staging for protected media. All four clear and protected H.264/HEVC cases reached 7.56 seconds after audio switching.

### J3：转码资源预览与线程分配
### J3: Transcode resource preview and thread allocation

`VodTranscoder::resources($plan)` 调用 FFprobe，使用与执行相同的[编译器](../../src/FFMpeg/Format/Hls/Vod/TranscodeCompiler.php)，不启动编码器、不调用接收端、不预留资源。执行时重新读取计划并探测文件。`maxInputPixels` 默认 `PHP_INT_MAX`，限制选中视频的源宽乘高，纯音频记零。输入、输出像素及进程、编码线程超限均在编码前拒绝。
`VodTranscoder::resources($plan)` runs FFprobe and uses the same [compiler](../../src/FFMpeg/Format/Hls/Vod/TranscodeCompiler.php) as execution, without starting encoders, calling a sink or reserving resources. Execution reads the plan and probes the file again. `maxInputPixels` defaults to `PHP_INT_MAX` and bounds source width times height for the selected video, zero for audio-only plans. Excess input or output pixels, processes or encoder threads cause rejection before encoding.

```php
$runner = new VodTranscoder(threads: 3, maxEncoderThreads: 5, maxProcesses: 2,
    isolateHighest: true, memoryStagingBytes: 4194304, autoThreads: true, maxInputPixels: 8294400);
$resources = $runner->resources($plan);
```

默认 `autoThreads: false` 保留固定线程。启用后，每轨先分配一个编码线程，AAC 固定一个。剩余名额按输出像素乘编码权重除以已分配线程数，从高到低逐个分配，同分按声明顺序，每视频不超过 `threads`。H.264 和 HEVC 权重暂取 1 和 2，仅为调度启发式。线程变化可能改变编码字节。解码和滤镜仍使用 `threads`，辅助线程和进程总内存由宿主限制。
The default `autoThreads: false` preserves fixed threads. When enabled, each output first receives one encoder thread. AAC stays at one. Assign remaining slots one at a time to the highest output pixel count times codec weight divided by allocated threads, breaking ties by declaration order, with `threads` as the per-video cap. H.264 and HEVC weights of 1 and 2 are scheduling heuristics. Thread changes may alter encoded bytes. Decoding and filters still use `threads`; the host limits auxiliary threads and total process memory.

返回 `inputPixels`、`outputPixels`、`encoderProcesses`、`isolatedTrack`、逐轨 `encoderThreads`、`stagingBytes` 和 `memoryBytesPerPipe`。`fragmentMicros` 使用视频 GOP 对齐后的目标片长，纯音频用配置值。逐轨 `nominalFragmentBytes` 为目标码率乘该时长换算字节后向上取整，不含封装、init 和码率波动。暂存仍以实际盒长执行限制，不能据此保证不超限。
Returns `inputPixels`, `outputPixels`, `encoderProcesses`, `isolatedTrack`, per-track `encoderThreads`, `stagingBytes` and `memoryBytesPerPipe`. `fragmentMicros` is the GOP-aligned target for video or the configured target for audio-only output. Per-track `nominalFragmentBytes` rounds target bitrate times that duration up to whole bytes, excluding packaging, init and rate variation. Staging still enforces actual declared box lengths; estimates cannot guarantee a fit.

### H8：长片多轨转码验收
### H8: Long-form multitrack transcoding

仓库根执行 `npm --prefix player run test:vod-long` 或追加 `-- --full`。用 [Node 测试](../../player/test/vod-long.mjs)生成 32.36 或 7202.36 秒低运动片源和双 ALAC，交由 [PHP](../../player/test/vod-long.php) 以 25 FPS、3.2 秒、GOP 80 编码 160×90、320×180 H.264 及 48/44.1 kHz 单声道 AAC。每 100 片分组，首组融合 init，实验描述修订 2。私有目录临时存储，逐对象核对回执，逐单元认证解密，逐轨完整解码；检查进度、背压、索引读回、动态清单和时间线。此项加速运行，未覆盖高码率、远端上传、浏览器正常速度播放或物理同步。
Run `npm --prefix player run test:vod-long` at the repository root or append `-- --full`. The [Node test](../../player/test/vod-long.mjs) generates 32.36 or 7202.36 seconds of low-motion video and dual ALAC. [PHP](../../player/test/vod-long.php) encodes 160×90 and 320×180 H.264 at 25 FPS with 3.2-second segments and GOP 80 plus 48/44.1 kHz mono AAC. Groups contain up to 100 fragments, with init joined to the first group and experimental descriptor revision 2. A private temporary directory stores objects for receipt checks, per-unit authentication and decryption, and full decoding per track. Checks include progress, backpressure, index readback, dynamic playlists and timelines. This accelerated run excludes high bitrates, remote uploads, normal-speed browser playback and physical sync.

完整复测：两个 FFmpeg 进程，每轨一个编码线程。视频各 2251 片，48/44.1 kHz AAC 分别为 2251/2248 片，四轨均连续呈现至 7202.36 秒，各清单累计误差不超过一个本轨时基刻度。AAC 按整包切片，不能用同序号代替时间对齐。92 个媒体对象、含 init 的 9005 个单元、468784 字节描述全部读回验证，四轨均通过 FFmpeg 完整解码。90 次背压等待，暂存预留峰值 58428 字节。转码调用耗时 61.26 秒，不含造源、独立资源预览和后续回读验证。
Full retest: two FFmpeg processes and one encoder thread per track. Each video had 2251 fragments; 48/44.1 kHz AAC had 2251/2248 respectively. All tracks presented continuously to 7202.36 s, with cumulative playlist errors within one tick per track. AAC cuts on packet boundaries; matching sequence numbers cannot substitute for time alignment. Readback verified 92 media objects, 9005 units including init and a 468784-byte descriptor. FFmpeg decoded all four tracks in full. There were 90 backpressure waits and peak staging reservations of 58428 bytes. The 61.26 s transcode call excludes source creation, separate resource preview and subsequent verification.

首片及之后每 1000 片采样，PHP 已用内存从 4296320 增至 12313640 字节；封装期间保留逐片索引和认证记录。含索引读回与清单生成的 PHP 分配峰值 34 MiB。FFmpeg 直接子进程同时 RSS 采样最大 110304 KiB，末次未观测到存活编码器。采样会遗漏瞬时峰值，未经多任务常驻进程测试，无法据此排除泄漏。
Sampling at the first fragment and every 1000 thereafter showed PHP usage increasing from 4296320 to 12313640 bytes. Packaging retains per-fragment index and authentication records. PHP peak allocation including index readback and playlist rendering was 34 MiB. The largest sampled simultaneous RSS of direct FFmpeg children was 110304 KiB, with no active encoder observed at the last sample. Samples may miss transient peaks. This does not rule out leaks across repeated jobs in a persistent process.

### K1～K3：探测、选档与流复用
### K1–K3: Probing, rendition selection and stream copy

K1：[VodTranscoder](../../src/FFMpeg/Format/Hls/Vod/VodTranscoder.php) 的 `probe()` 接受可信本地文件，按 FFprobe JSON 返回 `format`、`streams`，保留绝对流号、有理数及数字字符串。字段可缺省，包括容器时长、编码、宽高、像素格式、帧率、时间基、色彩、旋转、音频采样率、声道、语言、标题、默认及强制标记。字幕仅探测。标签作为不可信文本处理。流级标记可能遗漏逐帧 HDR 信息。
K1: [VodTranscoder](../../src/FFMpeg/Format/Hls/Vod/VodTranscoder.php) `probe()` accepts a trusted local file and returns FFprobe JSON fields `format` and `streams`, preserving absolute indices, rationals and numeric strings. Optional fields include container duration, codecs, dimensions, pixel format, frame rates, time base, color, rotation, audio sample rate, channels, language, title, default and forced flags. Subtitles are inspected only. Treat tags as untrusted text. Stream metadata may miss per-frame HDR information.

```php
$runner = new VodTranscoder();
$info = $runner->probe($path);
$plan = $runner->ladder('release', $path, [
    'low' => ['codec' => 'h264', 'height' => 180, 'bitrate' => 400000],
    'mid' => ['codec' => 'h264', 'height' => 360, 'bitrate' => 900000],
], videoStream: 0)->segmentDuration(3.2);
$plan->video('original', 'h264', 720, 4500000, copy: true)
    ->audio('en', 1, 'en', true, sampleRate: 48000, channels: 2, copy: true);
$result = $runner->run($plan, $sink);
```

K2：`ladder()` 选取指定视频或首个非封面视频，拒绝旋转、PQ、HLG 及已识别的 HDR 侧数据。按调用方顺序过滤高于源高度的候选，同编码同高度保留首项，允许不同编码共存；无可用档则报错。宽度沿用显示宽高比换算。调用方提供码率与音轨选择，显式追加的档位不参与去重。示例假定 720p 输入及匹配的立体声 AAC。未实现自动色调映射或感知质量分析。
K2: `ladder()` selects the specified video or the first non-cover video and rejects rotation, PQ, HLG and recognized HDR side data. In caller order, it skips targets taller than the source and keeps the first target per codec and height, allowing multiple codecs. An empty selection fails. Width follows the display aspect ratio. The caller supplies bitrates and selects audio. Explicit additions are outside deduplication. The example assumes 720p input and matching stereo AAC. Automatic tone mapping and perceptual quality analysis are outside this scope.

K3：[TranscodePlan](../../src/FFMpeg/Format/Hls/Vod/TranscodePlan.php) 的 `video()` 和 `audio()` 默认继续编码。`copy: true` 要求原流符合条件，不自动回退。复用轨不走滤镜、占零编码线程，仍计输出像素、管道、暂存和进程预算；最高档隔离仅考虑需编码的视频。复用时 `bitrate` 用于清单声明和容量估算，调用方须核实峰值，无法借此改变码流。支持与编码轨混用、明文和实验保护，索引和协议不变。
K3: [TranscodePlan](../../src/FFMpeg/Format/Hls/Vod/TranscodePlan.php) `video()` and `audio()` still encode by default. `copy: true` requires a compatible source with no automatic fallback. Copied tracks bypass filters and take zero encoder threads, while output pixels, pipes, staging and process budgets still apply. Highest-rendition isolation considers only encoded video. For copy, `bitrate` declares bandwidth and estimates capacity; callers must verify peak rates and cannot change the bitstream with it. Mixed jobs, clear output and experimental protection use the existing index and protocols.

仅限可信、不可变的 MP4 系列文件。默认 `resources()` 和执行各自调用 [CopyProbe](../../src/FFMpeg/Format/Hls/Vod/CopyProbe.php)。每轮编译合并扫描所有复用候选，单流用 `-select_streams`，多流按绝对流号分发并独立校验，回退重编译可能重新扫描。预检失败或取消时不调用接收端；运行中仍可能因封装、时间线或回执错误中止。仅在成功完成后发布。视频限逐行方形像素、8 位 yuv420p、原尺寸 avc1/hvc1、恒定帧率、连续 DTS、片内 PTS 完整、关键帧严格对齐目标 GOP。按文件偏移读取四字节长度前缀，核对每片首个视频编码层单元为 IDR。未完整解码或验证全部码流语法。
Only trusted immutable MP4-family files are supported. By default both `resources()` and execution invoke [CopyProbe](../../src/FFMpeg/Format/Hls/Vod/CopyProbe.php). Each compilation scans all copy candidates together, using `-select_streams` for one stream and dispatching by absolute index for independent validation of multiple streams. Fallback recompilation can repeat the scan. Failed or cancelled preflight leaves the sink untouched. Muxing, timeline or receipt failures can still abort execution. Publish only after success. Video requires progressive square-pixel 8-bit yuv420p, unchanged avc1/hvc1 dimensions, CFR, continuous DTS, complete intra-fragment PTS coverage and keyframes exactly aligned to the target GOP. Four-byte length prefixes at packet file offsets identify the first VCL unit of each fragment as IDR. This does not fully decode or validate bitstream syntax.

AAC-LC 要求采样率、声道和有效时长匹配，首包从 −1024 开始且明确跳过 1024 个采样；尾包允许短时长或可验证的不足一包的丢弃采样。输出保留整包时按实际跨度核对裁剪量。实测 3.19 秒、48 kHz、3.2 秒分片的单包尾片由 `tfhd` 提供包大小，[播放器](../../player/src/vod-aac-tail.js) 在播放副本中保留 544 个采样，并继续支持 `trun` 逐包大小。
AAC-LC requires matching rate, channels and valid duration, starting at −1024 with an explicit skip of 1024 samples. The last packet may be short or have verified discard padding below one packet. For full output packets, trimming is checked against actual spans. A 3.19 s, 48 kHz sample with 3.2 s fragmentation used a `tfhd` default size for its single-packet tail. The [player](../../player/src/vod-aac-tail.js) kept 544 samples in the playback copy and also supports per-packet `trun` sizes.

[功能测试](../../tests/FFMpeg/Functional/VodTranscoderTest.php) 对 H.264、HEVC 和 AAC 逐包核对复用前后的 SHA-256，容器字节允许变化。`npm --prefix player run test:vod-transcode -- --copy` 对照明文共享与逐轨进程的索引和回执。Chrome 159 实播复用 H.264、重编码 HEVC、复用 48/44.1 kHz AAC；改用 `--copy-hevc` 时复用 HEVC、重编码 H.264。两轮明密文切轨后音视频均到 7.56 秒。
[Functional tests](../../tests/FFMpeg/Functional/VodTranscoderTest.php) compare SHA-256 per H.264, HEVC and AAC packet before and after stream copy; container bytes may change. `npm --prefix player run test:vod-transcode -- --copy` compares clear indexes and receipts across shared and independent processes. Chrome 159 played copied H.264, re-encoded HEVC and copied 48/44.1 kHz AAC; `--copy-hevc` copied HEVC and re-encoded H.264. Both runs reached 7.56 s for audio and video after switching tracks in clear and protected playback.

### K2 / K3：可选码率估算与复用决策
### K2 / K3: Optional bitrate estimates and copy decisions

```php
$plan = $runner->ladder('release', $path, [
    'low' => ['codec' => 'h264', 'height' => 360, 'bitrate' => 'auto'],
    'top' => ['codec' => 'h264', 'height' => 720, 'bitrate' => 4500000],
])->segmentDuration(3.2)->preferCopy('top')
    ->audio('en', 1, 'en', true, channels: 2)->preferCopy('en');
$preview = $runner->resources($plan, reuseForRun: true);
$result = $runner->run($plan, $sink);
```

示例要求输入至少 720p。`ladder()` 只对 `bitrate: 'auto'` 的候选估算平均码率：输出宽高乘源平均帧率，H.264 每像素每帧取 0.10 位，HEVC 取 0.07 位，整数向上取整；同编码且已知源平均码率时取两者较小值，再限于 64000～1000000000 bit/s。此为初始经验值，之后修改帧率不会重新估算，未测量感知质量或峰值带宽。
The example assumes at least 720p input. `ladder()` estimates average rates only for `bitrate: 'auto'`: output width times height times mean source FPS, using 0.10 bits per pixel per frame for H.264 and 0.07 for HEVC, rounded up with integer arithmetic. For matching codecs take the lower of this and a known source average, then clamp to 64000–1000000000 bit/s. This heuristic is fixed when building the ladder. Later FPS changes do not recalculate it. It measures neither perceptual quality nor peak bandwidth.

`preferCopy($id)` 仅适用于已声明的编码目标。容器、编码参数、帧率、GOP 或已知源平均码率超过声明带宽等不兼容情况可在交付前逐轨回退，重新编译并核对进程与线程预算。预览和完成结果仅在回退时提供 `copyFallbacks`，按轨道 ID 记录诊断文本。严格复用、取消、超时、探测失败、未证实的 AAC 裁剪、HDR 拒绝和交付失败不触发回退。编码线程为零表示复用。
`preferCopy($id)` applies to an existing encoding target. Container, codec settings, FPS or GOP incompatibility and a known source average above declared bandwidth permit per-track fallback before delivery, with recompilation and process and thread budget checks. Preview and completed results include `copyFallbacks` only on fallback, with diagnostic text by track ID. Strict copy, cancellation, timeouts, probe failures, unverified AAC trimming, HDR rejection and delivery failures never trigger fallback. Zero encoder threads indicate copy.

`reuseForRun: true` 在同一实例暂存一次预检，下一次执行即消耗，新预览替换旧预览。计划变化重新探测；相同计划核对解析路径、设备、inode、大小、修改及状态变更时间，变化即拒绝。调用方须保证文件不可变，文件属性无法识别同秒等长覆写。执行重新开始计时并使用本次取消回调。测试通过 FFprobe 包装器计数，同源双轨预览加执行仅扫描一次，后续执行重新扫描。
`reuseForRun: true` retains one preflight on the same instance until the next execution or preview. A changed plan triggers fresh probing. For an identical plan, a change in resolved path, device, inode, size, modification or status change time causes rejection. Callers must guarantee immutability; file attributes may miss same-second equal-size rewrites. Execution starts a fresh deadline and uses its own cancellation callback. A test FFprobe wrapper counts one packet scan across preview and execution for two outputs sharing one stream, with a fresh scan on the next run.

测试现覆盖两个源流、三个输出，预览和首次执行合计一次包扫描。可选 `new VodTranscoder(overlapPreflight: true)` 在混合编码且剩余复用候选均为严格复用时先启动 FFmpeg。预检通过前不读取输出管道，管道满时 FFmpeg 可能阻塞。GOP 不合规和取消测试均确认接收端未调用、子进程已回收。纯复用、仍有优先复用候选及已复用预览的执行均不重叠。未测得稳定的延迟收益。
Tests now cover two input streams and three outputs with one packet scan across preview and first execution. Optional `new VodTranscoder(overlapPreflight: true)` starts FFmpeg early for mixed encoding when every remaining copy candidate is strict. Output pipes stay unread until preflight succeeds; full pipes can block FFmpeg. Invalid GOP and cancellation tests confirm no sink calls and child cleanup. Copy-only runs, remaining preferred candidates and reused previews skip overlap. No consistent latency gain has been established.

`new PlaylistRenderer(measuredBandwidth: true)` 按所选轨道共同的目标时长计算主清单。`BANDWIDTH` 取连续媒体片总时长在目标的 0.5～1.5 倍内的最高比特率，无窗口时使用全轨平均值。`AVERAGE-BANDWIDTH` 取全轨平均值。均按媒体范围字节和有效呈现时长计算，排除 init，逐轨向上取整。视频分别加上所选音轨峰值与均值的最大值。每次最多检查 400 万次窗口扩展，超限拒绝。默认仍使用声明带宽。
`new PlaylistRenderer(measuredBandwidth: true)` uses the shared target duration for selected tracks. `BANDWIDTH` uses the highest bitrate across consecutive media segments spanning 0.5–1.5 target durations, falling back to the track average if no window qualifies. `AVERAGE-BANDWIDTH` uses the track average. Both use media range bytes and effective presentation durations, exclude init and round up per track. Video adds the maximum selected audio peak and maximum selected audio average separately. Rendering rejects more than four million window extensions per call. Declared bandwidth remains the default.

`node player/test/vod-benchmark.mjs --overlap` 使用 60.36 秒循环闭合 GOP 和连续 AAC，严格复用原高 H.264 和音频，另编码 360p。各档依次串行、并行、并行、串行，索引轨道和回执摘要一致。1080p 首视频对象分别在 350/310/307/355 ms，360p 首片 427/391/380/425 ms，总耗时 3029/3082/3572/3103 ms。2160p 依次为 529/490/540/534 ms、594/560/619/602 ms 和 3788/5144/4232/4081 ms。并发运行其他测试，每种调度仅两次，维持默认关闭。
`node player/test/vod-benchmark.mjs --overlap` uses 60.36 s of repeated closed GOPs and continuous AAC, strictly copying source-height H.264 and audio while encoding 360p. Each resolution ran serial, overlapped, overlapped, serial with matching track and receipt digests. At 1080p first video objects arrived at 350/310/307/355 ms, first 360p fragments at 427/391/380/425 ms and total times were 3029/3082/3572/3103 ms. At 2160p the respective series were 529/490/540/534 ms, 594/560/619/602 ms and 3788/5144/4232/4081 ms. Other tests ran concurrently and each schedule had only two samples. Overlap remains off by default.

### K3：复用成本对照
### K3: Stream copy cost comparison

`node player/test/vod-benchmark.mjs --copy` 分辨率各用同一段 60.36 秒 `testsrc2`，25 FPS、GOP 80、H.264 和单声道 48 kHz AAC，先严格复用两轨再完整编码两轨。计时含预检和明文封装交付，不含造源。各自核对回执，比较每轨时基、逐片有效时长与终点。以下每对数据依次为复用、编码。
`node player/test/vod-benchmark.mjs --copy` uses the same 60.36 s `testsrc2` clip per resolution at 25 FPS, GOP 80, H.264 and mono 48 kHz AAC. Both tracks are strictly copied first and then re-encoded. Timing includes preflight and clear packaging and delivery, excluding source generation. Each run checks receipts and compares track timescales, per-fragment effective durations and endpoints. Each pair below lists copy then encoding.

1080p 总耗时 724/18134 ms，首视频对象 317/1282 ms，子进程 CPU 324/42305 ms，并发 RSS 采样峰值 27696/363552 KiB。2160p 依次为 1648/59828 ms、421/4057 ms、421/141458 ms 和 44576/1296480 KiB。子进程统计含 FFprobe，不含 PHP；`ps` 约每 100 ms 采样，可能遗漏瞬时峰值或重复计算共享页。单机单轮有并行测试负载，不能据此保证生产性能。
At 1080p elapsed time was 724/18134 ms, first video object 317/1282 ms, child CPU 324/42305 ms and peak sampled concurrent RSS 27696/363552 KiB. At 2160p the respective pairs were 1648/59828 ms, 421/4057 ms, 421/141458 ms and 44576/1296480 KiB. Child metrics include FFprobe and exclude PHP. Sampling with `ps` roughly every 100 ms may miss transient peaks or count shared pages twice. This single local run with concurrent tests cannot guarantee production performance.

追加 `--long` 使用 7202.36 秒低运动 320×180 合成输入。两轨时间线一致。复用和编码总耗时分别为 5947/52197 ms，首视频对象 3038/219 ms，子进程 CPU 4264/137513 ms，RSS 采样峰值 61264/74752 KiB，PHP 分配峰值均为 16 MiB。复用显著降低总耗时，但交付前须扫描长片，首视频对象更晚。预览复用只能免去第二次扫描。未执行两小时 1080p 和 2160p 对照。
Adding `--long` uses 7202.36 s of low-motion synthetic 320×180 input. Both track timelines matched. Copy and encoding respectively took 5947/52197 ms, with first video objects at 3038/219 ms, child CPU 4264/137513 ms, peak sampled RSS 61264/74752 KiB and PHP peak allocation of 16 MiB each. Copy cut total elapsed time substantially but required scanning the long input before delivery and delivered the first video object later. Reusing a preview only avoids a second scan. Two-hour 1080p and 2160p comparisons remain untested.

合并预检后，`--copy --hd-long` 用循环的 80 帧闭合 GOP 和连续 AAC 生成 7202.36 秒输入，仅测明文复用。1080p 和 2160p 片源分别为 4938256431 和 15502667343 字节，总耗时 58401/165127 ms，首视频对象 3799/3745 ms，子进程 RSS 采样峰值 61952/75696 KiB。两轨终点和交付回执通过。此项不含高清重编码或浏览器播放。
After merging preflight, `--copy --hd-long` generated 7202.36 s of input with a repeated closed 80-frame GOP and continuous AAC for clear copy alone. The 1080p and 2160p sources were 4938256431 and 15502667343 bytes respectively. Elapsed times were 58401/165127 ms, first video objects 3799/3745 ms and peak sampled child RSS 61952/75696 KiB. Track endpoints and delivery receipts passed. This run excludes HD re-encoding and browser playback.

### M1～M3：显式硬件编码
### M1–M3: Explicit hardware encoding

`VodTranscoder(videoBackend: 'videotoolbox')` 仅替换需要编码的视频轨，默认 `software`。解码、缩放、AAC、复用和封装保持原路径。每个硬件输出占一个调度名额，`resources()` 列出实际请求的编码器；名额不代表硬件会话容量。
`VodTranscoder(videoBackend: 'videotoolbox')` replaces only video encodes. The default is `software`. Decode, scaling, AAC, copy and packaging retain their existing paths. Each hardware output consumes one scheduling slot. `resources()` lists requested hardware encoders; slots do not establish hardware session capacity.

执行前用配置的 FFmpeg 按目标尺寸、帧率和码率试编八帧，禁用软件回退和 B 帧。试编不预留资源。强制按帧数设关键帧，交付前检查每片实际跨度与首个 VCL 的 IDR 类型。探测或运行失败禁止自动切换后端。索引及保护协议不变。
Before execution, the configured FFmpeg encodes eight trial frames at the target dimensions, frame rate and bitrate with software fallback and B frames disabled. Trials reserve no resources. Force keyframes by frame count and check each fragment's actual span and first VCL IDR type before delivery. Probe or runtime failures never switch backends automatically. Index and protection protocols remain unchanged.

`probeVideoToolbox()` 返回 `h264`、`hevc` 两个布尔值，使用 320×180、25 FPS 的 `testsrc2`。需要 `lavfi` 和对应编码器；非零退出或未完成八帧返回假，进程超时抛异常。`resources()` 仅规划 `hardwareEncoders`，即使复用预览，执行时仍逐档试编。纯复用和纯音频跳过硬件试编。
`probeVideoToolbox()` returns `h264` and `hevc` booleans using 320×180, 25 FPS `testsrc2`. It requires `lavfi` and the corresponding encoders. Nonzero exits or incomplete eight-frame trials return false; process timeouts throw. `resources()` only plans `hardwareEncoders`. Execution trials each rendition even with a reused preview. Copy-only and audio-only jobs skip hardware trials.

首轮 H.264 首片仅一帧、HEVC 第二片仅 61 帧。按实际 GOP 时长向下取整到微秒设置 `min_frag_duration` 后，额外同步帧不再提前分片。验证 25 FPS/GOP 80 及 30000/1001 FPS/GOP 60，拒绝 CRA 起片、帧长不均和多余分片。硬件多次编码长度可变，各自产物独立核对摘要与清单，跨次比较时间线。Chrome 159 两种编码明密文切换独立音轨后三终点均为 7.56 秒。
The first H.264 fragment initially held one frame and the second HEVC fragment held 61. Setting `min_frag_duration` to the actual GOP duration rounded down to microseconds prevented premature splitting on extra sync frames. Tests covered 25 FPS/GOP 80 and 30000/1001 FPS/GOP 60, rejecting CRA starts, unequal frame durations and excess fragments. Hardware output lengths varied across runs. Each output used its own digests and playlists, with timelines compared across runs. Chrome 159 reached all three endpoints at 7.56 s after standalone audio switches for both clear and protected renditions of both codecs.

[本机单轮对照](../../player/test/vod-benchmark.mjs)使用 10.36 秒合成源、单视频及 AAC，含试编和明文交付，不含造源。以下为软件→硬件的总耗时和首视频对象耗时（毫秒）：H.264 1080p 3345→1136、1273→725，2160p 11540→3275、4272→1607；HEVC 1080p 11611→1228、4063→751，2160p 36298→3197、12628→1501。未比较画质、功耗或长期吞吐。
The [single local comparison](../../player/test/vod-benchmark.mjs) used a 10.36 s synthetic source, one video and AAC, including trials and clear delivery and excluding source creation. Total and first video object times in milliseconds, software→hardware: H.264 1080p 3345→1136 and 1273→725, 2160p 11540→3275 and 4272→1607; HEVC 1080p 11611→1228 and 4063→751, 2160p 36298→3197 and 12628→1501. Quality, power and sustained throughput were not compared.

### M4～M6：硬件解码、缩放与多档评估
### M4–M6: Hardware decode, scaling and ladder evaluation

`videoBackend: 'videotoolbox-pipeline'` 仅对需编码的视频请求 VideoToolbox 解码、硬件帧和 `scale_vt`，沿用原有帧率与分片约束。限定逐行、8 位 `yuv420p`、通过 SDR 筛选的 H.264 或 HEVC 源。逐档使用真实输入试编，不声称驱动内部零拷贝。`maxHardwareEncoders` 默认 64，按单次任务实际需要编码的视频轨数检查，复用回退后重新计算，跨任务配额由调用方负责。
`videoBackend: 'videotoolbox-pipeline'` requests VideoToolbox decoding, hardware frames and `scale_vt` only for video encodes, preserving frame rate and fragment requirements. Inputs must be progressive 8-bit `yuv420p` H.264 or HEVC passing SDR screening. Trials use the real input for each rendition. No driver-level zero-copy guarantee is implied. `maxHardwareEncoders` defaults to 64 and caps video encodes per job, recalculated after copy fallback. The caller owns cross-job quotas.

试编按实际视频进程分组，复用共享滤镜图，每档最多八帧，使用 `framecrc` 核对编码包总数。`resources()` 的 `hardwareDecodeProcesses` 不含试编，纯复用或纯音频不返回此项。分组依次试编，不预留多个进程并发时的设备容量。`probeVideoToolbox()` 仍只探测编码能力。
Trials group video outputs by actual process, reuse the shared filter graph and cap each output at eight frames, checking the total packet count via `framecrc`. `hardwareDecodeProcesses` in `resources()` excludes trials and is absent for copy-only or audio-only plans. Groups run sequentially without reserving concurrent device capacity across processes. `probeVideoToolbox()` still probes encoding only.

`--quality` 对 10.36 秒合成源的 259 帧逐帧比较，以下依次为软件、仅硬编、硬件解码缩放及编码的平均 VMAF。原尺寸 1080p 使用 `vmaf_v0.6.1`，H.264 为 95.91/95.09/95.09，HEVC 为 94.81/94.68/94.68；原尺寸 2160p 使用 `vmaf_4k_v0.6.1`，分别为 96.15/95.56/95.56、95.03/95.37/95.38。不同模型分数不直接比较。码率为交付视频含容器的平均值，各路径实际码率有差异。
`--quality` compares all 259 frames of a 10.36 s synthetic source. Mean VMAF values follow software, hardware encode only, then hardware decode, scale and encode. Native 1080p uses `vmaf_v0.6.1`: 95.91/95.09/95.09 for H.264 and 94.81/94.68/94.68 for HEVC. Native 2160p uses `vmaf_4k_v0.6.1`: 96.15/95.56/95.56 and 95.03/95.37/95.38 respectively. Scores from different models are not directly comparable. Average video rates include container overhead and vary across paths.

`--ladder` 单轮运行 1080p 三档及 2160p 四档，共享 AAC，时间线一致。4K 四档仅硬编→硬件解码缩放及编码：H.264 总耗时 6149→5779 ms、首视频对象 2839→2386 ms、子进程 CPU 6444→1326 ms、RSS 采样峰值 434736→154176 KiB；HEVC 分别为 6304→6051 ms、2825→2462 ms、6623→1192 ms、438944→109136 KiB。先前逐档试编时两种编码的硬件解码路径总耗时均更长。合并试编后复测受并行负载影响，不能推断持续吞吐或设备上限。RSS 不覆盖全部驱动内存。
Single `--ladder` runs with three renditions at 1080p and four at 2160p shared AAC and matched timelines. For four 4K-source renditions, hardware encode only→hardware decode, scale and encode: H.264 total 6149→5779 ms, first video object 2839→2386 ms, child CPU 6444→1326 ms, sampled peak RSS 434736→154176 KiB. HEVC respectively: 6304→6051 ms, 2825→2462 ms, 6623→1192 ms, 438944→109136 KiB. With earlier per-rendition trials the hardware decode path took longer for both codecs. Concurrent load affected reruns after grouping trials; these do not establish sustained throughput or device limits. RSS excludes some driver memory.

`--quality --scaled` 以 Lanczos 缩放源为 720p 参考，目标 2500 kbps。仅硬编→硬件解码缩放及编码，1080p 输入 H.264/HEVC 的 VMAF 为 96.23→91.44、96.94→91.68；2160p 输入为 96.75→80.25、97.07→79.87。后两组实际码率分别为 2459→2461、2465→1825 kbps。参考滤镜和码率均可能影响结果；保留软件缩放作为优先评估路径，实际内容需复测。Chrome 159 新路径明密文两种编码切轨后三终点均为 7.56 秒。
`--quality --scaled` uses a Lanczos-scaled 720p reference and targets 2500 kbps. Hardware encode only→hardware decode, scale and encode yielded H.264/HEVC VMAF of 96.23→91.44 and 96.94→91.68 for 1080p inputs; 96.75→80.25 and 97.07→79.87 for 2160p inputs. Actual rates for the latter were 2459→2461 and 2465→1825 kbps. Both reference filtering and bitrate can affect results. Evaluate software scaling first and retest representative content. Chrome 159 reached all three endpoints at 7.56 s after audio switches using the new path with both codecs, clear and protected.

`videoBackend: 'videotoolbox-lanczos'` 复用硬件解码的输入约束、试编和预算，在统一帧率后通过 `hwdownload,format=nv12` 下载，再按各档尺寸使用软件 Lanczos 缩放，输出 `yuv420p` 至硬件编码器。每个共享进程在分流前下载一次，独立进程各自下载。此路径显式启用，默认仍为软件。不能下载 NV12 时试编失败。
`videoBackend: 'videotoolbox-lanczos'` reuses hardware decode input restrictions, trials and budgets. After frame rate conversion it downloads via `hwdownload,format=nv12`, applies software Lanczos scaling per rendition and sends `yuv420p` to the hardware encoder. Each shared process downloads once before splitting; independent processes download separately. This path is opt-in and software remains the default. Unsupported NV12 download fails the trial.

同一轮 2160p→720p 合成源复测，依次为仅硬编、`scale_vt`、硬解加 Lanczos、纯软件。H.264 的 VMAF 为 96.75/80.23/96.94/97.22，实际 kbps 为 2459/2449/2418/2495；HEVC 为 97.07/79.86/97.48/96.86，实际 kbps 为 2465/1682/2524/2550。参考也采用 Lanczos，匹配参考的滤镜有优势。Chrome 159 明密文、两种编码和 HEVC 复用搭配 H.264 编码均通过切轨，三终点 7.56 秒。
In one synthetic 2160p→720p rerun, results follow encode-only acceleration, `scale_vt`, hardware decode plus Lanczos, then software. H.264 VMAF was 96.75/80.23/96.94/97.22 at 2459/2449/2418/2495 kbps. HEVC scored 97.07/79.86/97.48/96.86 at 2465/1682/2524/2550 kbps. The Lanczos reference favors matching filters. Chrome 159 passed audio switches with both clear and protected codecs and HEVC copy alongside H.264 encoding, reaching 7.56 s at all three endpoints.

10.36 秒四档对照中，`scale_vt`→硬解加 Lanczos 的 H.264 总耗时 5809→5781 ms、子进程 CPU 1246→6646 ms、RSS 采样峰值 153776→484208 KiB；HEVC 分别为 6041→6031 ms、1159→6551 ms、102768→452736 KiB。短测并行负载有波动，耗时接近，软件缩放显著增加 CPU 与内存开销。
For four renditions over 10.36 s, `scale_vt`→hardware decode plus Lanczos yielded H.264 elapsed time 5809→5781 ms, child CPU 1246→6646 ms and sampled peak RSS 153776→484208 KiB. HEVC respectively yielded 6041→6031 ms, 1159→6551 ms and 102768→452736 KiB. Concurrent load varied in these short runs. Elapsed times were close and software scaling substantially increased CPU and memory usage.

`--ladder --concurrent` 两个独立 PHP 任务使用硬解加 Lanczos，共用只读循环 GOP 的 4K H.264 源，每任务编码四档和独立 AAC，分别验证明文交付、回执、终点及跨任务时间线。60.36 秒 H.264 两任务共耗时 48.69 秒；`--extended --hevc` 302.36 秒两任务共耗时 234.86 秒，首视频对象 4010/4411 ms，子进程 RSS 采样峰值 497216/507744 KiB。此为单机并发样本，未测设备极限或小时级稳定性。
`--ladder --concurrent` runs two independent PHP jobs using hardware decode plus Lanczos on a shared read-only looping-GOP 4K H.264 source. Each encodes four renditions and separate AAC, checking clear delivery, receipts, endpoints and matching timelines across jobs. Two 60.36 s H.264 jobs finished in 48.69 s. Two 302.36 s `--extended --hevc` jobs finished in 234.86 s, with first video objects at 4010/4411 ms and sampled child RSS peaks of 497216/507744 KiB. This single-host sample does not establish device limits or hour-scale stability.

### N1. 多任务资源预算
### N1. Multi-job resource budget

调用方在单个调度进程中共享一个 [TranscodeBudget](../../src/FFMpeg/Format/Hls/Vod/TranscodeBudget.php)，按唯一执行 ID 申请任务数、编码进程、CPU 名额、硬编路数、硬解进程、内存及管道暂存。直接使用 `resources()` 的完整结果，包括 `preferCopy()` 回退。申请后不得更换计划、源文件或转码配置。预检和试编的额外消耗由调用方另留余量。
Share one [TranscodeBudget](../../src/FFMpeg/Format/Hls/Vod/TranscodeBudget.php) in a single scheduler process. Each unique execution ID requests job, encoder process, CPU, hardware encoder, hardware decode process, memory and pipe staging capacity. Use the complete `resources()` snapshot including `preferCopy()` fallback. Keep the plan, source and transcoder configuration unchanged after admission. Allow additional headroom for preflight and trials.

CPU 名额为软件编码线程数（含 AAC）加调用方估算的解码、滤镜和其他开销；复用和硬编不计软件编码线程。内存按调用方估算的工作集加每管道额度乘轨数，暂存按完整 `stagingBytes` 预留，因为内存单元可能转存到文件。接收端对象、存储分块和其他临时文件另计。预算不强制限制系统资源，不提供跨进程锁、队列或设备预留。
CPU slots equal software encoder threads (including AAC) plus caller estimates for decoding, filtering and other work. Copy and hardware encoding consume no software encoder threads. Memory charges the estimated working set plus the per-pipe allowance times track count. Reserve full `stagingBytes` because in-memory units may spill. Account separately for sink objects, storage parts and other temporary files. The budget does not enforce OS limits, lock across processes, queue work or reserve devices.

`tryAcquire()` 暂时不足返回 `false`，空闲也无法容纳时抛出 `LengthException`，均不扣减额度。重复申请或释放未知 ID 抛出 `LogicException`。下例为同步调用，示例值仅用于演示；异步调度应在任务退出并回收子进程后释放，覆盖失败及取消。
`tryAcquire()` returns `false` on contention and throws `LengthException` if even an idle budget cannot fit the job. Neither consumes capacity. Duplicate admission or releasing an unknown ID throws `LogicException`. The synchronous example uses illustrative limits. Asynchronous schedulers must release after job exit and child cleanup, including failure and cancellation.

```php
use FFMpeg\Format\Hls\Vod\TranscodeBudget;

$budget = new TranscodeBudget(jobs: 2, encoderProcesses: 4, cpuSlots: 12,
    hardwareEncoders: 8, hardwareDecodeProcesses: 2, memoryBytes: 2147483648, stagingBytes: 134217728);
$preview = $runner->resources($plan, reuseForRun: true);
if (!$budget->tryAcquire($executionId, $preview, workingSetBytes: 805306368, extraCpuSlots: 3)) {
    return false;
}
try {
    return $runner->run($plan, $sink);
} finally {
    $budget->release($executionId);
}
```

`node player/test/vod-benchmark.mjs --videotoolbox --ladder --sweep` 依次执行 1、2、3、4 个任务，每任务对同一 60.36 秒循环 GOP 的 4K 源执行四档 H.264 加 AAC。批吞吐为任务数乘源时长除以整批墙钟时间。每 100 ms 对 PHP 和直属子进程同时采样 RSS，可能重复统计共享页、漏掉短时峰值和驱动分配。暂存记录单任务最大值。各批对照时间线，逐任务核验交付；基准直接启动各批，未启用预算限流。
`node player/test/vod-benchmark.mjs --videotoolbox --ladder --sweep` runs batches of 1, 2, 3 and 4 jobs in order. Each encodes four H.264 renditions plus AAC from the same 60.36 s looping-GOP 4K source. Throughput is job count times source duration divided by batch wall time. Simultaneous 100 ms RSS samples of PHP and direct children may count shared pages repeatedly and miss short peaks and driver allocations. Staging reports the largest individual job peak. Batches compare timelines and verify delivery per job. The benchmark launches each batch directly without budget throttling.

单轮 1/2/3/4 任务均通过，批耗时 28.972/45.529/69.487/94.980 秒，吞吐 2.083/2.651/2.606/2.542 倍实时，最慢首视频对象 2399/4386/6665/9119 ms，同步 RSS 峰值 526112/1138528/1729968/2233984 KiB。双任务为本轮吞吐最高点，三、四任务最慢单任务耗时已超过源时长。部分批次与 PHPUnit 重叠，差异需多轮复测；双任务仅作本机同类负载起点，SDK 不预设并发上限。
All batches passed in one sweep. For 1/2/3/4 jobs, elapsed time was 28.972/45.529/69.487/94.980 s, throughput 2.083/2.651/2.606/2.542 times real time, latest first video object 2399/4386/6665/9119 ms and simultaneous peak RSS 526112/1138528/1729968/2233984 KiB. Two jobs had the highest observed throughput. At three and four jobs the slowest job exceeded source duration. Some batches overlapped PHPUnit; repeat runs are needed to resolve small differences. Two jobs are a starting point for similar loads on this host. The SDK sets no default cross-job limit.

### N2～N4. 排队、过载与回收
### N2–N4. Queuing, overload and cleanup

N2：[TranscodeScheduler](../../src/FFMpeg/Format/Hls/Vod/TranscodeScheduler.php) 在单进程内串行调用，独占空闲预算。`enqueue()` 使用 `cost()` 校验完整预览和空闲上限，不扣费；调用方按 ID 保存计划和接收端，保持源和配置不变。`maxQueued` 默认 256，仅限等待任务，超限抛出 `OverflowException`，重复 ID 抛出 `LogicException`。
N2: [TranscodeScheduler](../../src/FFMpeg/Format/Hls/Vod/TranscodeScheduler.php) uses serialized calls in one process and a dedicated idle budget. `enqueue()` validates the complete preview against idle limits via `cost()` without charging. The caller retains plans and sinks by ID and keeps sources and settings unchanged. `maxQueued` defaults to 256 waiting jobs. Overflow throws `OverflowException` and duplicate IDs throw `LogicException`.

`next()` 按优先级数值降序、同级先进先出选择能放下的任务。每次成功派发，其他等待任务计数加一。最早等待者达到 `maxWaitAdmissions`（默认 8）后，只允许它启动或等待它被取消，可能暂时闲置资源。空查不计数。公平性依赖运行任务最终退出、过载解除和调用方继续调度。
`next()` selects a fitting job by descending numeric priority and FIFO within ties. Each admission increments all other waiters' counters. Once the oldest waiter reaches `maxWaitAdmissions` (default 8), other admissions stop until it starts or is cancelled, potentially idling capacity. Empty polls do not count. Fairness assumes eventual worker exit, pressure relief and continued dispatch.

N3：调用方定期传入 `feedback(cpu, memory)`，两项均为 0～1 的利用率。任一达到 `high`（默认 0.9）时暂停新派发，并发上限减半向下取整，最低 1，每次暂停仅减一次。不抢占运行任务。两项均不超过 `low`（默认 0.7）连续 `recoverySamples`（默认 3）次后恢复，其后每组健康样本增加一个名额，最多到预算上限。中间区间打断连续计数。暂停后停止采样将保持暂停。`status()` 返回排队数、运行数、暂停状态、动态上限和剩余额度。
N3: Supply `feedback(cpu, memory)` regularly with utilization fractions in [0, 1]. Either reaching `high` (default 0.9) pauses admissions and halves concurrency, rounded down to at least one, once per pause. Running tasks continue. Both values at or below `low` (default 0.7) for `recoverySamples` consecutive samples (default 3) resume dispatch. Each subsequent healthy group adds a slot up to the budget limit. Intermediate values reset the streak. Stopping samples during a pause leaves it paused. `status()` reports queued and running counts, pause state, dynamic limit and available capacity.

N4：`cancelQueued()` 仅移除等待任务。`next()` 返回已扣费的 [TranscodeExecution](../../src/FFMpeg/Format/Hls/Vod/TranscodeExecution.php) 或 `null`。`cancel()` 仅设置协作取消标志，跨进程传递由调用方负责。启动失败或工作进程及其子进程已退出后，用原句柄 `finish()` 一次。迟到或重复回调不能释放复用 ID 的新任务。进程崩溃后的持久化恢复和孤儿进程清理由调用方负责。
N4: `cancelQueued()` removes waiting jobs only. `next()` returns a charged [TranscodeExecution](../../src/FFMpeg/Format/Hls/Vod/TranscodeExecution.php) or `null`. `cancel()` sets a cooperative flag; the caller propagates it across processes. On launch failure or confirmed worker and child exit, call `finish()` once with the original handle. Late or repeated callbacks cannot release a replacement with a reused ID. The caller owns durable recovery and orphan cleanup after crashes.

同步示例：`runNext()` 在回调返回或抛出时归还额度，异常继续传播。异步工作应分开使用 `next()` 和 `finish()`。
Synchronous example: `runNext()` releases capacity when the callback returns or throws, propagating exceptions. Use separate `next()` and `finish()` calls for asynchronous work.

```php
use FFMpeg\Format\Hls\Vod\TranscodeScheduler;

$queue = new TranscodeScheduler($budget);
$queue->enqueue($executionId, $runner->resources($plan), 805306368, 3, priority: 10);
$queue->runNext(static function ($execution) use ($runner, $plan, $sink, &$result) {
    $result = $runner->run($plan, $sink, cancelled: [$execution, 'cancelled']);
});
```

`php player/test/vod-scheduler.php --extended`：两个工作名额，7.56 秒合成源，每任务两档软件 H.264 和独立 AAC。200 个正常任务在 82.849 秒内通过回执和三轨终点检查；另取消一个排队任务，首片后分别注入一次取消和一次回调异常，接收端中止且回执清空。人工压力样本触发暂停、单任务恢复再升至双任务，最终状态与空闲时相同。独立 PHPUnit 用例在背压期间强制终止 FFmpeg，核对 PID 回收与额度释放。此测试未测真实主机压力阈值或小时级稳定性。
`php player/test/vod-scheduler.php --extended`: two worker slots, a 7.56 s synthetic source, two software H.264 renditions and separate AAC per job. In 82.849 s, 200 normal jobs passed receipt and three-track endpoint checks. One queued job was cancelled; cancellation and callback failure were injected separately after first fragments, aborting sinks and clearing receipts. Synthetic pressure samples triggered a pause, resumption at one job and recovery to two. Final state matched idle. A separate PHPUnit case killed FFmpeg during backpressure and verified PID cleanup and capacity release. This does not calibrate actual host pressure thresholds or establish hour-scale stability.

### O1～O6. 未发布版本的对象恢复
### O1–O6. Object recovery for unpublished versions

O1：第 2 节的默认重启策略仍适用。仅在显式传入 [RecoveryJournal](../../src/FFMpeg/Format/Hls/Vod/RecoveryJournal.php) 时允许继续同一未发布版本。每次尝试新建日志和接收端，调用方持有独占写权限，保证源、编码环境、参数、密钥和已确认对象不可变。高层分块核对整个本地文件的 SHA-256；低层由生产者验证有序源清单。记录绑定源摘要、版本、轨道、布局、时间模式、保护标识、描述修订、自定义值和高层编码参数。
O1: The default restart policy in section 2 still applies. Only an explicit [RecoveryJournal](../../src/FFMpeg/Format/Hls/Vod/RecoveryJournal.php) permits continuing the same unpublished version. Create a fresh journal and sink per attempt. The caller holds exclusive write access and keeps the source, encoder environment, settings, key and confirmed objects immutable. The high-level API hashes the entire local file in chunks with SHA-256; low-level producers verify the ordered source manifest. Records bind the source digest, version, tracks, layout, timing mode, protection profile, descriptor revision, custom values and high-level encoding arguments.

O2：每个封闭媒体对象同步核对长度及 SHA-256 后追加一条 JSON 记录（默认最多 16 MiB），含顺序号、对象名、回执、各单元片序、长度、包跨度及可选认证信息。调用方必须原子提交记录及独立计数，首次为空和零。仅从可信存储加载最新完整记录；计数能发现缺尾，不能防止整份记录与计数一起回滚。日志包含敏感元数据，不含主密钥。回调失败应抛出异常。
O2: Each sealed media object gets one JSON record (16 MiB default maximum) after synchronous length and SHA-256 confirmation. It contains the ordinal, object ID, receipt, unit sequences, lengths, packet spans and optional authentication data. Atomically commit the record and independent count, starting empty at zero. Load the latest complete records from trusted storage only. The count detects truncation but cannot prevent rollback of both records and count. The journal holds sensitive metadata and excludes the master key. Callbacks must throw on failure.

```php
use FFMpeg\Format\Hls\Vod\RecoveryJournal;

$journal = new RecoveryJournal($sourceSha256, $records, $committedCount,
    $appendAndAdvanceCount, $confirmImmutableReceipt, $readExactRange);
$result = $runner->run($plan, $freshSink, journal: $journal);
```

接收端仅报告本次新对象的回执，拒绝覆盖。`abort()` 必须保留所有已记账对象。调用方重试前核对并清理本次未记账的残留，包括已封闭但记录尚未提交的对象、未完成上传和未发布的 `meta.bin`。无法确认归属或发布状态时停止恢复。单文件仅在封闭后可复用，按字节分组的未满尾组仅在下一单元确实触发分组时允许续写到新对象。
The sink reports only fresh receipts and refuses overwrites. `abort()` must preserve all journaled objects. Before retrying, reconcile and clean unrecorded leftovers belonging to this attempt, including sealed objects awaiting journal commit, incomplete uploads and unpublished `meta.bin`. Stop if ownership or publication state is uncertain. Single files become reusable only once sealed. An underfilled byte group can be followed by a new object only if the next unit actually triggers a split.

O3～O4：`VodPackager` 的两个 `open` 入口接受 `journal:`。恢复逐单元读回并重新探测，`cursor($id)` 返回 `needsInit`、`nextSequence`（尚无媒体片时为 `null`）及 `packetTicks`。生产者可从下一完整分片继续，结束时仍须提供全轨时间和 AAC 裁剪证据。`VodTranscoder` 默认从头运行 FFmpeg，按轨比对已恢复前缀的片序和明文 SHA-256，进度回调包含重放片。前缀不同或过早结束会失败。硬件输出可能无法逐字节复现。
O3–O4: Both `VodPackager` open methods accept `journal:`. Restoration reads and probes each unit again. `cursor($id)` returns `needsInit`, `nextSequence` (`null` before any media segment) and `packetTicks`. Producers can continue at the next complete fragment and must still provide full-track timing and AAC trim evidence at finish. By default `VodTranscoder` runs FFmpeg from the beginning, comparing sequence and clear SHA-256 per restored track prefix. Progress includes replayed fragments. Divergence or premature termination fails. Hardware output may not reproduce byte for byte.

O5：保护模式逐单元认证解密，复用原密文、范围及认证数据，全部媒体回执通过后重新生成描述。检查点独立于完成态索引和播放协议，冻结 V2 不变。O6 的跨进程测试使用本地临时文件和可控异常，不能证明存储系统掉电后的事务持久性。
O5: Protected recovery authenticates and decrypts each unit, retaining ciphertext, ranges and authentication data. The descriptor is regenerated after all media receipts pass. Checkpoints are separate from the completed index and playback protocol. Frozen V2 is unchanged. O6 cross-process tests use local temporary files and controlled exceptions and do not establish transaction durability after power loss.

O6：`npm run test:vod-long -- --recover --full` 在第 3、4000 个对象提交后中断，错误密钥被拒绝。新进程复用 4000 个媒体对象，仅新增 502 个，描述 477424 字节。最后一次转码耗时 66.45 秒（含重放，不含前两次尝试和后续解码），PHP 峰值 44 MiB。双 H.264 和 48/44.1 kHz AAC 共 9005 个单元通过 JS 认证解密、回执与清单核对及 FFmpeg 完整解码，四轨终点均为 7202.36 秒。源为 320×180 低运动合成视频。
O6: `npm run test:vod-long -- --recover --full` interrupted after objects 3 and 4000 were committed and rejected a wrong key. A new process reused 4000 media objects, added only 502 and produced a 477424-byte descriptor. The last transcode took 66.45 s including replay, excluding earlier attempts and subsequent decoding, with 44 MiB peak PHP allocation. Two H.264 renditions and 48/44.1 kHz AAC yielded 9005 units passing JS authenticated decryption, receipt and playlist checks and full FFmpeg decoding. All four endpoints were 7202.36 s on a low-motion 320×180 synthetic source.

`npm run test:vod-transcode -- --recover` 及追加 `--copy` 在首对象确认后强制终止 FFmpeg，确认 PID 回收后恢复；Chrome 159 全编码及混合复用各四组 H.264/HEVC 明密文切轨后三终点均为 7.56 秒。[低层测试](../../tests/FFMpeg/Functional/VodRecoveryTest.php) 核对直接续片、四布局重复恢复、缺尾、乱序、短读、源变化，以及存储回执一致但重放字节不同的拒绝路径。
`npm run test:vod-transcode -- --recover` with and without `--copy` killed FFmpeg after the first confirmed object and resumed after PID cleanup. In Chrome 159, both full encoding and mixed stream copy passed four clear/protected H.264/HEVC cases each, with all three endpoints at 7.56 s after switching audio. [Recovery tests](../../tests/FFMpeg/Functional/VodRecoveryTest.php) cover direct continuation, repeated recovery across four layouts, truncation, reordering, short reads, source changes and rejection of divergent replay bytes despite matching stored receipts.

### O7～O9. 跳过前缀编码与远端恢复
### O7–O9. Skipping prefix encoding and recovering remote objects

O7：向 `RecoveryJournal` 传入 `resumeEncoding: true`，供 `VodTranscoder` 显式启用软件续转。仍校验全源、读回已确认对象并从头解码，不对输入执行 `-ss`。已完成的软件编码轨直接核对终点，全部完成时 `encoderProcesses` 为 0。未完成的视频轨在统一帧率后按已确认的完整 GOP 帧数裁剪，重置局部时间戳，余下不足三帧时多编码并丢弃前一 GOP。新 init 必须逐字节匹配。`-fragment_index` 恢复序号，[Fmp4Timeline](../../src/FFMpeg/Format/Hls/Vod/Fmp4Timeline.php) 只对受控管道布局平移 64 位 `tfdt`，再核对连续 DTS、PTS 和首 VCL 的 IDR。每轨可从不同边界继续。
O7: Pass `resumeEncoding: true` to `RecoveryJournal` to opt into software restart in `VodTranscoder`. It still verifies the full source, reads confirmed objects and decodes from the beginning without input `-ss`. Completed software renditions have their endpoints checked directly; `encoderProcesses` is zero if all are complete. For unfinished video, trim after frame-rate conversion by the confirmed full GOP frame count and reset local timestamps. With fewer than three remaining frames, encode and discard the preceding GOP. New init bytes must match exactly. `-fragment_index` restores numbering. [Fmp4Timeline](../../src/FFMpeg/Format/Hls/Vod/Fmp4Timeline.php) shifts 64-bit `tfdt` only in the controlled pipe layout, followed by continuous DTS, PTS and first-VCL IDR checks. Each track can resume independently.

O8：AAC 重采样后，从已确认包跨度减去前一完整片跨度的位置开始裁剪，以采样为单位。重新编码并丢弃这一片，检查预热跨度，保留原始 priming 和全轨尾部核算。软件续转只回调新片；复用轨仍逐字节重放并回调，硬件编码不支持此选项。编码器状态重置后新增字节可能不同，无法保证与连续编码等码率或接缝不可闻。按字节分组若新片不能证明上次封组边界则拒绝。重复恢复应沿用续转选项。
O8: After AAC resampling, trim in samples starting at the confirmed packet span minus the preceding full fragment span. Re-encode and discard that fragment, checking its span while retaining original priming and full-track tail accounting. Resumed software outputs report only new fragments. Stream-copy tracks still replay and report their prefix. Hardware encoding does not support this option. Reset encoder state may change new bytes; identical bitrate and inaudible transitions are not guaranteed. Byte grouping rejects a new fragment that cannot justify the previous split. Keep the restart option enabled on subsequent retries.

`test:vod-long -- --resume --full` 在第 3 和 4000 个对象后中断，最后一次转码 25.32 秒，前次默认重放 66.45 秒。低档、高档、48/44.1 kHz 各保留 2106、1684、2106、2104 片，合计 8000 片。4502 个媒体对象、9005 个单元及四轨终点通过与 O6 相同的认证与解码检查。两次为独立单机合成源样本，未固定各轨中断位置。另测 30000/1001 HEVC、25 FPS H.264 单帧尾片，以及固定种子噪声的 48/44.1 kHz AAC。接缝前后各 4096 个采样窗口与连续解码对比，零偏移误差均小于偏移 ±1、±1024 采样的误差。
`test:vod-long -- --resume --full` interrupted after objects 3 and 4000. The final transcode took 25.32 s versus 66.45 s in the earlier default replay run. Low, high, 48 and 44.1 kHz tracks retained 2106, 1684, 2106 and 2104 fragments respectively, 8000 in total. All 4502 media objects, 9005 units and four endpoints passed the O6 authentication and decode checks. These were separate single-host synthetic trials without fixed per-track interruption positions. Further tests covered 30000/1001 HEVC, a one-frame 25 FPS H.264 tail and seeded noise for 48/44.1 kHz AAC. In 4096-sample windows around the join, error against continuous decoding was lower at zero offset than at ±1 or ±1024 samples.

O9：隔离 RustFS `--resume` 以条件写入交付对象，第九个上传成功后在提交记录之前注入失败。测试调用方保留八个对象，仅清除一个未记账对象。另一 PHP 进程经 20 次 `206` 读取恢复，24 个媒体对象、48 个单元均通过回执及认证检查，临时桶已删除。日志由 Node 父进程持有；未验证父进程掉电、分布式锁或未封闭 Multipart 的续传。首次测试因 PHP 8.5 空键弃用提示干扰 JSON，修正空键并隔离诊断流后复测通过。
O9: Isolated RustFS `--resume` used conditional writes and injected failure after upload nine but before journal commit. The fixture kept eight objects and removed only one unrecorded object. Another PHP process restored via 20 `206` reads. All 24 media objects and 48 units passed receipt and authentication checks, and the temporary bucket was deleted. The Node parent held the journal. Parent power loss, distributed locks and resumption of open multipart uploads remain untested. A PHP 8.5 null-key deprecation disrupted the first JSON exchange; fixing the key access and separating diagnostics resolved it.

`test:vod-transcode -- --resume` 及追加 `--copy-hevc` 强制终止 FFmpeg 后恢复。Chrome 159 全编码及复用 HEVC、双 AAC 的混合任务各四组，H.264、HEVC 明密文切轨后播放、音频、视频均到 7.56 秒。跨次比较时间线，各次按自己的字节验证回执。
`test:vod-transcode -- --resume` with and without `--copy-hevc` recovered after killing FFmpeg. Chrome 159 passed four cases each for full encoding and mixed HEVC plus dual AAC stream copy. Clear and protected H.264 and HEVC reached 7.56 s for playback, audio and video after switching audio. Timelines were compared across runs, with receipts checked against each run's own bytes.

### O10～O13. 视频输入定位、硬件续转与分块上传恢复
### O10–O13. Video input seeking, hardware restart and multipart recovery

O10：在 [RecoveryJournal](../../src/FFMpeg/Format/Hls/Vod/RecoveryJournal.php) 同时启用 `resumeEncoding: true, seekVideo: true`，仅用于可信、时间连续且可准确定位的源。仍核对完整源摘要并读回检查点。逐轨进程及隔离最高档可分别定位。共享进程仅在计划全为需编码的视频时定位，取未完成分支中最早的位置。复用和音频保留原有策略。未启用 `seekVideo` 时沿用 O7。
O10: Set `resumeEncoding: true, seekVideo: true` on [RecoveryJournal](../../src/FFMpeg/Format/Hls/Vod/RecoveryJournal.php) only for trusted, continuous and accurately seekable inputs. Full source hashing and checkpoint readback remain mandatory. Independent processes and the isolated highest rendition can seek separately. A shared process seeks only in an all-video encoding plan, using the earliest unfinished branch. Audio and copy retain their previous behavior. Omitting `seekVideo` retains O7.

从裁剪点再回退一个输出 GOP，向下取整至秒，正数时请求 `-copyts -ss`。统一帧率后按绝对 `start_pts` 裁剪，再归零局部时间戳。返回值 `videoSeekSeconds` 按轨报告请求秒数，未定位的轨道省略。实际解码起点受源关键帧影响。25 FPS 转 30000/1001 的双档测试中，共享进程请求第 3 秒，逐轨及隔离分别请求第 5、3 秒。与相同检查点从头解码再续转相比，所有对象摘要一致。
Back up one output GOP from the trim point, round down to whole seconds and request `-copyts -ss` for positive offsets. Trim by absolute `start_pts` after frame-rate conversion and reset local timestamps. The result field `videoSeekSeconds` reports requested seconds per track, omitting tracks without a seek. Actual decoding depends on input keyframes. For two outputs converting 25 FPS to 30000/1001, the shared process requested second 3; independent and isolated runs requested seconds 5 and 3. All object digests matched a restart decoding from the beginning with identical checkpoints.

O11：O8 的软件限制已解除。VideoToolbox 仅硬编、全硬件和下载后 Lanczos 三种路径均保留试编、init 字节比对、IDR、固定帧时长及帧数检查，不允许自动回退。两种编码各三组保留前三片后续转，仅报告第 3、4 片（从零计），完整解码通过。`test:vod-transcode -- --resume --videotoolbox-pipeline` 强制终止 FFmpeg 后，Chrome 159 明密文 H.264 和 HEVC 切轨后三终点均为 7.56 秒。不同驱动或编码环境仍可能拒绝恢复。
O11: The O8 software restriction has been lifted. VideoToolbox encode-only, full pipeline and downloaded Lanczos paths keep trial encoding, byte-identical init, IDR, fixed frame timing and frame count checks without automatic fallback. All three paths for each codec retained three fragments, reported only zero-based fragments 3 and 4 and passed full decoding. After killing FFmpeg in `test:vod-transcode -- --resume --videotoolbox-pipeline`, Chrome 159 reached 7.56 s for all three endpoints after audio switching in clear and protected H.264 and HEVC. Other drivers or encoding environments may reject recovery.

O12：调用方独占并核对上传 ID、对象、分块大小、连续序号及远端 ETag，重新绑定传输层，再对[示例接收端](../../examples/vod/MultipartSink.php)调用 `resume($objectId, $confirmed)` 代替 `begin()`。传入从 1 起的完整分块 SHA-256 表，从偏移零重放相同的暂存字节。匹配的前缀跳过上传，短读或不匹配中止，完成后仍须验证整对象。`--resume` 在首块上传后终止上传子进程，再通过 `ListParts` 核对，复用 5 MiB，仅提交剩余 32768 字节，回读 5275648 字节通过。
O12: The caller exclusively reconciles upload ID, object, part size, consecutive numbers and remote ETags, reattaches the transport and calls `resume($objectId, $confirmed)` instead of `begin()` on the [example sink](../../examples/vod/MultipartSink.php). Supply full-part SHA-256 digests keyed from one and replay identical staged bytes from offset zero. Matching parts skip upload, short or divergent replay aborts, and the final object still requires verification. `--resume` killed the uploader after part one and reconciled via `ListParts`. It reused 5 MiB, submitted only the remaining 32768 bytes and verified all 5275648 bytes on readback.

O13：`--hd-resume` 在首个 16 MiB 分块持久化记录后、确认返回前强制终止上传子进程。父进程核对记录、待上传密文摘要与远端分块后继续同一上传。32.36 秒 1080p 和 2160p 各认证 36 个单元，Chrome 各八次定位、一次暂停续期，最大偏差 35.8 ms。转码进程和协调进程保持运行。若两者丢失，只有完整保留原始密文和对应描述状态才可重放；`RecoveryJournal` 仍仅恢复已封闭对象。未验证整机掉电恢复。
O13: `--hd-resume` kills the uploader after persisting the first 16 MiB part record and before returning its acknowledgement. The parent checks the record, staged ciphertext digest and remote part before continuing the same upload. Both 32.36 s 1080p and 2160p runs authenticated 36 units each. Chrome passed eight seeks and one paused renewal per run with a maximum error of 35.8 ms. The transcoder and coordinator stayed alive. Losing both requires preserving the original ciphertext and matching descriptor state for replay. `RecoveryJournal` still restores sealed objects only. Host power loss remains untested.

O10 同检查点对照：`test:vod-long -- --seek --compare --full` 使用 7202.36 秒低运动合成源，复制日志并硬链接已确认对象到独立临时目录。低档、高档及 48/44.1 kHz 分别保留 2080、1764、2080、2076 片。先从头解码，再仅对隔离最高档请求第 5641 秒。耗时 28.87→20.32 秒，子进程累计 CPU 80.88→70.21 秒，两份索引一致。定位组 4502 个媒体对象、9005 个单元均通过回读、认证和完整解码。32.36 秒短测耗时 0.57→0.59 秒。单次顺序测试受缓存和并行任务影响。
O10 matched checkpoints: `test:vod-long -- --seek --compare --full` used a 7202.36 s low-motion synthetic source, copying the journal and hard-linking confirmed objects into a separate temporary directory. Low, high, 48 and 44.1 kHz tracks retained 2080, 1764, 2080 and 2076 fragments. Full-prefix decoding ran first, then only the isolated highest output requested second 5641. Wall time went from 28.87 to 20.32 s and cumulative child CPU from 80.88 to 70.21 s with identical indexes. The seek run passed readback, authentication and full decoding for 4502 media objects and 9005 units. The 32.36 s short trial took 0.57 then 0.59 s. Cache state and concurrent work can affect this single ordered comparison.

`--hd-resume --hevc` 在 1080p、2160p 均复用首个 16 MiB 分块，视频对象分别为 20959738 和 69180013 字节。两档各认证 36 个单元，Chrome 159 各完成八次定位和一次暂停续期，最大误差 35.8 ms，三终点均为 32.36 秒。临时桶已删除。
`--hd-resume --hevc` reused the first 16 MiB part at both 1080p and 2160p. Video objects measured 20959738 and 69180013 bytes respectively. Each run authenticated 36 units and passed eight Chrome 159 seeks and one paused renewal, with a maximum error of 35.8 ms and all three endpoints at 32.36 s. The temporary bucket was deleted.

O13 完整 `--hd-resume --full`：两档 H.264 均在上传子进程被强制终止后复用首个 16 MiB 分块。1080p、2160p 原高视频密文分别为 4871606934、15436017846 字节，分为 291、921 块。含回执回读的交付耗时分别为 406.695、490.478 秒。每档复用原高视频与 AAC、重编码 360p，三轨共用 351477 字节描述，各 6756 个单元全部认证解密通过。
Full O13 `--hd-resume --full`: Both H.264 runs reused the first 16 MiB part after forcibly terminating the uploader. The 1080p and 2160p source-height ciphertext objects measured 4871606934 and 15436017846 bytes across 291 and 921 parts. Delivery including receipt readback took 406.695 and 490.478 s respectively. Each run copied source-height video and AAC, encoded 360p and shared a 351477-byte descriptor across all three tracks. All 6756 units per run passed authentication and decryption.

Chrome 159 抽样实播分别完成 9、11 次定位，1080p 在 4 GiB、2160p 在 4/8/12 GiB 跨界片暂停续期，最大定位误差均为 40 ms。媒体请求返回 `206`，播放、时长和缓冲终点均为 7202.36 秒。确认无残留对象及未完成上传后删除临时桶。正常速度连续播放的独立结果见 L6。
Chrome 159 sampled playback passed 9 and 11 seeks respectively, with paused renewals on fragments crossing 4 GiB at 1080p and 4/8/12 GiB at 2160p. Both runs had a maximum seek error of 40 ms. Media requests returned `206`; playback, duration and buffered end reached 7202.36 s. The temporary bucket was deleted after confirming no objects or unfinished uploads remained. See L6 for the separate continuous real-time playback trial.

### P1～P3. 分片缓存与授权
### P1–P3. Slice caching and authorization

P1：从仓库根运行 `npm --prefix player run test:ump-cdn`，需 Chrome、Docker 和本地 `nginx:stable-alpine`、`node:22-alpine` 镜像。[回环实验](../../player/test/ump-cdn.mjs)使用两个临时容器，只有外层 Nginx 随机端口映射到主机回环地址。内层切片缓存与[测试源站](../../player/test/ump-cdn-origin.mjs)只监听容器网络命名空间的回环地址。测试使用 Nginx 1.30.9，密钥、描述和清单留在应用服务，播放器和协议不变。
P1: From the repository root run `npm --prefix player run test:ump-cdn` with Chrome, Docker and local `nginx:stable-alpine` and `node:22-alpine` images. The [loopback experiment](../../player/test/ump-cdn.mjs) uses two disposable containers. Only the outer Nginx port is mapped to a random host loopback port. The inner slice cache and [test origin](../../player/test/ump-cdn-origin.mjs) listen only on loopback in the container network namespace. The test used Nginx 1.30.9. Keys, descriptors and playlists stay on the application service. Player and protocol remain unchanged.

P2：外层每次请求均先授权，包括热缓存。测试签名绑定不可变对象路径、代次和过期时间，授权范围为对象，入口仅接受单个有界 GET Range。验签后才去除查询串，以版本化路径和 `$slice_range` 组成缓存键。限定单一私有源站，跨租户或跨源部署还要隔离命名空间。终端响应标为 `no-store`。首次单层配置在 `416` 重复写入允许来源头，拆分后 Chrome 159 可直接读取跨域 `403`、`416`、`206`。
P2: The outer layer authorizes every request, including warm hits. Test signatures bind the immutable object path, epoch and expiry, granting object-level access. The entry accepts a single bounded GET range. Only after verification is the query stripped; the cache key combines the versioned path and `$slice_range`. This assumes one private origin. Deployments spanning tenants or origins also need namespace isolation. Client responses use `no-store`. The original single-layer configuration duplicated the allowed-origin header on `416`. After separation Chrome 159 could read cross-origin `403`, `416` and `206` directly.

八个并发请求读取跨切片边界的相同 32 字节，冷缓存合计只回源两片。等待原 URL 过期后换签重读，新增媒体回源为零。过期、修改代次、跨版本借用签名、重复参数、缺签名，以及无 Range、开放、倒置、多范围请求均被拒绝。播放器完成 A 续期、切至 B 和回退 A，呈现宽度为 320、320、640、320。此实验未接入生产签发服务，未验证实时撤销、跨节点失效或商业 CDN。
Eight concurrent reads of the same 32 bytes across a slice boundary fetched only two cold slices in total. After waiting for the URL to expire, a freshly signed retry added no media origin reads. Expiry, altered epoch, cross-version signature reuse, duplicate parameters, missing signature and missing, open-ended, reversed or multiple ranges were rejected. Playback renewed A, switched to B and returned to A, rendering widths of 320, 320, 640 and 320. Production issuance, live revocation, cross-node invalidation and commercial CDNs remain untested.

P3：设置 `UMP_SLICE_BYTES=16384`、`65536`（实验默认）或 `262144`。固定读取视频和中文音轨各自的 init、首片、尾片，共六个范围、161361 字节。最初按片号 0 和 3 选择时仅命中两个 init，现按索引顺序选取，兼容从 65536 起的片号。三组冷缓存的媒体回源次数分别为 13、5、4，载荷分别为 199275、289257、427119 字节（1.23、1.79、2.65 倍），换签重读均无新增媒体回源。计数不含授权、请求头或传输开销。短片结果不足以确定高清生产配置。
P3: Set `UMP_SLICE_BYTES=16384`, `65536` (experiment default) or `262144`. The fixed trace requests init, first and last fragments for video and Chinese audio, six ranges totaling 161361 bytes. Selecting sequence numbers 0 and 3 initially matched only two init units. Selection now uses index order to support numbering from 65536. Cold media origin counts were 13, 5 and 4, with payloads of 199275, 289257 and 427119 bytes (1.23, 1.79 and 2.65 times). Rotating signatures and repeating the trace added no media origin traffic. Counts exclude authorization, headers and transport overhead. Short fixtures cannot determine production HD settings.

### P4～P6. RustFS 高清回源与缓存成本
### P4–P6. HD RustFS origin and cache costs

P4：[高清缓存实验](../../player/test/ump-store-cdn.mjs)在临时 RustFS 的网络命名空间中启动 Nginx 和 Node 适配层。外层校验对象签名与有界 Range，内层按版本化路径与切片缓存密文。适配层持有指向容器回环地址的短期 GET 预签名 URL，按切片核对 RustFS 的 `206`、范围、总长、ETag 及实际长度。回环页面提供密钥和清单，描述由浏览器直读临时桶。测试端允许本机回环来源，生产部署须限定实际来源。
P4: The [HD cache experiment](../../player/test/ump-store-cdn.mjs) starts Nginx and a Node adapter in the disposable RustFS network namespace. The outer layer checks object signatures and bounded ranges; the inner layer caches ciphertext by versioned path and slice. The adapter holds short-lived presigned GET URLs for container loopback and checks RustFS status `206`, range, total size, ETag and actual length per slice. The loopback application serves keys and playlists. The browser fetches the descriptor directly from the temporary bucket. The fixture allows loopback origins; production requires an explicit origin policy.

P5：`--hd-play --cdn` 使用 1 MiB 切片在 Chrome 定位、切档和暂停续期。H.264 短测 1080p、2160p 各八次定位和一次续期，最大偏差 35.8 ms，播放、时长和缓冲终点均为 32.36 秒。追加 `--full` 使用两小时循环 GOP 源，逐个检查原高视频跨越每个 4 GiB 边界的片。完整回读认证与浏览器抽样实播分开验收。
P5: `--hd-play --cdn` uses 1 MiB slices for Chrome seeks, switches and paused renewal. Short H.264 runs at 1080p and 2160p each passed eight seeks and one renewal with a maximum error of 35.8 ms. Playback, duration and buffered end all reached 32.36 s. Add `--full` for two-hour looped GOP sources and checks on every source-height fragment crossing a 4 GiB boundary. Full authenticated readback and sampled browser playback are separate checks.

P6：顺序样本交错读取原高视频和 AAC 的 init 及前十片。拖动和 `--hd-abr --cdn` 样本记录 Chrome 通过授权的媒体范围，包含重复和随后取消的请求。使用独立缓存路径按原顺序串行完整回放，在 1 MiB、256 KiB、4 MiB 下分别核对每个范围的 SHA-256 与已认证密文一致、回源次数及字节与相交切片并集一致、换签重读无新增回源。以去重单元字节为分母计算切片开销。该对照排除授权和传输头，无法推断其他切片大小下的实际自适应选档或取消节流效果。
P6: The sequential sample interleaves source-height video and AAC init units and their first ten fragments. Seek and `--hd-abr --cdn` traces capture authorized Chrome media ranges including repeats and subsequent cancellations. Separate cache paths replay complete ranges serially in order at 1 MiB, 256 KiB and 4 MiB. Each range must match the authenticated ciphertext SHA-256, origin counts and bytes must match the union of intersecting slices, and a second pass with rotated signatures must add no media reads. Slice overhead uses distinct unit bytes as the denominator. This comparison excludes authorization and headers and cannot predict actual adaptation or cancellation savings at other sizes.

首次按场景统计时，切换 Nginx 后误用了适配层的累计请求数，HEVC 第二轮得到 102 次（含上轮 21 次），预期 81 次。现按场景取每轮前后差值。H.264 4K 短测复测中，1 MiB 切片的浏览器结束快照为 67 次、68848618 字节。将全部 116 个授权请求串行读完，去重后为 72728335 字节，实际回源 71 次、73042922 字节。两者口径不同。1080p 和 4K 的顺序与拖动样本在三种切片下换签后均无新增媒体回源。
The initial per-scenario counters included earlier requests after replacing Nginx. The second HEVC pass reported 102 reads (including 21 earlier reads) instead of 81. Each pass now subtracts its initial per-scenario counters. In the short H.264 4K rerun the browser end snapshot at 1 MiB showed 67 reads and 68848618 bytes. Completing all 116 authorized requests serially covered 72728335 distinct bytes and fetched 73042922 bytes in 71 reads. These measurements have different scopes. Rotated signatures added no media reads for sequential or seek traces at either resolution across all three slice sizes.

HEVC 复测确认 1080p 顺序样本在 256 KiB 下回源 81 次。两档均通过八次定位和一次暂停续期，最大偏差 35.8 ms，三终点均为 32.36 秒。4K 顺序样本在 256 KiB 和 1 MiB 下均回源 68444570 字节，请求分别为 262 和 66 次；4 MiB 为 69467143 字节、18 次。所有换签回放均无新增媒体回源。
The HEVC rerun confirmed 81 origin reads for the 1080p sequential trace at 256 KiB. Both resolutions passed eight seeks and one paused renewal with a maximum error of 35.8 ms and all three endpoints at 32.36 s. The 4K sequential trace fetched 68444570 bytes at both 256 KiB and 1 MiB in 262 and 66 requests respectively; 4 MiB fetched 69467143 bytes in 18 requests. All replays with rotated signatures added zero media reads.

P6 四档 H.264：首次实播后第二轮对照断言失败，旧诊断仅定位到调用方，具体断言未确认。修正计数后复测，五轨 350 个单元全部认证。Chrome 159 在 1 MiB 切片下自动呈现 2160→1080→720→360→720→1080→2160，手动切至 1080p 后恢复自动 2160p。三终点为 218.36 秒，零中途等待，丢 1 帧，Worker 往返 P95 为 9.8 ms。
P6 four-rendition H.264: The second comparison failed after the first playback run. Earlier diagnostics only identified the caller, leaving the exact assertion unknown. The rerun after counter correction authenticated all 350 units across five tracks. With 1 MiB slices Chrome 159 automatically rendered 2160→1080→720→360→720→1080→2160, switched manually to 1080p and returned to automatic 2160p. All three endpoints reached 218.36 s with no midstream waits, one dropped frame and a Worker round-trip P95 of 9.8 ms.

156 个授权范围共 208232041 字节，去重后 194515693 字节。按 256 KiB、1 MiB、4 MiB 顺序列出，冷回放分别回源 753、194、55 次，读取 196979571、203008883、225395356 字节，额外读取 1.27%、4.37%、15.88%。1 MiB 实播结束快照与同尺寸回放一致。三组换签均无新增媒体回源，临时桶已删除。
The 156 authorized ranges totaled 208232041 bytes, covering 194515693 distinct bytes. For 256 KiB, 1 MiB and 4 MiB respectively, cold replay fetched 196979571, 203008883 and 225395356 bytes in 753, 194 and 55 reads, adding 1.27%, 4.37% and 15.88% overhead. The 1 MiB playback snapshot matched the corresponding replay. All three rotated signatures added zero media reads. The temporary bucket was deleted.

P5 长测：H.264 原高密文 1080p、2160p 分别为 4871606934、15436017846 字节，每档三轨各 6756 个单元全部认证。Chrome 159 分别定位 9、11 次，在 4 GiB（片 1984）及 4/8/12 GiB（片 626、1252、1878）暂停续期。媒体均返回 `206`，最大误差 40 ms，三终点均为 7202.36 秒。1 MiB 实播结束快照分别为 82 次、85657671 字节和 250 次、261826151 字节。临时桶已删除。
P5 long run: H.264 source-height ciphertext measured 4871606934 and 15436017846 bytes at 1080p and 2160p. Each run authenticated all 6756 units across three tracks. Chrome 159 passed 9 and 11 seeks with paused renewals at 4 GiB (fragment 1984) and 4/8/12 GiB (fragments 626, 1252 and 1878) respectively. Media returned `206`, maximum error was 40 ms and all three endpoints reached 7202.36 s. The 1 MiB playback snapshots recorded 82 reads totaling 85657671 bytes and 250 reads totaling 261826151 bytes respectively. The temporary bucket was deleted.

P6 长片拖动，按 256 KiB、1 MiB、4 MiB 列出：1080p 的 173 个范围去重后为 65492100 字节，回源 272、87、38 次，载荷 70977607、90900551、153815111 字节；4K 的 208 个范围去重后为 238948365 字节，回源 937、256、82 次，载荷 245311079、268117607、337323623 字节。4K 顺序样本为 68866059 字节，回源 264、67、18 次，载荷 69206016、70254592、75497472 字节。换签重读均无新增媒体回源。建议混合负载先测 1 MiB，频繁拖动且流量敏感时先测 256 KiB，按实际请求和流量单价复核。未修改 SDK 默认值。
P6 long-form seeks, ordered by 256 KiB, 1 MiB and 4 MiB: the 173 ranges at 1080p covered 65492100 distinct bytes and fetched 70977607, 90900551 and 153815111 bytes in 272, 87 and 38 reads. The 208 ranges at 4K covered 238948365 distinct bytes and fetched 245311079, 268117607 and 337323623 bytes in 937, 256 and 82 reads. The 68866059-byte 4K sequential sample fetched 69206016, 70254592 and 75497472 bytes in 264, 67 and 18 reads. Rotating signatures added no media reads. Start evaluation at 1 MiB for mixed traffic or 256 KiB for frequent seeks with high bandwidth costs. Check actual request and transfer prices. SDK defaults remain unchanged.

### P7～P9. 播放恢复与版本保留的调用方边界
### P7–P9. Caller responsibilities for playback recovery and version retention

运行 `npm --prefix player run test:ump-cdn-lifecycle`，依赖同 P1。仅[测试调用方](../../player/test/ump-cdn.mjs)与[临时源站](../../player/test/ump-cdn-origin.mjs)模拟签发、故障与退役。PHP-FFMpeg 不管理发布指针、缓存策略、对象保留期或远端清理。
Run `npm --prefix player run test:ump-cdn-lifecycle` with the P1 prerequisites. Only the [test caller](../../player/test/ump-cdn.mjs) and [disposable origin](../../player/test/ump-cdn-origin.mjs) simulate issuance, outages and retirement. PHP-FFMpeg does not manage publication pointers, cache policies, object retention periods or remote cleanup.

P7：播放器授权仍有效时，延迟第二个视频片的真实请求至媒体 URL 过期。20 秒超时反例中已收到五次 `403`，hls.js 仍在重试。保留 1.7.3 默认行为后，Chrome 159 在三种切片下均收到七次 `403`，随后一次 `fragLoadError` 终止代次。测试调用方从 `timeupdate` 保存约 3.11 秒的位置，取得同版本新授权，调用 `replace()` 并恢复播放，第二代到达 10.36 秒。次数受加载策略影响。正常使用应在最早的 URL 或授权期限前调用 `renew()`；致命错误后需重新挂载。仅凭 `403` 不能断定过期，是否允许重签由调用方决定。
P7: While the playback grant remains valid, defer the actual second video fragment request until the media URL expires. A 20 s timeout caught hls.js still retrying after five `403` responses. With 1.7.3 defaults Chrome 159 received seven `403` responses at each slice size, then one `fragLoadError` ended the generation. The test caller saved about 3.11 s via `timeupdate`, obtained a fresh grant for the same release and called `replace()` before resuming. Generation two reached 10.36 s. Counts depend on load policy. Normally call `renew()` before the earliest URL or grant deadline; fatal teardown requires reattachment. A `403` alone does not establish expiry. The caller decides whether to reauthorize.

P8：授权服务保持可用，媒体源站故障时冷请求返回 `503`。恢复后重新填充，第二次故障期间未过期切片仍命中，超过两秒缓存期限后返回 `503`。恢复后八个并发请求均取得正确字节，随后命中。最初假设过期刷新只回源一次，实际观察到两次；后续 16、64、256 KiB 样本分别观察到 5、8、8 次。冷缓存锁未保证过期刷新合并，次数受调度影响。未启用过期对象兜底。
P8: Authorization remains available. A cold request returns `503` during a media origin outage. After refill, the fresh slice remains a hit during the next outage and returns `503` after its two-second TTL. All eight concurrent requests receive correct bytes after recovery, followed by a hit. An initial expectation of one expired refresh failed with two reads; subsequent 16, 64 and 256 KiB trials observed 5, 8 and 8 reads. Cold cache locking did not guarantee coalescing expired refreshes. Counts depend on scheduling. Stale fallback was disabled.

P9：两份独立发布 A、B 经播放器切换和回退。保留期内两版同名音轨的 ETag 与字节分别校验。随后移除临时源站 A 的内存映射；A 的既有和新签名请求均在读取缓存前被拒，B 仍命中，无新增媒体回源。调用方应保留旧版清单、描述、密钥引用和对象直至播放授权及回退窗口结束，再按自身策略退役与清理。该测试未删除真实存储对象，未验证跨节点清除，已交付的字节无法收回。
P9: Playback switches between independent releases A and B and rolls back. During retention, the same audio track name is checked against each release's ETag and bytes. Removing A from the temporary origin's in-memory mapping then denies both existing and newly signed A requests before cache access. B remains a hit with no additional media reads. The caller should retain prior playlists, descriptors, key references and objects through playback grants and rollback windows, then retire and clean up under its own policy. The test does not delete real storage objects or verify distributed purges. Delivered bytes cannot be recalled.

### P10. HTTP 交付验收边界
### P10. HTTP delivery acceptance boundary

P 阶段以[实验入口交付清单](../../player/README.md#experimental-http-delivery-checklist)收尾。调用方先核对媒体和描述回执，再将同一不可变版本的索引、描述修订、对象强 ETag 和清单地址组成可信授权。清单中的地址变化后重算文本摘要。播放器按完整 URL 匹配，缓存层仅在授权后按不可变对象及切片复用密文。V2 根入口的请求选项与实验入口分开。
Phase P closes with the [experimental delivery checklist](../../player/README.md#experimental-http-delivery-checklist). The caller checks media and descriptor receipts before assembling a trusted grant from the same immutable release's index, descriptor revision, strong object ETags and playlist locations. Recompute text digests after changing embedded URLs. Playback matches full URLs; the cache reuses ciphertext by immutable object and slice only after authorization. V2 root request options remain separate from the experimental entry.

验收时分别检查[加载器](../../player/src/ump-loaders.js)的有界 `206`、整对象 `200`、跨域响应头和 `416` 终止，以及[会话](../../player/src/ump-session.js)的密钥和描述长度、过期与销毁。P1～P9 是本地集成证据。切片大小、真实发布切换、授权服务、跨节点失效、移动设备和对象清理留给部署方验收，E 审批仍未完成。
Check the [loaders](../../player/src/ump-loaders.js) for bounded `206`, whole-object `200`, cross-origin headers and termination on `416`, and the [session](../../player/src/ump-session.js) for key and descriptor lengths, expiry and disposal. P1–P9 provide local integration evidence. Deployment owners must validate slice sizing, real publication switches, authorization services, distributed invalidation, mobile devices and object cleanup. E approval remains open.

### Q1. 独立评审准备与功能基线
### Q1. Independent review preparation and functional baseline

范围：以 `81130239` 的冻结 V2 为兼容基线。Q1 核对本地工作副本 `8778c1fa` 的 PHP、JS、Worker 与安装包行为。评审前须指定不可变候选提交、工具版本及向量版本；工作副本记录仅用于定位本轮实测。以下命令从 PHP-FFMpeg 根目录运行。
Scope: frozen V2 at `81130239` is the compatibility baseline. Q1 checks PHP, JS, Worker and installed package behavior in local working copy `8778c1fa`. Identify an immutable candidate commit, tool versions and vector versions before independent review. The working copy identifies this local run only. Run the following from the PHP-FFMpeg repository root.

```sh
vendor/bin/phpunit --no-progress --filter 'CtrHmacV2Test|UnifiedMediaProtectionTest'
npm --prefix player run test:vod-sdk
npm --prefix player run test:ump-protection
npm --prefix player run test:ump-contract
npm --prefix player run test:ump-protected
npm --prefix player run test:ump-package
```

专项 PHPUnit 14 项、145 个断言通过。四布局及两种 init 放置共核对 134 个明文对象。[互操作测试](../../player/test/ump-protection.mjs)与[描述契约](../../player/test/ump-meta-contract.mjs)通过，三种长片模拟各检查 20259 个单元。[离线安装包](../../player/test/ump-package.mjs)验证根入口隔离、实验 Worker 加载、续期恢复手选档位和音轨。仅记录功能正确性与兼容性。
Focused PHPUnit passed 14 tests and 145 assertions. Four layouts and two init placements covered 134 clear objects. [Interoperability](../../player/test/ump-protection.mjs) and [descriptor contracts](../../player/test/ump-meta-contract.mjs) passed with 20259 units checked in each of three long-form simulations. The [offline package](../../player/test/ump-package.mjs) verified root entry isolation, experimental Worker loading and restoration of manual level and audio selection on renewal. This records functional correctness and compatibility only.

待独立签署：按第 5 节 C 项记录候选版本、评审人、日期、范围、结论和未决事项；部署方另行确认授权新鲜度、轮换、恢复与资源限额。独立结论缺失时，C 项保持未勾选，禁止注册实验标识、冻结新协议或发布。记录中不得包含生产密钥、签名地址或原始日志。
Independent sign-off pending: record the candidate, reviewer, date, scope, decision and open items under section 5 item C. Deployment owners separately confirm grant freshness, rotation, recovery and resource limits. Without an independent decision, leave C unchecked and do not register the experimental identifier, freeze a new protocol or release it. Exclude production keys, signed URLs and raw logs from the record.

### Q2～Q5. 接口、密钥生命周期、资源与互操作
### Q2–Q5. Interfaces, key lifecycle, resources and interoperability

Q2：从仓库根运行 `npm --prefix player run build` 和 `tsc -p player/test/tsconfig.ump.json`。TypeScript 5.9.3 [消费者样例](../../player/test/ump-api.ts)通过包导出检查两种入口、默认 Worker 地址可省略及未知修订的类型拒绝。父工作区 WebCodecs 全局声明与内置 DOM 冲突，专用配置仅关闭环境类型自动引入，保留严格声明检查。[PHP 测试](../../tests/FFMpeg/Unit/Format/Hls/VodTest.php)覆盖未知修订在交付前拒绝、显式取消和编码失败释放密钥引用。
Q2: From the repository root run `npm --prefix player run build` and `tsc -p player/test/tsconfig.ump.json`. The TypeScript 5.9.3 [consumer fixture](../../player/test/ump-api.ts) checks both package exports, optional Worker location and rejection of unknown revisions. Parent workspace WebCodecs globals conflicted with the built-in DOM declarations. The dedicated configuration disables ambient type auto-inclusion while retaining strict declaration checks. [PHP tests](../../tests/FFMpeg/Unit/Format/Hls/VodTest.php) cover rejection of unknown revisions before delivery and key reference release on cancellation and encoder failure.

Q3：[KeyMaterial](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/KeyMaterial.php) 的构造参数在 PHP 8.2 起使用 `SensitiveParameter`，PHP 8.5.13 开启异常参数记录时实测已脱敏。旧版 PHP 不提供此保护。调用方不得记录密钥、授权或签名 URL，也不应导出对象内部状态。[会话](../../player/src/ump-session.js)逐块复制密钥后清空已读块；32 字节缓冲成功转移后主线程视图分离，失败关闭时清空仍持有的缓冲。释放引用或终止 Worker 无法保证擦除运行时及系统副本。
Q3: The [KeyMaterial](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/KeyMaterial.php) constructor uses `SensitiveParameter` on PHP 8.2 and later. Redaction was verified with trace arguments enabled on PHP 8.5.13. Earlier PHP versions lack this protection. Callers must avoid logging keys, grants and signed URLs or exporting internal state. The [session](../../player/src/ump-session.js) clears key chunks after copying. Successful transfer detaches the main thread's 32-byte view; closure on failure clears the buffer if still owned. Releasing references or terminating a Worker cannot guarantee erasure of runtime or system copies.

Q4：[加载器](../../player/src/ump-loaders.js)在请求前按 Worker 既有限额检查声明长度，init 1 MiB、媒体片 64 MiB，边界接受、超一字节拒绝。该检查不限制网络层超量响应或并发总内存。[会话测试](../../player/test/ump-session.mjs)覆盖分块取钥、短响应、描述超限、转移失败、乱序完成、过期、异常和重复销毁。每次关闭终止一次 Worker，取消请求并拒绝待处理任务。
Q4: Before loading, the [Loader](../../player/src/ump-loaders.js) applies existing Worker limits to declared lengths, accepting 1 MiB for init and 64 MiB for media and rejecting one extra byte. This does not bound oversized network responses or aggregate concurrent memory. [Session tests](../../player/test/ump-session.mjs) cover chunked key reads, short responses, oversized descriptors, failed transfer, out-of-order completion, expiry, errors and repeated disposal. Closure terminates the Worker once, aborts requests and rejects pending tasks.

Q5：复跑 Q1 命令中的 `test:ump-protection`、`test:ump-contract`、`test:ump-package` 及 `npm --prefix player run test:v2-worker`。[新增对照](../../player/test/ump-protection.mjs)逐字节核对 PHP 输出的修订 2 紧凑载荷及 JS 读回，覆盖融合 init、起始序号 65536 和布尔 KV。固定的是描述内部布局；加密封装仍使用随机 nonce。原 UMP 修订 1 与冻结 V2 向量保持不变。独立审批仍待完成。
Q5: Repeat Q1's `test:ump-protection`, `test:ump-contract`, `test:ump-package` and run `npm --prefix player run test:v2-worker`. The [new comparison](../../player/test/ump-protection.mjs) checks PHP revision 2 compact payload bytes and JS readback for joined init, starting sequence 65536 and boolean custom data. Only the inner descriptor layout is fixed; the encrypted envelope still uses a random nonce. Existing UMP revision 1 and frozen V2 vectors remain unchanged. Independent approval is pending.

### Q6. 独立评审材料与验收证据
### Q6. Independent review material and acceptance evidence

可复验入口为[评审复验脚本](../../doc/evidence/vod-review.mjs)。它从 `PHP-FFMpeg/` 根按固定顺序检查 PHP 专项 PHPUnit、文档索引、hls.js 锁定版本、V2 固定向量、播放器构建、TypeScript 声明、V2 Loader/Worker、VOD 索引、UMP 契约与保护、Chrome 实播、网络异常和离线安装包。脚本只输出版本、受控输入 SHA-256 与结果，不保存媒体、密钥、授权、签名 URL 或原始日志。
The [review replay script](../../doc/evidence/vod-review.mjs) is the reproducible entry point. From `PHP-FFMpeg/` it checks focused PHPUnit, documentation indexes, the locked hls.js version, the V2 fixed vector, player build, TypeScript declarations, V2 Loader/Worker, VOD index, UMP contracts and protection, Chrome playback, network faults and offline installation in a fixed order. It outputs only versions, controlled input SHA-256 values and results; it does not store media, keys, grants, signed URLs or raw logs.

Q6 当前基线为父提交 `81130239caf51e9b862050cadf8dadbf5af78211` 与本地工作副本 `1a02b7a8dc88b223afee5ec2a710fd5735726e9c`。工作副本不是发行候选。已核对 PHP 8.5.13、PHPUnit 10.5.67、Node 26.15.0、npm 11.21.3、FFmpeg/FFprobe 9.1、hls.js 1.7.3、TypeScript 5.9.3；锁文件摘要为 `c10267917523486ac18e273c58264b78704efc74da1f4ab301867146a57818f6`，V2 向量摘要为 `599aa788328f533de2148e193b08f09396378a7c97b3005f46ed61452e73e3ce`。
Q6 currently records parent `81130239caf51e9b862050cadf8dadbf5af78211` and local working copy `1a02b7a8dc88b223afee5ec2a710fd5735726e9c`. The working copy is not a release candidate. Verified tools are PHP 8.5.13, PHPUnit 10.5.67, Node 26.15.0, npm 11.21.3, FFmpeg/FFprobe 9.1, hls.js 1.7.3 and TypeScript 5.9.3. The lockfile digest is `c10267917523486ac18e273c58264b78704efc74da1f4ab301867146a57818f6`; the V2 vector digest is `599aa788328f533de2148e193b08f09396378a7c97b3005f46ed61452e73e3ce`.

Q6 只证明当前本机工具链下的功能复现和证据可追踪性。它不构成密码学安全结论、标准合规结论、移动设备结论、真实 CDN 结论或发行授权。异常退出时脚本不会把子进程原始输出写入仓库；失败名称需由评审者在本地重新执行对应命令诊断。
Q6 proves functional replay and evidence traceability for the current local toolchain only. It is not a cryptographic security conclusion, standards-compliance conclusion, mobile-device result, production-CDN result or release authorization. The script does not write child-process raw output to the repository on failure; reviewers should rerun the named command locally for diagnosis.

### Q7. 独立评审与发行准入
### Q7. Independent review and release admission

Q7 尚未完成。[独立评审记录模板](../../doc/evidence/Q7-independent-review.md)列出候选提交、Q6 证据、必审范围、逐项问题、结论字段和签名栏。独立评审人必须针对实验保护格式、密钥派生与 nonce/tag 使用、认证绑定、描述解析、授权新鲜度、Worker 资源边界、错误路径和恢复语义给出书面范围、结论与未决事项。结论须引用不可变候选提交和 Q6 复验记录，由项目负责人确认适用范围。未完成前，C、D、E 保持未勾选，不注册实验标识、不冻结协议、不发布生产包。
Q7 is not complete. The [independent review record](../../doc/evidence/Q7-independent-review.md) lists the candidate commit, Q6 evidence, required scope, per-question decisions, conclusion fields and signatures. An independent reviewer must provide written scope, decision and open items for the experimental protection format, key derivation and nonce/tag use, authentication binding, descriptor parsing, grant freshness, Worker resource boundaries, error paths and recovery semantics. The decision must cite an immutable candidate commit and the Q6 replay record, with the project owner confirming its applicability. Until then, C, D and E remain unchecked; do not register the experimental identifier, freeze the protocol or publish a production package.

## 4. 浏览器与兼容性
## 4. Browser and compatibility

候选 `await preparePlayback(grant, { signal, requestOptions })` 返回 `entryUrl`、`hlsConfig`、只读 `custom`、错误订阅和幂等 `destroy()`。先核对可信授权、格式、修订、版本、期限和来源，再并行取一次密钥与描述。首选轨道已知时可并行预取已授权清单；不确定时仅预取主清单。每次重新授权建立新代次，丢弃旧回调，销毁时中止请求并终止 Worker。
Candidate `await preparePlayback(grant, { signal, requestOptions })` returns `entryUrl`, `hlsConfig`, read-only `custom`, error subscription and idempotent `destroy()`. Check trusted grant, profile, revision, release, expiry and origins before fetching the key and descriptor once in parallel. Prefetch authorized playlists when preferences are known, otherwise only the master. Reauthorization starts a fresh generation. Drop stale callbacks and abort requests and terminate the worker on disposal.

`pLoader` 在解析前检查清单关联；`fLoader` 包装默认加载器，保留原生 Range、ABR、取消及错误，关闭渐进交付。验证请求对应的对象、206、范围、总长、编码与强 ETag；统一 Worker 完整验证 init 或逻辑片前，成功和进度回调均不得释放明文。切轨、拖动、切档和续读不追加逐片元数据请求。格式错配、认证失败和版本变化终止当前代次，网络瞬断仅在同一可信版本内有界重试。
`pLoader` checks playlist association before parsing. `fLoader` wraps the default loader, preserving native Range, ABR, cancellation and errors with progressive delivery off. Validate object, 206, range, total size, encoding and strong ETag. Neither success nor progress callbacks may expose plaintext before the shared worker verifies a whole init or logical segment. Switching, seeking and resuming add no per-segment metadata requests. Format mismatch, failed authentication and release changes terminate the generation. Bound transient network retries to the same trusted release.

保留 [V2 封装器](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php)所有入口、返回值及默认行为和[旧播放入口](../../player/src/playback-session.js)。旧客户端只获授权的 V2。新客户端明确选择 V2 或已批准新格式，未知格式取钥前拒绝。新密文无法由通用 HLS 播放器直接播放。回退由服务端重新签发旧版本授权，保留在途旧对象；禁止客户端自动降级或就地改写。
Preserve all [V2 packager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) entry points, results and defaults and the [legacy playback entry](../../player/src/playback-session.js). Legacy clients receive only authorized V2. New clients select explicit V2 or an approved new profile and reject unknown profiles before key retrieval. Generic HLS players cannot play the new ciphertext directly. Roll back by issuing a new grant for the prior release and retaining in-flight objects. No client downgrade or in-place rewrite.

仅对限定范围请求强制 206，返回 200 立即拒绝。显式整对象请求可接受 200，前提是可信映射确认它只包含本次请求的完整单元且长度一致，仍须通过认证。AAC 修正候选采用[播放器实验](../../player/test/ump-av-sync.mjs)的控制器配置方式，仅限验证过的版本。与调用方自定义控制器或 Loader 冲突时在启动前明确报错。原生输出的物理延迟仍需外部测量。
Require 206 for bounded requests and reject 200 immediately there. Explicit whole-object requests may accept 200 only when the trusted mapping identifies exactly the requested complete unit and the length matches. Authentication remains mandatory. The candidate AAC adapter uses the [playback experiment](../../player/test/ump-av-sync.mjs) controller configuration only on verified versions. Reject conflicting caller controllers or loaders before startup. Native physical output latency still requires external measurement.

候选调用示意：调用方持有 Hls 实例；结束时先使会话失效，再释放播放器。`untilDisposed` 代表宿主生命周期。等待媒体挂载后再加载可能命中预取缓存的清单。
Candidate usage: the caller owns Hls. Invalidate the session before releasing the player. `untilDisposed` represents host lifetime. Wait for attachment before loading a potentially prefetched playlist.

```js
const session = await preparePlayback(grant, { signal, requestOptions });
let hls;
try {
  hls = new Hls(session.hlsConfig);
  hls.once(Hls.Events.MEDIA_ATTACHED, () => hls.loadSource(session.entryUrl));
  hls.attachMedia(media);
  await untilDisposed(signal);
} finally {
  session.destroy();
  hls?.destroy();
}
```

## 5. 分阶段交付与审批清单
## 5. Delivery stages and approval checklist

以下勾选框跟踪验收。五阶段施工已获批准，独立安全评审、真实环境准入、协议冻结和发布仍单独核实。每阶段保留旧入口回归、PHPUnit、真实 FFmpeg、对应浏览器用例及双语文档；失败时停在当前阶段，保持 V2 可用。
Checkboxes track acceptance. All five stages are authorized for implementation. Independent security review, environment access, protocol freeze and release remain separate checks. Each stage retains legacy regression tests, PHPUnit, real FFmpeg, applicable browser tests and bilingual documentation. Stop at the failing stage with V2 available.

当前 A/B 可用入口为 [VodPackager::openClear](../../src/FFMpeg/Format/Hls/Vod/VodPackager.php)。[完整调用](../../player/test/vod-sdk.php)使用本地封闭文件、整数起点和包跨度、最终清单时长数组及裁剪证据。`finish(0, true)` 核对回执后返回 `index` 和 `receipts`。§2 的对象化签名仍为候选。输入限受控单轨、零起点、连续且无重排的 fMP4。尚未验证通用编辑列表。
The current A/B entry is [VodPackager::openClear](../../src/FFMpeg/Format/Hls/Vod/VodPackager.php). The [complete example](../../player/test/vod-sdk.php) uses closed local files, integer starts and packet spans, final playlist duration arrays and trim evidence. `finish(0, true)` verifies receipts and returns `index` and `receipts`. The object-based signatures in §2 remain proposals. Input is limited to controlled, single-track, zero-based continuous fMP4 without reordering. General edit lists remain unverified.

可选的 [FragmentedMp4Encoder::run](../../src/FFMpeg/Format/Hls/Vod/FragmentedMp4Encoder.php) 在 POSIX 上直接启动单轨 FFmpeg。调用方提供可信输入与编码参数（不含输出）、预期的逐片包跨度和起始序号。入口控制 `pipe:1`，只接收 32 位显式长度的 `ftyp + moov` 和连续的 `moof + mdat`。分片由关键帧决定。每片沿用会话的 FFprobe 校验。成功返回要求输出完整、无多余数据、编码器正常退出。调用方再提交真实的 `finishTrack` 汇总并在所有轨道完成后调用 `finish`。
Optional [FragmentedMp4Encoder::run](../../src/FFMpeg/Format/Hls/Vod/FragmentedMp4Encoder.php) launches single-track FFmpeg directly on POSIX. The caller supplies trusted input and codec arguments without outputs, expected packet spans per fragment and the initial sequence. The runner owns `pipe:1` and accepts only `ftyp + moov` followed by `moof + mdat` pairs with explicit 32-bit sizes. Keyframes determine fragmentation. Each unit passes the session's FFprobe checks. Success requires complete output, no trailing bytes and a clean process exit. The caller then supplies the actual `finishTrack` summary and calls `finish` after all tracks complete.

对于零起点、连续、无重排且无需裁剪的视频，可以调用 `$encoder->runVideo($session, 'v', $arguments, expectedTicks: 45568, firstSequence: 70000)`。预期总时长使用轨道时基的整数刻度，此例为 12800 时基下的 3.56 秒。入口读取到完整分片边界的 EOF，复用 [FragmentProbe::check](../../src/FFMpeg/Format/Hls/Vod/FragmentProbe.php) 校验首包与累计起点、每包 PTS/DTS、正整数时长及安全整数上限。每个单元仍调用一次 FFprobe，无额外探测。编码器正常退出且总时长完全匹配后自动完成该轨，调用方只需在所有轨道完成后调用 `finish`。AAC 仍需显式提供裁剪证据。
For continuous, zero-based video without reordering or trimming, call `$encoder->runVideo($session, 'v', $arguments, expectedTicks: 45568, firstSequence: 70000)`. Supply the expected total duration in integer track ticks, here 3.56 seconds at timescale 12800. The runner reads to EOF at a complete fragment boundary and reuses [FragmentProbe::check](../../src/FFMpeg/Format/Hls/Vod/FragmentProbe.php) to check the first packet against the cumulative start, every PTS/DTS, positive integer durations and the safe integer limit. Each unit still invokes FFprobe once without a second probe. Clean exit and an exact total duration match finish the track automatically. The caller invokes `finish` once all tracks are complete. AAC still requires explicit trim evidence.

实测手动与自动路径在两次背压后产生相同的完整索引、长度和 SHA-256 回执。25 FPS、GOP 80 的两片跨度为 40960 和 4608（时基 12800）；30000/1001 FPS、GOP 60 为 60060 和 11011（时基 30000）。总长相差一个刻度、完整首片后提前正常退出、截断 `mdat`、残缺盒头或重复尾片均中止会话，不返回发布结果。
After two backpressure events, manual and automatic paths produced identical complete indexes, lengths and SHA-256 receipts. Spans were 40960 and 4608 at 25 FPS, GOP 80 (timescale 12800), and 60060 and 11011 at 30000/1001 FPS, GOP 60 (timescale 30000). A one-tick total mismatch, clean early exit after the first complete fragment, truncated `mdat`, partial box header or repeated tail aborted the session without a release result.

内部 [Fmp4Timeline](../../src/FFMpeg/Format/Hls/Vod/Fmp4Timeline.php) 仅用于差异对照。它从单轨 init 读取轨道编号、样本入口和时基，核对 `trex`，要求 `tfhd` 显式给出默认时长、大小和标志。每片仅接受一个 `traf` 和一个 `trun`，按 `tfdt` 校验连续起点，核对数据偏移和样本总长度与 `mdat` 的对应关系。限 32 位显式盒长、1 MiB init、64 MiB 分片和每片 65536 个样本。允许没有编辑列表或单个零起点、零时长、单位速率的占位编辑。实测拒绝非零编辑起点、带合成时间偏移的 B 帧样本及 12 项结构异常。
Internal [Fmp4Timeline](../../src/FFMpeg/Format/Hls/Vod/Fmp4Timeline.php) is for differential checks only. It reads track ID, sample entry and timescale from a single-track init, checks `trex` and requires explicit default duration, size and flags in `tfhd`. Each fragment must have one `traf` and one `trun`, a continuous `tfdt` start, and a data offset and aggregate sample size matching `mdat`. Limits are explicit 32-bit box sizes, 1 MiB init, 64 MiB fragments and 65536 samples per fragment. Edits must be absent or a single zero-origin, zero-duration, unit-rate placeholder. Tests rejected a nonzero edit origin, B frames with composition offsets and 12 structural inconsistencies.

在 `player` 运行 `npm run test:vod-timeline`。[逐包对照](../../player/test/vod-timeline.php)覆盖 H.264、HEVC 和 48/44.1 kHz AAC 共六轨、26 片、2199 包。样本入口、时基、片起点和跨度，以及每包 DTS、PTS、时长、大小和同步标志均一致。三次本机开发测量中 PHP 解析共 2.875～3.633 ms，逐片 FFprobe 共 733.472～805.632 ms。均排除文件读取；PHP 包含六次 init 解析，FFprobe 包含逐片启动、输入传输及 JSON 解码。此计时仅覆盖提取步骤。容器字段无法验证实际编码内容，默认封装仍逐单元使用 FFprobe。
Run `npm run test:vod-timeline` in `player`. The [packet comparison](../../player/test/vod-timeline.php) covered six tracks, 26 fragments and 2199 packets across H.264, HEVC and 48/44.1 kHz AAC. Sample entries, timescales, fragment starts and spans, and each packet's DTS, PTS, duration, size and sync flag matched. Across three local development runs PHP parsing totaled 2.875 to 3.633 ms and per-fragment FFprobe totaled 733.472 to 805.632 ms. Both exclude file reads; PHP includes six init parses and FFprobe includes process startup per fragment, input transfer and JSON decoding. Timings cover extraction alone. Container fields cannot validate the encoded payload, so default packaging retains FFprobe for every unit.

上述拒绝 B 帧为首轮行为。第二轮仅扩展内部 `Fmp4Timeline::inspect`，按 `trun` v0 无符号或 v1 有符号偏移计算 `PTS = DTS + offset`，保留解码顺序和未经编辑的容器时间。限定受控闭合 GOP、片内固定帧时长、首个同步样本最先呈现。逐帧校验呈现位置唯一、对齐且不越界。调用方逐片传入前片的 `presentationEndTicks` 核对下一片的 `presentationStartTicks`。未知版本、重复位置、错位、越界及跨片偏差一个刻度均拒绝。默认封装及 `runVideo` 仍不接受重排。
The B-frame rejection above describes the first pass. The second pass extends only internal `Fmp4Timeline::inspect`, computing `PTS = DTS + offset` with unsigned `trun` v0 or signed v1 offsets while retaining decode order and unedited container timestamps. It assumes controlled closed GOPs, constant frame duration within each fragment and the first sync sample presenting first. Each presentation slot must be unique, aligned and in range. The caller passes the preceding `presentationEndTicks` to check the next `presentationStartTicks`. Unknown versions, duplicate slots, misalignment, out-of-range slots and a one-tick boundary mismatch were rejected. Default packaging and `runVideo` still reject reordering.

同一命令用 H.264、HEVC 分别交叉验证 25 FPS（时基 12800、GOP 80）和 30000/1001 FPS（时基 30000、GOP 60）及两种偏移格式，共八组、24 片、1192 帧，每组尾片九帧。v0 原始呈现区间分别为 `[1024,87552)` 和 `[2002,131131)`，与 FFprobe 一致。v1 分别为 `[0,86528)` 和 `[0,129129)`；本机 FFprobe 9.1 整轨报告的 PTS 比容器值晚一帧（H.264）或两帧（HEVC）。测试仅用首包测得的一个差值核对全轨 PTS，逐包直接核对 DTS、时长、大小和同步标志。差值不写入媒体或播放器，尚未验证 B 帧实播与音画同步。
The same command crossed H.264 and HEVC with 25 FPS (timescale 12800, GOP 80), 30000/1001 FPS (timescale 30000, GOP 60) and both offset formats: eight cases, 24 fragments and 1192 frames, with nine frames in each tail. Raw v0 intervals were `[1024,87552)` and `[2002,131131)` respectively, matching FFprobe. For v1 they were `[0,86528)` and `[0,129129)`; local FFprobe 9.1 reported PTS one frame later for H.264 or two frames later for HEVC across each stream. The test uses one difference measured on the first packet to check all PTS and compares DTS, duration, size and sync flags directly per packet. No adjustment is applied to media or players. B-frame playback and A/V synchronization remain unverified.

第三轮内部 `Fmp4Timeline::presentation` 通过 [EditWindow](../../src/FFMpeg/Format/Hls/Vod/EditWindow.php) 映射原始区间。支持 `elst` v0/v1、一个单位速率媒体编辑和可选前置空编辑。`media_time` 使用轨道刻度，编辑时长由电影时基约分后精确换算，零时长媒体编辑需外部有效时长。空编辑保留播放延迟。视频以首帧原始 PTS 为原点，AAC 需独立 priming 证据；非占位编辑必须与原点吻合，只扣一次。拒绝非整数换算、冲突证据、不连续区间及整片裁掉的情况。该范围不涵盖任意剪辑、变速或多段拼接。
In the third pass, internal `Fmp4Timeline::presentation` maps raw intervals through [EditWindow](../../src/FFMpeg/Format/Hls/Vod/EditWindow.php). It supports `elst` v0/v1 with one unit-rate media edit and an optional leading empty edit. `media_time` uses track ticks; edit durations are converted exactly from movie ticks using a reduced ratio. A zero-duration media edit requires an external valid duration. Empty edits preserve playback delay. Video uses the first raw PTS as origin; AAC requires independent priming evidence. Non-placeholder edits must agree with that origin, applied once. Inexact conversions, conflicting evidence, discontinuities and fully trimmed fragments are rejected. Arbitrary cuts, rate changes and splices are outside this scope.

`test:vod-timeline` 对照原六轨的逐片呈现起点、时长和尾部补齐，核对八组重排视频归一化后的片界。另用 `delay_moov` 生成六组两片样本，媒体编辑起点均为各轨 1024 刻度。H.264 和 HEVC 各测无延迟及 200 ms 空编辑，有效时长 45568/12800 秒，终点分别为 3.56 和 3.76 秒。48/44.1 kHz AAC 有效采样分别为 170880 和 156996，尾部补齐 128 和 700，终点均为 3.56 秒。仅核对索引时间，未更改正式封装、清单或播放器。
`test:vod-timeline` compares per-fragment presentation starts, durations and padding for the original six tracks and checks normalized boundaries for eight reordered video cases. Six further two-fragment `delay_moov` samples all have media edit origins of 1024 ticks in their respective tracks. H.264 and HEVC each cover zero delay and a 200 ms empty edit, with 45568/12800 seconds of content ending at 3.56 and 3.76 seconds respectively. AAC at 48/44.1 kHz has 170880 and 156996 valid samples and 128 and 700 padding samples respectively, both ending at 3.56 seconds. These checks cover index timing only; production packaging, playlists and players are unchanged.

第四轮通过 `new VodPackager(nativeTiming: true)` 显式选择原生时间线，适用于可信、不可变的单轨 FFmpeg 输出。`openClear` 和 `openExperimentalProtected` 均在接收端就绪后用 FFprobe 检查每轨 init 和首片属性，所有媒体片由 PHP 校验结构、时间与范围。后续片不再探测载荷、编码属性变化或实际关键帧。失败中止，不回退。默认仍逐单元调用 FFprobe 并拒绝重排。原生 `runVideo` 使用 `delay_moov`，实测两片视频含 init 共两次探测。手动 `run` 的 `empty_moov` 不变。
The fourth pass opts into native timing via `new VodPackager(nativeTiming: true)` for trusted immutable single-track FFmpeg output. After sink readiness, both `openClear` and `openExperimentalProtected` probe each init and first fragment's properties with FFprobe. PHP checks structure, timing and ranges for every fragment. Subsequent payloads, codec changes and actual keyframes are not probed. Failure aborts without fallback. The default still probes every unit and rejects reordering. Native `runVideo` uses `delay_moov`; a two-fragment video including init took two probes. Manual `run` retains `empty_moov`.

`MediaIndex` 修订 1 仍要求从零呈现。原生封装拒绝前置空编辑、缺少对应媒体编辑的非零视频首帧 PTS，以及已有非零编辑起点的 AAC（播放器仍负责裁剪）。本机默认 HLS B 帧样本带 80 ms 前置空编辑；实播样本编码使用 `-avoid_negative_ts disabled`。`test:vod-sdk` 对照四布局及两种 init 的 134 个对象，默认与原生输出索引和清单一致。`test:ump-bframes` 使用双档 H.264 和单档 HEVC，共享双 AAC；Chrome 159 密文实播切轨 0→1、拖动至 20/8/40 秒，H.264 宽度 320→640，各八个画面标记和十五个音频脉冲，音视频缓冲与播放终点均为 42.36 秒。
`MediaIndex` schema 1 still requires a zero presentation origin. Native packaging rejects leading empty edits, nonzero initial video PTS without a matching media edit and AAC already carrying a nonzero edit origin (the player still trims audio). The local default HLS B-frame fixture had an 80 ms leading empty edit; playback fixtures use `-avoid_negative_ts disabled` during encoding. `test:vod-sdk` compared 134 objects across four layouts and both init placements with identical default and native indexes and playlists. `test:ump-bframes` uses two H.264 renditions and one HEVC rendition sharing dual AAC. Chrome 159 protected playback switched audio 0→1 and sought to 20/8/40 seconds, with H.264 width 320→640. Each case recorded eight flashes and fifteen audio pulses; both buffers and playback ended at 42.36 seconds.

`test:vod-browsers` 首轮 Safari 明文 H.264 的播放和视频缓冲终点为 7.56 秒，音频仅 7.552 秒，少 384 个采样。复用[尾片适配器](../../player/src/vod-aac-tail.js)，明文加载后或密文认证后仅重建最后一片 AAC 的 MSE 副本，保留存储字节及范围。Chrome 159 和系统 Safari 使用 hls.js 1.7.3，各测 H.264、HEVC 明文与密文，八组均修正一次，三个终点均为 7.56 秒。明密文除 profile 外索引相等，清单一致。仅验证受控单 `traf`、默认 1024 采样、仅列大小的 AAC 布局；当时仅用于测试。自然结束不证明绝对音画同步或移动设备兼容性。
On the first `test:vod-browsers` run, Safari clear H.264 playback and video buffering ended at 7.56 seconds but audio ended at 7.552 seconds, short by 384 samples. The shared [tail adapter](../../player/src/vod-aac-tail.js) rebuilds only the last AAC fragment's MSE copy after clear loading or protected authentication, preserving stored bytes and ranges. Chrome 159 and system Safari with hls.js 1.7.3 each played clear and protected H.264 and HEVC. All eight cases applied one correction and reached 7.56 seconds at all three endpoints. Clear and protected indexes matched except for profile, with identical playlists. Coverage is limited to the controlled single-`traf`, default 1024-sample, size-only AAC layout; the adapter was then test-only. Natural completion does not establish absolute A/V sync or mobile compatibility.

第五轮将 [vodAacConfig](../../player/src/vod-aac.js) 加入播放器构建及类型声明，保留 `clearVodAacConfig`。调用方按一个稳定音频组的顺序提供可信参数，纯音频按 hls.js 档位顺序。按分片 `level` 查轨，要求有效时长相等。尾片加载器包装已有 `fLoader`，核对解码起点、补齐量和载荷长度。实验授权 `timing.tracks` 的顺序、各轨裁剪、尾片序号及 `audioOnly` 纳入续期校验。详见[用法与限制](../../player/README.md#separate-aac-lc-for-fmp4-vod)。
The fifth pass adds [vodAacConfig](../../player/src/vod-aac.js) to the player build and type declarations, retaining `clearVodAacConfig`. Supply trusted parameters in stable audio group order or hls.js level order for audio-only playback. Fragment `level` selects the timing; effective durations must match. The tail loader wraps the existing `fLoader` and checks decode start, padding and payload length. Experimental renewal checks `timing.tracks` order, per-track trim, final sequences and `audioOnly`. See [usage and limits](../../player/README.md#separate-aac-lc-for-fmp4-vod).

`test:vod-mixed-aac` 从 48 kHz（前导 1024，补齐 640）切到 44.1 kHz（前导 1280，含人工加入的 256 个静音采样，补齐 172）。Chrome 159、系统 Safari 各测 H.264 和 HEVC 明密文，八组均记录到 −21.333 和 −29.025 ms 的追加偏移，三个终点均为 7.56 秒。`test:vod-aac` 另测不同尾片序号、整包与部分裁剪、错误跨度、截断和上游失败。
`test:vod-mixed-aac` switches from 48 kHz (1024 leading samples, 640 padding) to 44.1 kHz (1280 leading samples including 256 injected silent samples, 172 padding). Chrome 159 and system Safari each played clear and protected H.264 and HEVC. All eight runs recorded append offsets of −21.333 and −29.025 ms and three endpoints of 7.56 seconds. `test:vod-aac` also covers different final sequences, whole and partial packet trimming, inconsistent spans, truncation and upstream failure.

单轨入口每次只暂存一个单元，写入前按盒长校验 `stagingBytes`，init 另限 1 MiB。`WOULD_BLOCK` 时保留同一文件，停止读取管道，等待一次有界的 `wait` 回调或短暂让出 CPU 后重试。取消和总超时在读取与重试之间检查，无法抢占同步探测、迭代器或接收端回调。此上限仅约束当前输入暂存文件的逻辑长度，不含管道、进程内存、接收端和其他并行运行。既有目录模式无此保证。
Single-track entry points stage one unit at a time, checking box lengths against `stagingBytes` before writing, with a further 1 MiB init cap. On `WOULD_BLOCK` they retain the same file, stop reading the pipe and retry after a bounded `wait` callback or short yield. Cancellation and total timeout checks between reads and retries cannot preempt synchronous probes, iterators or sink callbacks. The limit covers the logical length of the current input staging file only, excluding pipes, process memory, sinks and concurrent runs. The existing directory path has no such guarantee.

第六轮 [FragmentedMp4Encoder::runConcurrent](../../src/FFMpeg/Format/Hls/Vod/FragmentedMp4Encoder.php) 在 POSIX 上每轨独立启动一个 FFmpeg，最多 64 轨。`jobs` 按轨道 ID 给出可信 `arguments`、有效时长 `expectedTicks` 和可选 `firstSequence`。音轨须给出编码器 `primingSamples`，在参数中设置分片策略（测试用 `-frag_duration 3200000` 微秒）。各进程分别读取输入，不共享解码器。调用方负责源对齐、闭合 GOP、进程及线程预算。成功后轨道已收尾，由调用方调用 `finish(0, true)` 核对交付并决定发布。
In pass six, [FragmentedMp4Encoder::runConcurrent](../../src/FFMpeg/Format/Hls/Vod/FragmentedMp4Encoder.php) starts one FFmpeg process per track on POSIX, up to 64 tracks. Supply trusted `arguments`, effective `expectedTicks` and optional `firstSequence` in `jobs` keyed by track ID. Audio requires encoder `primingSamples` and a fragmentation policy in the arguments (`-frag_duration 3200000` microseconds in tests). Processes read inputs independently without a shared decoder. The caller manages source alignment, closed GOPs and process and thread budgets. Success finishes the tracks; the caller invokes `finish(0, true)` to verify delivery and decides publication.

每轮每条就绪管道最多读取 64 KiB，每轨至多一个暂存单元。写入前按声明盒长合计预留，超过共享 `stagingBytes` 立即中止，返回值为成功运行的预留峰值。任一轨道背压暂停全部读取，按原单元重试。所有进程正常退出且输出排空后才汇总。首测提前调用 `proc_close` 导致未读完的管道被关闭，现缓存退出状态并等候 EOF。测试用两个各声明 64 字节的盒触发 100 字节总限额，另验取消、超时及单进程失败后两个 PID 均已回收。
Each ready pipe reads at most 64 KiB per turn with at most one staged unit per track. Reserve declared box sizes before writing, abort immediately above the shared `stagingBytes` limit and return the peak reservation on success. Backpressure on any track pauses all reads and retries the same unit. Summaries require clean exit and drained output from every process. Early `proc_close` initially closed unread pipes; exit status is now cached until EOF. Two 64-byte box declarations exceeded a shared 100-byte budget in tests. Cancellation, timeout and one failed child also left neither PID running.

管道 AAC 以 `trun` 的实际包时长为准，要求总跨度精确等于有效采样与前导采样之和。短尾包已写入有效时长，`paddingSamples` 为零，播放器保留原尾片。两种探测模式均拒绝有效时长偏差一个采样。另用真实 H.264、HEVC 闭合 GOP 和独立 44.1 kHz AAC 验证明文并发、两次背压与回执。
Pipe AAC uses actual packet durations in `trun` and requires the total span to equal valid plus leading samples exactly. A short final packet already carries its effective duration, so `paddingSamples` is zero and the player retains the original tail. Both probe modes rejected a one-sample duration mismatch. Real closed-GOP H.264 and HEVC plus standalone 44.1 kHz AAC also verified concurrent clear delivery, two backpressure events and receipts.

[功能测试](../../tests/FFMpeg/Functional/FragmentedMp4EncoderTest.php)使用 25 FPS、GOP 80、12800 时基，验证两次背压后按序交付 3.2 秒和 0.36 秒两片。失败用例包括配额不足、取消、超时、等待失败、片数不符、启动参数错误，以及回放完整媒体后以状态 7 退出。失败时回收自有临时文件、终止并回收直接子进程、中止会话。此路径不管理外部进程树或存储服务。
[Functional tests](../../tests/FFMpeg/Functional/FragmentedMp4EncoderTest.php) use 25 FPS, GOP 80 and timescale 12800 to verify ordered delivery of 3.2 s and 0.36 s fragments after two backpressure events. Failure cases cover insufficient budget, cancellation, timeout, waiter failure, wrong fragment count, invalid startup arguments and exit status 7 after replaying complete media. Failure releases the owned temporary file, terminates and reaps the direct child and aborts the session. This path does not manage external process trees or storage services.

E 的[本地存储实验](../../player/test/ump-rustfs.mjs)在 macOS 使用 `rustfs-container` 的镜像启动独立 RustFS 1.0.4，使用随机凭据和临时桶。默认使用 tmpfs；`--large` 和高清模式使用随容器移除的匿名磁盘卷，须为本地源和 Docker 分块及对象分别预留空间。以下命令从仓库根执行。`--large`、`--hd`、`--resume` 和 `--faults` 不打开浏览器，`--hd-play`、`--hd-abr`、`--hd-drop` 和 `--soak` 仅用无头 Chrome，`--safari-hd` 和 `--safari-seek` 仅后台打开 Safari，其余模式需要 Chrome 和 Safari。厂商 SDK 仅供测试。
The [local storage experiment](../../player/test/ump-rustfs.mjs) starts isolated RustFS 1.0.4 from the image of `rustfs-container` on macOS with random credentials and a temporary bucket. It defaults to tmpfs. `--large` and HD modes use an anonymous disk volume removed with the container; reserve space for the local source and Docker parts and object separately. Run these commands at the repository root. `--large`, `--hd`, `--resume` and `--faults` skip browsers. `--hd-play`, `--hd-abr`, `--hd-drop` and `--soak` use headless Chrome only. `--safari-hd` and `--safari-seek` open Safari in the background only. Other modes require Chrome and Safari. The vendor SDK is test-only.

```sh
deps=$(mktemp -d)
npm install --prefix "$deps" --ignore-scripts @aws-sdk/client-s3@3.1195.0 @aws-sdk/s3-request-presigner@3.1195.0
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --live
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --resilience
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --pipes
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --large
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd --full
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-play
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-play --full
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-play --cdn
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-play --cdn --full
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-abr --cdn
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-abr
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-abr --hevc
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-drop
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-drop --hevc
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --resume
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --hd-resume --full
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --soak --full
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --safari-hd
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --safari-hd --hevc
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --safari-seek --full
NODE_PATH="$deps/node_modules" npm --prefix player run test:ump-rustfs -- --faults
```

`--hd` 使用[循环闭合 GOP 片源](../../player/test/vod-hd-source.mjs)和连续单声道 AAC，分别严格复用 1080p 和 2160p，默认 32.36 秒，追加 `--full` 为 7202.36 秒。每轨单文件、融合 init、修订 2，16 MiB 分块，最多两个待确认块。[测试调用方](../../player/test/ump-live.php)等待整对象回读计算的 SHA-256 回执。计时包含预检、加密、上传和回执，排除造源和第二轮读回。第二轮按 `meta.bin` 与索引逐单元核对映射、认证、解密、长度、盒类型及呈现时间线，跨越 4 GiB 整数倍的单元另取 `206` 核对字节。未逐帧解码或实播这些高清对象。
`--hd` strictly copies [repeated closed GOPs](../../player/test/vod-hd-source.mjs) and continuous mono AAC at 1080p and 2160p for 32.36 s by default or 7202.36 s with `--full`. It uses one file per track, joined init, revision 2, 16 MiB parts and at most two outstanding parts. The [test caller](../../player/test/ump-live.php) waits for SHA-256 receipts from full object readback. Timing includes preflight, protection, upload and receipts, excluding source generation and the second readback. Pass two checks each unit against `meta.bin` and the index for mapping, authentication, decryption, length, box type and presentation timing. Units crossing multiples of 4 GiB also get independent byte comparisons via `206`. These HD objects did not undergo frame decoding or playback.

首次长测的 2160p 视频上传 921 块后，PHP 等待完成回执时将空输入解析为 JSON，测试失败。此机 Node 为 PHP 标准输入提供套接字，默认超时 60 秒。独立缩时实验复现读取超时和 EOF 均返回 `false`，首轮无法区分。仅在高清测试中将套接字读取超时改为 600 秒，并分别报告超时和输入关闭。SDK 保持原有超时与回执校验。
In the first long run, after 921 video parts at 2160p, PHP parsed empty input as JSON while waiting for the completion receipt and the test failed. Node supplied a socket for PHP stdin with a 60 s default timeout on this host. A separate reduced-timeout test reproduced `false` for both timeout and EOF; the first run could not distinguish them. Only the HD fixture raises the socket read timeout to 600 s. The bridge now distinguishes timeout from closed input. SDK timeouts and receipt checks remain unchanged.

`--hd --full` 复测通过。按 1080p、2160p 顺序，视频密文分别为 4871606934/15436017846 字节，291/921 块，首块确认 3839/4209 ms，含回执交付耗时 81525/232864 ms，其中视频分块合并与完整回读耗时 20389/58804 ms。背压等待 292/921 次，暂存峰值 2192766/6886505 字节，PHP 分配峰值 55377920/74498048 字节。
The `--hd --full` rerun passed. For 1080p and 2160p respectively, encrypted video totaled 4871606934/15436017846 bytes in 291/921 parts. First confirmations took 3839/4209 ms and delivery with receipts took 81525/232864 ms, including 20389/58804 ms for video multipart completion and full readback. Backpressure caused 292/921 waits. Peak staging was 2192766/6886505 bytes and peak PHP allocation was 55377920/74498048 bytes.

每档 AAC 均为 63714737 字节、4 块，`meta.bin` 为 234356 字节，4504 个单元全部通过认证解密。1080p 跨 4 GiB、2160p 跨 4/8/12 GiB 的独立范围均与流式回读一致。确认无残留对象及未完成上传后删除临时桶。
Each run produced 63714737 AAC bytes in four parts and a 234356-byte `meta.bin`. All 4504 units per run authenticated and decrypted. Independent ranges crossing 4 GiB at 1080p and 4/8/12 GiB at 2160p matched the streamed readback. The temporary bucket was deleted after verifying no remaining objects or pending uploads.

`--hd-play` 在原高视频和 AAC 复用之外编码 360p，三轨共用一份描述。完整回读后，[浏览器定位测试](../../player/test/ump-hd-seek.mjs)通过预签名地址直读 RustFS，检查开头、跨 4 GiB 整数倍的片中点、六个固定种子位置及片尾。每次要求目标音视频片经过 `206` 和 Worker 认证，画面高度匹配、帧时间误差不超过 120 ms，并续播至少 0.2 秒。最后播至结束。这是抽样实播。
`--hd-play` adds a 360p encode alongside copied source-height video and AAC, sharing one descriptor across all three tracks. After full readback, the [browser seek test](../../player/test/ump-hd-seek.mjs) reads RustFS directly via presigned URLs at the opening, midpoints of fragments crossing multiples of 4 GiB, six seeded positions and the tail. Each seek requires authenticated `206` audio and video units through the Worker, matching frame height, frame time within 120 ms and at least 0.2 s of resumed playback. The last seek plays through the end. This samples playback.

L1：短测同时切档和定位曾超时，暂停后复现时目标为 15.435 秒，画面回调为 16.000 秒。底层插件对照组等目标档的 `FRAG_BUFFERED` 再定位，两组 32.36 秒短测各通过 8 个位置，最大误差 35.8 ms。
L1: Concurrent switching and seeking timed out in a short run. A paused reproduction targeted 15.435 s but the frame callback reported 16.000 s. The raw plugin baseline waits for `FRAG_BUFFERED` on the requested level before seeking and passed eight positions per 32.36 s fixture with a maximum error of 35.8 ms.

L1 长测：1080p、2160p 混合封装及回执分别耗时 359804、482899 ms，每组认证 6756 个单元，描述均为 351477 字节。Chrome 159 分别通过 9、11 个定位点，最大误差 40 ms，播放、时长及缓冲终点均为 7202.36 秒。1080p 跨 4 GiB 的片序号为 1984，呈现时间为 6350.4 秒；2160p 跨 4/8/12 GiB 的片序号为 626/1252/1878，呈现时间为 2004.8/4008/6011.2 秒。所有目标片均通过 `206` 交付。
L1 long run: mixed packaging and receipts took 359804 and 482899 ms at 1080p and 2160p respectively, with 6756 authenticated units and a 351477-byte descriptor per release. Chrome 159 passed 9 and 11 seeks with a maximum error of 40 ms. Playback, duration and buffered end all reached 7202.36 s. At 1080p the fragment crossing 4 GiB was sequence 1984, displayed at 6350.4 s. At 2160p the fragments crossing 4/8/12 GiB were sequences 626/1252/1878, displayed at 2004.8/4008/6011.2 s. All target fragments arrived via `206`.

L2：4K [控制器](../../player/src/ump-playback.js)复现时播放位置为 14.951919 秒，画面为 16.000 秒。hls.js 立即切档会清空视频缓冲，浏览器内部原因尚未确定。暂停手选档位期间跟踪最新拖动，目标片入缓冲时若仍暂停且位置未变，重新定位一次。播放、再次切档或代次结束时移除监听。此处理限于控制器。
L2: A 4K [controller](../../player/src/ump-playback.js) reproduction showed a 16.000 s frame at a playback position of 14.951919 s. Immediate hls.js switching flushes video buffers. The internal browser cause remains uncertain. During a paused manual switch the controller tracks the latest seek, reapplying it once when the target fragment is buffered if still paused at the same position. Playback, another level selection or generation teardown removes the listeners. This handling applies only to the controller.

L3：安装包 `--stress` 增加十组连续拖动，每组一秒内十次，期间切换音轨与档位，检查每组末次选择、画面高度及时间，误差上限 120 ms。[加载器测试](../../player/test/ump-loaders.mjs)阻塞旧解密，取消或销毁旧请求，新请求成功后才放行旧结果及迟到的错误、超时与网络成功回调。仅新请求交付。
L3: Installed `--stress` adds ten bursts of ten seeks each within one second, switching audio and video during each burst. It checks final selections, frame height and timestamp within 120 ms per burst. The [loader test](../../player/test/ump-loaders.mjs) blocks old decryption and aborts or destroys the old request. It releases that result and late error, timeout and network success callbacks after the new request succeeds. Only the new request delivers.

L4：第二轮使用公开控制器暂停时同时切档和定位，在每个跨界片中点续期，短片改在首个随机位置续期。更新取钥地址，沿用有效的媒体预签名地址，按授权代次检查目标视频片入缓冲、画面时间和高度、暂停状态及手选档位。此项未模拟存储签名过期。
L4: A second pass uses the public controller to switch and seek together while paused, renewing at each crossing fragment midpoint or at the first seeded position on short sources. It changes the key URL and retains valid signed media URLs. Checks cover target video buffering by generation, frame timestamp and height, paused state and manual level. Storage signature expiry is outside this test.

Chrome 159 两小时片源复测通过。1080p 定位 9 次，在跨 4 GiB 片续期一次；2160p 定位 11 次，在跨 4/8/12 GiB 片各续期一次。控制器最大帧时间误差均为 40 ms。
Chrome 159 passed the two-hour source rerun. At 1080p it sought nine times and renewed once on the fragment crossing 4 GiB. At 2160p it sought eleven times and renewed once at each of 4/8/12 GiB. Maximum controller frame timestamp error was 40 ms in both cases.

控制器修改后，两种分辨率各四轮短测通过，每轮八次定位、一次暂停续期，最大误差 35.8 ms。安装包百次快速拖动每组最长 232.4 ms，末次画面最大误差 40 ms。14 个网络场景及 630 代生命周期回归通过，末轮销毁后 UMP Worker 和页面 JS 监听器均为零。
After the controller change, four short runs per resolution passed eight seeks and one paused renewal each with a maximum error of 35.8 ms. Across 100 rapid installed-package seeks the longest burst took 232.4 ms and the maximum final frame error was 40 ms. All 14 network scenarios and 630 lifecycle generations passed with zero UMP Workers and page JS listeners after final disposal.

L5：[高清实播](../../player/test/ump-hd-play.mjs)分别使用 H.264 或 HEVC，严格复用 2160p 和独立 AAC，另编码 360p、720p、1080p，目标视频码率按分辨率递增为 0.7/2.5/5/16 Mbps，主清单采用实测带宽。Chrome 首轮 122.36 秒限速 30/8/3/1/5/12/30 Mbps，两种编码画面均为 2160→1080→720→360→1080，未通过恢复 4K 的断言。后续增加 60 Mbps 阶段，保留 hls.js 默认 EWMA，分别检查自动恢复和手选 1080p 后恢复自动模式。
L5: [HD playback](../../player/test/ump-hd-play.mjs) uses H.264 or HEVC, strictly copies 2160p and standalone AAC, and encodes 360p, 720p and 1080p. Ascending video targets are 0.7/2.5/5/16 Mbps. The master uses measured bandwidth. The first 122.36 s Chrome run at 30/8/3/1/5/12/30 Mbps rendered 2160→1080→720→360→1080 for both codecs, failing the 4K recovery assertion. Follow-up runs add a 60 Mbps stage, retain default hls.js EWMA and check automatic recovery separately from manual 1080p selection and returning to automatic mode.

174.36 秒复测固定在 147 秒锁档，仅按高度变化记录，未能验证手选状态。最终 218.36 秒样本同时记录高度与模式，首次指定 4K，自动降至 1080、720、360，再经 720、1080 回到 4K。H.264、HEVC 在 192、188.8 秒自动恢复 4K 后才手选 1080p，恢复自动后于 204.8、201.6 秒再次呈现 4K。两组均零中途等待、零报告丢帧，三终点一致，Worker P95 为 11.9、11.2 ms。
The 174.36 s rerun locked at 147 s and recorded height changes alone, failing to verify manual mode. The final 218.36 s fixture records height and mode, starts at a specified 4K, automatically descends through 1080 and 720 to 360, then returns through 720 and 1080 to 4K. H.264 and HEVC recovered 4K at 192 and 188.8 s before manual 1080p selection. After automatic mode resumed, 4K appeared again at 204.8 and 201.6 s. Both runs had zero mid-play waits, zero reported drops, matching endpoints and Worker P95 of 11.9 and 11.2 ms.

无头 Chrome `--hd-drop` 在 4 秒后从 30 降到 1 Mbps，24 秒后断网并拖到 45 秒，观察到媒体请求断网失败后恢复 30 Mbps。两种编码各触发一次紧急取消，12.8 秒呈现 360p，各一次等待、零丢帧，三终点均为 64.36 秒。
Headless Chrome `--hd-drop` drops from 30 to 1 Mbps after 4 s, goes offline after 24 s, seeks to 45 s and restores 30 Mbps after observing a disconnected media request. Both codecs triggered one emergency cancellation each and displayed 360p at 12.8 s, with one wait, zero drops and all three endpoints at 64.36 s.

L6：`--soak` 单档 4K 正常速度实播，要求全部单元通过 `206` 认证交付，每五秒采样页面与 Worker 独立堆、后备存储、Chrome 进程合计 RSS、累计 CPU 时间及播放位置两侧缓冲。后备存储包含其他数据，RSS 可能重复计算共享页，采样可能遗漏瞬时峰值。Worker 往返统计为发送解密请求至收到响应的 P50/P95/P99/最大值。32.36 秒 H.264 短测 809 帧、零丢帧、零中途等待，两处各六次堆采样。
L6: `--soak` plays a single 4K rendition at normal speed and requires all units to be authenticated via `206`. Five-second samples cover separate page and Worker heaps, backing storage, combined Chrome process RSS, cumulative CPU time and buffered spans around the playhead. Backing storage includes other data, RSS can double-count shared pages, and samples may miss transient peaks. Worker round trips measure decrypt request to response at P50/P95/P99/maximum. The 32.36 s H.264 smoke run reported 809 frames, zero drops, zero mid-play waits and six heap samples per isolate.

L6 完整 `--soak --full`：Chrome 159 单档 H.264 2160p，180059 帧、4504 个 `206` 单元，零丢帧、零中途等待，播放、时长、缓冲均到 7202.36 秒。Worker 往返 P50/P95/P99/最大值 4.30/7.70/8.60/10.90 ms。页面和 Worker 各 1440 次采样，堆峰值 12155616/1776840 字节，后备存储峰值 46819214/34594204 字节。合计 RSS 峰值 1231808 KiB，累计 CPU 829.24 秒，后向/前向缓冲峰值 23.08/17.02 秒，临时桶已删除。单轮采样不能排除长期泄漏。
Full L6 `--soak --full`: Chrome 159, single H.264 2160p rendition, 180059 frames and 4504 `206` units. Zero drops or mid-play waits; playback, duration and buffer reached 7202.36 s. Worker P50/P95/P99/maximum round trips were 4.30/7.70/8.60/10.90 ms. Page and Worker each had 1440 samples, peak heaps of 12155616/1776840 bytes and peak backing storage of 46819214/34594204 bytes. Combined peak RSS was 1231808 KiB, cumulative CPU 829.24 s and peak buffered spans behind/ahead 23.08/17.02 s. The temporary bucket was deleted. One sampled run cannot rule out long-term leaks.

L7：macOS Safari 27.2 经 `open -g` 后台静音播放，两种编码均呈现 2160→1080→2160，播放、时长和缓冲终点均为 32.36 秒，各有两次等待。H.264、HEVC 两档短片各通过八次定位及一次暂停续期，最大偏差 35.8 ms。测试未覆盖移动设备或物理音画同步。
L7: Muted background playback via `open -g` in macOS Safari 27.2 rendered 2160→1080→2160 with both codecs. Playback, duration and buffered end reached 32.36 s with two waits each. Both resolutions of H.264 and HEVC short fixtures passed eight seeks and one paused renewal each, with a maximum error of 35.8 ms. Mobile devices and physical synchronization were outside the test.

Safari 27.2 使用 7202.36 秒 H.264 片源抽样实播，1080p 定位 9 次、2160p 定位 11 次，最大偏差 38.7 ms，三终点均为 7202.36 秒。跨界片与 L1 相同，分别在 4 GiB 及 4/8/12 GiB 完成暂停续期。测试实例的临时桶已删除。
Safari 27.2 sampled 7202.36 s H.264 sources with nine seeks at 1080p and eleven at 2160p. Maximum error was 38.7 ms and all three endpoints reached 7202.36 s. Paused renewals succeeded on the same crossing fragments as L1 at 4 GiB and 4/8/12 GiB respectively. The test instance's temporary bucket was deleted.

H6/H7：FFmpeg 使用 CBR 填充生成 4319808151 字节明文 H.264 fMP4，分 129 块上传。4 GiB 之前、跨界、之后和尾部四个 64 KiB 范围均逐字节匹配 `206`，完整回读 SHA-256 一致。仅覆盖存储层。取消、媒体或描述回执错误、持续丢失确认均未发布且无残留对象或未完成上传。另在 [PHPUnit](../../tests/FFMpeg/Functional/VodTranscoderTest.php) 的背压期间向测试 FFmpeg 发送 SIGKILL，确认 PID 回收；独立 PHP 子进程限制单文件为 1 字节触发短写，中止后无回执。此测试未实际耗尽文件系统空间。
H6/H7: FFmpeg used CBR stuffing to generate a 4319808151-byte clear H.264 fMP4 uploaded in 129 parts. Four 64 KiB `206` ranges before, across and beyond 4 GiB and at the tail matched byte-for-byte, as did the full readback SHA-256. This covers storage only. Cancellation, invalid media or descriptor receipts and persistent acknowledgment loss left no publication, objects or pending uploads. [PHPUnit](../../tests/FFMpeg/Functional/VodTranscoderTest.php) sent SIGKILL to its test FFmpeg under backpressure and verified PID reaping. A separate PHP process limited file size to one byte to induce a short write, aborting without receipts. This did not exhaust filesystem space.

`--pipes` 经[测试调用方](../../player/test/ump-live.php)实时编码 1080p 18 Mbps 和 360p 2 Mbps H.264、两条独立 48 kHz AAC，时长 10.36 秒。首块确认后取消，临时桶无对象及未完成上传。成功复测首个 5 MiB 在 3915 ms 确认，封装及完整回读共 10476 ms。第 2 块确认丢失后重试，两次接收共 728 ms，实际等待约 0 ms；旧的等待至少 400 ms 断言无法反映重试与编码重叠。Chrome 159 和 Safari 27.2 各交付 11 个 `206` 单元，均由低档升至高档，播放位置、时长与缓冲终点为 10.36 秒。
`--pipes` uses the [test caller](../../player/test/ump-live.php) to encode 10.36 s of 1080p 18 Mbps and 360p 2 Mbps H.264 and two independent 48 kHz AAC tracks in real time. Cancellation after first confirmation left no objects or pending uploads. The successful retest confirmed the first 5 MiB at 3915 ms and completed packaging and full readback in 10476 ms. Part two was accepted twice after a lost acknowledgment, taking 728 ms with about 0 ms spent waiting; the old 400 ms minimum wait assertion missed overlap with encoding. Chrome 159 and Safari 27.2 each delivered eleven `206` units, switched from low to high and reached 10.36 s for position, duration and buffered end.

本次 12 MiB 输入预算下预留峰值 7200551 字节，独立上传目录采样峰值 5242880 字节，PHP 分配器峰值 36241408 字节。PHP、子进程和 Node CPU 分别约 617、4466 和 489 ms，最大 RSS 分别为 64241664、251576320 和 192836640 字节。Node 为采样值，子进程最大值不代表所有进程同时驻留总量。单次本地测量不证明生产吞吐量。
With a 12 MiB input budget, peak reservation was 7200551 bytes, sampled upload directory peak 5242880 bytes and PHP allocator peak 36241408 bytes. PHP, child and Node CPU times were about 617, 4466 and 489 ms with maximum RSS of 64241664, 251576320 and 192836640 bytes respectively. Node was sampled; child maximum RSS does not measure aggregate concurrent residency. One local measurement cannot establish production throughput.

默认测试以随机数据验证并发上传 5 MiB、32 KiB 两块、合并、跨界 32 字节 `206` 回读和取消后无待完成上传。媒体另用 `PutObject`，描述和媒体经预签名地址跨域读取，清单与测试密钥来自回环服务。临时桶需允许页面来源并暴露 `Content-Range` 和 `ETag`。尚未覆盖生产 CDN、Android 或 iPhone。
The default test uses random data for concurrent 5 MiB and 32 KiB part uploads, completion, a 32-byte cross-boundary `206` read and no pending uploads after abort. Media uses `PutObject` separately. Presigned cross-origin requests fetch the descriptor and media, while loopback serves playlists and the test key. The temporary bucket must allow the page origin and expose `Content-Range` and `ETag`. Production CDN, Android and iPhone remain untested.

临时桶还暴露 `Content-Length` 和 `Content-Encoding`。媒体应禁用内容转换；加载器核对可见的长度和编码，仅接受无编码或 `identity`。跨域时浏览器无法区分未暴露和不存在的响应头。每个媒体地址的对象标识、总长和强 ETag 必须一致。强 ETag 只用于匹配对象版本，媒体仍需通过 Worker 认证。
The temporary bucket also exposes `Content-Length` and `Content-Encoding`. Disable media transformations. The loader checks visible lengths and encodings, allowing absent encoding or `identity`. Browsers cannot distinguish hidden cross-origin headers from absent ones. Object ID, total size and strong ETag must agree per media URL. A strong ETag only identifies the object version; the Worker must still authenticate the media.

SDK 通过 [DeliverySink](../../src/FFMpeg/Format/Hls/Vod/DeliverySink.php) 交付有序字节，或通过 [SealedObjectSink](../../src/FFMpeg/Format/Hls/Vod/SealedObjectSink.php) 交付完整对象。核心处理背压、取消和回执校验。调用方选择存储，管理凭据、上传调度、网络重试、远端清理和发布。Multipart 仅为可选示例，不在 Composer 自动加载或 SDK 公开接口内。
The SDK delivers ordered bytes through [DeliverySink](../../src/FFMpeg/Format/Hls/Vod/DeliverySink.php) or complete objects through [SealedObjectSink](../../src/FFMpeg/Format/Hls/Vod/SealedObjectSink.php). The core handles backpressure, cancellation and receipt verification. Callers choose storage and manage credentials, upload scheduling, network retries, remote cleanup and publication. Multipart is an optional example outside Composer autoloading and the public SDK API.

加载 Composer 后显式引入 [MultipartSink](../../examples/vod/MultipartSink.php)，由调用方实现 [MultipartTransport](../../examples/vod/MultipartTransport.php)。示例默认每个打开对象一个 5 MiB 组装缓冲，最多 8 个对象、全局 2 个待确认块、每对象 10000 块。`WOULD_BLOCK` 后调用示例的 `waitOne()` 再重试原单元。单元内满队列或封闭对象会同步等待；等待失败须中止会话。预算不含完整输入单元、探测器、加密副本、网络库和编码器输出目录。
After loading Composer, explicitly require [MultipartSink](../../examples/vod/MultipartSink.php) and implement [MultipartTransport](../../examples/vod/MultipartTransport.php) in the caller. The example defaults to one 5 MiB assembly buffer per open object, at most 8 open objects, 2 pending parts globally and 10000 parts per object. After `WOULD_BLOCK`, call the example's `waitOne()` and retry the same unit. A full queue within a unit or sealing an object waits synchronously. Abort the session on wait failure. Budgets exclude whole input units, probes, encryption copies, network libraries and encoder output directories.

`--live` [编码实验](../../player/test/ump-live.php)使用 `openExperimentalProtected()`，视频实时编码为 1080p H.264、18 Mbps、25 FPS、GOP 80、3.2 秒，交错送入预制双 AAC。首个 5 MiB 在 FFmpeg 退出前确认，单文件视频 5 块、音轨各 1 块。RustFS 完整回读的密文 SHA-256 和长度通过 SDK 对账。`finish()` 先核对媒体，再通过同一接收端写入 `<versionId>/meta.bin`，复核累计回执，返回 `index`、`receipts` 和 `descriptorRef`。描述不占媒体范围。调用方管理发布指针。
The `--live` [encoding experiment](../../player/test/ump-live.php) uses `openExperimentalProtected()` for real-time 1080p H.264 at 18 Mbps, 25 FPS, GOP 80 and 3.2 s, interleaving two prebuilt AAC tracks. The first 5 MiB was acknowledged before FFmpeg exited. The single video object used five parts and each audio track one. The SDK reconciled ciphertext SHA-256 and lengths from full RustFS reads. `finish()` verifies media, writes `<versionId>/meta.bin` through the same sink, rechecks cumulative receipts and returns `index`, `receipts` and `descriptorRef`. The descriptor occupies no media range. The caller manages the publication pointer.

实测：首块确认后取消、媒体摘要错误、仅描述摘要错误均未交付发布结果，桶内对象与未完成上传计数均为零。成功路径描述为 2003 字节，Chrome 159 和桌面 Safari 27.2 各通过 `206` 交付 10 个单元，播放位置、时长和缓冲终点均为 10.36 秒。首次误用旧发布 ID 时两端均在初始化阶段拒绝；改用可信索引的 `versionId` 后通过。
Observed: cancellation after first acknowledgment, a wrong media digest and a wrong descriptor digest alone each yielded no release, zero objects and zero pending uploads. On success the descriptor was 2003 bytes. Chrome 159 and desktop Safari 27.2 each delivered 10 units via `206`, with position, duration and buffered end at 10.36 s. Both initially rejected a stale release ID during initialization and passed with the trusted index's `versionId`.

`--resilience` 由同一个 FFmpeg 进程实时输出 1080p 18 Mbps 和 360p 2 Mbps 两档 H.264，沿用两条预制 AAC、25 FPS、GOP 80 和 3.2 秒分片。仅本用例将待确认部件上限设为 1。高档第 2 块经回环测试接收端送入 RustFS，存储成功后延迟 450 ms 并断开确认连接。接收端等待 100 ms，使用同一个对象、上传 ID、部件号和逐字节相等的密文重试一次。该故障发生在测试接收端与调用方之间，未修改 SDK 默认策略，也未模拟存储节点宕机。
`--resilience` uses one real-time FFmpeg process for 1080p at 18 Mbps and 360p at 2 Mbps, both H.264, with two prebuilt AAC tracks, 25 FPS, GOP 80 and 3.2 s segments. Only this test caps outstanding parts at one. A loopback test receiver uploads high-rendition part 2 to RustFS, delays 450 ms after successful storage and drops the acknowledgment connection. The transport waits 100 ms and retries once with the same object, upload ID, part number and byte-identical ciphertext. The fault is between the test receiver and its caller. SDK defaults remain unchanged and storage node failure is not simulated.

低档第 2 片遇到 `WOULD_BLOCK`。两次确认都丢失时，外部 `waitOne()` 抛错，调用方中止会话，无发布结果、暂存对象或未完成上传。第二次确认成功时，重送原低档片，核对两档起点与时长、全部回读摘要和 1243 字节的修订 2 描述。实测 PHP 分配器峰值 42827776 字节，不含 FFmpeg、Node、浏览器及临时文件。单档固定 10 个单元的断言不适用于升档；并行认证时 Safari 的首个音频片曾先于 init 返回。按轨核对 init 唯一性和媒体序号，认证完成顺序不表示 MSE 追加顺序。
The second low-rendition segment encounters `WOULD_BLOCK`. Losing both acknowledgments makes external `waitOne()` throw. The caller aborts the session, leaving no release, staged objects or incomplete uploads. On successful second acknowledgment, the caller retries the original low-rendition segment and checks aligned starts and durations, all readback digests and the 1243-byte revision 2 descriptor. Measured PHP allocator peak was 42827776 bytes, excluding FFmpeg, Node, browsers and temporary files. The fixed single-rendition count of ten units does not cover an upswitch. Safari once returned the first audio segment before its init during concurrent authentication. Check unique init per track and media sequences; authentication completion order does not indicate MSE append order.

双档复测的失败和成功路径分别等待 608 和 620 ms。Chrome 159 与 Safari 27.2 均交付低档首片、高档后三片、四个中文音频片及三份 init，全部为 `206`，播放位置、时长和缓冲终点均为 10.36 秒。并行测试期间 Safari 的单档 `--live` 曾超时，单独复跑通过，原因待核实；建议串行运行涉及系统 Safari 的用例。
Dual-rendition retests waited 608 ms on failure and 620 ms on success. Chrome 159 and Safari 27.2 both delivered the low first segment, three subsequent high segments, four Chinese audio segments and three init units, all via `206`. Position, duration and buffered end reached 10.36 s. Safari timed out once during concurrent tests on single-rendition `--live` and passed on an isolated rerun. The cause remains unconfirmed; run system Safari cases serially.

资源统计覆盖启动 PHP 至子进程退出，包含重试和回读。PHP 在发送结果前通过 `getrusage` 分别记录自身及已回收子进程（FFmpeg、FFprobe）的 CPU 时间和最大 RSS。Node 在此区间统计 CPU，每 100 ms 及每条桥接请求采样自身 RSS 与本次工作目录文件逻辑长度之和（含音频硬链接）。采样可能漏过瞬时峰值，文件长度不等于新增磁盘分配。各峰值不可相加，未计入 RustFS、浏览器和预制音轨的编码过程。
Resource accounting spans PHP launch through process exit, including retries and readback. Before sending results PHP uses `getrusage` for CPU time and maximum RSS of itself and its reaped children (FFmpeg and FFprobe) separately. Node records interval CPU and samples its RSS and total logical file lengths in the run directory (including audio hard links) every 100 ms and at bridge requests. Sampling can miss transient peaks. File lengths do not measure additional allocated storage. Peaks cannot be added. RustFS, browsers and audio fixture encoding are excluded.

双档测试调用方在 `WOULD_BLOCK` 时保留原片，仅在 `ACCEPTED` 后删除测试目录中的明文片或硬链接。成功时检查无 `.m4s` 和 `part-*` 残留。对比保留所有明文片的基线，两次各采样 139 次，目录峰值从 31138625 降至 15203377 字节（约 51.2%）。复测用时 10777 ms，PHP、子进程和 Node 的 CPU 时间分别约 639、4532、496 ms，最大 RSS 分别为 70860800、321994752、230765312 字节（Node 为采样值）。两浏览器均播放至 10.36 秒。慢上传时编码器仍可继续写入待消费片，这组数据不能保证磁盘上限。
The dual-rendition test caller retains the original segment on `WOULD_BLOCK` and removes only its test file or hard link after `ACCEPTED`. Success requires no remaining `.m4s` or `part-*` files. With 139 samples per run, directory peak fell from 31138625 bytes when retaining all clear segments to 15203377 bytes (about 51.2% lower). The retest took 10777 ms. PHP, child processes and Node used approximately 639, 4532 and 496 ms of CPU time, with maximum RSS of 70860800, 321994752 and 230765312 bytes respectively (sampled for Node). Both browsers reached 10.36 s. The encoder can still produce queued segments during slow uploads, so these measurements cannot guarantee a disk limit.

[实验插件](../../player/src/ump-plugin.js)通过 `createUmpPlugin(Hls, grant, { onError, prepareMedia })` 组合 [Loader](../../player/src/ump-loaders.js) 和[会话](../../player/src/ump-session.js)。可信快照提供地址、清单摘要、媒体范围、ETag、版本、修订、代次及过期时间。并发取钥和描述，禁止初始化重定向。等待 `ready` 后使用 `config` 创建 hls.js；可选 `prepareMedia` 只处理认证后的明文。调用方负责 `dispose()` 和销毁 hls.js，须在 `onError` 停止播放并清理缓冲。插件仅从实验子入口导出。
The [experimental plugin](../../player/src/ump-plugin.js) combines [loaders](../../player/src/ump-loaders.js) and a [session](../../player/src/ump-session.js) via `createUmpPlugin(Hls, grant, { onError, prepareMedia })`. A trusted snapshot supplies URLs, playlist digests, media ranges, ETags, release, revision, generation and expiry. Key and descriptor fetches run concurrently without redirects. Await `ready` before creating hls.js with `config`; optional `prepareMedia` only handles authenticated plaintext. The caller owns `dispose()` and hls.js destruction and must stop playback and clear buffers on `onError`. Only the experimental subpath exports this plugin.

过期、Worker 异常或认证失败会中止初始化及活动加载，拒绝待决任务。单个加载器取消后抑制迟到交付；正常销毁不报告错误。
Expiry, Worker errors and authentication failure abort initialization and active loads and reject pending tasks. Individual loader cancellation suppresses late delivery; normal disposal reports no error.

[实验播放控制器](../../player/src/ump-playback.js) `createUmpPlayback(Hls, media, { workerUrl, allowedOrigins, authorize, onError })` 独占媒体元素，管理插件及 hls.js。应用提供可信 Worker 地址、来源列表及 `authorize({ releaseId, renewal, signal })`，每次返回已认证的新授权。授权含 `profile`、`revision`、`releaseId`、毫秒时间戳 `expiresAt`、`keyUrl`、`metaUrl`、`entryUrl`、`playlists`、`units` 和可选 `timing`。仅允许登记来源的 HTTPS 绝对地址，本机回环测试允许 HTTP。代次由控制器分配。
The [experimental playback controller](../../player/src/ump-playback.js) `createUmpPlayback(Hls, media, { workerUrl, allowedOrigins, authorize, onError })` exclusively owns the media element, plugin and hls.js. The application supplies a trusted Worker URL, allowed origins and `authorize({ releaseId, renewal, signal })`, returning a fresh authenticated grant per call. Grants contain `profile`, `revision`, `releaseId`, millisecond timestamp `expiresAt`, `keyUrl`, `metaUrl`, `entryUrl`, `playlists`, `units` and optional `timing`. Require absolute HTTPS URLs from listed origins, allowing HTTP for loopback tests. The controller assigns generations.

`replace(releaseId, position)` 停止旧代次，清空偏好，重新授权并挂载清单，返回时尚未保证首帧，调用方启动播放。`renew()` 保留位置、播放意图及手选偏好，重新取钥与描述；允许更新地址及摘要，要求修订、裁剪参数和有序媒体映射（含 ETag）一致。重建可能短暂停顿。`revoke()` 停止当前代次，回退须重新调用 `replace` 取得授权；`dispose()` 永久关闭控制器并释放元素。失败不自动恢复旧版。
`replace(releaseId, position)` stops the old generation, resets preferences, reauthorizes and attaches a new source. Resolution does not guarantee a first frame; the caller starts playback. `renew()` preserves position, play intent and manual preferences and refetches the key and descriptor. URLs and digests may rotate; revision, trim and ordered media mappings including ETags must match. Rebuilding may interrupt playback. `revoke()` stops the current generation. Rollback requires fresh authorization via `replace`; `dispose()` permanently closes the controller and releases the element. Failure never restores an old release automatically.

G 在私有 npm 包中新增 [experimental 子入口](../../player/src/experimental.js)和[类型声明](../../player/src/experimental.d.ts)，V2 根入口不变。默认从模块同目录加载 `ump-record-worker.js`，打包器可通过 `./experimental/worker` 定位资源并传入可信同源 `workerUrl`。[离线安装测试](../../player/test/ump-package.mjs)运行 `npm --prefix player run test:ump-package`，从临时目录安装本地归档及 hls.js 1.7.3，再用无头 Chrome 加载安装产物。未公开发布。
G adds an [experimental subpath](../../player/src/experimental.js) and [types](../../player/src/experimental.d.ts) to the private npm package, preserving the V2 root. The default loads `ump-record-worker.js` beside the module. Bundlers can locate the asset via `./experimental/worker` and supply a trusted same-origin `workerUrl`. Run the [offline installation test](../../player/test/ump-package.mjs) with `npm --prefix player run test:ump-package`. It installs local archives of the player and hls.js 1.7.3 in a temporary directory and loads the installed files in headless Chrome. No public publication.

每个模块实例内，同一媒体元素只能由一个控制器占用。`selection` 在清单解析前为 `null`，`selectAudio`、`selectLevel` 使用从零开始的索引，档位 `-1` 恢复自动选择。限定单一稳定音频组。续期按索引复核手选档位的尺寸、码率和编码以及手选音轨的名称、语言和组。首次双实例测试在 `MANIFEST_PARSED` 时读取尚未建立的活动音频组，错误中止续期；改为核对事件携带的完整列表。切换和续期还须通过 `onError` 处理异步失败。
Within a module instance, only one controller may own a media element. `selection` is `null` until manifest parsing. `selectAudio` and `selectLevel` use zero-based indices; level `-1` restores automatic selection. Require a single stable audio group. Renewal checks manual level dimensions, bitrate and codecs and manual audio name, language and group at their saved indices. The initial dual-player test read the uninitialized active audio group at `MANIFEST_PARSED` and incorrectly aborted renewal. Validation now uses the full list on the event. Handle asynchronous replacement and renewal failures via `onError`.

Chrome 159 安装包实测：续期后手选档位及音轨索引均为 1，确认请求高档和英文音轨。暂停续期保持暂停与自动档，重新挂载清空偏好。再签发摘要且仅改变手选档位码率时，该实例停止，另一实例继续播放。重复占用同一元素被拒绝，销毁后可复用。
Chrome 159 installed-package results: renewal restored level and audio indices 1, with requests for the high rendition and English track. Paused renewal retained pause and ABR, and replacement reset preferences. Changing only the manually selected bitrate with a fresh digest stopped that instance while its peer kept playing. Duplicate ownership was rejected and disposal allowed element reuse.

运行 `npm --prefix player run test:ump-grants`。[Chrome 回环测试](../../player/test/ump-grants.mjs)使用两份独立打包的密文发布，A 选择 180p，B 选择 360p。授权回调由测试端模拟；真实签发、防重放、撤销通知传输、CDN 和无缝续期未验收。已交付的数据无法撤回。
Run `npm --prefix player run test:ump-grants`. The [Chrome loopback test](../../player/test/ump-grants.mjs) uses two independently packaged encrypted releases, selecting 180p on A and 360p on B. The test simulates the authorization provider. Real issuance, replay protection, revocation transport, CDN behavior and seamless renewal remain unverified. Already delivered data cannot be retracted.

运行 `npm --prefix player run test:ump-network`。[网络实验](../../player/test/ump-network.mjs)在 Chrome 回环服务上只干预首个视频媒体片，保留并发音频和 init 请求。测试专用 hls.js 1.7.3 分片策略：首字节 700 ms、总时限 1500 ms、最多重试两次、退避 100/200 ms。插件不另加重试。最初单档播放收到 `416` 后仍发起同范围请求，因此实验加载器现在直接终止该代次。媒体 XHR 比较最终地址，无法阻止浏览器先跟随重定向。
Run `npm --prefix player run test:ump-network`. The [network experiment](../../player/test/ump-network.mjs) intercepts only the first video media segment on Chrome loopback, leaving concurrent audio and init requests untouched. The test-only hls.js 1.7.3 fragment policy uses a 700 ms first-byte deadline, 1500 ms total deadline and at most two retries with 100/200 ms backoff. The plugin adds no retries. Single-rendition playback originally retried the same range after `416`, so the experimental loader now terminates that generation directly. Media XHR checks the final URL and cannot prevent the browser from first following redirects.

Chrome 159 下，单次 `503`、半途断流、首字节超时和响应体停滞均完整重取原范围一次，各场四个视频片按序各交付一次，播放至 10.36 秒。持续 `503` 共请求三次。范围请求返回整对象、范围偏移、总长错误、ETag 不符、异常编码、短响应、密文损坏、`416` 和最终地址变化均未重试原请求。十个失败场景均未交付视频媒体片。每场密钥、描述与主清单各请求一次。未测生产默认重试策略、片内断点续传或中途缓冲耗尽后的恢复时间。
On Chrome 159, a transient `503`, disconnect mid-body, first-byte timeout and stalled body each caused one full retry of the original range. All four video segments were delivered once in order per run and playback reached 10.36 s. Persistent `503` produced three attempts. Whole-object responses to range requests, shifted ranges, wrong totals, ETag mismatches, unexpected encoding, short responses, corrupted ciphertext, `416` and a changed final URL triggered no retry of the original request. None of the ten failure cases delivered a video media segment. Each run fetched the key, descriptor and master once. Default retry settings, resuming within a segment and recovery latency after mid-play buffer depletion were not measured.

运行 `npm --prefix player run test:ump-switching`。在 Chrome 159、本机回环服务、hls.js 1.7.3 上，[密文交互实验](../../player/test/ump-switching.mjs)使用修订 2、每组两片、融合 init、42.36 秒、25 FPS、3.2 秒 GOP 和两条共享裁剪参数的 48 kHz AAC。H.264 与 HEVC 分别加载主清单，从中文切到英文后依次拖至 20、8、40 秒。两者均检出 8 个画面标记和 15 个音频脉冲，英文额外脉冲间隔 120 ms。H.264 通过 `nextLevel` 从 320×180 切至 640×360。HEVC 仅测试单档。拖动目标处出现等待，未测恢复时延。
Run `npm --prefix player run test:ump-switching`. On Chrome 159, loopback and hls.js 1.7.3, the [protected interaction experiment](../../player/test/ump-switching.mjs) uses revision 2, two segments per group, joined init, 42.36 s, 25 FPS, a 3.2 s GOP and two 48 kHz AAC tracks with shared trim. H.264 and HEVC use separate masters and switch from Chinese to English before seeking to 20, 8 and 40 s. Both yielded eight visual markers and 15 audio pulses, including English extra pulses 120 ms apart. H.264 switched from 320×180 to 640×360 via `nextLevel`. HEVC used one rendition. Waiting occurred at seek targets; recovery latency was not measured.

独立 H.264 自动 ABR 实验用 Chrome CDP 限速 6 → 1 → 6 Mbps，延迟 15 ms，按高档组 1 和低档组 3 的请求触发，测试专用 EWMA 半衰期 1/2 秒。观察到实际渲染宽度 320 → 640 → 320 → 640，22 个画面标记和 22 个音频脉冲，无中途等待。三场播放的播放位置、音频和视频缓冲终点均为 42.36 秒，密钥与描述每场各请求一次。Safari 切轨与物理音画同步仍待验证。
A separate H.264 auto-ABR run used Chrome CDP at 6 → 1 → 6 Mbps with 15 ms latency, triggered by requests for high group 1 and low group 3, with test-only EWMA half-lives of 1/2 seconds. Rendered widths were 320 → 640 → 320 → 640 with 22 visual markers, 22 audio pulses and no mid-play wait. Position and both audio and video buffered ends reached 42.36 s in all three runs, each fetching key and descriptor once. Safari track switching and physical output sync remain unverified.

`npm --prefix player run test:ump-ewma` 保留 hls.js 1.7.3 默认 VOD EWMA 半衰期 3/9 秒，沿用 `startLevel: 0` 和 3/4 秒测试缓冲配置。Chrome 159 中高档组 2、低档组 6 请求触发 6 → 1 → 6 Mbps 切换，延迟 15 ms。实测渲染宽度 320 → 640 → 320 → 640，62 对标记、无中途等待，三终点均为 122.36 秒。多轮限速与耗尽恢复另用 1/2 秒 EWMA 测试。
`npm --prefix player run test:ump-ewma` keeps the hls.js 1.7.3 default VOD EWMA half-lives of 3/9 s with `startLevel: 0` and the 3/4 s test buffer settings. In Chrome 159, requests for high group 2 and low group 6 triggered 6 → 1 → 6 Mbps at 15 ms latency. Rendered widths were 320 → 640 → 320 → 640 with 62 marker pairs, no mid-play waits and all three endpoints at 122.36 s. Repeated throttling and depletion recovery use the separate 1/2 s EWMA test.

后续用 `performance.now()` 记录 `waiting` 至 `playing`。上述三次拖动的回环复测分别为 H.264 8.4、9.4、12.7 ms，HEVC 8.2、8.4、10.7 ms。此区间不含操作到等待事件的时间，不代表实际屏幕恢复或生产 CDN 延迟。
A follow-up measured `waiting` to `playing` with `performance.now()`. The three seeks on loopback took 8.4, 9.4 and 12.7 ms for H.264 and 8.2, 8.4 and 10.7 ms for HEVC. This interval excludes the time from input to the waiting event and does not measure physical screen recovery or production CDN latency.

`npm --prefix player run test:ump-recovery` 增加第二轮限速。早期 82.36 秒实验使用浏览器请求拦截时曾在 12.91 秒超时，原因未确定。将延迟移至回环 HTTP 服务后，在 63.98 秒等待约 141 ms，播放至结束，但未观察到第二次恢复升档。后续将样本延长为 122.36 秒，分开验收断流前的两轮升降档和断流后的播放恢复。
`npm --prefix player run test:ump-recovery` adds a second throttling cycle. An early 82.36 s trial with browser interception timed out at 12.91 s for an undetermined reason. Moving the delay to the loopback HTTP service yielded a wait of about 141 ms at 63.98 s and playback to the end, but no second recovery upswitch. The follow-up extends the fixture to 122.36 s to check two bandwidth cycles before the interruption separately from playback recovery afterwards.

Chrome 159 实测带宽 6 → 1 → 6 → 1 → 6 Mbps，沿用测试 EWMA，延迟 15 ms。高档组 1、低档组 3、高档组 6 和低档组 8 触发限速变化。断流前标记帧宽度依次为 320 → 640 → 320 → 640 → 320 → 640。服务端暂扣视频组 16 的首个响应，收到 102.378667 秒的等待事件后放行，423.3 ms 后恢复播放。3 秒为回环测试断言上限。检出 62 个画面标记和 62 个音频脉冲，密钥与描述各取一次，播放位置和两条缓冲终点均为 122.36 秒。未验证默认 EWMA 或两小时漂移。
Chrome 159 ran at 6 → 1 → 6 → 1 → 6 Mbps with the test EWMA and 15 ms latency. Requests for high group 1, low group 3, high group 6 and low group 8 triggered rate changes. Marker widths before the interruption were 320 → 640 → 320 → 640 → 320 → 640. The server held the first video group 16 response until a waiting event at 102.378667 s. Playback resumed after 423.3 ms. The loopback assertion ceiling is 3 s. The run detected 62 visual markers and 62 audio pulses, fetched the key and descriptor once each, and reached 122.36 s for position and both buffered ends. Default EWMA and two-hour drift remain unverified.

`openExperimentalProtected()` 的第五个参数 `revision` 默认 1，显式传 2 使用[紧凑描述](SDD-20261222-ump-security.md)。`finish()` 另返回 `descriptorRevision`；授权须指定同一修订。修订 2 要求每轨连续序号、从零编号的 SDK 对象名。上述 1080p 样本的描述从修订 1 的 2003 字节减至 965 字节。冻结的 CTR/HMAC V2 不受影响。
The fifth argument `revision` of `openExperimentalProtected()` defaults to 1. Pass 2 explicitly for the [compact descriptor](SDD-20261222-ump-security.md). `finish()` also returns `descriptorRevision`; the grant must specify the same revision. Revision 2 requires contiguous per-track sequences and zero-based SDK object names. The 1080p sample above shrank from 2003 descriptor bytes in revision 1 to 965. Frozen CTR/HMAC V2 is unchanged.

修订 2 的 `custom` 根为字符串键映射，嵌套连续索引数组（包括空数组）为列表。允许字符串、布尔值、空值和绝对值不超过 9007199254740991 的有限数字。最多 8 层容器、累计 256 项、带类型 JSON 65536 字节。读取端拒绝重复键，主线程收到副本后递归冻结。PHP 数组构造前已覆盖的重复键无法检测。
Revision 2 `custom` uses a string-keyed root map; nested sequential arrays (including empty arrays) are lists. Values may include strings, booleans, null and finite numbers of magnitude at most 9007199254740991. Limits are eight container levels, 256 entries overall and 65536 bytes of typed JSON. The reader rejects duplicate keys and the main thread recursively freezes its copy. Duplicate keys overwritten during PHP array construction cannot be detected.

[描述容量测试](../../player/test/ump-protection.mjs)使用模拟两小时、六视频三音轨、20259 单元、短 ID、空 `custom` 和定长 nonce/tag 占位，实际由 PHP 加密描述并用 JS 解密逐行核对。独立对象、每组 100 片和单文件分别为 2554899、2688886、2734679 字节，低于 4 MiB。长 ID 可能超限；该测试不含媒体加密、网络、Worker 或两小时连续播放。
The [descriptor capacity test](../../player/test/ump-protection.mjs) models two hours, six video and three audio tracks, 20259 units, short IDs, empty `custom` and fixed-width nonce/tag placeholders. PHP encrypts the descriptor and JS decrypts and checks every row. Separate objects, groups of 100 and single files use 2554899, 2688886 and 2734679 bytes respectively, below 4 MiB. Longer IDs may exceed the budget. This excludes media encryption, networking, Worker execution and two-hour playback.

同一模拟输入下修订 2 分别为 1094204、1054505、1053731 字节。两种修订解出的范围、序号、对象总长、nonce 和标签逐行相等。此处未测首帧耗时。
Revision 2 uses 1094204, 1054505 and 1053731 bytes respectively on the same simulated input. Ranges, sequences, object totals, nonces and tags match row by row across revisions. Startup latency was not measured here.

反例：仅设置追加窗口时，桌面 Safari 27.2 的 44.1 kHz 纯音频播放位置、时长和缓冲终点均为 456704 个采样，较目标 456876 少 172 个。Chrome 159 的自动播放被拒绝后改用 Playwright 点击启动。
Counterexample: with window-based tail trimming alone, desktop Safari 27.2 reported 456704 samples for position, duration and buffered end on 44.1 kHz audio-only, 172 short of 456876. Chrome 159 used a Playwright click after autoplay was denied.

复测：`trimTail` 在认证后仅重建送入 MSE 的纯音频尾片，去除整帧填充并显式写入剩余有效时长。存储对象与 BYTERANGE 不变。Chrome 159 和桌面 Safari 27.2 均通过视频（10 个单元，`206`）和纯音频（7 个单元，`200`）实播，结束位置、时长及缓冲终点均为 10.36 秒。此处理仅用于测试中单 `traf`、`trun` 逐样本仅列大小的 FFmpeg AAC 样本，未接入默认播放器。媒体时间线通过不代表已测量实际扬声器输出。
Retest: after authentication, `trimTail` rebuilt only the audio-only tail for MSE, dropping complete padding frames and writing the remaining valid duration explicitly. Stored objects and BYTERANGE values were unchanged. Chrome 159 and desktop Safari 27.2 both played video (10 units, `206`) and audio-only (7 units, `200`), with final position, duration and buffered end all at 10.36 seconds. This test-only adjustment targets the single-`traf` FFmpeg AAC fixture with size-only per-sample `trun` entries. It is outside the default player. Timeline checks do not measure physical speaker output.

C 的实验核心现已加入，但保持未注册和未接入默认播放器：`UnitProtector` 产生等长 AES-CTR 单元及 HMAC 标签，`MetaDescriptor` 产生加密认证 `meta.bin`，`ump-record-worker.js` 只在描述认证成功后接受单元解密。PHP/JS 固定向量、错误密文和错误版本均已测试。正式保护格式仍需独立评审后再冻结。
C's experimental core is now present but remains unregistered and disconnected from the default player: `UnitProtector` produces equal-length AES-CTR units and HMAC tags, `MetaDescriptor` produces authenticated encrypted `meta.bin`, and `ump-record-worker.js` accepts unit decryption only after descriptor authentication. PHP/JS fixed vectors, corrupted ciphertext and wrong-release cases are tested. The production protection format still requires independent review before freezing.

H 的[安装包验收](../../player/test/ump-package.mjs)从仓库根运行 `npm --prefix player run test:ump-package --`，分别追加 `--cycles`、`--network`、`--endurance` 或 `--endurance --full`。每次重新打包，串行运行以免并发重建 `dist`。Chrome 159 使用安装目录的 hls.js、实验入口和同源模块 Worker，网络与长测另从安装包根入口加载 AAC 适配器。
For H [installed-package checks](../../player/test/ump-package.mjs), run `npm --prefix player run test:ump-package --` from the repository root with `--cycles`, `--network`, `--endurance` or `--endurance --full`. Each run repacks; run serially to avoid concurrent `dist` rebuilds. Chrome 159 loads installed hls.js, the experimental entry and the same-origin module Worker. Network and endurance tests also load the AAC adapter from the installed root entry.

H1 安装包 `--endurance --full` 首轮最后一次采样在 2966.628057 秒，随后浏览器目标关闭，任务以 SIGTERM（143）结束。终止来源未确定。[长测](../../player/test/ump-endurance.mjs)增加中断诊断并保留首个异常后，Chrome 159 复测耗时 7205.143 秒，播放、视频和音频均到 7202.36 秒，3602 对标记，零中途等待，4504 个唯一单元，2251 次 AAC 修正。242 次页面 JS 堆采样峰值 10917828 字节，Worker 往返 P50/P95/最大值 0.5/1.3/5.2 ms。
The first H1 installed-package `--endurance --full` run last sampled at 2966.628057 s before the browser target closed and the job ended with SIGTERM (143). The cause remains unknown. After adding interruption diagnostics and preserving the first error in the [endurance test](../../player/test/ump-endurance.mjs), Chrome 159 took 7205.143 s to reach 7202.36 s for playback, video and audio with 3602 marker pairs, zero mid-play waits, 4504 unique units and 2251 AAC corrections. Page JS heap peaked at 10917828 bytes over 242 samples. Worker round trips were 0.5/1.3/5.2 ms at P50/P95/maximum.

安装包复测首、中、尾图时钟偏差为 −5.33/4.87/10.77 ms，输出估算为 27.93/37.95/43.75 ms。使用 320×180 合成视频和回环 HTTP。此结果不覆盖扬声器到屏幕的物理同步、高清长播或生产网络。
In the installed rerun, graph clock offsets at the start, middle and end were −5.33/4.87/10.77 ms and output estimates were 27.93/37.95/43.75 ms. The test used synthetic 320×180 video over loopback HTTP. It does not cover physical speaker-to-screen sync, HD endurance playback or production networks.

[生命周期测试](../../player/test/ump-grants.mjs)复用两个元素，五轮各创建两个控制器，每个首次播放后续期四次，一路播放、另一路暂停续期。共 50 代，每代各请求一次密钥、描述和主清单。每轮结束检查授权信号取消、元素清空及 Worker 关闭。实测 UMP Worker 并发峰值 2，每轮销毁后 0；强制回收后 DOM 节点均为 302，页面 JS 堆从首轮 3508192 增至末轮 3582684 字节。该样本不能排除长期内存增长或衡量浏览器整体内存。
The [lifecycle test](../../player/test/ump-grants.mjs) reuses two elements over five rounds with two controllers per round. Each starts playback and renews four times, one playing and one paused on renewal. Each of 50 generations requested the key, descriptor and master once. Each round checks authorization signal cancellation, cleared elements and Worker closure. UMP Workers peaked at two concurrently with zero left after each round. After forced collection DOM nodes stayed at 302 and page JS heap increased from 3508192 to 3582684 bytes from first to last round. This sample cannot rule out long-term memory growth or measure whole-browser memory.

[网络测试](../../player/test/ump-network.mjs)的 14 个回环场景通过，临时 503、断流、响应头及响应体超时均重试一次并播至 10.36 秒，另外十种故障未交付目标视频媒体片。[安装包短测](../../player/test/ump-endurance.mjs)检出 14 对标记，20 个单元、9 次 AAC 修正，三终点均为 26.36 秒，无中途等待。长测使用单次授权的插件，续期由生命周期测试单独覆盖。真实 CDN、生产授权、物理同步与独立安全评审仍待验证。
The [network test](../../player/test/ump-network.mjs) passed 14 loopback cases. Transient 503, disconnect, header and body timeouts each recovered after one retry and played to 10.36 s. Ten other failures delivered no target video media segments. The [installed smoke test](../../player/test/ump-endurance.mjs) detected 14 marker pairs, 20 units and nine AAC corrections, reaching 26.36 s at all three endpoints without mid-play waits. Endurance uses a single grant with the plugin; lifecycle tests cover renewals separately. Real CDN, production grants, physical sync and independent security review remain outstanding.

H2：`--cycles --full` 扩至 63 轮，126 个控制器、504 次续期、630 代。Chrome 159 每轮销毁后 UMP Worker 为零，峰值 2。首末轮强制回收后页面堆为 3509756/3727252 字节，记录点均为 302 个 DOM 节点。
H2: `--cycles --full` extends to 63 rounds, 126 controllers, 504 renewals and 630 generations. Chrome 159 had zero UMP Workers after each round, peaking at two. First and last post-collection page heaps were 3509756/3727252 bytes, with 302 DOM nodes at recorded checkpoints.

H3：`--jitter` 使用[安装包自动切档测试](../../player/test/ump-switching.mjs)，Chrome CDP 限速 6 → 1 → 6 Mbps，15 ms 延迟，服务端按固定种子额外延迟 0 至 59 ms，并中断两次音频响应。测试专用 EWMA 半衰期为 1/2 秒。实测画面宽度 320 → 640 → 320 → 640，22 对标记，零中途等待，三终点 42.36 秒。回环故障模拟不覆盖公网和 CDN。
H3: `--jitter` runs the [installed ABR test](../../player/test/ump-switching.mjs) with Chrome CDP at 6 → 1 → 6 Mbps and 15 ms latency, adding seeded server delays of 0 to 59 ms and disconnecting two audio responses. Test EWMA half-lives were 1/2 seconds. Observed widths were 320 → 640 → 320 → 640 with 22 marker pairs, zero mid-play waits and all endpoints at 42.36 s. Loopback simulation excludes the public network and CDN.

H4/H5：`--stress` 使用[五分钟压力测试](../../player/test/ump-stress.mjs)，302.36 秒受保护样本、双 H.264 档位、48/44.1 kHz AAC。CDP 离线拖至 285 秒，观察断网请求后恢复网络，首帧 284.96 秒。20 次固定种子拖动各发两次选轨及一次选档，检查选择和画面时间；此次首帧与目标相差至多 0.04 秒，断言容差 0.4 秒。此项未比对每次切轨后的扬声器输出。分别阻塞取钥、描述、主清单直到过期，三代均未请求媒体。续期描述被阻塞时撤销，重新授权后放行旧响应，旧代次未请求主清单，新代次从 60 秒恢复。
H4/H5: `--stress` runs a [five-minute stress test](../../player/test/ump-stress.mjs) on 302.36 s of protected dual H.264 levels with 48/44.1 kHz AAC. A CDP offline seek to 285 s followed by network restoration after a disconnected request produced a frame at 284.96 s. Each of 20 seeded seeks issues two audio selections and one level selection, checking selection and frame time. Observed frame errors were at most 0.04 s against a 0.4 s assertion tolerance. Speaker output after each switch was not measured. Holding key, descriptor or master until expiry yielded no media requests in those three generations. Revocation during a blocked renewal descriptor followed by fresh authorization and release of the old response produced no old-generation master request; the new generation resumed at 60 s.

早期 122.36 秒 H.264/AAC 连播捕获 62/62 对标记，39 次 AAC 修正，无中途等待，视频与音频缓冲均在 122.36 秒结束，首尾相对变化 0 毫秒。Chrome `outputLatency` 观测为 264 毫秒，不能固化为补偿。
Earlier 122.36 s H.264/AAC playback captured 62/62 marker pairs, made 39 AAC corrections, had no mid-playback waits and ended both buffers at 122.36 s with 0 ms endpoint change. Chrome's observed `outputLatency` of 264 ms must not become a fixed compensation.

G 之前的内存构建在 Chrome 159 完成正常速度密文长测，耗时 7206.33 秒，三终点均为 7202.36 秒，3602 对标记，无中途等待，4504 个不同单元、46 个对象、234541 字节描述、2251 次 AAC 修正。音频图时钟首中尾偏差中位数为 0.57/4.27/8.27 ms，输出估算为 33.55/37.33/41.43 ms，首尾变化分别为 +7.70/+7.88 ms。页面 JS 堆 242 次采样峰值 12876720 字节，Worker 往返中位数/P95/最大值为 0.4/1.0/4.8 ms。未覆盖安装包两小时播放或外部物理同步。
The pre-G in-memory build completed normal-speed encrypted playback in Chrome 159 in 7206.33 s with all three endpoints at 7202.36 s, 3602 marker pairs, no mid-play waits, 4504 unique units, 46 objects, a 234541-byte descriptor and 2251 AAC corrections. First/middle/last median offsets were 0.57/4.27/8.27 ms for the audio graph and 33.55/37.33/41.43 ms for estimated output, changing by +7.70/+7.88 ms respectively. Page JS heap peaked at 12876720 bytes across 242 samples. Worker median/P95/max round trips were 0.4/1.0/4.8 ms. This did not cover two hours of installed-package playback or external physical sync.

从仓库根运行 `npm --prefix player run test:ump-endurance`，追加 `-- --full` 将 26.36 秒短测切换为 7202.36 秒正常速度连播。[生成与测量](../../player/test/ump-endurance.mjs)使用低码率 320×180 H.264、25 FPS、GOP 80 和独立 48 kHz AAC，每两秒一对标记，另加末标。[封装](../../player/test/ump-endurance.php)使用修订 2、3.2 秒分片、每 100 片分组和融合 init。核对逐个画面时间、脉冲总数、单元去重计数、单次取钥和描述、三终点与中途等待。
Run `npm --prefix player run test:ump-endurance` from the repository root. Append `-- --full` for 7202.36 s of normal-speed playback instead of the 26.36 s smoke test. [Generation and measurement](../../player/test/ump-endurance.mjs) use low-bitrate 320×180 H.264 at 25 FPS, GOP 80 and separate 48 kHz AAC, with marker pairs every two seconds and one final pair. [Packaging](../../player/test/ump-endurance.php) uses revision 2, 3.2 s segments, groups of 100 and joined init. Checks cover individual frame times, pulse count, unique units, single key and descriptor fetches, three endpoints and mid-play waits.

短测复跑：Chrome 159 检出 14 对标记，20 个单元、9 次 AAC 修正，无等待，三终点 26.36 秒。Worker 往返中位数和 P95 为 0.2 和 0.4 ms，含排队及消息传递。首尾各 7 对的音频图时钟和设备输出估算偏差中位数分别变化 +0.60 和 +0.49 ms。长测在首尾及一小时处各取 15 对，每 30 秒采样页面 JS 堆。采样不覆盖整个浏览器或 Worker 内存，低码率样本不用于推断高码率吞吐或物理同步。
Smoke retest: Chrome 159 detected 14 pairs, 20 units and nine AAC corrections with no waits and all endpoints at 26.36 s. Worker median and P95 round trips were 0.2 and 0.4 ms, including queuing and messaging. Median offsets over the first and last seven pairs changed by +0.60 ms on the audio graph clock and +0.49 ms for estimated device output. The full run uses 15 pairs at each endpoint and around one hour, sampling page JS heap every 30 s. Samples exclude whole-browser and Worker memory. This low-bitrate fixture cannot establish high-bitrate throughput or physical sync.

- [ ] A：批准从 RC 新建 `feat/vod-incremental-packaging` 的范围和明文索引、轨道、清单接口。仅带入相关规格和实验，不引入 F01。验证 3.2 秒、25 FPS、GOP 80、48 kHz 及 2 秒、44.1 kHz 对照；纯音频、共享双语、两编码、四布局、两种 init、超过 4 GiB 偏移和逐范围回读。明确首版对 B 帧、编辑列表和断点的支持或拒绝方式。
  A: approve scope for `feat/vod-incremental-packaging` from the RC plus clear index, track and playlist interfaces. Carry relevant specs and experiments only, excluding F01. Test 3.2 s, 25 FPS, GOP 80, 48 kHz and a 2 s, 44.1 kHz control; audio-only, bilingual sharing, both codecs, four layouts, both init placements, offsets beyond 4 GiB and range readback. Specify support or explicit rejection of B-frames, edit lists and discontinuities.
- [ ] B：批准增量输入所有权、两种接收模式、预算和取消策略。用可控慢接收端验证并发、跨轨交错、非可寻址输出、满队列零消费、取消后零发布、重复清理、错误回执及封闭前上传。静态与增量索引和对象逐字节对照。服务商 Multipart 限制在适配层另验。
  B: approve incremental ownership, two sink modes, budgets and cancellation. With a controlled slow receiver verify concurrency, track interleaving, non-seekable output, zero consumption on backpressure, no publication after cancellation, repeated cleanup, wrong receipts and uploads before sealing. Compare static and incremental indexes and object bytes. Check provider multipart constraints separately in adapters.
- [ ] C：独立安全评审通过后另批格式、授权新鲜度、认证单元、描述与 KV 限额、轮换、恢复和向量。要求 PHP、JS、Worker 互操作，四布局对象及范围长度和偏移差为零；错钥、错版、错轨、截断、损坏和旧代次对受影响单元交付零明文字节。未通过前不得以实验标识发行。
  C: after independent security review separately approve format, grant freshness, authentication units, descriptor and KV limits, rotation, recovery and vectors. Require PHP, JS and worker interoperability and zero length and offset deltas for objects and ranges in all layouts. Wrong keys, versions, tracks, truncation, corruption and stale generations must deliver zero plaintext bytes for affected units. No release under experimental identifiers.
- [ ] D：批准播放器入口、支持的 hls.js 版本、时间修正适配、授权清单绑定和设备预算。验证冷启动各取一次密钥和描述、切轨与拖动无追加请求、预取失误、续期、重定向、取消与迟到结果。至少两小时连续实播，记录首尾偏差和卡顿恢复；外部测量确认绝对音画目标后再放行。未通过时保留原播放器与旧授权。
  D: approve player entry, supported hls.js versions, timing adapter, grant binding and device budgets. Verify one key and descriptor per cold start, no extra metadata on switching or seeking, prefetch misses, renewal, redirects, cancellation and late results. Run at least two hours continuously, recording endpoint drift and stall recovery. Require external confirmation of absolute sync targets before release. Retain the original player and legacy grants on failure.
- [ ] E：部署方另批真实存储、CDN 和设备验收。核对 Range、CORS、缓存切片、版本保留、发布指针切换与回退；覆盖 Android、iPhone、桌面浏览器和高码率 1080p。先双版本小范围发放，再按错误率、首帧和资源预算扩大。上线前确定阈值、负责人及回退窗口。
  E: deployment owners separately authorize real storage, CDN and device validation. Check Range, CORS, cache slicing, version retention, release switch and rollback. Cover Android, iPhone, desktop browsers and high-bitrate 1080p. Start with limited dual-version distribution and expand according to error, first-frame and resource budgets. Set thresholds, owners and rollback windows before launch.
