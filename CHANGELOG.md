# Changelog

All Notable changes to the library will be documented in this file

## [2.4.0] (from v2.3.0)

- 显式实验 / Experimental, opt-in: [指定音轨、长窗及离线检索 / Selected tracks, long-media windows and offline search](doc/audio-fingerprint.md) · [跨集片头片尾候选 / Episode intro and credits suggestions](doc/episode-audio.md).
- 仅供人工复核，普通转码无需新增工具。For human review only. Ordinary transcoding needs no additional tools. [v2.4.0 升级、限制与回退 / Upgrade, limits and rollback](doc/releases/v2.4.0.md).

## [2.3.0] (from v2.2.0)

- 限定支持 / Supported within scope: [MP4 色彩信令 / MP4 color signaling](doc/color-inspection.md), [已知切点规划 / Keyframe planning from supplied cuts](doc/keyframe-planning.md).
- 显式实验 / Opt-in experiments: [复杂度与已有测量试算 / Complexity and measurement replay](doc/complexity.md), [V2 本地观测 / Local V2 observations](player/LOCAL-QOE.md).
- [升级、限制与回退 / Upgrade, limits and rollback](doc/releases/v2.3.0.md). 默认编码策略不变。Default encoding policies are unchanged.

## [2.2.0] (from v2.1.1)

- F10: [明文 HLS 多语言宿主示例 / Clear HLS host example](examples/f10/README.md). Shared audio, preference fallback and manual switching.
- F12: [两遍响度标准化 / Two-pass loudness](doc/F12-loudness.md). Measure the source and verify encoded output before publication.
- F13: [精确裁剪 / Accurate clipping](doc/F13-clipping.md). Explicit copy-only, re-encode and automatic policies for local MKV.
- F08: 仅修正波形测试夹具的时序和 PID 诊断，生产超时不变。Test-only timing and PID diagnostics; runtime deadlines are unchanged.

[升级、限制和回退 / Upgrade, limits and rollback](doc/releases/v2.2.0.md). F30 DASH/CMAF 研究不随包发行。F30 research is excluded.

## [2.1.0]

以下十二项变更以 [v2.0.0](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0) 为基线。候选版验证使用 [v2.1.0-rc.1](https://github.com/ussaaass/PHP-FFMpeg/tree/v2.1.0-rc.1)。升级前检查子类同名方法，保留原配置、锁文件、播放器和媒体版本。详见[发行与回退说明](doc/releases/v2.1.0.md)。

The twelve changes below are relative to [v2.0.0](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0). Candidate testing used [v2.1.0-rc.1](https://github.com/ussaaass/PHP-FFMpeg/tree/v2.1.0-rc.1). Check subclass methods and retain the previous manifest, lockfile, player and media version. See [release and rollback notes](doc/releases/v2.1.0.md).

[v2.1 集成范围与升级回退 / v2.1 integration scope, upgrade and rollback](doc/releases/v2.1-readiness.md)

- [F08 音频波形峰值 / Waveform Peaks](doc/F08-waveform-guide.md)：可配置的分声道 min/max 流、真实尾窗和 JSON 收集。Configurable per-channel min/max streaming, exact partial windows and JSON collection.
- [F09 元数据清理 / Metadata sanitization](doc/evidence/F09.md)：固定暂存文件身份，验证前后校验全文摘要，收紧语言及技术字段允许清单，修正跨流计数。Pin the staged file, compare whole-file digests around verification, restrict language and technical tags, and accumulate counts across streams.
- [F25 RustFS 1.1.0 严格 Multipart 复验 / Strict Multipart replay](doc/evidence/F25-native.md)：固定 ARM64 组合通过严格生产 Multipart 与恢复；1.0.4 保持禁用。The pinned ARM64 combination passed production Multipart and recovery; keep it disabled on 1.0.4.
- [F25 第三轮 / Round three](doc/evidence/F25-rustfs.md)：隔离 RustFS 1.0.4 验证 PUT、Range、条件媒体发布和旧会话；`ListParts` 缺少分块 SHA-256，正式 Multipart 未取得部署资格。Isolated RustFS 1.0.4 passed tested PUT, Range, conditional media publication and retained sessions; missing per-part SHA-256 in `ListParts` blocks production Multipart qualification.
- [F25 第二轮 / Round two](doc/specs/SDD-20261230-f25-object-storage-resume.md)：固定快照 Range、不可变版本发布、旧会话、传输控制及显式 Abort。Snapshot-pinned Range, immutable publication, retained sessions, transfer control and explicit abort.
- [F25 第一轮 / Round one](doc/specs/SDD-20261230-f25-object-storage-resume.md)：可选 S3 传输、分块检查点与完整回读。Optional S3 transfer, multipart checkpoints and full readback.

- [F24 本地阶段恢复 / Local stage recovery](doc/evidence/F24-matrix.md)：复用已验证的完整档位，支持阶段时限、显式释放和放弃。Reuse verified complete renditions with stage deadlines, explicit cleanup and abandonment.
- F24 修复独立审查发现的截断误发布：新档位、复用档位及未决发布均核对原始媒体覆盖。F24 fixes truncated publication found in independent review: check source media coverage for new and reused renditions and pending publications. [Evidence / 证据](doc/evidence/F24.md).

- 新增 [F21 编码基准](doc/evidence/F21.md)：受限计划、并发吞吐、质量和码率配对、可独立复核的 JSONL。
- Added [F21 encoder benchmarks](doc/evidence/F21.md): bounded plans, concurrent throughput, quality and rate pairing, and independently replayable JSONL.

- 新增可选 [F20 策略](doc/specs/SDD-20261227-f20-hardware-fallback.md)、严格 VideoToolbox 预检、交付前单次软件重新准入和位深回读。[设备验收](doc/evidence/F20.md)区分分片边界与严格 GOP、净码率与画质配对，以及素材时长与墙钟负载。
- Added opt-in [F20 policies](doc/specs/SDD-20261227-f20-hardware-fallback.md), strict VideoToolbox trials, one budgeted software retry before delivery and depth readback. [Device acceptance](doc/evidence/F20.md) distinguishes segment boundaries from strict GOP, payload rate from quality pairing, and source duration from wall load.

- [F03 拖动预览](doc/specs/SDD-20261224-f03-storyboard.md)：分页 JPEG 或 WebP 雪碧图、WebVTT 和 JSON 索引，可选播放器画布与应用加载器。
- Added [F03 seek previews](doc/specs/SDD-20261224-f03-storyboard.md): paged JPEG or WebP sheets, WebVTT and JSON indexes, and an opt-in player canvas with an application-provided loader.
- [F04 媒体质检](doc/specs/SDD-20261224-f04-quality.md)：分流检查时间和异常区间，区分扫描不完整与损坏包。
- Added opt-in [F04 media quality inspection](doc/specs/SDD-20261224-f04-quality.md) with per-stream intervals, timing checks and separate handling for incomplete scans and corrupt packets.
- [F06 封面选帧](doc/specs/SDD-20261224-f06-covers.md)：评分、去重、手动时间点和私有输出。WebP 编码器缺失或试跑失败时告警并回退 JPEG，雪碧图仍严格检查格式。
- Added [F06 cover selection](doc/specs/SDD-20261224-f06-covers.md) with quality scores, duplicate suppression, manual timestamps and private JPEG or WebP output.
- WebP cover requests warn and fall back to JPEG when the encoder is missing or fails its trial. Storyboard format checks remain strict.
- [F07 动态预览](doc/specs/SDD-20261224-f07-motion.md)：从封面时间生成受限的无声 MP4，悬停播放失败时保留静态图。
- Added [F07 motion previews](doc/specs/SDD-20261224-f07-motion.md) with bounded video-only MP4 clips from cover timestamps and opt-in hover playback with still fallback.
- [F11 外挂字幕](doc/specs/SDD-20261224-f11-subtitles.md)：转换 SRT 和 WebVTT，支持正负偏移、强制和听障标记及授权切换。
- Added [F11 external subtitles](doc/specs/SDD-20261224-f11-subtitles.md): SRT and WebVTT conversion, signed offsets, forced and SDH metadata, and authorized browser track switching.
- [F17 参考画质指标](doc/specs/SDD-20261226-f17-quality-metrics.md)：检查对齐，计算 SSIM、PSNR、可选 VMAF 和分段百分位。
- Added [F17 reference video metrics](doc/specs/SDD-20261226-f17-quality-metrics.md) with alignment checks, SSIM, PSNR, optional VMAF and segment percentiles.

长音频应逐窗处理，元数据清理不保证匿名化。明文 VOD 仍为默认，CTR-HMAC V2 保持兼容，UMP 仍须显式启用且为实验功能。播放器保持私有，AWS SDK 仅为可选依赖。

Stream long audio by window. Metadata sanitization cannot guarantee anonymity. Clear VOD stays the default, CTR-HMAC V2 remains compatible, and UMP remains experimental and opt-in. The player stays private and the AWS SDK is optional.

## [2.0.0] - 2026-12-24

[GitHub release](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0) · [Upgrade and rollback](doc/releases/v2.0.0.md) · [Approval and verification](doc/releases/v2.0.0-readiness.md)

- Ships incremental VOD, typed HLS workflows, recovery and both CTR-HMAC V2 layouts. No runtime changes since RC.5.
- Supports capability inspection, tiered media checks, advisory track planning and optional run reports as 2.x APIs.
- Includes experimental UMP packaging, player and Worker source. UMP has no cross-version format guarantee. The player package remains private.

## [2.0.0-rc.5] - 2026-12-24

[GitHub prerelease](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0-rc.5) · [Release and upgrade notes](doc/releases/v2.0.0-rc.5.md)

- Added a bilingual [security policy](SECURITY.md) and private reporting links.
- Added a RustFS publication and rollback test and [deployment results](doc/evidence/E019-rustfs-deployment-surrogate.md).
- Corrected the [desktop timing record](doc/evidence/E018-desktop-av-sync.md). PHP, player and Worker runtime code is unchanged from RC.4.

## [2.0.0-rc.4] - 2026-12-24

[GitHub prerelease](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0-rc.4) · [Release and upgrade notes](doc/releases/v2.0.0-rc.4.md)

### Added

- Reproducible desktop software A/V synchronization evidence covering media-clock timing, seeking, rendition and audio-track switching, mixed AAC sample rates, protected playback and long-form completion.
- Explicit release boundaries: physical speaker/display latency, mobile devices, independent security review and production deployment acceptance remain pending.

## [2.0.0-rc.3] - 2026-12-24

[GitHub prerelease](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0-rc.3) · [Release and upgrade notes](doc/releases/v2.0.0-rc.3.md)

### Fixed

- New `VodTranscoder` jobs with a `RecoveryJournal` disable asynchronous lookahead for multithreaded software H.264 to reduce intermittent replay differences. This can increase encoding time. Existing checkpoints retain their original settings and may still reject a differing replay. See the [recovery experiments](doc/evidence/recovery-consistency.md).

## [2.0.0-rc.2] - 2026-12-23

[GitHub prerelease](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0-rc.2) · [Release and upgrade notes](doc/releases/v2.0.0-rc.2.md)

### Added

- `FFMpeg\Format\Hls\Vod`: declarative H.264/HEVC ladders, independent AAC tracks, audio-only VOD, optional stream copy, VideoToolbox backends and resource scheduling.
- Incremental or sealed-object delivery, bounded grouping by segment count or bytes, delivery receipts and recovery of unpublished releases.
- Persistable `MediaIndex`, dynamic master and media playlists, measured bandwidth estimates and optional AAC timing helpers.
- Experimental UMP: equal-length protected fMP4, one encrypted descriptor per release, opt-in compact descriptor revision 2 and separate player and Worker exports.

### Fixed

- Recover exact AAC pipe durations from fMP4 sample tables when FFprobe 6.1.1 omits the first packet duration and reports a short tail as a full frame.

### Compatibility

- Existing CTR-HMAC V2 media and player entry points remain supported. UMP descriptor revisions are independent of V2. No new Composer or npm runtime dependencies.
- Experimental callers: explicit PHP nonces require vector mode. Revision 1 now limits custom data to eight container levels, 256 entries and 64 KiB; older experimental inputs outside those limits can fail to load.

## [2.0.0-rc.1] - 2026-12-21

First fork prerelease, based on upstream [v1.5.0](https://github.com/PHP-FFMpeg/PHP-FFMpeg/releases/tag/v1.5.0) (`e0c4446`). Fork versions are independent of upstream and the record protocol.

### Added

- Typed HLS VOD workflow, fMP4 validation, CTR-HMAC packaging and a browser player with Worker authentication and decryption.
- V2 single-file BYTERANGE packaging per rendition alongside the default multi-file layout. V1 remains a separate format.
- [Evidence and decisions](doc/README.md), compatibility boundaries, offline documentation checks and a [release checklist](doc/specs/SDD-20261221-fork-releases.md).

### Changed

- CI covers PHP 8.0 through 8.6 with Ubuntu FFmpeg and lowest/stable dependency sets. Install the candidate via the [fork VCS repository](README.md#installation).
- Upstream MIT terms and [fork-specific terms](LICENSE-ADDITIONS) apply to their respective contributions.

### Known limitations

- Custom playback requires the matching player and Worker. Single-file delivery requires 64-bit PHP, correct HTTP ranges and strong ETags. See [external validation still pending](doc/compliance/compatibility-matrix.md).

## Upstream history

## 1.0.1 - 2022-02-22

- Added configuration key to customize the temporary directory used for passes.
- Fix for the path of the default `ffmpeg-passes*` temporary directory.

## 1.0.0 - 2022-02-09

Upgraded dependencies, integrated the Alchemy Binary library, and dropped support for anything below PHP 8.0

- Support for Symfony 5.4 and 6.0
- Support for `psr/log` v3
- GitHub actions against FFmpeg 4.4 and 5.0
- Integrated the Alchemy Binary library
- Replaced `neutron/temporary-filesystem` with `spatie/temporary-directory`
- PHPUnit 9.5
- Removed Silex Service Provider
- Removed the auto-generated docs
- Removed support for anything below PHP 8.0
