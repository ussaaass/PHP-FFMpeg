# F01～F33 开发台账
# F01 to F33 development tracker

2026-12-24，基线 [v2.0.0](../releases/v2.0.0-readiness.md) `c5fa7ac9`。按已发行接口统计，保留[原始验收问题](features-after-rc3.md)。以下批次为建议顺序，不承诺发行日期。
2026-12-24, baseline [v2.0.0](../releases/v2.0.0-readiness.md) `c5fa7ac9`. Counts refer to shipped APIs. Keep the [original acceptance criteria](features-after-rc3.md). Batches indicate priorities, without release dates.

## 分支验证
## Branch verification

`feat/f03-storyboard`：`StoryboardTest` 与播放器 `npm run test:storyboard` 已通过。23 秒样例得到两页 JPEG、五段索引，尾段 3 秒。桌面 Chrome 验证像素、跨页、淘汰、迟到响应、拒绝加载、模拟触摸和销毁。未发布；真机和部署鉴权由接入方独立验收。
`feat/f03-storyboard`: `StoryboardTest` and player `npm run test:storyboard` passed. A 23-second clip produced two JPEG sheets and five cues with a three-second tail. Desktop Chrome checked pixels, transitions, eviction, stale responses, denial, simulated touch and disposal. Unreleased; verify devices and deployment authorization separately.

`feat/f04-quality`：[F04 质检](../specs/SDD-20261224-f04-quality.md) 在 `MediaQualityInspectorTest` 通过 7 项、37 个断言。三组正常对照无误阻断，隔行推测仍有误报，生产样本待验证。未发布。
`feat/f04-quality`: [F04 QC](../specs/SDD-20261224-f04-quality.md) passed seven `MediaQualityInspectorTest` cases with 37 assertions. No false blocks on three controls. Interlace estimates had false positives; production samples remain unverified. Unreleased.

`feat/f06-covers`：[F06 智能封面](../specs/SDD-20261224-f06-covers.md) 基于本地 F03/F04 集成提交。`CoverSelectorTest` 11 项、55 个断言通过。23 秒合成样片选出 5.8、18、20.2 秒三帧。JPEG 已实测，当前 FFmpeg 缺少 `libwebp`，仅验证拒绝路径。真实片源盲评待开展，尚未发行。
`feat/f06-covers`: [F06 covers](../specs/SDD-20261224-f06-covers.md) builds on local F03/F04 integration. `CoverSelectorTest` passed 11 cases with 55 assertions. The 23-second synthetic clip yielded frames at 5.8, 18 and 20.2 seconds. JPEG verified; local FFmpeg lacks `libwebp`, so only rejection was tested. Blind evaluation on real titles remains open. Unreleased.

F06 集成验证：PHPUnit 735 项、2537 个断言、8 项既有跳过；Chrome 雪碧图回归通过。分别用 23 秒定帧率样片和 8 秒变帧率样片（前 4 秒 10 fps，后 4 秒 6 fps）手动复取全部六张推荐帧，时间与评分指标均一致。
F06 integration: 735 PHPUnit tests, 2537 assertions, eight known skips. Chrome storyboard regression passed. Manual selection reproduced timestamps and metrics for all six recommendations across the 23-second constant-rate clip and an eight-second variable-rate clip (four seconds each at 10 and 6 fps).

## 发行基线与后续计划
## Release baseline and next steps

- 已交付 4 项：F01 能力、F02 检查、F05 规划建议、F23 报告。自动决策和跨任务调度不在承诺内。
  Four shipped: F01 capabilities, F02 inspection, F05 advice and F23 reports. Automated decisions and cross-job scheduling are outside this scope.
- 部分覆盖 7 项：F10 移动及多声道、F17 质量对照、F20 硬编降级、F21 并发基准、F24 阶段进度、F25 续传异常、F28 重启接缝待验。F25 已通过 [RustFS 指定范围](E019-rustfs-deployment-surrogate.md)。
  Seven partial: F10 mobile and multichannel, F17 quality controls, F20 hardware fallback, F21 concurrency, F24 stage progress, F25 upload faults and F28 restart seams need evidence. F25 passed the [RustFS subset](E019-rustfs-deployment-surrogate.md).
- 基线待建 22 项：首批 [F03 雪碧图](../specs/SDD-20261224-f03-storyboard.md)（分支开发中）、F04 质检、F06 封面、F07 动态预览、F11 字幕。F06 依赖 F03/F04，F07 依赖 F06。
  22 missing at baseline. First: [F03 storyboards](../specs/SDD-20261224-f03-storyboard.md) (in development), F04 QC, F06 covers, F07 motion previews and F11 subtitles. F06 follows F03/F04; F07 follows F06.
- 后续：F08 波形、F09 元数据、F12 响度、F13 精剪、F14 章节、F18 按片优化、F19 场景分片、F22 HDR、F29 遥测、F30 DASH/CMAF。
  Later: F08 peaks, F09 metadata, F12 loudness, F13 clipping, F14 chapters, F18 per-title optimization, F19 scene cuts, F22 HDR, F29 telemetry and F30 DASH/CMAF.
- 另行研究：F15 片头片尾、F16 动态裁剪、F26 视频指纹、F27 音频指纹、F31 直播、F32 自动字幕、F33 超分辨率。
  Research: F15 intros, F16 reframing, F26 video fingerprints, F27 audio fingerprints, F31 live, F32 captions and F33 super-resolution.
