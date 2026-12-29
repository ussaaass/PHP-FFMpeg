# 实验档案
# Experiment archive

[F08 波形峰值](F08.md) · [性能矩阵](F08-performance.md) · [规格](../specs/SDD-20261227-f08-waveform-peaks.md)
[F08 Waveform Peaks](F08.md) · [Performance matrix](F08-performance.md) · [Specification](../specs/SDD-20261227-f08-waveform-peaks.md)

[F09 元数据清理](F09.md)：仅清理可见标签。
[F09 Metadata sanitization](F09.md): Visible tags only.

[F25 对象存储与续传](F25.md) · [故障矩阵](F25-matrix.md) · [规格](../specs/SDD-20261230-f25-object-storage-resume.md) · [隔离 RustFS](F25-rustfs.md) · [资源实测](F25-resources.md)：第三轮部分通过，RustFS 1.0.4 的 ListParts 缺少分块 SHA-256，正式 Multipart 未取得部署资格。
[F25 object storage and resume](F25.md) · [Fault matrix](F25-matrix.md) · [Specification](../specs/SDD-20261230-f25-object-storage-resume.md) · [Isolated RustFS](F25-rustfs.md) · [Resource measurements](F25-resources.md): round three partially qualified. RustFS 1.0.4 ListParts omits per-part SHA-256, blocking production Multipart qualification.

以下记录共用[单文件规格](../specs/SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md)（B，尤其 §§24–26）与[编码规格](../specs/SDD-20261031-codec-dimension-in-object-path.md)（C）。`e0c9f26` 是可复查的代码快照，非每次实验的确切提交。C22、C23 以 [f7b3902](https://github.com/ussaaass/PHP-FFMpeg/commit/f7b3902) 和[浏览器断言](../../player/test/v2-mixed-master-browser.mjs)为准。未记录的工具版本或输入散列均未知。
These records share the [single-file specification](../specs/SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) (B, especially §§24–26) and [codec specification](../specs/SDD-20261031-codec-dimension-in-object-path.md) (C). `e0c9f26` is the reviewable code snapshot, not the exact revision of each run. For C22 and C23 use [f7b3902](https://github.com/ussaaass/PHP-FFMpeg/commit/f7b3902) and the [browser assertions](../../player/test/v2-mixed-master-browser.mjs). Unrecorded tool versions and input hashes are unknown.

[报告摘录](observations.json)来自本地 macOS Chrome，保留原报告指纹以供持有原件者核对，不能据此还原原件。B55 的 31+30 项和 B58 的 13+12 项有重叠，不可相加。长片为 720p 来源，1080p 经上采样。四组内存数据按每份报告 `max(samples[].rss.renderer) / 1048576` 计算。
[Report extracts](observations.json) come from local macOS Chrome. Digests allow holders to identify originals, not reconstruct them. B55's 31+30 and B58's 13+12 cases overlap; do not sum them. The long source was 720p with upscaled 1080p. Compute each of the four memory peaks as `max(samples[].rss.renderer) / 1048576`.

复跑：按[播放器说明](../../player/README.md#reproducing-acceptance)构建并分别生成两种布局。下文场景名代入 `V2_RUNTIME=场景 V2_MIXED_ROOT="$RELEASE" npm --prefix player run test:v2-mixed`，命令从仓库根执行。变更相关组件、输入或策略后复查对应记录。新记录模板：编号、问题与条款、版本与输入指纹、操作、预期、实际、反例、局限、复验触发条件和后继记录。
Replay: follow the [player guide](../../player/README.md#reproducing-acceptance) to build both layouts separately. Substitute case names below into `V2_RUNTIME=CASE V2_MIXED_ROOT="$RELEASE" npm --prefix player run test:v2-mixed` from the repository root. Recheck affected entries on component, input or policy changes. New record template: ID, question and clause, version and input digest, steps, expectation, observation, counterexample, limits, rerun trigger and successor.

Q7：[独立评审记录](Q7-independent-review.md)区分本地预审、候选复验与独立签署。
Q7: the [independent review record](Q7-independent-review.md) separates local pre-review, candidate replay and independent sign-off.

Q6 复验：`node doc/evidence/vod-review.mjs` 按固定顺序运行受控的 PHP、文档、包、向量、Loader、Worker、浏览器和安装检查。它只输出工具版本、输入 SHA-256 和通过/失败记录，不保存媒体、密钥、授权、签名 URL 或原始日志。TypeScript 不在工作区默认位置时设置 `TSC`。
Q6 replay: `node doc/evidence/vod-review.mjs` runs the bounded PHP, documentation, package, vector, Loader, Worker, browser and installation checks in a fixed order. It prints only tool versions, input SHA-256 values and pass/fail records. It does not store media, keys, grants, signed URLs or raw logs. Set `TSC` when the TypeScript binary is outside the workspace default.

### E001
**渐进解复用，历史反例。** [入口注释](../../player/src/index.js)记录 hls.js 1.7.3 对多 moof 明文也曾丢失缓冲区间、缩短 `frag.duration`。原始跟踪未保存。升级时用同一明文片在独立 hls.js 页面切换 `progressive`，对照 EXTINF、追加后的 buffered 区间和片尾帧；两路都应连续。现有自动化没有复现这条负例。
**Progressive demux, historical counterexample.** The [entry comment](../../player/src/index.js) records lost buffered ranges and reduced `frag.duration` in hls.js 1.7.3 even with clear multi-moof input. No original trace survives here. On upgrade toggle `progressive` in a standalone hls.js page with identical clear segments. Compare EXTINF, buffered intervals after append and final frames; both paths should be continuous. Automation does not reproduce this negative control.

### E002
**交付与容量。** B3、B10、B14、B25、B34、B53：B §19 的 30 fps AVC 1080p 首片，在 512 KiB 余量限制下整片返回 1,988,835 字节，渐进回调 16 次，两路逐字节相等。小余量不能限制整片。运行 `V2_LARGE=1 npm --prefix player run test:v2-loader`，64 MiB 恰好通过，预算少一字节须拒绝。这是交付测试，不证明 E001 已消失。
**Delivery and capacity.** B3, B10, B14, B25, B34, B53: with a 512 KiB remainder cap, the first 30 fps AVC 1080p segment in B §19 returned 1,988,835 bytes whole versus 16 progressive callbacks, byte-identical. A small remainder does not bound a whole segment. Run `V2_LARGE=1 npm --prefix player run test:v2-loader`; 64 MiB fits exactly and a budget one byte smaller must fail. Delivery equality does not resolve E001.

### E003
**起播。** B36、B55：`gate,gate-avc,gate-auto,gate-seek` 阻塞后片，核对首帧时间、档位与请求。两种布局从 4.2 秒起播均在该媒体时间出画。旧断言只看选档可能误过。此项不测 MP4 文件头搬移，也不承诺首帧延迟。
**Startup.** B36, B55: `gate,gate-avc,gate-auto,gate-seek` hold later responses and check first-frame time, level and request. Both layouts rendered at 4.2 seconds for that start position. Selection alone could falsely pass. This does not measure MP4 header relocation or guarantee startup latency.

### E004
**切片。** B15、B27、B31–B33：25 fps 下八组 13 帧达到 4.16 秒，按时长切可能错过同步帧。运行 `node experiments/hls-ctr-v2-acceptance/verify-frame-rates.mjs`；历史 24、25、30、30000/1001 fps 共 60 片带 init 可独立解码，最后一组 DTS 为 0、4.004、8.008 秒。用[切片检查](../../experiments/hls-ctr-v2-acceptance/verify-slicer.mjs)按 B §24.1 重测九秒无同步边界尾片，须拒绝。
**Slicing.** B15, B27, B31–B33: eight groups of 13 frames at 25 fps reach 4.16 seconds, so duration-only cuts may miss sync. Run `node experiments/hls-ctr-v2-acceptance/verify-frame-rates.mjs`; historically all 60 segments with init decoded independently at 24, 25, 30 and 30000/1001 fps. Last-rate DTS: 0, 4.004, 8.008 seconds. Repeat the nine-second tail without sync boundaries via the [slicer check](../../experiments/hls-ctr-v2-acceptance/verify-slicer.mjs) in B §24.1; require rejection.

### E005
**混合主清单。** B1、B4、B8、B37，C1–C23：30 分钟五档共 2,255 片，抽样 20 片独立解码；短片双布局共 8 次自然结束。按[生成脚本](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php)复核同高度不同编码、配置字段及峰值窗口，不能写死 HEVC 后缀或单取极短尾片。短片不设 `V2_RUNTIME`，分别设置 `V2_NOOP_LEVEL=1`、`V2_NOOP_SEEK=1` 作应失败的对照。C 系列是追踪范围，不代表每项都已有独立报告。
**Mixed master.** B1, B4, B8, B37, C1–C23: 2,255 segments across five 30-minute levels, 20 independent decode samples; eight natural short completions across layouts. Check equal-height codec separation, configuration fields and peak windows in the [publisher](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php); neither a constant HEVC suffix nor an isolated tiny tail suffices. For short clips omit `V2_RUNTIME` and separately set `V2_NOOP_LEVEL=1` and `V2_NOOP_SEEK=1` as expected failures. C numbers denote trace scope, not individual reports for every finding.

### E006
**内存。** B35：`memory-legacy,memory` 固定 AVC 720p，各 61 点，自然结束且无卡顿。旧配置到当前配置的渲染进程峰值单文件 876.77→651.52、多文件 884.48→635.27 MiB。采样会漏掉瞬时峰值，不能外推至手机。
**Memory.** B35: `memory-legacy,memory` fixed AVC 720p, 61 samples each, natural completion without stalls. Sampled renderer peaks from legacy to current were 876.77→651.52 single and 884.48→635.27 MiB multi. Sampling misses transients; no phone extrapolation.

### E007
**网络。** B35、B46：`abr,outage,worker` 在 12→1.1→12 Mbps 下出现 360→1080→360→720，两种布局离线 12 秒后继续出画。Worker 下载异常曾被判为永久不支持；应有限重试，构造失败另判。模拟链路不代表蜂窝网络。
**Network.** B35, B46: `abr,outage,worker` saw 360→1080→360→720 under 12→1.1→12 Mbps and both layouts kept rendering after 12 seconds offline. Worker download failure was mistaken for permanent incompatibility; retry finitely and distinguish construction failure. Shaping is not a cellular trial.

### E008
**区间与并发。** B2、B6、B11、B13、B16、B21–B24、B28、B29、B49：`cut` 和[大偏移复验](../../player/README.md#reproducing-acceptance)连续两次截断后从完整记录边界恢复，见摘录中的闭区间。`V2_LARGE=1 npm --prefix player run test:v2-range` 验证 32 MiB 请求首块后取消，服务端少读且并行尾片正确；旧 64 KiB 请求读完也可误过。逐请求归属另经静态核对。Loader 生命周期覆盖取消者不得绑定版本。
**Ranges and concurrency.** B2, B6, B11, B13, B16, B21–B24, B28, B29, B49: `cut` and the [large-offset replay](../../player/README.md#reproducing-acceptance) resumed twice at complete record boundaries; see inclusive ranges in the extract. `V2_LARGE=1 npm --prefix player run test:v2-range` checks reduced server reads after cancelling a 32 MiB request after one chunk and a correct concurrent tail; the old 64 KiB read could finish and still pass. Per-request attribution also received static review. Loader lifecycle checks prevent cancelled requests binding versions.

### E009
**验证器。** B38、B39：隔离 RustFS 1.0.4 对匹配和失配的 `If-Range` 都返回 206。升级时对同一临时对象 GET `Range: bytes=0-15`，先用当前强 ETag 再用不同的合法强标签；无其他条件时预期先 206 再忽略 Range 返回完整 200。另测越界 416。此为手工复验，E010 脚本不覆盖失配。开发桶 CORS 不能证明生产设置。
**Validators.** B38, B39: isolated RustFS 1.0.4 returned 206 for matching and mismatched `If-Range`. On upgrade GET the same temporary object with `Range: bytes=0-15`, first using its strong ETag then a different valid strong tag. With no other conditions expect 206 then a full 200 ignoring Range. Also check out-of-bounds 416. This replay is manual; E010 does not test mismatch. Development CORS does not establish production settings.

### E010
**真实对象。** B40：按 B §24.1 在约 40 GiB 可用空间的隔离 Docker 环境运行[脚本](../../experiments/hls-ctr-v2-acceptance/verify-rustfs.sh)。5,573,010,892 字节分段上传后 64 次随机读取内容及越界 416 通过。随机偏移未归档，重跑验证属性。
**Real object.** B40: use the [script](../../experiments/hls-ctr-v2-acceptance/verify-rustfs.sh) per B §24.1 in isolated Docker with about 40 GiB free. After multipart upload of 5,573,010,892 bytes, 64 random content checks and out-of-range 416 passed. Random offsets were not archived; reruns test the property.

### E011
**寻址。** B40：同一脚本对 33 GiB 组合对象跨 2、4、8、16、32 GiB 边界各读 64 KiB 并核对内容通过。重复素材只证明存储寻址，不能证明连续时间轴。
**Addressing.** B40: the same script verified 64 KiB reads straddling 2, 4, 8, 16 and 32 GiB in a 33 GiB composite. Repetition demonstrates storage addressing only, not a continuous timeline.

### E012
**恢复预算。** B41、B42、B51：`reset,fallback,exhaust,hevc-only,avc-only` 注入解码故障，验证一次重建、存在 AVC 时允许一次回退、耗尽只报一次终态。新帧与时间推进才算成功；`npm --prefix player run test:v2-recovery` 另测跳转覆盖旧位置。故障注入不等于硬件故障。
**Recovery budget.** B41, B42, B51: `reset,fallback,exhaust,hevc-only,avc-only` inject decode errors and verified one reset, one fallback where AVC exists and one terminal report on exhaustion. Require new frames and advancing time; `npm --prefix player run test:v2-recovery` also checks that seeks supersede stale positions. Injection is not hardware failure.

### E013
**能力预测。** B43–B45、B54、B56：`power,unsupported,delayed,size1,size2,fps,legacy-signal` 检查实际请求与档位。低能效未单独触发强降档；移除 `throwIfAborted` 仍出画。桌面模拟不覆盖真机解码器与后台策略。
**Capability predictions.** B43–B45, B54, B56: `power,unsupported,delayed,size1,size2,fps,legacy-signal` check requests and levels. Low efficiency alone did not force a downgrade; removing `throwIfAborted` still allowed rendering. Desktop simulation does not cover device decoders or background policy.

### E014
**暂停。** B57：重建曾覆盖原生错误监听器内的暂停。`native-pause,pause,reset,reload,destroy` 两布局保持宿主暂停，显式续播有新帧，正常播放自动恢复。浏览器事件顺序变化时复验两个方向。
**Pause.** B57: rebuilding once overrode a pause in the native error listener. In `native-pause,pause,reset,reload,destroy` both layouts retained host pause, rendered new frames after explicit resume and automatically recovered normal playback. Retest both directions when browser event ordering changes.

### E015
**超时。** B48、B58：`timeout` 挂起首个请求，5000 ms 总期限内只收到一次非致命 `Timeout after 500ms`，重试出画。旧路径对同一异常重复通知。`npm --prefix player run test:v2-loader` 用模拟时钟核对正文与续传共用总期限。
**Timeout.** B48, B58: `timeout` holds the first request; within a 5000 ms total limit only one nonfatal `Timeout after 500ms` appeared and retry rendered. The old path notified twice for one exception. `npm --prefix player run test:v2-loader` checks shared body and resumption deadlines with mock time.

### E016
**发布。** B5、B7、B9、B12、B17、B19、B20、B50：1,335 字节 init 仅写入 16 字节曾发布 112 字节区间。按 B §24.1 运行[故障注入](../../experiments/hls-ctr-v2-acceptance/verify-staging.php)与[单测](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php)，失败应无发布；成功五档 2,259,765,648 字节、合并复制零字节、PHP 峰值 8 MiB。仅限本地暂存与重命名。
**Publication.** B5, B7, B9, B12, B17, B19, B20, B50: staging just 16 of 1,335 init bytes once published a 112-byte range. Run [fault injection](../../experiments/hls-ctr-v2-acceptance/verify-staging.php) and [unit tests](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) per B §24.1; failures must not publish. Five successful levels totaled 2,259,765,648 bytes with zero merge copy and 8 MiB peak PHP memory. Local staging and rename only.

### E017
**格式与错误。** B26、B30、B47、B52：`npm --prefix player run test:v2-worker`、`test:v2-loader`、`test:error-classification` 分别检查[固定向量](../vectors/CTR-HMAC-V2-001.json)、明文 init 截断不得成功、格式和容量异常不能误报网络失败。B18 是双语编辑问题，见 B §14，非播放实验。
**Format and errors.** B26, B30, B47, B52: `npm --prefix player run test:v2-worker`, `test:v2-loader`, `test:error-classification` respectively check the [fixed vector](../vectors/CTR-HMAC-V2-001.json), rejection of truncated clear init and distinguishing format and capacity failures from network errors. B18 concerns bilingual editing in B §14, not playback.

### E018
**桌面软件音画同步。** [E018 详细记录](E018-desktop-av-sync.md)在 `bd2dc79b`、Chrome 159、hls.js 1.7.3、FFmpeg 9.1 下测得 42.36 秒媒体时钟偏差 `-15 ms` 至 `+24 ms`，122.36 秒长样本结束点一致；通过切轨、拖动、ABR、H.264、HEVC、混合采样率和保护播放。浏览器输出延迟不是物理音画延迟，移动设备、真实扬声器、显示器和生产 CDN 仍待验收。
**Desktop software A/V synchronization.** The [E018 detailed record](E018-desktop-av-sync.md) measured a `-15 ms` to `+24 ms` media-clock range on `bd2dc79b` with Chrome 159, hls.js 1.7.3 and FFmpeg 9.1; the 122.36-second long sample had matching end points. Switching, seeking, ABR, H.264, HEVC, mixed sample rates and protected playback passed. Browser output latency is not physical A/V latency; mobile devices, real speakers, displays and production CDN remain pending.

### E019
**RustFS 部署仿真。** [E019 详细记录](E019-rustfs-deployment-surrogate.md)在本地 RustFS Docker 环境通过了 SIGKILL 后续传、分片复用、20 次 Range、48 个 UMP 单元、孤儿对象清理和 bucket 删除。该结果关闭 RustFS surrogate 子项，并明确不等价于真实 CDN 的冷/热缓存、并发回源、跨域标头、签名服务或生产部署验收。
**RustFS deployment surrogate.** The [E019 detailed record](E019-rustfs-deployment-surrogate.md) passed post-SIGKILL resume, part reuse, 20 Range reads, 48 UMP units, orphan cleanup and bucket deletion in local RustFS Docker. It closes the RustFS surrogate sub-item while explicitly remaining separate from real-CDN cold/warm cache, concurrent origin fetches, CORS headers, signing service and production deployment acceptance.
