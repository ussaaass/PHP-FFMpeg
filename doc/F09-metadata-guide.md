# F09 本地元数据清理
# F09 local metadata sanitization

仅处理可信、独立、操作期间不变的本地普通文件。源和目标使用相同容器及扩展名，目标必须不存在。预留一份输出空间。音视频内容、字幕正文、压缩流内的 SEI、隐写和任意私有字段不在清理保证内。清理不等于匿名化。
Use trusted, self-contained local regular files that stay unchanged throughout the operation. Choose the same container and extension and an absent target. Allow space for one output. Audio, video, subtitle bodies, in-band SEI, steganography and arbitrary private fields are outside the removal guarantee. This does not anonymize content.

```php
use FFMpeg\Metadata\MetadataPolicy;
use FFMpeg\Metadata\MetadataSanitizer;

$service = new MetadataSanitizer('ffmpeg', 'ffprobe', 300);
$policy = MetadataPolicy::privacy();
$plan = $service->inspect($source, $policy);
if ($plan->jsonSerialize()['status'] === 'planned') {
    $report = $service->sanitize($source, $newPath, $policy);
    echo json_encode($report, JSON_THROW_ON_ERROR);
}
```

已打开的 Audio、Video 可调用 `$media->inspectMetadata($policy)` 和 `$media->sanitizeMetadata($newPath, $policy)`，使用原路径和驱动配置。普通 `save()`、历史 Audio 标签和 artwork 过滤器不变。检查只返回 `planned` 或 `unsupported`，探测失败可抛异常。正式执行重新制定计划；仅 `published` 的 `verified()` 为真。错误按阶段抛出，`digestAfter` 表示复核完整内容阶段，`publish` 包含目标冲突。失败后核实目标归属，勿强制覆盖。
Opened Audio and Video expose `$media->inspectMetadata($policy)` and `$media->sanitizeMetadata($newPath, $policy)` using the source path and configured drivers. Normal `save()` and legacy Audio tags and artwork filters are unchanged. Inspection reports `planned` or `unsupported`; probing can throw. Execution replans and only `published` returns true from `verified()`. Exceptions identify stages: `digestAfter` covers the final content check and `publish` includes conflicts. Check ownership after failure; never force replacement.

## 保留策略
## Retention policy

默认按范围清除可见标签，保留支持的播放语言和章节时间。封面及普通附件默认删除；`withCovers`、`withAttachments` 可传 `MetadataPolicy::REJECT`。`withChapters(MetadataPolicy::DROP)` 删除章节。以下主动保留可能暴露个人信息；每步返回新对象，字段名按 ASCII 大小写折叠后全名匹配，不扩展命名空间和语言后缀。保留字段为空、重复、非法 UTF-8 或超过 4096 字节时拒绝。探针已折叠的重复键、已替换的无效字符无法还原。
Default removal is scoped to visible tags; supported playback languages and chapter times stay. Drop covers and ordinary attachments, or pass `MetadataPolicy::REJECT` to `withCovers` or `withAttachments`. Use `withChapters(MetadataPolicy::DROP)` to remove chapters. Explicit retention below may expose personal information. Each call returns a new policy. ASCII case-folded names match exactly without namespace or language suffix expansion. Empty, duplicate, invalid UTF-8 or over-4096-byte selected values are rejected. Duplicate keys or invalid bytes already normalized by the probe cannot be reconstructed.

```php
$custom = $policy->keepFormatTags(['title'])
    ->keepStreamTags(['title'], 'audio')
    ->keepChapterTags(['title']);
```

语言仅接受 [MetadataPolicy](../src/FFMpeg/Metadata/MetadataPolicy.php) 中的有限完整列表，按大小写无关方式选择，原样回写并逐字验证。音频、视频、字幕均拒绝私有 `-x-`、标准扩展如 `-u-`、未知扩展及未列入的代码；显式保留 `language` 也不绕过。支持部分文字系统及地区组合。MKV 实测 `eng/jpn/zho/en-US/zh-CN/zh-Hans/zh-Hant/pt-BR` 往返；`und` 在本机 MKV 为缺省。MP4 实测 `eng/jpn/zho/und`，其余五种复合标签生成源时即不可见，私有串可能被截成 `eng`，不能据此宣称已清除原串。回写后丢失或变化会拒绝发布。
Languages use the finite whole-tag list in [MetadataPolicy](../src/FFMpeg/Metadata/MetadataPolicy.php), selected case-insensitively, written unchanged and checked exactly. Audio, video and subtitle tracks reject private `-x-`, standard extensions such as `-u-`, unknown extensions and unlisted codes even when explicitly retaining `language`. Selected scripts and regions are supported. MKV round-tripped `eng/jpn/zho/en-US/zh-CN/zh-Hans/zh-Hant/pt-BR`; local MKV omitted `und`. MP4 preserved `eng/jpn/zho/und`. The five compound tags were already absent at fixture creation, and a private tag could reduce to `eng`; this proves no removal. Loss or change during remux prevents publication.

## 报告与部署
## Reports and deployment

`inputTags` 为容器、全部流（含丢弃资源）及章节字典长度之和；`retainedTags` 为策略选中的出现次数（含语言）；`excludedTags` 为前两项之差。`generated` 在输出中逐作用域累计非保留、符合容器技术规则的字段，例如两轨 MKV 的 `duration:2`。显式保留优先。名称或值相同不能证明来源；生成字段可能和原值相同。`seconds` 按阶段计秒。报告不附原值、路径、命令或错误输出。启用 `zend.exception_ignore_args=1`，禁止记录命令、调用参数及对象内部状态；同机观察者可能看到进程参数。
`inputTags` sums format, all stream (including dropped assets) and chapter dictionaries. `retainedTags` counts selected occurrences including language. `excludedTags` is their difference. `generated` sums non-retained output occurrences matching container rules across scopes, for example `duration:2` for two MKV tracks. Explicit retention takes precedence. Matching names and values cannot establish origin; regenerated values may equal input. `seconds` reports stage times. Reports omit raw values, paths, commands and diagnostics. Set `zend.exception_ignore_args=1` and avoid logging commands, arguments and internals. Local observers may see process arguments.

依赖 64 位 POSIX、本地同盘硬链接、稳定的可信目录和可信子进程。独立复探，逐流比较播放属性、时间轴及包摘要，完整解码输出音视频，验证前后核对固定文件内容。无覆盖建链提供原子可见性，不保证掉电持久、进程崩溃后清理或防御同权限恶意写者。Ogg/Vorbis、mov_text 样本验证失败；ASS 及字体依赖、时间码和遥测拒绝。见[设计](specs/SDD-20261231-f09-metadata.md)、[矩阵](evidence/F09-matrix.md)、[实验](evidence/F09.md)和[示例](../examples/f09.php)。
Requires 64-bit POSIX, local same-filesystem hard links, stable trusted directories and trusted children. Fresh probes, playback comparisons, per-track packet and timeline digests, full output AV decode and whole-file checks bracket verification. No-clobber linking provides atomic visibility without crash durability, crash cleanup or protection against hostile same-user writers. Ogg/Vorbis and mov_text samples failed verification; ASS and font dependencies, timecode and telemetry were rejected. See [design](specs/SDD-20261231-f09-metadata.md), [matrix](evidence/F09-matrix.md), [experiments](evidence/F09.md) and [examples](../examples/f09.php).
