# F09 元数据清理
# F09 Metadata sanitization

状态：本地待审，2026-12-31。负责人：维护者；无关联 PR。依据 `7d2be7cc` 的 F09，基线为含 F24、F25 的 master，独立于 F08。
Status: local candidate, 2026-12-31. Owner: maintainers; no PR. Based on F09 at `7d2be7cc` and master with F24 and F25, independent of F08.

## 调查与选择
## Investigation and decision

`AudioMetadataTest` 和 `AddMetadataFilter::apply` 证明 null 使用 `-map_metadata -1 -vn`，后者同时排除画面和封面；非空参数追加字段并可映射 artwork。Audio、Video 的 save 与过滤器链不动。AbstractStreamableMedia 提供路径和 Driver。FFProbe 的 format、streams 经 AbstractData 映射和路径缓存，不是一份新鲜的流、章节、节目联合快照。F02 MediaInspector 的显示角仅为摘要，不能证明镜像；F01 的能力清单不能证明实际复用。F11 外挂字幕与本地内嵌流不同。沿用独立检查入口、F23 脱敏和 F24 先验证后发布原则，不复用其日志、恢复或 F25 远端指针。
`AudioMetadataTest` and `AddMetadataFilter::apply` show that null uses `-map_metadata -1 -vn`; the latter excludes both images and covers. Nonempty options add fields and can map artwork. Audio and Video save and filters stay intact. AbstractStreamableMedia provides paths and drivers. FFProbe format and streams use AbstractData mapping and path caching, not a fresh joint snapshot with chapters and programs. F02 MediaInspector display angle cannot prove reflection. F01 inventories cannot prove actual muxing. F11 external captions differ from embedded streams. Follow separate inspection, F23 redaction and F24 validation before publication without using their logs, recovery or F25 remote pointers.

Real A/B/C/D trials (`routes.txt`) used 1 s H.264/AAC, MKV and MP4. Global suppression alone removed titles here but lost Japanese; explicit negative global, stream and chapter maps still lost it. Explicit indices and language restored it. Per-chapter assignment restored CH09 without an FFmetadata parser. MP4 also exposed a text data track; do not assume arbitrary data is a chapter. Explicit maps only, no fallback encoding. An exit code alone proves neither removal nor playback.
真实 A/B/C/D 对照（`routes.txt`）使用一秒 H.264/AAC、MKV 与 MP4。仅关闭全局映射在这里删除了标题但丢失日语；分别关闭全局、流及章节映射仍丢失。显式索引和语言恢复日语。逐章赋值恢复 CH09，无需解析 FFmetadata。MP4 还暴露文本数据轨，不能假设任意数据就是章节。仅显式映射，不回退编码。退出码不足以证明清理或播放。
Real A/B/C/D trials are recorded with individual timings and sizes; the explicit mapping route is mandatory even on builds where global suppression happens to strip stream titles.

## 合约与失败
## Contract and failures

仅受控本地普通文件、同容器、固定几何。MetadataSanitizer 及 Audio、Video 的 inspectMetadata 和 sanitizeMetadata 为显式入口。MetadataPolicy::privacy 按容器、每流、每章独立选择，ASCII 大小写折叠、全键匹配、后缀和命名空间不扩展；语言作为播放属性。只处理探针可见字典，重复键被折叠时不可恢复。默认保留章节时间、清标题，可删章；默认丢封面、普通附件，也可拒绝；拒绝字体依赖、数据、时间码、节目及未知组合。
Only controlled local regular files, same container, fixed geometry. MetadataSanitizer and Audio/Video inspectMetadata and sanitizeMetadata are explicit. MetadataPolicy::privacy selects exact ASCII case-folded keys by format, stream and chapter, without expanding suffixes or namespaces; language is playback information. Only visible dictionaries are processed; collapsed duplicates cannot be recovered. Keep chapter times without titles or remove chapters. Drop covers and attachments or reject them. Reject font dependencies, data, timecode, programs and unknown combinations.

探测全部流、章节、节目、标签、方向矩阵、色彩及附加数据。仅复制允许的音视频字幕流。复探新文件，比较参数、声道、语言、处置、编解码配置、章节时间、时序及逐流包摘要；不接受表示变化或无法验证的组合。实际显示解码、PCM 和静态 HDR 帧信息另做实验。动态 HDR、画面、声音、字幕正文、隐写、未知私有信息和外部记录不保证。无转码、远端、任务系统或播放器变更。
Probe all streams, chapters, programs, tags, matrices, color and side data. Copy only approved AV and subtitle streams. Probe the new file independently; compare geometry, channels, languages, dispositions, codec configuration, chapter times, timing and per-stream packet digests. Reject representation changes or unverifiable combinations. Display decode, PCM and static HDR frames receive separate experiments. Dynamic HDR, pixels, sound, subtitle text, steganography, unknown private fields and external records are not covered. No transcoding, remote processing, job system or player changes.

命令使用数组、限时与有界管道，失败只提供阶段码。检查和计划不表示成功。正式报告只含统计、索引和边界。可信本机目录内用独立私有目录和同盘硬链接提交，失败仅清理本次暂存；需要完整输出空间。不可依赖缓存、覆盖目标、在操作期间修改源或共享不可信目录。只保证本地原子不覆盖，不保证掉电持久。回退为停用新入口。以真实哨兵、故障注入、竞争和回归验证，未测范围不宣称支持。
Array commands, deadlines and bounded pipes expose only stage codes on failure. Inspection and planning are not success. Reports contain counts, indices and boundaries only. Commit from a private directory by local hard link and clean only owned staging on failure; budget one full output. No cache, replacement, concurrent source mutation or untrusted directory writers. Atomic local no-clobber, not crash durability. Roll back by stopping calls. Validate with real sentinels, faults, races and regression; no claims for untested cases.
