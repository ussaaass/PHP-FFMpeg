# F04 源片与成品质检
# F04 source and output quality checks

状态：Implementing。2026-12-24，基线 `master` `c5fa7ac9`。按[原评估](../evidence/features-after-rc3.md)单独检查可信、不可变、本地可解码文件。应用管理发布策略，不改变转码、恢复或媒体保护。
Status: Implementing. 2026-12-24, baseline `master` `c5fa7ac9`. Following the [assessment](../evidence/features-after-rc3.md), inspect trusted immutable local decodable files separately. Applications own publication policy. Transcoding, recovery and media protection stay unchanged.

`FFMpeg\Inspection\MediaQualityInspector::inspect` 复用 F02 快速探测。跳过封面、字幕与数据流，逐音视频轨解码，保留绝对流编号。报告黑场、冻结、静音区间，疑似削波、黑边、隔行帧计数及时间异常。区间为相对各轨首帧的秒数，尾段优先采用本轨时长，未知时结束时间可空。
`FFMpeg\Inspection\MediaQualityInspector::inspect` uses F02 quick probing. Decode each audio and video stream except cover art, preserving absolute indices. Report black, frozen and silent intervals, suspected clipping, border and interlace frame counts and timing issues. Times are seconds relative to each stream's first frame. Prefer stream duration at EOF and allow unknown ends.

仅明确标损的数据包可标为阻断。探测、扫描或解码失败单列为未完成，工具超时向调用方传播。内容信号仅供复核；静帧、正常黑尾、静音和时间偏移本身均不能证明损坏。可传入预期时长和容差。省略调用即可回退。
Only an explicitly corrupt packet can flag a block. Probe, scan and decode failures indicate incomplete checks. Tool timeouts propagate. Content signals are advisory: stills, black tails, silence and timestamp offsets alone cannot prove damage. Expected duration and tolerance are optional. Omit this call to roll back.

用合成正常运动、静帧、片尾、静音、满幅、黑边、损坏与多轨对照测区间误差和误阻断。控制样本无法推断生产误报率。
Measure interval error and false blocks with synthetic motion, stills, endings, silence, full scale, borders, damaged files and multiple streams. Controls do not establish production false positive rates.

## 报告解释
## Reading the report

`complete` 仅表示执行完成，`incomplete` 需查看 `failures`，`blocked` 优先且要求 FFprobe 数据包标志 `C`。`durationMismatch` 比较容器时长与预期值，超过容差才为真，未比较时为 `null`。`backwardDts` 统计各轨已知解码时间戳倒退次数，不比较相邻显示时间戳。每个进程独立超时，轨道越多需读取文件越多次。
`complete` means execution finished. Inspect `failures` for `incomplete`. `blocked` takes precedence and requires the FFprobe packet flag `C`. `durationMismatch` is true only outside the container duration tolerance and null without a comparison. `backwardDts` counts regressions in known per-track decode timestamps, ignoring presentation order. Each process has its own timeout. More tracks require more file reads.

黑场和冻结采用 FFmpeg 的 `blackdetect`、`freezedetect` 默认像素与噪声阈值，静音采用 −60 dB。已知区间至少 1 秒。`borderFrames` 统计任一侧至少 4 像素的有效裁剪候选。`possibleClippingFrames` 统计样本峰值达到 −0.001 dBFS 的音频帧，无法证明削波。`idetInterlacedCandidates` 与 `fieldOrder` 分列：测试中 115 帧的逐行运动图有 107 帧被推测为隔行。
Black and freeze detection use FFmpeg's default pixel and noise thresholds. Silence uses −60 dB. Known intervals must last at least one second. `borderFrames` counts valid crop candidates with at least four pixels on any edge. `possibleClippingFrames` counts audio frames with sample peaks at or above −0.001 dBFS, which cannot prove clipping. Keep `idetInterlacedCandidates` separate from `fieldOrder`: 107 of 115 progressive motion test frames were classified as interlaced.

`php vendor/bin/phpunit --filter MediaQualityInspectorTest`：正常运动、静帧黑尾及带黑边短黑闪三组均未阻断。10 fps 静帧与黑尾区间边界误差不超过 0.1 秒，双静音轨误差不超过 0.03 秒。截断样本不能通过；满幅峰值、损坏标志和倒退 DTS 使用模拟工具输出验证。
`php vendor/bin/phpunit --filter MediaQualityInspectorTest`: no blocks on the three controls (motion, still with black tail, bordered motion with a short black flash). Interval boundaries were within 0.1 seconds for the 10 fps still and black tail and 0.03 seconds for both silent tracks. Truncation prevented completion. Full-scale peaks, corrupt flags and backward DTS used simulated tool output.
