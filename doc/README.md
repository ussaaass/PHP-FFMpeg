# 媒体工程文档
# Media engineering documentation

一条规则从哪里来？哪次实验改变了我们的选择？什么结果会让我们改变主意？
Where did a rule come from? Which experiment changed our choice? What result would change our minds?

- [追踪矩阵](compliance/standards-matrix.md) · [平台与版本](compliance/compatibility-matrix.md) · [已知偏差](compliance/known-deviations.md)
- [Trace matrix](compliance/standards-matrix.md) · [Platforms and versions](compliance/compatibility-matrix.md) · [Known deviations](compliance/known-deviations.md)
- [来源与许可](standards/README.md) · [实验档案](evidence/README.md) · [架构决策](decisions/README.md) · [维护与检查](compliance/README.md)
- [Sources and rights](standards/README.md) · [Experiment archive](evidence/README.md) · [Architecture decisions](decisions/README.md) · [Maintenance and checks](compliance/README.md)

- [v2.4.0 升级、限制与回退](releases/v2.4.0.md) · 显式实验：[音频指纹、长窗、离线检索与 Rust 构建](audio-fingerprint.md) · [指纹示例](../examples/audio-fingerprint.php) · [跨集片头片尾候选](episode-audio.md) · [剧集示例](../examples/episode-audio.php)
- [v2.4.0 upgrade, limits and rollback](releases/v2.4.0.md) · Opt-in experiments: [Audio fingerprints, windows, offline search and Rust build](audio-fingerprint.md) · [Fingerprint example](../examples/audio-fingerprint.php) · [Episode segment suggestions](episode-audio.md) · [Episode example](../examples/episode-audio.php)
- [v2.3.0 发行说明、兼容与回退](releases/v2.3.0.md) · [实验：V2 本地播放观测](../player/LOCAL-QOE.md)
- [v2.3.0 release notes, compatibility and rollback](releases/v2.3.0.md) · [Experimental local V2 playback observations](../player/LOCAL-QOE.md)
- [限定 MP4 色彩信令检查](color-inspection.md)
- [Restricted MP4 color signaling inspection](color-inspection.md)
- [v2.2.0 发行准备与升级](releases/v2.2.0.md) · [F10 多音轨](../examples/f10/README.md) · [F12 响度](F12-loudness.md) · [F13 精剪](F13-clipping.md)
- [v2.2.0 release preparation and upgrade](releases/v2.2.0.md) · [F10 Multi-audio](../examples/f10/README.md) · [F12 Loudness](F12-loudness.md) · [F13 Clipping](F13-clipping.md)
- [v2.1 本地集成与发行检查](releases/v2.1-readiness.md)
- [v2.1 local integration and release checks](releases/v2.1-readiness.md)
- [v2.0.0 发行与升级说明](releases/v2.0.0.md)
- [v2.0.0 release and upgrade notes](releases/v2.0.0.md)
- [v2.0.0 发行审批与验收](releases/v2.0.0-readiness.md)
- [v2.0.0 release approval and verification](releases/v2.0.0-readiness.md)
- [RC.5 发行说明：安全反馈与 RustFS 发布验收](releases/v2.0.0-rc.5.md) · [安全政策](../SECURITY.md)
- [RC.5 release notes: security reporting and RustFS publication checks](releases/v2.0.0-rc.5.md) · [Security policy](../SECURITY.md)
- [v2.0.0 后 F01～F33 台账](evidence/features-after-v2.md) · [F03 进度条预览](specs/SDD-20261224-f03-storyboard.md)
- [F01–F33 after v2.0.0](evidence/features-after-v2.md) · [F03 seek previews](specs/SDD-20261224-f03-storyboard.md)
- [F04 源片与成品质检](specs/SDD-20261224-f04-quality.md)
- [F04 source and output quality checks](specs/SDD-20261224-f04-quality.md)
- [F06 智能封面](specs/SDD-20261224-f06-covers.md)
- [F06 cover selection](specs/SDD-20261224-f06-covers.md)
- [实验：影片复杂度、采样与已有测量试算](complexity.md)
- [Experimental complexity, sampling and measurement replay](complexity.md)
- [F07 动态预览](specs/SDD-20261224-f07-motion.md)
- [F07 motion previews](specs/SDD-20261224-f07-motion.md)
- [已知场景切点的关键帧建议](keyframe-planning.md)
- [Keyframe recommendations from supplied scene frames](keyframe-planning.md)
- [F11 外置字幕与转换](specs/SDD-20261224-f11-subtitles.md)
- [F11 external subtitles and conversion](specs/SDD-20261224-f11-subtitles.md)
- [F24 阶段恢复及源媒体覆盖](specs/SDD-20261229-f24-stage-recovery.md) · [验收证据](evidence/F24.md) · [清理、故障与缺口](evidence/F24-matrix.md)
- [F24 recovery and source media coverage](specs/SDD-20261229-f24-stage-recovery.md) · [Acceptance evidence](evidence/F24.md) · [Disposal, faults and gaps](evidence/F24-matrix.md)
- [F08 音频波形峰值](specs/SDD-20261227-f08-waveform-peaks.md) · [使用指南](F08-waveform-guide.md) · [媒体证据](evidence/F08.md) · [性能](evidence/F08-performance.md)
- [F08 Waveform Peaks](specs/SDD-20261227-f08-waveform-peaks.md) · [Usage guide](F08-waveform-guide.md) · [Media evidence](evidence/F08.md) · [Performance](evidence/F08-performance.md)
- [F09 元数据清理指南](F09-metadata-guide.md) · [实测](evidence/F09.md) · [能力和故障矩阵](evidence/F09-matrix.md)
- [F09 metadata sanitization guide](F09-metadata-guide.md) · [Measurements](evidence/F09.md) · [Capability and fault matrix](evidence/F09-matrix.md)
- [F25 对象存储与续传](specs/SDD-20261230-f25-object-storage-resume.md) · [分轮验收](evidence/F25.md) · [故障矩阵](evidence/F25-matrix.md)
- [F25 object storage and resume](specs/SDD-20261230-f25-object-storage-resume.md) · [Round-by-round evidence](evidence/F25.md) · [Fault matrix](evidence/F25-matrix.md)
- [F25 使用指南](F25-storage-guide.md) · [真实 RustFS 资格与限制](evidence/F25-rustfs.md) · [资源实测](evidence/F25-resources.md)
- [F25 usage guide](F25-storage-guide.md) · [Live RustFS qualification and limits](evidence/F25-rustfs.md) · [Resource measurements](evidence/F25-resources.md)
- [F21 编码器基准](specs/SDD-20261228-f21-encoder-benchmarks.md) · [设备与复核](evidence/F21.md)
- [F21 encoder benchmarks](specs/SDD-20261228-f21-encoder-benchmarks.md) · [Device and replay](evidence/F21.md)
- [F20 硬编和自动降级](specs/SDD-20261227-f20-hardware-fallback.md) · [设备矩阵、画质和负载复核](evidence/F20.md)
- [F20 hardware and automatic fallback](specs/SDD-20261227-f20-hardware-fallback.md) · [Device matrix, quality and load replay](evidence/F20.md)
- [F17 参考视频画质对照](specs/SDD-20261226-f17-quality-metrics.md)
- [F17 reference quality metrics](specs/SDD-20261226-f17-quality-metrics.md)
- [RC.3 后 F01～F33 台账](evidence/features-after-rc3.md) · [F23 运行报告](specs/SDD-20261224-f23-run-reports.md)
- [F01–F33 after RC.3](evidence/features-after-rc3.md) · [F23 run reports](specs/SDD-20261224-f23-run-reports.md)
- [RC.3 发行说明：多线程续转、兼容性与回退](releases/v2.0.0-rc.3.md)
- [RC.3 release notes: multithreaded recovery, compatibility and rollback](releases/v2.0.0-rc.3.md)
- [RC.4 发行说明：桌面音画同步证据与验收边界](releases/v2.0.0-rc.4.md)
- [RC.4 release notes: desktop A/V evidence and acceptance boundaries](releases/v2.0.0-rc.4.md)
- [RC.2 发行说明：升级、限制与回退](releases/v2.0.0-rc.2.md) · [复验与发行记录](evidence/R6-rc2.md)
- [RC.2 release notes: upgrade, limits and rollback](releases/v2.0.0-rc.2.md) · [Verification and release record](evidence/R6-rc2.md)
- [视频续转一致性：四组对照与复现步骤](evidence/recovery-consistency.md)
- [Video recovery consistency: four controls and reproduction steps](evidence/recovery-consistency.md)

## SDD 文档管理

本目录用于管理 PHP-FFMpeg 后续的 SDD（Specification-Driven Development，规格驱动开发）文档。每个有明确用户价值、影响公开 API 或涉及多处实现的改动，都应先有一份 SDD；小型缺陷修复可以直接通过 issue 和代码评审跟踪。

## 文档组织

- `SDD_TEMPLATE.md`：新 SDD 的起始模板。
- `specs/`：具体需求规格。每项需求一份 Markdown 文件。

文件名格式：`SDD-YYYYMMDD-简短英文主题.md`。日期使用首次起草日期；文件创建后保持路径稳定。

## 编写与评审流程

1. 从模板创建文档，先写清问题、目标和明确不做的范围。
2. 记录现状、用户场景、行为要求，以及公开 API、兼容性和错误处理约定。
3. 补充实现方案、测试/验证方式、风险和待决事项。未确定的内容明确标为待决，不要伪装成已达成的决定。
4. 状态设为 `Review`，完成需求和方案评审后改为 `Approved`。
5. 实施期间状态设为 `Implementing`；实现完成并核对验收标准后改为 `Complete`。
6. 需求被新规格取代时，将旧文档设为 `Superseded`，并互相链接；不要删除已批准或已完成的规格。

状态只能表示文档当前阶段：`Draft`、`Review`、`Approved`、`Implementing`、`Complete`、`Superseded`。

## 强制双语规则

所有 SDD 必须逐行中英对照，不得豁免。每一行有实际含义的中文内容后，必须紧接一行意思对应的英文内容；先中文，后英文。标题、元数据、段落、列表项、表格内容、图注、代码注释和验收标准都适用此规则。

中英文必须表达相同的要求、范围、约束和状态，不能只翻译摘要或部分章节。代码、命令、标识符、链接和纯分隔符等无需翻译；但其说明文字仍须成对出现。表格中的中文与英文可在同一单元格内分行排列。

新建或更新 SDD 时，评审者必须检查全文逐行双语对应情况；不符合时不得标记为 `Approved` 或 `Complete`。以英文读者（包括原项目维护者）能够仅阅读英文行准确理解规格为验收要求。

## 维护约定

- SDD 描述预期行为和决策；实现细节只有在影响接口、兼容性或后续维护时才写入。
- 验收标准应可观察、可验证，并尽量覆盖成功路径、失败路径和兼容性。
- 实施过程中若需求或方案发生实质变化，先更新 SDD，再继续实现。
- 标记 `Complete` 前，检查规格中的验收标准是否已满足，并记录实际验证结果。
- SDD 不替代代码注释、用户文档、变更日志或 issue；需要时在文档中链接它们。

## SDD 索引

新建规格后，在下方登记标题、状态和日期，便于查找。

| 文档 | 状态 | 创建日期 | 简述 |
| --- | --- | --- | --- |
| [F01](specs/SDD-20261224-f01-runtime.md) | Approved | 2026-12-24 | 运行能力 / Runtime capabilities |
| [F02](specs/SDD-20261224-f02-inspection.md) | Approved | 2026-12-24 | 媒体检查 / Media inspection |
| [F03](specs/SDD-20261224-f03-storyboard.md) | Implementing | 2026-12-24 | 雪碧图 / Storyboards |
| [F04](specs/SDD-20261224-f04-quality.md) | Implementing | 2026-12-24 | 源片与成品质检 / Source and output QC |
| [SDD-20261224-f05-planning.md](specs/SDD-20261224-f05-planning.md) | Approved | 2026-12-24 | 逐轨转码建议。<br>Per-track transcoding advice. |
| [F06](specs/SDD-20261224-f06-covers.md) | Implementing | 2026-12-24 | 智能封面 / Cover selection |
| [F07](specs/SDD-20261224-f07-motion.md) | Implementing | 2026-12-24 | 动态预览 / Motion previews |
| [F08](specs/SDD-20261227-f08-waveform-peaks.md) | Pending review | 2026-12-27 | 分声道音频峰值 / Per-channel waveform peaks |
| [F11](specs/SDD-20261224-f11-subtitles.md) | Implementing | 2026-12-24 | 外置字幕与转换 / External subtitles and conversion |
| [F17](specs/SDD-20261226-f17-quality-metrics.md) | Implementing | 2026-12-26 | 参考视频画质对照 / Reference quality metrics |
| [F24](specs/SDD-20261229-f24-stage-recovery.md) | Implementing | 2026-12-29 | 明文档位边界 / Clear rendition boundaries |
| [F25](specs/SDD-20261230-f25-object-storage-resume.md) | Implementing | 2026-12-30 | 单对象续传、固定快照 Range、不可变版本发布 / Object resume, pinned Range and immutable version publication |
| [F21](specs/SDD-20261228-f21-encoder-benchmarks.md) | Complete | 2026-12-28 | 编码基准与离线复核 / Encoder benchmarks and offline replay |
| [F20](specs/SDD-20261227-f20-hardware-fallback.md) | Complete | 2026-12-27 | VideoToolbox 清晰 VOD 和有限降级 / Clear VOD and bounded fallback |
| [SDD-20261224-f23-run-reports.md](specs/SDD-20261224-f23-run-reports.md) | Approved | 2026-12-24 | F23 可选运行报告与脱敏。<br>Opt-in F23 run reports and redaction. |
| [SDD-20261222-vod-sdk-review.md](specs/SDD-20261222-vod-sdk-review.md) | Implementing | 2026-12-22 | 点播 SDK 分阶段施工。<br>Staged VOD SDK implementation. |
| [SDD-20261222-unified-media-protection.md](specs/SDD-20261222-unified-media-protection.md) | Review | 2026-12-22 | 统一保护与播放器。<br>Unified protection and playback. |
| [SDD-20261222-ump-security.md](specs/SDD-20261222-ump-security.md) | Draft | 2026-12-22 | 独立安全评审。<br>Independent security review. |
| [SDD-20261222-vod-tracks-grouping-incremental.md](specs/SDD-20261222-vod-tracks-grouping-incremental.md) | Draft | 2026-12-22 | 轨道、分组与增量交付。<br>Tracks, grouping and incremental delivery. |
| [SDD-20261224-f02-inspection.md](specs/SDD-20261224-f02-inspection.md) | Review | 2026-12-24 | 分级媒体分析。<br>Tiered media inspection. |
| [SDD-20261224-f01-runtime.md](specs/SDD-20261224-f01-runtime.md) | Review | 2026-12-24 | 工具试跑与 CPU 限制。<br>Tool trials and CPU limits. |
| [SDD-20261221-fork-releases.md](specs/SDD-20261221-fork-releases.md) | Complete | 2026-12-21 | Fork 发布检查与回退。<br>Fork release checks and rollback. |
| [SDD-20261221-standards-evidence-and-traceability.md](specs/SDD-20261221-standards-evidence-and-traceability.md) | Complete | 2026-12-21 | 标准、证据与决策追踪。<br>Standards, evidence and decision traceability. |
| [SDD-20261003-dockerized-development.md](specs/SDD-20261003-dockerized-development.md)<br>容器化开发环境 | Approved | 2026-10-03 | 使用 Docker 提供本地 PHP、Composer 与 FFmpeg 开发和验证环境。<br>Use Docker for the local PHP, Composer, and FFmpeg development and verification environment. |
| [SDD-20261003-test-suite-maintenance.md](specs/SDD-20261003-test-suite-maintenance.md)<br>测试稳定性与弃用清理 | Complete | 2026-10-03 | 修正进度速率测试并清理 PHP/PHPUnit 弃用。<br>Fix progress-rate tests and clean up PHP/PHPUnit deprecations. |
| [SDD-20261003-hls-support.md](specs/SDD-20261003-hls-support.md)<br>HLS 输出与输入支持 | Review | 2026-10-03 | 设计媒体编排、HLS 输出、加密及执行前兼容性预检。<br>Specify media orchestration, HLS output, encryption, and pre-execution compatibility checks. |
| [SDD-20261004-hls-technical-validation.md](specs/SDD-20261004-hls-technical-validation.md)<br>HLS 技术验证计划 | Implementing | 2026-10-04 | 记录 FFmpeg 9 HLS 实验，并规定隔离的 Docker CTR 播放 Demo 与 Worker/MSE、弱网验证。<br>Record FFmpeg 9 HLS experiments and specify an isolated Docker CTR playback Demo with Worker/MSE and poor-network validation. |
| [SDD-20261004-hls-api-usage-design.md](specs/SDD-20261004-hls-api-usage-design.md)<br>HLS 编排 API 使用方式与参数模型 | Review | 2026-10-04 | 提议 Docker 工作流中的结构化输入、步骤、输出、加密与预检 API。<br>Propose structured input, step, output, encryption, and preflight APIs for Docker workflows. |
| [SDD-20261006-hls-ctr-encryption-and-player.md](specs/SDD-20261006-hls-ctr-encryption-and-player.md)<br>CTR-HLS V1 加密与播放器 | Superseded | 2026-10-06 | 记录有逐片 JSON sidecar 重大缺陷的历史 V1 实现与验收；后续维护不再支持 V1，改由 V2 SDD 取代。<br>Record the historical V1 implementation and acceptance with its major per-segment JSON sidecar defect; future maintenance no longer supports V1, which is superseded by the V2 SDD. |
| [SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md](specs/SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md)<br>CTR-HLS V2 无 Sidecar 播放与对象 URI 契约 | Complete | 2026-10-20 | T0–T8 完成；Docker Chromium H.264/ABR/seek/Range、macOS Chrome HEVC 与 RustFS CDN-surrogate 验收及全量 PHPUnit 通过；真机与生产 CDN 验收待完成。<br>T0–T8 complete; Docker Chromium H.264/ABR/seeking/Range, macOS Chrome HEVC, and RustFS CDN-surrogate acceptance plus full PHPUnit passed; physical-device and production-CDN acceptance remain. |
| [SDD-20261020-retire-ctr-hmac-v1-workflow.md](specs/SDD-20261020-retire-ctr-hmac-v1-workflow.md)<br>从 HLS Workflow API 中退役 CTR-HMAC V1 | Review | 2026-10-20 | 解决公开 Workflow 仍能生成维护播放器不支持的 V1 sidecar 产物的问题。<br>Address the issue where the public Workflow can still emit V1 sidecar artifacts unsupported by the maintained player. |
| [SDD-20261031-codec-dimension-in-object-path.md](specs/SDD-20261031-codec-dimension-in-object-path.md)<br>CTR-HLS V2 对象路径的 codec 维度 | Review | 2026-10-31 | 修订 REQ-URI-1，在对象路径中加入 `videoCodec` 段，使同分辨率的 H.264 与 HEVC rendition 可以共存于同一次发布。<br>Revise REQ-URI-1 to add a `videoCodec` segment so H.264 and HEVC renditions at the same resolution can coexist within one release. |
| [SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md](specs/SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md)<br>CTR-HLS V2 单文件 EXT-X-BYTERANGE 打包与播放 | Review | 2026-12-20 | 将加密后的 `init` 与全部媒体分片按顺序拼入单个 `stream.m4s`，通过 `#EXT-X-BYTERANGE` 与闭合 HTTP Range 在 Web Worker 中独立验签解密。<br>Concatenate encrypted `init` and all media segments into one `stream.m4s` and authenticate/decrypt each `#EXT-X-BYTERANGE` slice independently in the Web Worker via bounded HTTP Range requests. |

- [F24 第三轮 / Round three](evidence/F24-matrix.md)：显式释放或放弃、阶段时限，验收中，未发行。Explicit release or abandonment and stage deadlines; acceptance pending, unreleased.
