# F17 参考视频画质对照
# F17 reference video quality metrics

状态：Implementing。2026-12-26，基线 `master` `c5fa7ac9`。依据[原始验收问题](../evidence/features-after-rc3.md)为同一来源的可信不可变本地样片提供独立对照。保留原有硬件基准，不改变转码、媒体保护和发布策略。
Status: Implementing. 2026-12-26, baseline `master` `c5fa7ac9`. Following the [assessment](../evidence/features-after-rc3.md), compare trusted immutable local samples from the same source. Leave hardware benchmarks, transcoding, protection and publication unchanged.

`VideoQualityComparator::compare` 先传参考片，再传转码片。F02 选择唯一非封面视频轨。首版最多 18000 帧，限同尺寸、方形像素、无旋转、逐行 SDR `yuv420p`。检查色彩声明、逐帧显示时间与时长，不缩放、不自动校时、不补帧。双方均未声明的色彩属性需标明未知。
`VideoQualityComparator::compare` takes the reference first and the rendition second. F02 selects the sole non-cover video stream. Limit pairs to 18,000 frames of equal-size, square-pixel, unrotated progressive SDR `yuv420p`. Check color declarations, frame presentation times and durations. No scaling, automatic realignment or frame padding. Flag color fields missing from both inputs.

在时间检查之外，以低分辨率亮度比较相邻帧，明显错位时拒绝。此启发式检查无法证明来源一致，静止、重复、极度降质或局部错位仍需人工核查。调用方须保证同源。
In addition to timing checks, compare low-resolution luminance against neighboring frames and reject clear shifts. This heuristic cannot establish provenance. Static, repeated, heavily degraded or locally shifted material still needs review. Callers must ensure a common source.

用 F01 确认滤镜，记录 FFmpeg 版本及内置 VMAF 模型。缺滤镜或模型时明确跳过 VMAF，其他执行错误拒绝。报告全片及每个半开时间段的均值、帧级第 5 百分位和各段均值的第 5 百分位。不同模型和处理条件不能直接横比。停用调用即可回退。
Use F01 for filter inventory. Report FFmpeg version and the built-in VMAF model. Explicitly skip VMAF when its filter or model is missing; reject other execution failures. Report overall and per-window means and frame p05, plus p05 across segment means. Windows are half-open. Avoid comparisons across different models or processing conditions. Omit the call to roll back.

验收：同源、降质、时间错位、重置时间后的错帧、缺模型、尾段、色彩与尺寸不符。相同输入不要求 VMAF 满分。
Verify identical, degraded, timestamp-shifted and retimed frame-shifted pairs, missing models, partial tails, color and dimension mismatches. Identical inputs need not score perfect VMAF.

## 判定与统计
## Checks and pooling

以微秒核对连续 PTS 和末帧时间，按首帧相对时间分窗，仅统计有帧起点的窗口。16×9 灰度缩略图仅用于对齐检查。比较当前与前后最多三帧的平均绝对差，当前差值超过 32 拒绝。差值跨度至少 0.5 的帧中，超过 40% 的当前差值大于最佳差值的 1.25 倍加 0.25 时拒绝。无有效运动证据标为 `inconclusive`。这些是合成样片上的启发式阈值，不能作为上线质量门槛。
Check continuous PTS and final frame end in microseconds. Group frame starts relative to the first frame, skipping empty windows. Use 16×9 gray thumbnails for alignment only. Compare mean absolute errors at zero and up to three frames either side. Reject current error above 32. Among frames with error spread at least 0.5, reject if over 40% exceed 1.25 times the best error plus 0.25. Mark insufficient motion evidence `inconclusive`. These synthetic-sample heuristics are not release thresholds.

`ssim` 为 FFmpeg `All`，`psnrDb` 为全分量 `psnr_avg`，汇总时先还原归一化均方误差，取均值后再转分贝，零误差写为字符串 `inf`。VMAF 使用指定内置模型。帧均值等权，分段低分位以各段等权，使用升序第 `ceil(n × 0.05)` 项。与旧脚本的亮度 PSNR 和 `float_ssim` 分开解释。
Use FFmpeg SSIM `All` and all-component `psnr_avg`. For pooled `psnrDb`, average normalized squared errors before converting back to decibels. Encode zero error as the string `inf`. Use the named built-in VMAF model. Weight frames equally within means and segments equally for segment p05. Take ascending rank `ceil(n × 0.05)`. Interpret separately from the earlier script's luma PSNR and `float_ssim`.
