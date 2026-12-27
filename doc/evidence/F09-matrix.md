# F09 能力与故障矩阵
# F09 capability and fault matrix

沿用原始 A、V 编号。M 为 [matrix.py](../../experiments/f09/matrix.py) 的独立记录，方法名指 `MetadataSanitizerTest`。R 表示真实媒体执行，T 为自动化，I 为受控注入，拒绝表示未发布。局部证据不能推广到整个格式。见[实验](F09.md)及[使用指南](../F09-metadata-guide.md)。
Original A and V numbering. M identifies records from [matrix.py](../../experiments/f09/matrix.py); method names refer to `MetadataSanitizerTest`. R denotes real media, T automation, I controlled injection. Rejection means no publication. Evidence applies to fixtures only. See [experiments](F09.md) and [usage](../F09-metadata-guide.md).

## 原始场景
## Original cases

|ID|场景 / Case|证据和结果 / Evidence and outcome|
|---|---|---|
|A01|MP4 标题作者 / title and artist|R M01 removed|
|A02|模拟坐标 / synthetic GPS|R M01 removed|
|A03|QuickTime ISO6709 位置 / location|R M48 removed|
|A04|制造商和型号 / make and model|R M48 removed|
|A05|创建时间和日期 / creation time and date|R M01 + M48 removed|
|A06|自定义键 / QuickTime custom keys|R M48 removed|
|A07|容器与视频同名 / format and video title|R M50 removed|
|A08|音轨标签 / audio title|R M50 removed|
|A09|字幕标签 / subtitle title|R M50 removed|
|A10|章节标题及自定义键 / chapter title and custom key|R M50 removed|
|A11|章节时间 / chapter timing|R M45, M50 preserved|
|A12|显式删章 / drop chapters|R T RealPrivacyAndScopeIsolation|
|A13|保留标题 / keep title|R M03 exact|
|A14|分范围保留 / retain by scope|R T RealPrivacyAndScopeIsolation: format, audio, chapter only|
|A15|未知键 / custom tags|R M41, M48; 500-key fixture; literal scans limited to listed markers|
|A16|多语引号换行 / Unicode, quotes, newline|R T AudioApiAndLiteralUnicode FLAC|
|A17|重复及大小写 / duplicates and case|T PlanIsImmutableAndExact; collapsed physical duplicates 未验证 / unverified|
|A18|零度 / normal|R M01 RGB|
|A19|旋转 / rotation 90|R M04 RGB|
|A20|旋转 / rotation 180|R M05 RGB|
|A21|旋转 / rotation 270|R M06 RGB; M07–09 mirrors and combination|
|A22|非方形像素 / SAR and DAR|R M11 4:3 SAR|
|A23|色彩 / BT.709|R M13 matrix only; primaries and transfer not established / 未证实原色与传递函数|
|A24|范围 / full and limited|R M13 pc, M12 tv|
|A25|十位 / 10-bit|R M14–15 HEVC yuv420p10le|
|A26|静态 HDR / static metadata|R M14 first-frame mastering and light levels equal; dynamic HDR 未验证 / unverified|
|A27|双语音轨 / dual audio|R M37 jpn, eng|
|A28|默认音轨 / default audio|R M37 1,0; T RealPrivacyAndScopeIsolation|
|A29|六声道 / 5.1|R M31 AAC PCM comparison|
|A30|强制字幕 / forced subtitles|R M36 WebVTT, M50 SRT; M34 mov_text 拒绝 / rejected at verify|
|A31|字体依赖 / ASS and fonts|R M35, M47 plan 拒绝 / rejected; synthetic attachment, SSA rendering 未验证 / unverified|
|A32|MP3 封面 / artwork|R M25 dropped, M26 rejected|
|A33|M4A 封面 / attached picture|R M27 dropped, M28 rejected|
|A34|FLAC 图片 / picture|R M29 dropped, M30 rejected|
|A35|普通附件 / attachment|R M39 dropped|
|A36|未知附件及隐藏名 / opaque hidden attachment|R M49 dropped|
|A37|时间码 / tmcd|R M32 plan 拒绝 / rejected|
|A38|模拟遥测 / data track|R M33 MPEG-TS plan 拒绝 / rejected; container also unsupported|
|A39|纯音频 / audio only|R M19–21, M23–24; M22 Ogg/Vorbis verify 拒绝 / rejected|
|A40|纯视频 / video only|R M01, M16–18|
|A41|无可见标签 / no visible tags|R M51 WAV|
|A42|重复清理 / repeat|R M02, M38/40/42/44/46; semantic only|
|A43|损坏源 / broken input|T DamagedHeaderTruncationAndEmptySource: input 拒绝 / rejected|
|A44|截断源 / truncated source|T same method, 16-byte prefix rejected; readable pre-existing truncation 未验证 / unverified|
|A45|无有效流 / no valid stream|T same method, empty file rejected|
|A46|非零退出 / FFmpeg exit 4|I ProcessFailuresAndRedaction: remux|
|A47|探测失败 / FFprobe exit 9|I same method: input|
|A48|残留标签 / residual tags|I V01–03|
|A49|播放差异 / playback mismatch|I V04/06/07/08|
|A50|音轨丢失 / missing audio|I V05|
|A51|超时 / timeout|I ProcessFailuresAndRedaction: remux|
|A52|相同路径 / same path|R T AliasesAndConflicts: stage|
|A53|软硬链接 / symlink and hard link|R T AliasesAndConflicts: stage|
|A54|目标存在 / existing destination|R T AliasesAndConflicts; I P13|
|A55|进程竞争 / competing workers|R T P12|
|A56|异常回收 / cleanup|I P01–15|
|A57|脱敏 / redaction|T RealPrivacyAndScopeIsolation, ProcessFailuresAndRedaction; report and exception message only|
|A58|旧接口 / legacy Audio|T AudioMetadataTest add, artwork, remove|
|A59|新鲜探测 / fresh output probe|I V11, V13|
|A60|全量解码对照 / full decode comparison|R M50 RGB, PCM and SRT; M37 both audio tracks|

## 原始反向验证
## Original negative checks

以下均为自动故障注入并拒绝发布。V01–03、05–07、14–15 对应 `testRejectsSubstitutedRemux`，V04、08–10 对应 `testNoPublicationAfterMatrixColorAssetOrDataMutation`。原来重用 V11–13 的丢字幕、丢章节、等长静音三组保留为 `extra`，均拒绝。
All are automated injected failures with publication rejected. V01–03, 05–07 and 14–15 use `testRejectsSubstitutedRemux`; V04 and 08–10 use `testNoPublicationAfterMatrixColorAssetOrDataMutation`. Missing subtitle, missing chapter and equal-length muted audio previously labeled V11–13 remain as rejected `extra` cases.

|ID|故障 / Fault|阶段 / Stage|
|---|---|---|
|V01|容器残留 / format title|verify|
|V02|流残留 / stream title|verify|
|V03|章节残留 / chapter title|verify|
|V04|方向变化 / rotation|verify|
|V05|删除音轨 / missing audio|verify|
|V06|语言变化 / language|verify|
|V07|默认轨变化 / default disposition|verify|
|V08|色彩变化 / color|verify|
|V09|残留封面 / retained cover|verify|
|V10|新增数据 / timecode data|verify|
|V11|旧路径干净缓存 / stale clean JSON|verify, V11CachedCleanProbeFromAnotherPath|
|V12|退出零但空或无效 / exit zero, empty or unreadable|remux or probeOutput, ProcessFailuresAndRedaction|
|V13|验证中损坏 / damage after probe|verify, FreshOutputProbeBypassesOldMetadataAndDetectsLateDamage|
|V14|可读短片 / readable 0.3 s excerpt|verify|
|V15|伪造技术字段 / forged audio encoder|verify; GeneratedCountsAndForgedTechnicalFields also injects wrong scopes|

## 发布故障
## Publication faults

`testStagedOutputFault` 使用 [inject.php](../../experiments/f09/inject.php) 在真实命令完成后记录阶段和修改前后身份及摘要。每行检查源、另一媒体、目标及私有目录；P12 独立启动两个 PHP 进程，核对成功者摘要和失败者阶段。测试只覆盖受控故障，无法模拟任意本地对手。
`testStagedOutputFault` uses [inject.php](../../experiments/f09/inject.php) to record phase, identity and digest around changes after real commands. It checks the source, another file, target and staging. P12 independently runs two PHP processes and checks the winner digest and loser stage. Controlled faults do not model arbitrary local adversaries.

|ID|命中 / Trigger|结果 / Outcome|
|---|---|---|
|P01|输出探测后 / after output probe|verify|
|P02|源包扫描后 / after source packets|verify|
|P03|输出包扫描后 / after output packets|verify|
|P04|解码后换原件 / restore original after decode|verify|
|P05|同长度换 inode 改内容 / equal size, different inode and bytes|verify|
|P06|原地首字节 / same inode, first byte|digestAfter|
|P07|软链接 / symlink to source|verify|
|P08|硬链接 / hard link to source|verify|
|P09|带禁止标签的可解码替代 / decodable forbidden title|verify|
|P10|末段截断 / truncate after decode|verify|
|P11|文件中部单字节 / one middle byte in place|digestAfter|
|P12|两个工作进程 / two workers|one verified, one stage or publish conflict|
|P13|抢先创建目标 / target appears after decode|publish, winner unchanged|
|P14|输出包扫描后异常 / nonzero after output packets|verify|
|P15|别的任务文件硬链接 / alias another task file|verify, other file unchanged|
