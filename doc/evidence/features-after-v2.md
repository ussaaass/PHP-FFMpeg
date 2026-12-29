# F01～F33 开发台账
# F01 to F33 development tracker

- [F09 元数据清理](F09.md)：本地修订待独立复审。已补身份绑定、语言限制、字段计数及[验收矩阵](F09-matrix.md)。下方发行时分类保留原貌。
- [F09 Metadata sanitization](F09.md): Local revision awaiting independent review. Adds file identity checks, language restrictions, corrected counts and an [acceptance matrix](F09-matrix.md). Release-time categories below are historical.


[F25 RustFS 1.1.0 严格 Multipart 复验](F25-native.md)：F25 追加资格仅适用于固定的 RustFS 1.1.0 ARM64 实例。以下台账中的旧阻塞保留历史语境。
[F25 RustFS 1.1.0 strict Multipart replay](F25-native.md): Additional F25 qualification covers only the pinned RustFS 1.1.0 ARM64 instance. Earlier blocks below retain their historical scope.


2026-12-24，基线 [v2.0.0](../releases/v2.0.0-readiness.md) `c5fa7ac9`。按已发行接口统计，保留[原始验收问题](features-after-rc3.md)。以下批次为建议顺序，不承诺发行日期。
2026-12-24, baseline [v2.0.0](../releases/v2.0.0-readiness.md) `c5fa7ac9`. Counts refer to shipped APIs. Keep the [original acceptance criteria](features-after-rc3.md). Batches indicate priorities, without release dates.

[F21 编码器基准](F21.md)提供独立 PHP 入口、严格硬编试跑、有限校准和本地复核。下方发行日统计保留原口径。
[F21 encoder benchmarks](F21.md) provide a separate PHP entry point, strict hardware trials, bounded calibration and local replay. Release-day counts below retain their original scope.

[F08 波形峰值](F08.md)：本地 `feat/f08-waveform-peaks` 首版提供分声道 min/max、精确窗口和有界流式提取。[性能实测](F08-performance.md)已记录，等待独立审查，未发行。
[F08 Waveform Peaks](F08.md): Local `feat/f08-waveform-peaks` adds per-channel min/max, exact windows and bounded streaming. [Performance results](F08-performance.md) are recorded; independent review is pending and the feature is unreleased.

## 分支验证
## Branch verification

`feat/f03-storyboard`：`StoryboardTest` 与播放器 `npm run test:storyboard` 已通过。23 秒样例得到两页 JPEG、五段索引，尾段 3 秒。桌面 Chrome 验证像素、跨页、淘汰、迟到响应、拒绝加载、模拟触摸和销毁。未发布；真机和部署鉴权由接入方独立验收。
`feat/f03-storyboard`: `StoryboardTest` and player `npm run test:storyboard` passed. A 23-second clip produced two JPEG sheets and five cues with a three-second tail. Desktop Chrome checked pixels, transitions, eviction, stale responses, denial, simulated touch and disposal. Unreleased; verify devices and deployment authorization separately.

`feat/f04-quality`：[F04 质检](../specs/SDD-20261224-f04-quality.md) 在 `MediaQualityInspectorTest` 通过 7 项、37 个断言。三组正常对照无误阻断，隔行推测仍有误报，生产样本待验证。未发布。
`feat/f04-quality`: [F04 QC](../specs/SDD-20261224-f04-quality.md) passed seven `MediaQualityInspectorTest` cases with 37 assertions. No false blocks on three controls. Interlace estimates had false positives; production samples remain unverified. Unreleased.

`feat/f06-covers`：[F06 智能封面](../specs/SDD-20261224-f06-covers.md) 基于本地 F03/F04 集成提交。23 秒合成样片选出 5.8、18、20.2 秒三帧。Homebrew `ffmpeg-full` 9.1 已实测 WebP；普通版缺少 `libwebp` 时，封面请求警告一次并回退 JPEG，雪碧图仍拒绝。真实片源盲评待开展，尚未发行。
`feat/f06-covers`: [F06 covers](../specs/SDD-20261224-f06-covers.md) builds on local F03/F04 integration. The 23-second synthetic clip yielded frames at 5.8, 18 and 20.2 seconds. Homebrew `ffmpeg-full` 9.1 produced WebP. Without `libwebp`, WebP cover requests warn once and fall back to JPEG; storyboards still reject. Blind evaluation on real titles remains open. Unreleased.

F06 集成验证：PHPUnit 735 项、2537 个断言、8 项既有跳过；Chrome 雪碧图回归通过。分别用 23 秒定帧率样片和 8 秒变帧率样片（前 4 秒 10 fps，后 4 秒 6 fps）手动复取全部六张推荐帧，时间与评分指标均一致。
F06 integration: 735 PHPUnit tests, 2537 assertions, eight known skips. Chrome storyboard regression passed. Manual selection reproduced timestamps and metrics for all six recommendations across the 23-second constant-rate clip and an eight-second variable-rate clip (four seconds each at 10 and 6 fps).

`feat/f07-motion`：[F07 动态预览](../specs/SDD-20261224-f07-motion.md) 用上述三帧生成 6 秒无音轨 MP4（320×180，15 fps，91,479 字节）。`MotionPreviewTest` 验证首帧、顺序、禁区、尾界、体积和损坏输入。`ffmpeg-full` 下三项预览套件共 21 项、122 个断言。默认版本全量 741 项、2592 个断言、8 项既有跳过。Chrome `npm run test:motion` 验证播放像素、触摸、模拟拒绝自动播放、授权失败和资源释放。真机待验，未发行。
`feat/f07-motion`: [F07 motion previews](../specs/SDD-20261224-f07-motion.md) produced a six-second video-only MP4 from those times (320×180, 15 fps, 91,479 bytes). `MotionPreviewTest` checks first frame, order, exclusions, tail, size and damaged input. The three preview suites passed 21 tests and 122 assertions under `ffmpeg-full`. Default build: 741 tests, 2592 assertions, eight known skips. Chrome `npm run test:motion` checked playback pixels, touch, simulated autoplay denial, authorization failure and disposal. Physical devices pending. Unreleased.

`feat/f11-subtitles`：[F11 外置字幕](../specs/SDD-20261224-f11-subtitles.md) 支持 UTF-8 SRT 和 WebVTT。`SubtitleConverterTest` 5 项、27 个断言通过。Chrome `npm run test:subtitles` 在三段各 2 秒的明文 HLS 上验证中文跨段、偏移、强制与听障标记、切换、关闭、拒绝加载、迟到响应和销毁。内嵌提取、图形字幕、真机和部署鉴权未验；尚未发行。
`feat/f11-subtitles`: [F11 external subtitles](../specs/SDD-20261224-f11-subtitles.md) supports UTF-8 SRT and WebVTT. `SubtitleConverterTest` passed five tests with 27 assertions. Chrome `npm run test:subtitles` checked spanning Chinese cues, offsets, forced and SDH flags, switching, disabling, denial, stale responses and disposal on three two-second clear HLS segments. Embedded extraction, bitmap subtitles, devices and deployment authorization remain unverified. Unreleased.

`feat/f17-quality-metrics`：[F17 参考画质对照](../specs/SDD-20261226-f17-quality-metrics.md) 在默认 FFmpeg 9.1 和 `ffmpeg-full` 下均通过 `VideoQualityComparatorTest` 6 项、36 个断言。5 秒 125 帧合成片同源 VMAF 均值 99.98，模糊并重新编码后 34.19，分段均值 p05 为 33.02（`vmaf_v0.6.1`，2 秒窗口）。拒绝重置时间后错开一帧的样片。缺滤镜或模型时保留 SSIM、PSNR。真实片源误判率待验，尚未发行。
`feat/f17-quality-metrics`: [F17 reference metrics](../specs/SDD-20261226-f17-quality-metrics.md) passed six `VideoQualityComparatorTest` cases and 36 assertions on both default FFmpeg 9.1 and `ffmpeg-full`. The five-second, 125-frame synthetic control averaged 99.98 VMAF against itself and 34.19 after blur and re-encoding, with segment mean p05 of 33.02 (`vmaf_v0.6.1`, two-second windows). A retimed one-frame shift was rejected. Missing filters or models for VMAF retained SSIM and PSNR. Real-title error rates remain unverified. Unreleased.

[F20 策略](../specs/SDD-20261227-f20-hardware-fallback.md)在 Apple M2 Max 完成[首版复验](F20.md)：115 条媒体通过，12/18 组可对照画质，600 秒素材 10/10，墙钟任务 386/386。硬件双档额外 IDR 仍会触发严格 GOP 拒绝。其他厂商仅有探测入口，尚未发布。
[F20 policies](../specs/SDD-20261227-f20-hardware-fallback.md) completed [first-scope trials](F20.md) on Apple M2 Max: 115 media passes, 12/18 eligible quality groups, 10/10 on a 600-second input and 386/386 wall jobs. Extra hardware ladder IDRs still fail strict GOP. Other vendors have probes only. Unreleased.

## 发行基线与后续计划
## Release baseline and next steps

- 已交付 4 项：F01 能力、F02 检查、F05 规划建议、F23 报告。自动决策和跨任务调度不在承诺内。
  Four shipped: F01 capabilities, F02 inspection, F05 advice and F23 reports. Automated decisions and cross-job scheduling are outside this scope.
- 发行时部分覆盖 7 项：F10 移动及多声道、F17 质量对照、[F20 硬编降级](F20.md)、F21 并发基准、F24 阶段进度、F25 续传异常、F28 重启接缝。F25 已通过 [RustFS 指定范围](E019-rustfs-deployment-surrogate.md)。
  Seven partial at release: F10 mobile and multichannel, F17 quality controls, [F20 hardware fallback](F20.md), F21 concurrency, F24 stage progress, F25 upload faults and F28 restart seams. F25 passed the [RustFS subset](E019-rustfs-deployment-surrogate.md).
- 基线待建 22 项：首批 [F03 雪碧图](../specs/SDD-20261224-f03-storyboard.md)（分支开发中）、F04 质检、F06 封面、F07 动态预览、F11 字幕。F06 依赖 F03/F04，F07 依赖 F06。
  22 missing at baseline. First: [F03 storyboards](../specs/SDD-20261224-f03-storyboard.md) (in development), F04 QC, F06 covers, F07 motion previews and F11 subtitles. F06 follows F03/F04; F07 follows F06.
- 后续：F08 波形、F09 元数据、F12 响度、F13 精剪、F14 章节、F18 按片优化、F19 场景分片、F22 HDR、F29 遥测、F30 DASH/CMAF。
  Later: F08 peaks, F09 metadata, F12 loudness, F13 clipping, F14 chapters, F18 per-title optimization, F19 scene cuts, F22 HDR, F29 telemetry and F30 DASH/CMAF.
- 另行研究：F15 片头片尾、F16 动态裁剪、F26 视频指纹、F27 音频指纹、F31 直播、F32 自动字幕、F33 超分辨率。
  Research: F15 intros, F16 reframing, F26 video fingerprints, F27 audio fingerprints, F31 live, F32 captions and F33 super-resolution.

- [F24 第三轮及独立审查修复](F24-matrix.md)：显式释放或放弃、阶段时限、按源媒体核对档位覆盖；未发行。
- [F24 round three and independent-review fix](F24-matrix.md): Explicit release or abandonment, stage deadlines and source-based rendition coverage; unreleased.
- [F25](F25.md)：阶段 1～7 已通过各轮独立验收，包括中断前持久化首次可信 HEAD。第三轮[隔离 RustFS](F25-rustfs.md)验证了 PUT、Range、真实媒体条件发布与旧会话；缺失 ListParts 分块摘要阻塞正式 Multipart。等待最终独立复审，尚未发行。
- [F25](F25.md): Stages 1–7 passed their independent reviews, including durability of the first trusted HEAD across interruption. Round three [isolated RustFS](F25-rustfs.md) verified PUT, Range, conditional publication of real media and retained sessions; missing ListParts part digests block production Multipart. Pending final independent review; unreleased.
