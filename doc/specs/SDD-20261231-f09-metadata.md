# F09 元数据清理
# F09 Metadata sanitization

状态：本地待审，2026-12-31。负责人：维护者；无关联 PR。依据 `7d2be7cc` 的 F09，基线为含 F24、F25 的 master，独立于 F08。
Status: local candidate, 2026-12-31. Owner: maintainers; no PR. Based on F09 at `7d2be7cc` and master with F24 and F25, independent of F08.

## 调查与选择
## Investigation and decision

`AudioMetadataTest` 和 `AddMetadataFilter::apply` 证明 null 使用 `-map_metadata -1 -vn`，后者同时排除画面和封面；非空参数追加字段并可映射 artwork。Audio、Video 的 save 与过滤器链不动。AbstractStreamableMedia 提供路径和 Driver。FFProbe 的 format、streams 经 AbstractData 映射和路径缓存，不是一份新鲜的流、章节、节目联合快照。F02 MediaInspector 的显示角仅为摘要，不能证明镜像；F01 的能力清单不能证明实际复用。F11 外挂字幕与本地内嵌流不同。沿用独立检查入口、F23 脱敏和 F24 先验证后发布原则，不复用其日志、恢复或 F25 远端指针。
`AudioMetadataTest` and `AddMetadataFilter::apply` show that null uses `-map_metadata -1 -vn`; the latter excludes both images and covers. Nonempty options add fields and can map artwork. Audio and Video save and filters stay intact. AbstractStreamableMedia provides paths and drivers. FFProbe format and streams use AbstractData mapping and path caching, not a fresh joint snapshot with chapters and programs. F02 MediaInspector display angle cannot prove reflection. F01 inventories cannot prove actual muxing. F11 external captions differ from embedded streams. Follow separate inspection, F23 redaction and F24 validation before publication without using their logs, recovery or F25 remote pointers.

真实 A/B/C/D 对照（`routes.txt`）使用一秒 H.264/AAC、MKV 与 MP4。仅关闭全局映射在这里删除了标题但丢失日语；分别关闭全局、流及章节映射仍丢失。显式索引和语言恢复日语。逐章赋值恢复 CH09，无需解析 FFmetadata。MP4 还暴露文本数据轨，不能假设任意数据就是章节。仅显式映射，不回退编码。退出码不足以证明清理或播放。
Real A/B/C/D trials (`routes.txt`) used 1 s H.264/AAC, MKV and MP4. Global suppression alone removed titles here but lost Japanese; explicit negative global, stream and chapter maps still lost it. Explicit indices and language restored it. Per-chapter assignment restored CH09 without an FFmetadata parser. MP4 also exposed a text data track; do not assume arbitrary data is a chapter. Explicit maps only, no fallback encoding. An exit code alone proves neither removal nor playback.

## 修订后的发布条件
## Revised publication conditions

审查发现最终解码退出前替换路径可发布原件。`StagedOutput` 先要求单链接、非空普通文件，再以打开的句柄及私有硬链接固定对象。输出探测检查路径和大小；各子进程结束核对类型、设备、inode、大小、链接数。验证前后通过同一描述符按最多 1 MiB 分块比较 SHA-256；源路径另查身份。最后一次校验后从私有链接原子建目标，再对正式目标做身份核对。仅在自己建链成功且目标仍指向固定 inode 时尝试撤回异常发布。超时检查贯穿摘要读取。暂存路径和固定链接仅在本次私有目录内清理。
Review reproduced source publication when a child replaced the path just before decode exit. `StagedOutput` requires a nonempty regular file with one link and pins it with an open handle and a private hard link. Check the probe path and size, then type, device, inode, size and link count after each child. Compare SHA-256 on the same descriptor in chunks up to 1 MiB before and after validation; check the source separately. After a final check, atomically link from the private name and check the published identity. Roll back a failed postcondition only after successful linking and only while the target still names the pinned inode. Digest reads check the deadline. Cleanup owns only staging names within this operation’s directory.

假设 POSIX 本地文件系统、稳定目录、可信工具、无后台写者。固定链接与媒体文件共享内容，不能冻结 inode。持续替换和可见修改应失败；同权限恶意写者在两次观察间改写又还原、最终摘要后写入、调换父目录、伪造工具结果或进程崩溃均不在保证内。详见[指南](../F09-metadata-guide.md)及[反向验证](../evidence/F09-matrix.md)。
Assume a local POSIX filesystem, stable directories, trusted tools and no background writers. The private link shares bytes and cannot freeze the inode. Persistent replacement and visible mutation must fail. A hostile peer rewriting and restoring between observations, writing after the last digest, swapping directories, lying tools and crashes are outside the guarantee. See the [guide](../F09-metadata-guide.md) and [negative tests](../evidence/F09-matrix.md).

语言以 `MetadataPolicy::LANGUAGES` 的完整条目匹配；标准扩展和私有扩展均拒绝。`RemuxVerifier` 按容器和作用域限制例外，逐次累加输出中非显式保留的技术字段。没有可靠来源证明时只报告符合规则的出现次数。
Match entire language entries in `MetadataPolicy::LANGUAGES`; reject standard and private extensions. `RemuxVerifier` limits exceptions by container and scope and adds every technical occurrence outside retained fields. Counts describe observed matches without asserting provenance.

## 合约与失败
## Contract and failures

仅受控本地普通文件、同容器、固定几何。MetadataSanitizer 及 Audio、Video 的 inspectMetadata 和 sanitizeMetadata 为显式入口。MetadataPolicy::privacy 按容器、每流、每章独立选择，ASCII 大小写折叠、全键匹配、后缀和命名空间不扩展；语言作为播放属性。只处理探针可见字典，重复键被折叠时不可恢复。默认保留章节时间、清标题，可删章；默认丢封面、普通附件，也可拒绝；拒绝字体依赖、数据、时间码、节目及未知组合。
Only controlled local regular files, same container, fixed geometry. MetadataSanitizer and Audio/Video inspectMetadata and sanitizeMetadata are explicit. MetadataPolicy::privacy selects exact ASCII case-folded keys by format, stream and chapter, without expanding suffixes or namespaces; language is playback information. Only visible dictionaries are processed; collapsed duplicates cannot be recovered. Keep chapter times without titles or remove chapters. Drop covers and attachments or reject them. Reject font dependencies, data, timecode, programs and unknown combinations.

探测全部流、章节、节目、标签、方向矩阵、色彩及附加数据。仅复制允许的音视频字幕流。复探新文件，比较参数、声道、语言、处置、编解码配置、章节时间、时序及逐流包摘要；不接受表示变化或无法验证的组合。实际显示解码、PCM 和静态 HDR 帧信息另做实验。动态 HDR、画面、声音、字幕正文、隐写、未知私有信息和外部记录不保证。无转码、远端、任务系统或播放器变更。
Probe all streams, chapters, programs, tags, matrices, color and side data. Copy only approved AV and subtitle streams. Probe the new file independently; compare geometry, channels, languages, dispositions, codec configuration, chapter times, timing and per-stream packet digests. Reject representation changes or unverifiable combinations. Display decode, PCM and static HDR frames receive separate experiments. Dynamic HDR, pixels, sound, subtitle text, steganography, unknown private fields and external records are not covered. No transcoding, remote processing, job system or player changes.

命令使用数组、限时与有界管道，失败只提供阶段码。检查和计划不表示成功。正式报告只含统计、索引和边界。可信本机目录内用独立私有目录和同盘硬链接提交，失败仅清理本次暂存；需要完整输出空间。不可依赖缓存、覆盖目标、在操作期间修改源或共享不可信目录。只保证本地原子不覆盖，不保证掉电持久。回退为停用新入口。以真实哨兵、故障注入、竞争和回归验证，未测范围不宣称支持。
Array commands, deadlines and bounded pipes expose only stage codes on failure. Inspection and planning are not success. Reports contain counts, indices and boundaries only. Commit from a private directory by local hard link and clean only owned staging on failure; budget one full output. No cache, replacement, concurrent source mutation or untrusted directory writers. Atomic local no-clobber, not crash durability. Roll back by stopping calls. Validate with real sentinels, faults, races and regression; no claims for untested cases.
