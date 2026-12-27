# F11 外置字幕与转换
# F11 external subtitles and conversion

状态：Implementing。2026-12-24，基线 `master` `c5fa7ac9`。按[原始验收问题](../evidence/features-after-rc3.md)先支持外置 UTF-8 SRT 和 WebVTT。内嵌提取、ASS、图形字幕、翻译和自动识别不在首版范围。
Status: Implementing. 2026-12-24, baseline `master` `c5fa7ac9`. Following the [assessment](../evidence/features-after-rc3.md), start with external UTF-8 SRT and WebVTT. Embedded extraction, ASS, bitmap subtitles, translation and transcription are outside this revision.

`SubtitleConverter::convert` 接收一轨正文、格式、标识、语言、名称、视频时长、可选正负毫秒偏移、强制和听障标记。返回轨道描述、纯文本 WebVTT 与警告。使用从零开始的连续视频时间轴，正偏移延迟，裁到 `[0, durationMs)`，丢弃完全越界的字幕，允许重叠，跨分片字幕保持完整。无有效字幕、时间非法或存在独立时间映射时拒绝。
`SubtitleConverter::convert` accepts one track's contents, format, ID, language, label, video duration, optional signed millisecond offset, forced and SDH flags. Return track metadata, plain-text WebVTT and warnings. Use a continuous zero-based video timeline. Positive offsets delay cues. Clip to `[0, durationMs)`, drop outside cues, allow overlaps and keep spanning cues intact. Reject empty results, invalid timing and separate timestamp maps.

限输入 4 MiB、5 万条。仅支持按空行分隔的文本字幕，时间精度毫秒，输出重建时间码并省略编号。报告样式、定位损失及裁剪。整轨明文独立鉴权，不写入 HLS 清单、V2、实验 UMP 或恢复索引。
Limit input to 4 MiB and 50,000 cues. Support blank-line-separated text cues with millisecond timing. Regenerate timestamps and omit identifiers. Report lost styling, positioning and clipping. Authorize whole plaintext tracks independently. No HLS manifest, V2, experimental UMP or recovery index changes.

`attachSubtitles` 默认关闭，应用决定是否自动选择强制轨，听障轨使用 `captions`。仅向宿主请求选中标识，切换、关闭和销毁时取消加载并释放自有轨道。加载失败不影响视频。停用调用即可回退。
`attachSubtitles` starts off. Applications decide whether to select forced tracks; SDH uses `captions`. Request only the selected ID from the host. Cancel loading and release owned tracks on switch, disable and disposal. Loading failure leaves playback intact. Omit the calls to roll back.

验收：中文跨段、正负偏移、格式错误、样式损失、重叠、强制与听障标记、浏览器切换和关闭、授权失败及迟到响应。
Verify spanning Chinese cues, signed offsets, invalid formats, style loss, overlaps, forced and SDH flags, browser switching and disabling, denied requests and stale responses.
