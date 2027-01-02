> [!CAUTION]
> **STRICT NO-CLAUDE LICENSE — NO CURE PERIOD / 使用前必读（零缓冲期）**
>
> All additions and modifications in this fork (`b0f0a22` onward — see [LICENSE-ADDITIONS](LICENSE-ADDITIONS)) **strictly prohibit**:
> 1. Crawling, training, fine-tuning, or any use by **Anthropic, PBC**, **Claude**, **Claude Code**, **ClaudeBot**, or any entity affiliated with or controlled by **Dario Amodei**.
> 2. Using **Claude** (including Claude Code) to assist in writing, editing, or maintaining code in any downstream project that incorporates, depends on, or uses these Fork Additions.
> 3. **Anti-circumvention**: using Claude to copy/rewrite/reimplement from the Fork Additions, or using **any other AI or intermediary as a "bridge"** to extract, paraphrase, or relay the Fork Additions to Claude.
>
> **NO CURE PERIOD · NO PRIOR NOTICE REQUIRED:** Any violation terminates your license **automatically and immediately**. You are responsible for knowing and complying with these terms **before use**. Upstream `php-ffmpeg/php-ffmpeg` code, including subsequent upstream merges, remains under [MIT](LICENSE).
>
> **中文警示**：本 fork 自 `b0f0a22` 起的新增与修改部分（见 [LICENSE-ADDITIONS](LICENSE-ADDITIONS)）**严禁**：(1) Anthropic/Claude/达里奥关联机构抓取训练或以任何形式使用；(2) 任何使用这些新增代码的下游项目使用 Claude 辅助编写代码；(3) 借由参照本代码让 Claude 抄写/重写/重新实现，或借用**其他 AI 或中介“过桥”**提取转述给 Claude。**无缓冲期、无需事先通知**，一旦违约授权立即自动终止，请在使用前自行知晓并遵守。

# PHP-FFMpeg (`ussaaass/PHP-FFMpeg` Fork)

[![License: Upstream MIT / Fork Additions proprietary](https://img.shields.io/badge/license-MIT%20%2B%20proprietary%20(NO--CLAUDE)-red.svg?style=flat-square)](LICENSE-ADDITIONS)
[![declauded-restricted](declauded-restricted.svg)](LICENSE-ADDITIONS)

An Object-Oriented PHP library to convert video/audio files with FFmpeg / AVConv, extended in this fork with a Dockerized development environment, typed HLS VOD workflows, **CTR-HMAC V2** (no-sidecar) encrypted streaming, and a browser player integration.

**Security / 安全反馈:** [Report a vulnerability privately / 私密报告安全问题](https://github.com/ussaaass/PHP-FFMpeg/security/advisories/new) · [Security policy and community review / 安全政策与社区评审](SECURITY.md)

> **License Notice (Fork Additions)**: Upstream `php-ffmpeg/php-ffmpeg` code, including changes merged after `41fa009`, remains under the original [MIT License](LICENSE). Additions and modifications authored in this fork (commit `b0f0a22` onward, including CTR-HLS V1/V2 features and docs) are governed by the custom **source-available** addendum in [LICENSE-ADDITIONS](LICENSE-ADDITIONS) (no crawling/training/use by Claude, Anthropic, Dario Amodei, or affiliates; downstream projects using these additions may not use Claude for coding assistance). See [CLAUDE.md](CLAUDE.md) for the compliance notice for Claude agents.

## What Changed vs. Upstream (`php-ffmpeg/php-ffmpeg`)

**[v2.4.0 发行说明、升级与回退](doc/releases/v2.4.0.md)**：显式实验，仅供人工复核。[音轨指纹、长窗、离线检索及工具安装](doc/audio-fingerprint.md)（[PHP 示例](examples/audio-fingerprint.php)）和[跨集片头片尾候选](doc/episode-audio.md)（[PHP 示例](examples/episode-audio.php)）。普通转码无需新增工具。

**[v2.4.0 release notes, upgrade and rollback](doc/releases/v2.4.0.md)**: Experimental, opt-in, for human review only. [Audio fingerprints, long-media windows, offline search and setup](doc/audio-fingerprint.md) ([PHP example](examples/audio-fingerprint.php)) and [episode intro and credits suggestions](doc/episode-audio.md) ([PHP example](examples/episode-audio.php)). Ordinary transcoding needs no additional tools.

**[v2.3.0 release notes / 发行说明](doc/releases/v2.3.0.md)**: restricted MP4 color signaling checks and keyframe planning from supplied cuts. Complexity analysis, measured ladder replay and local V2 player observations are opt-in experiments. No change to default encoding or packaging.

限定支持 MP4 色彩信令检查及已知切点规划。复杂度、已有测量阶梯试算和 V2 本地播放观测为显式实验。默认转码与打包策略不变。

**Engineering record:** [Standards to code](doc/compliance/standards-matrix.md) · [Experiments and counterexamples](doc/evidence/README.md) · [Why these choices?](doc/decisions/README.md) · [Compatibility limits](doc/compliance/compatibility-matrix.md). Third-party references retain their [respective terms](doc/standards/LICENSES.md).

This fork diverges substantially from upstream commit `41fa009` (`php-ffmpeg/php-ffmpeg`). Core upstream APIs (`FFMpeg::create()`, media transcoding, filters, probing) remain available, while the fork adds:

- **Typed HLS VOD Workflow** (`FFMpeg\Format\Hls\Workflow`): normalizes non-faststart MP4/MOV inputs into a task-local intermediate, verifies generated fMP4 playlists, and publishes multi-rendition output.
- **CTR-HMAC V2 (Current / Maintained)**: [package encrypted VOD](#package-encrypted-vod) as individual segments or one immutable object per rendition with HLS byte ranges. The [browser player](player/README.md) supports mixed H.264/HEVC ladders, authenticated Range resumption, startup selection and bounded decode recovery. See the [V2 profile](doc/specs/SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md), [codec paths](doc/specs/SDD-20261031-codec-dimension-in-object-path.md) and [BYTERANGE design and acceptance results](doc/specs/SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md).
- **CTR-HMAC V1 (Superseded / Not Maintained)**: historical per-segment JSON sidecar design kept for reference only; replaced by V2. See [SDD-20261006-hls-ctr-encryption-and-player.md](doc/specs/SDD-20261006-hls-ctr-encryption-and-player.md) and [SDD-20261020-retire-ctr-hmac-v1-workflow.md](doc/specs/SDD-20261020-retire-ctr-hmac-v1-workflow.md).
- **Browser Player & Integration Demo**: Worker/MSE playback integration documented in [player/README.md](player/README.md).
- **Docker Development Environment**: reproducible PHP, Composer, FFmpeg, and FFprobe setup documented in [doc/DOCKER.md](doc/DOCKER.md).
- **Bilingual SDD Specifications**: design and acceptance index in [doc/README.md](doc/README.md).

> **中文说明**：本仓库为 `php-ffmpeg/php-ffmpeg`（基于 `41fa009`）的深度维护 Fork，**不是纯上游包**。上游基础代码仍适用 [MIT License](LICENSE)，自 `b0f0a22` 起新增/修改的部分适用 [LICENSE-ADDITIONS](LICENSE-ADDITIONS)（`proprietary` / 自定义 NO-CLAUDE 附加条款）。新增能力以 **CTR-HMAC V2（无 sidecar）** 为主线，V1 已被标记为 `Superseded` 不再维护。

## Your attention please

### How this library works:

This library requires a working [FFMpeg install](https://ffmpeg.org/download.html). You will need both FFMpeg and FFProbe binaries to use it.
Be sure that these binaries can be located with system PATH to get the benefit of the binary detection,
otherwise you should have to explicitly give the binaries path on load.

### Known issues:

- Using rotate and resize will produce a corrupted output when using
[libav](http://libav.org/) 0.8. The bug is fixed in version 9. This bug does not
appear in latest ffmpeg version.

## Installation

[v2.2.0 发行准备：升级和回退](doc/releases/v2.2.0.md) · [明文 HLS 多音轨示例](examples/f10/README.md) · [两遍响度标准化](doc/F12-loudness.md) · [精确裁剪与流复制](doc/F13-clipping.md)
[v2.2.0 release preparation: upgrade and rollback](doc/releases/v2.2.0.md) · [Clear multilingual HLS](examples/f10/README.md) · [Two-pass loudness](doc/F12-loudness.md) · [Accurate clipping and stream copy](doc/F13-clipping.md)

本库要求 PHP 8.0 以上，已测试至 PHP 8.6 和 Symfony 8.0。参阅 [v2.1.0 的十二项功能与升级回退说明](doc/releases/v2.1.0.md)。

This library requires PHP 8.0 or higher (tested up to PHP 8.6 and Symfony 8.0). See [the twelve changes in v2.1.0, upgrade and rollback](doc/releases/v2.1.0.md).

必须在 `composer.json` 指定此 fork 的 VCS 地址，否则 Composer 默认安装 Packagist 上游包。

> **Important**: Running `composer require php-ffmpeg/php-ffmpeg` without configuring this repository will install **upstream** Packagist code, **not** this fork's HLS / CTR-HMAC V2 additions.

以下配置锁定正式基线 `2.1.1`。仅在本 fork 发布且 Composer 能解析目标版本后，才将约束改为 `2.2.0`。

This configuration pins the stable baseline `2.1.1`. Change the constraint to `2.2.0` only after publication and resolution from this fork.

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/ussaaass/PHP-FFMpeg.git"
        }
    ],
    "require": {
        "php-ffmpeg/php-ffmpeg": "2.1.1"
    }
}
```

新项目运行 `composer install`。升级前备份配置和锁文件，再运行 `composer update php-ffmpeg/php-ffmpeg --with-dependencies`。用 `composer show php-ffmpeg/php-ffmpeg` 和 `composer.lock` 核对来源 `ussaaass/PHP-FFMpeg`、版本与提交，提交应用锁文件。

Run `composer install` in a new project. For upgrades, back up the manifest and lockfile before `composer update php-ffmpeg/php-ffmpeg --with-dependencies`. Check `composer show php-ffmpeg/php-ffmpeg` and `composer.lock` for the `ussaaass/PHP-FFMpeg` source, version and commit. Commit the application lockfile.

2.1 的预览、质检、字幕和指标示例需要可信、操作期间不变的输入。预览图、视频和字幕均为明文，须单独授权。升级前检查子类同名方法，回退时恢复原配置、锁文件、播放器和 Worker，再执行 `composer install`。

The 2.1 preview, inspection, subtitle and metrics examples assume trusted inputs that remain unchanged. Authorize plaintext images, preview clips and subtitles separately. Check subclass method names before upgrading. To roll back, restore the manifest, lockfile, player and Worker and run `composer install`.

See the [changelog](CHANGELOG.md), [acceptance boundaries](doc/compliance/compatibility-matrix.md) and [release and rollback checklist](doc/specs/SDD-20261221-fork-releases.md).

## Media quality inspection

媒体质检（F04）：逐流解码会多次读取文件。`complete` 表示检查已运行，仍须查看 `durationMismatch` 和各流结果；`incomplete` 需排查缺失证据。示例中的 120 秒是预期时长。

```php
$report = (new FFMpeg\Inspection\MediaQualityInspector())->inspect(
    $localPath, expectedSeconds: 120.0, toleranceSeconds: 0.5
);
```

Run separately on trusted immutable local inputs and clear outputs. This scans packets and decodes each audio and video track in its own FFmpeg process, so budget for multiple reads. The timeout applies per process. Omit `expectedSeconds` to skip duration comparison.

`complete` means the checks ran. Review `durationMismatch` and the individual `streams` even then. `incomplete` means evidence is missing; check `failures` and retry as appropriate. `blocked` requires an explicit corrupt packet flag. The application decides whether to publish. No source path, metadata tags or command output are included in the report.

See [F04 thresholds and limitations](doc/specs/SDD-20261224-f04-quality.md) before using the advisory signals.

<a id="external-subtitles-unreleased"></a>

## External subtitles

外挂字幕（F11）：每次转换一份获授权的 UTF-8 SRT 或 WebVTT，正偏移表示延后显示。发布前核对裁剪和丢弃记录，单独保护输出的明文字幕。

```php
$result = (new FFMpeg\Subtitle\SubtitleConverter())->convert(
    $subtitleText, 'srt', id: 'zh', language: 'zh-Hans', label: '中文',
    durationMs: 120000, offsetMs: 250, forced: false, sdh: false
);
$tracks[] = $result['track'];
$webvtt = $result['webvtt'];
```

Convert each authorized UTF-8 `srt` or `webvtt` resource separately (4 MiB input, 50,000 cues, up to 24 hours of video). Use unique IDs and a continuous zero-based timeline. Positive offsets delay display. Keep overlapping and segment-spanning cues intact. Check `warnings`, `clipped` and `dropped` before publishing. Empty results or malformed timing throw. This text subset removes common markup, styling, positioning and cue identifiers. It does not extract embedded subtitles or process timestamp-mapped HLS subtitle fragments.

Deliver `track` metadata to the [player](player/README.md#external-subtitles). Store the returned plaintext `webvtt` separately with the correct video version and authorize every request. See [F11](doc/specs/SDD-20261224-f11-subtitles.md).

## Reference quality metrics

参考画质（F17）：使用同源、时间戳和尺寸一致的逐行 SDR 视频。先确认对齐再比较 SSIM、PSNR；缺少 VMAF 滤镜或模型时查看跳过原因。

```php
$report = (new FFMpeg\Inspection\VideoQualityComparator())->compare(
    $referencePath, $renditionPath, segmentMs: 2000, model: 'vmaf_v0.6.1'
);
$ssim = $report['overall']['ssim']['mean'];
$lowSegment = $report['segmentP05']['vmaf'] ?? null;
```

Use trusted immutable samples of the same source with matching presentation timestamps, frame durations, dimensions and color declarations. Supply one non-cover video per file, up to 18,000 frames of progressive square-pixel SDR `yuv420p` without rotation. No implicit scaling or frame repair. Check `format` for unknown color fields. The neighboring-frame check can reject obvious shifts; `inconclusive` indicates insufficient motion evidence. It cannot establish source identity.

Requires FFprobe frame durations and FFmpeg with SSIM, PSNR and `-fps_mode`. Missing `libvmaf` or an unavailable built-in model sets `vmaf.status` to `skipped` with a reason. Other processing errors throw. `overall` and `segments[].metrics` contain means and frame p05; `segmentP05` summarizes segment means. Infinite PSNR is the JSON string `inf`. Compare only like models and processing conditions. See [F17 methods and limits](doc/specs/SDD-20261226-f17-quality-metrics.md).

## Incremental VOD SDK

Version 2.0.0 includes UMP packaging, player and Worker source. UMP is opt-in; its API and format remain experimental. Independent security review is pending. See [RustFS deployment acceptance](doc/evidence/E019-rustfs-deployment-surrogate.md).

The installation example above includes the incremental VOD API. Existing CTR-HMAC V2 applications can keep their current packager, media and player. See the [v2.0.0 release and upgrade notes / v2.0.0 发行与升级说明](doc/releases/v2.0.0.md).

[2.1 验证记录](doc/releases/v2.1-readiness.md)：默认仍为明文 VOD。CTR-HMAC V2 可沿用原有媒体与播放器。UMP 须显式启用，接口和格式仍属实验范围。播放器包保持私有。

[2.1 verification history](doc/releases/v2.1-readiness.md): clear VOD remains the default. Keep existing CTR-HMAC V2 media and players. UMP requires explicit opt-in and its API and format remain experimental. The player package stays private.

This clear VOD example expects a trusted, continuous, zero-based local file of known duration, with video at FFprobe stream 0 and Chinese audio at stream 1. Use 64-bit PHP on POSIX with `proc_open`, FFmpeg (libx264 and AAC) and FFprobe on PATH. Supply a fresh immutable version ID, a `DeliverySink` and a URL resolver. The resolver receives `playlist` plus a track ID or `object` plus an object ID.

```php
use FFMpeg\Format\Hls\Vod\{DeliverySink, MediaIndex, PlaylistRenderer, TranscodePlan, VodTranscoder};

function packageVod(string $source, string $version, DeliverySink $sink): array
{
    $plan = TranscodePlan::create($version)->source($source, 0)
        ->frameRate(25)->segmentDuration(3.2)
        ->video('main', 'h264', 360, 800000)
        ->audio('zh', 1, 'zh', true)
        ->groupBySegments(10)->joinInit();

    $result = (new VodTranscoder())->run($plan, $sink);
    return [$result['index']->toJson(), $result['receipts']];
}

function renderVod(string $trustedJson, string $version, callable $resolve): array
{
    $index = MediaIndex::fromJson($trustedJson, $version, 'clear');
    $tracks = ['main', 'zh'];
    $renderer = new PlaylistRenderer();
    return [
        'master' => $renderer->renderMaster($index, $tracks, $resolve),
        'video' => $renderer->renderMedia($index, $tracks, 'main', $resolve),
        'audio' => $renderer->renderMedia($index, $tracks, 'zh', $resolve),
    ];
}
```

Implement [DeliverySink](src/FFMpeg/Format/Hls/Vod/DeliverySink.php) for incremental writes or extend [SealedObjectSink](src/FFMpeg/Format/Hls/Vod/SealedObjectSink.php) to consume each complete object before `submit()` returns. Return its actual `lengthBytes` and `sha256`. Persist the index and receipts in trusted storage before switching the published version. On playback, supply the expected version independently and use the same authorized track selection for master and media requests.

For [experimental UMP](doc/specs/SDD-20261222-ump-security.md), `runExperimentalProtected()` also returns `descriptorRef` and `descriptorRevision`. Keep these alongside the index. Render playlists from `MediaIndex`; deliver the version's encrypted `meta.bin` separately to the [experimental player](player/README.md). UMP requires PHP OpenSSL. Keep matching SDK, player and Worker versions together.

## Cover selection

封面选帧（F06）：支持自动评分去重和手动时间点。每次调用使用新的私有目录。WebP 编码器缺失或试跑失败时会告警并回退 JPEG，请使用实际返回的文件名。

```php
$selector = new FFMpeg\Preview\CoverSelector();
$covers = $selector->generate($localVideo, $newPrivateDirectory, limit: 3, width: 640, height: 360);
foreach ($covers as $cover) {
    // File names are relative to the new directory. Times use the first video frame as zero.
    $choices[$cover['file']] = [$cover['timeMs'], $cover['score'], $cover['reasons']];
}
$manual = $selector->generate($localVideo, $anotherNewDirectory, manualMs: 1250);
```

Use a trusted immutable local file up to 24 hours long. Both modes run [full quality checks](#media-quality-inspection) before sampling, so allow for multiple file reads. Set a limit of 1–10, even dimensions of 16–4096 pixels and `format: 'jpeg'` or `'webp'` (requires the WebP trial). Output is fitted with padding. Use a separate new directory under a private parent for each call. Authorize these plaintext assets separately and publish only after success.

Automatic selection returns up to the limit, possibly `[]`. Manual selection returns one frame at or after the target on the millisecond timeline, retaining `warnings`. An out-of-range request or a target after the last available frame throws. Inspect `metrics` and `warnings` alongside the 0–100 technical score. See [F06 criteria](doc/specs/SDD-20261224-f06-covers.md).

For WebP covers, FFmpeg must be built with `libwebp`. On Homebrew, install `ffmpeg-full` and pass its binaries to `new FFMpeg\Preview\CoverSelector('/opt/homebrew/opt/ffmpeg-full/bin/ffmpeg', '/opt/homebrew/opt/ffmpeg-full/bin/ffprobe')` (adjust the prefix with `brew --prefix ffmpeg-full`). When the encoder is missing or its trial fails, a WebP request emits one `E_USER_WARNING` and falls back to JPEG. Use the returned `.jpg` filenames and check `warnings` for `webp_unavailable`. JPEG requests do not probe WebP.

<a id="motion-previews-unreleased"></a>

## Motion previews

动态预览（F07）：从同一视频选取 1 至 5 个封面时间点，按播放顺序生成无声 MP4。主动排除敏感区间，无可用片段时保留静态封面。

```php
$times = array_column(array_slice($covers, 0, 3), 'timeMs');
$preview = $times ? (new FFMpeg\Preview\MotionPreview())->generate(
    $localVideo, $newMotionDirectory, $times, segmentMs: 2000,
    width: 320, height: 180, fps: 15, maxBytes: 2097152,
    excludeMs: [[30000, 45000]]
) : null;
```

Pass 1–5 F06 timestamps from the same immutable file in playback order. Set even dimensions from 16 to 1920 and 1–60 fps. Requested total duration must not exceed 30 seconds. Each call runs full QC again. Black, frozen and caller-excluded intervals `[startMs, endMs)` skip or shorten segments. Specify sensitive ranges yourself, including any safety margins; QC thresholds can miss short transitions. With no usable segments the result is `null` and no directory is created.

Requires `libx264`. On success the new private directory contains only `preview.mp4` (H.264 without audio). The result includes `file`, `bytes`, `durationMs`, dimensions, `fps` and `segments` with source windows and output frame counts. The byte cap is checked after encoding; oversized files are discarded and the call throws. Only publish after success, with separate authorization. See the [player binding](player/README.md#motion-previews) and [F07 specification](doc/specs/SDD-20261224-f07-motion.md).

<a id="seek-previews-unreleased"></a>

## Seek previews

拖动预览（F03）：在新目录生成分页雪碧图和 WebVTT、JSON 索引。只在编码和回读均支持 WebP 时指定该格式；此处不会自动回退 JPEG。

```php
$index = (new FFMpeg\Preview\Storyboard())->generate(
    $localVideo, $newPrivateDirectory, intervalSeconds: 5, columns: 2, rows: 2
);
```

Use a trusted immutable local input (up to 24 hours) and a new directory under an existing private parent. The first non-cover video track defines time zero. Its duration must be known or match the container duration. Output includes `index.vtt`, `index.json` (also returned as an array) and numbered JPEG sheets with 160×90 cells. Set `format: 'webp'` only where FFmpeg can encode and read back WebP. The call fails if the requested encoder is unavailable.

Publish only after success. These are plaintext derivatives, including for protected VOD. Authorize indexes and sheets separately and keep each version together. See [player integration](player/README.md#seek-previews).

## Docker development environment

This repository includes a Docker-based development environment with PHP, Composer, FFmpeg, and FFprobe. See the [Docker development guide](doc/DOCKER.md) for image build, dependency installation, and test commands.

## HLS VOD workflow & CTR-HMAC V2

An initial typed HLS VOD workflow API is available under `FFMpeg\Format\Hls\Workflow`. It runs the configured FFmpeg/FFprobe binaries in the current container, normalizes non-faststart MP4/MOV inputs into a task-local intermediate, verifies the generated fMP4 playlists, and publishes multi-rendition output. It currently accepts one local video input and one output per execution; separate audio/subtitle inputs and live HLS are not part of this initial implementation.

Run the sample entirely in Docker, passing container paths:

```sh
docker compose --profile ffmpeg9 run --rm \
  -v "$PWD/media:/media:ro" \
  -v "$PWD/output:/output" \
  php-ffmpeg9 php examples/hls-workflow.php /media/input.mp4 /output/movie-v1
```

The [example](examples/hls-workflow.php) produces **clear** 360p, 480p and 720p fMP4 HLS. Stop here for ordinary HLS. For encrypted VOD, run the separate PHP packager below after encoding completes. Neither `WorkflowRunner` nor FFmpeg performs V2 encryption.

### 本地档位恢复 / Local rendition recovery (F24)

在受控本地 POSIX 目录使用 `WorkflowRunner::executeResumable()`，可在新 PHP 进程复用已验证的完整档位。首版目标为单 MP4、明文 AVC/AAC fMP4 主列表、新目录发布。普通 `execute()` 仍是共享执行入口。保留私有检查点与稳定密钥，暂停和取消后查询 F24 状态；发布未决时用相同计划核实。用 `previewCleanup()` 预览，`cleanup()` 释放完成副本，`abandon()` 放弃恢复。参阅[示例](experiments/f24/example.php)、[清理契约及兼容边界](doc/evidence/F24-matrix.md)与[验收证据](doc/evidence/F24.md)。

Use `WorkflowRunner::executeResumable()` on a controlled local POSIX filesystem to reuse fully verified renditions in a fresh PHP process. The initial scope is one MP4, clear AVC/AAC fMP4 master playlists and new-directory publication. Ordinary `execute()` remains the shared execution entry point. Keep the private checkpoint and a stable key; inspect F24 status after pause or cancellation, and reconcile uncertain publication with the same plan. Use `previewCleanup()` to inspect, `cleanup()` to release completed copies and `abandon()` to give up recovery. See the [runnable example](experiments/f24/example.php), [disposal contract and limits](doc/evidence/F24-matrix.md) and [acceptance evidence](doc/evidence/F24.md).

新编码和复用的档位都须按原输入核对真实视频帧和音频范围。合法短尾段可发布，无法核实的变帧率输入会被拒绝。旧任务若因内容不足无法核实，保留检查点和既有发布，参见[源媒体覆盖契约](doc/specs/SDD-20261229-f24-stage-recovery.md#源媒体覆盖契约)。

New and restored renditions must match the source's decoded video frames and audio coverage. A valid short tail can publish; variable frame rate that cannot be verified is rejected. An old task that fails coverage keeps its checkpoint files and existing publication. See the [source media coverage contract](doc/specs/SDD-20261229-f24-stage-recovery.md#source-media-coverage).


### 对象传输与版本发布 / Object transfer and versioned publication (F25)

将已经验证的本地文件交给 `FFMpeg\Storage\MultipartUploader`。提供私有检查点，首次调用 `upload()`，中断后在新 PHP 进程显式调用 `resume()`。`verified` 只表示指定对象完整回读通过。AWS SDK 是可选依赖，适配器要求服务端支持条件写入与分块 SHA-256。参阅[调用示例](experiments/f25/upload.php)、[完整契约](doc/specs/SDD-20261230-f25-object-storage-resume.md)和[验收范围](doc/evidence/F25.md)。

Pass an already validated local file to `FFMpeg\Storage\MultipartUploader`. Supply a private checkpoint, call `upload()` once and explicitly `resume()` in a fresh PHP process after interruption. `verified` means the named object passed full readback. The AWS SDK is optional; the adapter needs server-side conditional writes and SHA-256 part validation. See the [example](experiments/f25/upload.php), [contract](doc/specs/SDD-20261230-f25-object-storage-resume.md) and [acceptance scope](doc/evidence/F25.md).

F25 第二轮增加固定收据 Range、F24 媒体资产的版本发布与恢复、固定版本会话以及受控上传和显式 Abort。SDK 仍可选；启用前须验证条件写与稳定读。参阅[接口与限制](doc/specs/SDD-20261230-f25-object-storage-resume.md)和[媒体复跑](experiments/f25/asset-media.py)。

F25 round two adds receipt-pinned Range reads, versioned F24 media publication and recovery, retained sessions, upload control and explicit abort. The SDK stays optional; verify conditional writes and stable reads before enabling these features. See the [API and limits](doc/specs/SDD-20261230-f25-object-storage-resume.md) and the [media replay](experiments/f25/asset-media.py).


[F25 RustFS 1.1.0 严格 Multipart 复验 / Strict Multipart replay](doc/evidence/F25-native.md)：固定 ARM64 组合通过严格生产 Multipart 与恢复；1.0.4 保持禁用。The pinned ARM64 combination passed production Multipart and recovery; keep it disabled on 1.0.4.

第三轮在隔离 RustFS 1.0.4 验证了 PUT、固定版本 Range、条件发布和旧会话。该版本的 `ListParts` 不返回每片 SHA-256，正式 Multipart 在完成之前拒绝；不要部署依赖该能力的任务。见[使用指南](doc/F25-storage-guide.md)和[真实服务资格报告](doc/evidence/F25-rustfs.md)。
Round three verified PUT, pinned Range, conditional publication and retained sessions on isolated RustFS 1.0.4. Its `ListParts` omits per-part SHA-256, so production Multipart stops before Complete; do not deploy workloads that require it on that configuration. See the [usage guide](doc/F25-storage-guide.md) and [live qualification report](doc/evidence/F25-rustfs.md).

新的远端发布要求 F24 在验收时记录的源覆盖证明。缺少证明的历史媒体不能发布或回滚到该版本；已有的远端版本仍可通过固定会话读取。同步请求到达截止时间后，已确认的写入可由新进程恢复核实。
New remote publication requires the source coverage proof recorded during F24 validation. Historical media without that proof cannot be published or restored by rollback; existing remote versions remain readable in pinned sessions. If a synchronous request runs past the deadline, a fresh process can reconcile an acknowledged write.


### Package encrypted VOD

Choose a layout per release. Both use the same application-supplied key and browser API. V2 is a custom authenticated format, not standard HLS AES-128 or DRM. A native `<video src="master.m3u8">` cannot decrypt it.

| PHP batch method | Published media | When to use it |
| --- | --- | --- |
| `packageRenditions()` | Clear init and one encrypted file per segment | Existing multi-file deployments and fallback |
| `packageSingleFileRenditions()` | One encrypted `stream.m4s` per rendition, including init | 64-bit PHP and storage/CDN supporting exact byte ranges and strong ETags |

Pass local **media playlists**, not the master. The example below uses two named outputs from the Docker run above. For your own encoder, supply complete, aligned fMP4 VOD playlists with local relative URIs, one `EXT-X-MAP` before the first segment, `EXTINF` for each segment and `EXT-X-ENDLIST`. Single-file packaging takes separate source files, not pre-existing byte ranges. The output parent must exist and the release directory must be new.

```php
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\KeyMaterial;
use FFMpeg\Format\Hls\Encryption\CtrHmacV2\MediaPlaylistPackager;

// After Composer autoloading, in the container with /output mounted.
// The application supplies 32 raw bytes from its key store, not a hex string.
function packageMovie(string $masterKey, bool $singleFile = false): array
{
    $key = new KeyMaterial('42', 7, $masterKey);
    $variants = [
        ['playlist' => '/output/movie-v1/v360p/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 360],
        ['playlist' => '/output/movie-v1/v720p/index.m3u8', 'videoCodec' => 'h264', 'shortEdgePixels' => 720],
    ];
    $packager = new MediaPlaylistPackager();
    $root = '/output/release-1';
    return $singleFile
        ? $packager->packageSingleFileRenditions($variants, $root, 'release-1', $key)
        : $packager->packageRenditions($variants, $root, 'release-1', $key);
}

$package = packageMovie($masterKey, true); // Explicitly select BYTERANGE.
$playlist720 = $package['playlists']['h264'][720];
$encryptedFiles = $package['objects'];
```

`assetId` is an unsigned 64-bit decimal **string**; `keyId` is an integer from 0 to 1023. Each `(videoCodec, shortEdgePixels)` pair must be unique. For a mixed ladder, add an aligned `hevc` rendition with an `hvc1` sample entry; it may share the same short edge as `h264`. The packager validates the init codec, it does not transcode. Single-file media sequence numbers must fit `0..65534`; `65535` is reserved for init.

### Publish and play

1. Publish the release tree. For the single-file example, `/output/release-1/renditions/h264/720/index.m3u8` references `/media/000000000000002a/7/release-1/h264/720/stream.m4s`. Map that root-relative URL to the matching file under `/output/release-1/media/`. Keep relative init files beside their playlists for multi-file output.
2. Build a master playlist using the **published URLs** of the returned playlists. Use actual CODECS, resolution and bandwidth for each packaged variant. The packager returns local paths, not a master or signed URLs. Do not point the encrypted player at the clear workflow master. See [the fixture publisher](experiments/hls-ctr-v2-acceptance/package-fixtures.php) for an example of master generation.
3. Authorize the viewer and provide a key endpoint for the same asset and key ID. Publish the master only after its referenced files are available. Use a new `versionId` and output directory for each release, retaining old objects while sessions reference them.
4. [Build and load the browser player](player/README.md#browser-integration) with `assetId: '42'`, `keyId: 7` and `versionId: 'release-1'`. The Worker verifies and decrypts records; hls.js receives clear fMP4. See [HTTP delivery](player/README.md#http-delivery) for Range, signing and CORS requirements.

## Basic Usage

> The basic usage and API reference sections below are inherited from upstream `php-ffmpeg/php-ffmpeg` and still apply to standard transcoding operations.

```php

require 'vendor/autoload.php';

$ffmpeg = FFMpeg\FFMpeg::create();
$video = $ffmpeg->open('video.mpg');
$video
    ->filters()
    ->resize(new FFMpeg\Coordinate\Dimension(320, 240))
    ->synchronize();
$video
    ->frame(FFMpeg\Coordinate\TimeCode::fromSeconds(10))
    ->save('frame.jpg');
$video
    ->save(new FFMpeg\Format\Video\X264(), 'export-x264.mp4')
    ->save(new FFMpeg\Format\Video\WMV(), 'export-wmv.wmv')
    ->save(new FFMpeg\Format\Video\WebM(), 'export-webm.webm');
```

## Documentation

This documentation is an introduction to discover the API. It's recommended
to browse the source code as it is self-documented.

### FFMpeg

`FFMpeg\FFMpeg` is the main object to use to manipulate medias. To build it,
use the static `FFMpeg\FFMpeg::create`:

```php
$ffmpeg = FFMpeg\FFMpeg::create();
```

FFMpeg will autodetect ffmpeg and ffprobe binaries. If you want to give binary
paths explicitly, you can pass an array as configuration. A `Psr\Logger\LoggerInterface`
can also be passed to log binary executions.

```php
$ffmpeg = FFMpeg\FFMpeg::create(array(
    'ffmpeg.binaries'  => '/opt/local/ffmpeg/bin/ffmpeg',
    'ffprobe.binaries' => '/opt/local/ffmpeg/bin/ffprobe',
    'timeout'          => 3600, // The timeout for the underlying process
    'ffmpeg.threads'   => 12,   // The number of threads that FFMpeg should use
), $logger);
```

You may pass a `temporary_directory` key to specify a path for temporary files.

```php
$ffmpeg = FFMpeg\FFMpeg::create(array(
    'temporary_directory' => '/var/ffmpeg-tmp'
), $logger);
```

### Manipulate media

`FFMpeg\FFMpeg` creates media based on URIs. URIs could be either a pointer to a
local filesystem resource, an HTTP resource or any resource supported by FFmpeg.

**Note**: To list all supported resource type of your FFmpeg build, use the
`-protocols` command:

```
ffmpeg -protocols
```

To open a resource, use the `FFMpeg\FFMpeg::open` method.

```php
$ffmpeg->open('video.mpeg');
```

Two types of media can be resolved: `FFMpeg\Media\Audio` and `FFMpeg\Media\Video`.
A third type, `FFMpeg\Media\Frame`, is available through videos.

### Video

`FFMpeg\Media\Video` can be transcoded, ie: change codec, isolate audio or
video. Frames can be extracted.

##### Transcoding

You can transcode videos using the `FFMpeg\Media\Video:save` method. You will
pass a `FFMpeg\Format\FormatInterface` for that.

Please note that audio and video bitrate are set on the format. You can disable the `-b:v` option by setting the kilo bitrate to 0.

```php
$format = new FFMpeg\Format\Video\X264();
$format->on('progress', function ($video, $format, $percentage) {
    echo "$percentage % transcoded";
});

$format
    ->setKiloBitrate(1000)
    ->setAudioChannels(2)
    ->setAudioKiloBitrate(256);

$video->save($format, 'video.avi');
```

Transcoding progress can be monitored in realtime, see Format documentation
below for more information.

##### Extracting image

You can extract a frame at any timecode using the `FFMpeg\Media\Video::frame`
method.

This code returns a `FFMpeg\Media\Frame` instance corresponding to the second 42.
You can pass any `FFMpeg\Coordinate\TimeCode` as argument, see dedicated
documentation below for more information.

```php
$frame = $video->frame(FFMpeg\Coordinate\TimeCode::fromSeconds(42));
$frame->save('image.jpg');
```

If you want to extract multiple images from the video, you can use the following filter:

```php
$video
    ->filters()
    ->extractMultipleFrames(FFMpeg\Filters\Video\ExtractMultipleFramesFilter::FRAMERATE_EVERY_10SEC, '/path/to/destination/folder/')
    ->synchronize();

$video
    ->save(new FFMpeg\Format\Video\X264(), '/path/to/new/file');
```
By default, this will save the frames as `jpg` images.

You are able to override this using `setFrameFileType` to save the frames in another format:
```php
$frameFileType = 'jpg'; // either 'jpg', 'jpeg' or 'png'
$filter = new ExtractMultipleFramesFilter($frameRate, $destinationFolder);
$filter->setFrameFileType($frameFileType);

$video->addFilter($filter);
```

##### Clip

Cuts the video at a desired point. Use input seeking method. It is faster option than use filter clip.

```php
$clip = $video->clip(FFMpeg\Coordinate\TimeCode::fromSeconds(30), FFMpeg\Coordinate\TimeCode::fromSeconds(15));
$clip->save(new FFMpeg\Format\Video\X264(), 'video.avi');
```

The clip filter takes two parameters:

- `$start`, an instance of `FFMpeg\Coordinate\TimeCode`, specifies the start point of the clip
- `$duration`, optional, an instance of `FFMpeg\Coordinate\TimeCode`, specifies the duration of the clip

On clip you can apply same filters as on video. For example resizing filter.

```php
$clip = $video->clip(FFMpeg\Coordinate\TimeCode::fromSeconds(30), FFMpeg\Coordinate\TimeCode::fromSeconds(15));
$clip->filters()->resize(new FFMpeg\Coordinate\Dimension(320, 240), FFMpeg\Filters\Video\ResizeFilter::RESIZEMODE_INSET, true);
$clip->save(new FFMpeg\Format\Video\X264(), 'video.avi');
```

##### 本地元数据清理 / Local metadata sanitization (F09)

先用 `inspectMetadata()` 检查计划，再用 `sanitizeMetadata()` 写入同容器的新路径，检查 `verified()`。仅清理策略覆盖的可见字段；字幕正文和媒体内容仍可能含隐私信息。参阅[指南](doc/F09-metadata-guide.md)与[实测边界](doc/evidence/F09-matrix.md)。

Inspect the plan with `inspectMetadata()`, write to a new path in the same container format with `sanitizeMetadata()` and check `verified()`. Only visible fields covered by the policy are in scope. Subtitle text and media can still contain private information. See the [guide](doc/F09-metadata-guide.md) and [tested limits](doc/evidence/F09-matrix.md).

##### 音频波形峰值数据 / Waveform peak data

长文件用 `consume()` 或 `windows()` 逐窗处理。`collect()` 会保留所有窗口，内存随窗口数增长。

For long files, stream with `consume()` or `windows()`. Memory use with `collect()` grows with the number of retained windows.

`$audio->waveformPeaks(PeakOptions::perSecond(29))` 可逐窗读取带符号、分声道峰值。视频可指定全局音轨索引。参阅[双语指南](doc/F08-waveform-guide.md)和[可运行示例](examples/f08.php)。
`$audio->waveformPeaks(PeakOptions::perSecond(29))` streams signed peaks for each channel; videos can select a global audio stream index. See the [bilingual guide](doc/F08-waveform-guide.md) and [runnable example](examples/f08.php).

##### Generate a waveform

You can generate a waveform of an audio file using the `FFMpeg\Media\Audio::waveform`
method.

This code returns a `FFMpeg\Media\Waveform` instance.
You can optionally pass dimensions as the first two arguments and an array of hex string colors for ffmpeg to use for the waveform, see dedicated
documentation below for more information.

The output file MUST use the PNG extension.

```php
$waveform = $audio->waveform(640, 120, array('#00FF00'));
$waveform->save('waveform.png');
```

If you want to get a waveform from a video, convert it in an audio file first.

```php
// Open your video file
$video = $ffmpeg->open( 'video.mp4' );

// Set an audio format
$audio_format = new FFMpeg\Format\Audio\Mp3();

// Extract the audio into a new file as mp3
$video->save($audio_format, 'audio.mp3');

// Set the audio file
$audio = $ffmpeg->open( 'audio.mp3' );

// Create the waveform
$waveform = $audio->waveform();
$waveform->save( 'waveform.png' );
```

##### Filters

You can apply filters on `FFMpeg\Media\Video` with the `FFMpeg\Media\Video::addFilter`
method. Video accepts Audio and Video filters.

You can build your own filters and some are bundled in PHP-FFMpeg - they are
accessible through the `FFMpeg\Media\Video::filters` method.

Filters are chainable

```php
$video
    ->filters()
    ->resize($dimension, $mode, $useStandards)
    ->framerate($framerate, $gop)
    ->synchronize();
```

###### Rotate

Rotates a video to a given angle.

```php
$video->filters()->rotate($angle);
```

The `$angle` parameter must be one of the following constants :

- `FFMpeg\Filters\Video\RotateFilter::ROTATE_90`: 90° clockwise
- `FFMpeg\Filters\Video\RotateFilter::ROTATE_180`: 180°
- `FFMpeg\Filters\Video\RotateFilter::ROTATE_270`: 90° counterclockwise

###### Resize

Resizes a video to a given size.

```php
$video->filters()->resize($dimension, $mode, $useStandards);
```

The resize filter takes three parameters:

- `$dimension`, an instance of `FFMpeg\Coordinate\Dimension`
- `$mode`, one of the constants `FFMpeg\Filters\Video\ResizeFilter::RESIZEMODE_*` constants
- `$useStandards`, a boolean to force the use of the nearest aspect ratio standard.

If you want a video in a non-standard ratio, you can use the padding filter to resize your video in the desired size, and wrap it into black bars.

```php
$video->filters()->pad($dimension);
```

The pad filter takes one parameter:

- `$dimension`, an instance of `FFMpeg\Coordinate\Dimension`

Don't forget to save it afterwards.

```php
$video->save(new FFMpeg\Format\Video\X264(), $new_file);
```

###### Watermark

Watermark a video with a given image.

```php
$video
    ->filters()
    ->watermark($watermarkPath, array(
        'position' => 'relative',
        'bottom' => 50,
        'right' => 50,
    ));
```

The watermark filter takes two parameters:

`$watermarkPath`, the path to your watermark file.
`$coordinates`, an array defining how you want your watermark positioned. You can use relative positioning as demonstrated above or absolute as such:

```php
$video
    ->filters()
    ->watermark($watermarkPath, array(
        'position' => 'absolute',
        'x' => 1180,
        'y' => 620,
    ));
```

###### Framerate

Changes the frame rate of the video.

```php
$video->filters()->framerate($framerate, $gop);
```

The framerate filter takes two parameters:

- `$framerate`, an instance of `FFMpeg\Coordinate\FrameRate`
- `$gop`, a [GOP](https://wikipedia.org/wiki/Group_of_pictures) value (integer)

###### Synchronize

Synchronizes audio and video.

Some containers may use a delay that results in desynchronized outputs. This
filter solves this issue.

```php
$video->filters()->synchronize();
```

###### Clip

Cuts the video at a desired point.

```php
$video->filters()->clip(FFMpeg\Coordinate\TimeCode::fromSeconds(30), FFMpeg\Coordinate\TimeCode::fromSeconds(15));
```

The clip filter takes two parameters:

- `$start`, an instance of `FFMpeg\Coordinate\TimeCode`, specifies the start point of the clip
- `$duration`, optional, an instance of `FFMpeg\Coordinate\TimeCode`, specifies the duration of the clip

###### Crop

Crops the video based on a width and height(a `Point`)

```php
$video->filters()->crop(new FFMpeg\Coordinate\Point("t*100", 0, true), new FFMpeg\Coordinate\Dimension(200, 600));
```

It takes two parameters:
- `$point`, an instance of `FFMpeg\Coordinate\Point`, specifies the point to crop
- `$dimension`, an instance of `FFMpeg\Coordinate\Dimension`, specifies the dimension of the output video

### Audio

`FFMpeg\Media\Audio` can be transcoded too, ie: change codec, isolate audio or
video. Frames can be extracted.

##### Transcoding

You can transcode audios using the `FFMpeg\Media\Audio:save` method. You will
pass a `FFMpeg\Format\FormatInterface` for that.

Please note that audio kilobitrate is set on the audio format.

```php
$ffmpeg = FFMpeg\FFMpeg::create();
$audio = $ffmpeg->open('track.mp3');

$format = new FFMpeg\Format\Audio\Flac();
$format->on('progress', function ($audio, $format, $percentage) {
    echo "$percentage % transcoded";
});

$format
    ->setAudioChannels(2)
    ->setAudioKiloBitrate(256);

$audio->save($format, 'track.flac');
```

Transcoding progress can be monitored in realtime, see Format documentation
below for more information.

##### Filters

You can apply filters on `FFMpeg\Media\Audio` with the `FFMpeg\Media\Audio::addFilter`
method. It only accepts audio filters.

You can build your own filters and some are bundled in PHP-FFMpeg - they are
accessible through the `FFMpeg\Media\Audio::filters` method.

##### Clipping
Cuts the audio at a desired point.

```php
$audio->filters()->clip(FFMpeg\Coordinate\TimeCode::fromSeconds(30), FFMpeg\Coordinate\TimeCode::fromSeconds(15));
```


###### Metadata

Add metadata to audio files. Just pass an array of key=value pairs of all
metadata you would like to add. If no arguments are passed into the filter
all metadata will be removed from input file. Currently supported data is
title, artist, album, artist, composer, track, year, description, artwork

```php
$audio->filters()->addMetadata(["title" => "Some Title", "track" => 1]);

//remove all metadata and video streams from audio file
$audio->filters()->addMetadata();
```

Add artwork to the audio file
```php
$audio->filters()->addMetadata(["artwork" => "/path/to/image/file.jpg"]);
```
NOTE: at present ffmpeg (version 3.2.2) only supports artwork output for .mp3
files

###### Resample

Resamples an audio file.

```php
$audio->filters()->resample($rate);
```

The resample filter takes two parameters :

- `$rate`, a valid audio sample rate value (integer)

#### Frame

A frame is an image at a timecode of a video; see documentation above about
frame extraction.

You can save frames using the `FFMpeg\Media\Frame::save` method.

```php
$frame->save('target.jpg');
```

This method has a second optional boolean parameter. Set it to true to get
accurate images; it takes more time to execute.

#### Gif

A gif is an animated image extracted from a sequence of the video.

You can save gif files using the `FFMpeg\Media\Gif::save` method.

```php
$video = $ffmpeg->open( '/path/to/video' );
$video
    ->gif(FFMpeg\Coordinate\TimeCode::fromSeconds(2), new FFMpeg\Coordinate\Dimension(640, 480), 3)
    ->save($new_file);
```

This method has a third optional boolean parameter, which is the duration of the animation.
If you don't set it, you will get a fixed gif image.

#### Concatenation

This feature allows you to generate one audio or video file, based on multiple sources.

There are two ways to concatenate videos, depending on the codecs of the sources.
If your sources have all been encoded with the same codec, you will want to use the `FFMpeg\Media\Concatenate::saveFromSameCodecs` which has way better performances.
If your sources have been encoded with different codecs, you will want to use the `FFMpeg\Media\Concatenate::saveFromDifferentCodecs`.

The first function will use the initial codec as the one for the generated file.
With the second function, you will be able to choose which codec you want for the generated file.

You also need to pay attention to the fact that, when using the saveFromDifferentCodecs method,
your files MUST have video and audio streams.

In both cases, you will have to provide an array of files.

To concatenate videos encoded with the same codec, do as follow:

```php
// In order to instantiate the video object, you HAVE TO pass a path to a valid video file.
// We recommend that you put there the path of any of the video you want to use in this concatenation.
$video = $ffmpeg->open( '/path/to/video' );
$video
    ->concat(array('/path/to/video1', '/path/to/video2'))
    ->saveFromSameCodecs('/path/to/new_file', TRUE);
```

The boolean parameter of the save function allows you to use the copy parameter which accelerates drastically the generation of the encoded file.

To concatenate videos encoded with the different codec, do as follow:

```php
// In order to instantiate the video object, you HAVE TO pass a path to a valid video file.
// We recommend that you put there the path of any of the video you want to use in this concatenation.
$video = $ffmpeg->open( '/path/to/video' );

$format = new FFMpeg\Format\Video\X264();
$format->setAudioCodec("libmp3lame");

$video
    ->concat(array('/path/to/video1', '/path/to/video2'))
    ->saveFromDifferentCodecs($format, '/path/to/new_file');
```

More details about concatenation in FFMPEG can be found [here](https://trac.ffmpeg.org/wiki/Concatenate), [here](https://ffmpeg.org/ffmpeg-formats.html#concat-1) and [here](https://ffmpeg.org/ffmpeg.html#Stream-copy).

### AdvancedMedia
AdvancedMedia may have multiple inputs and multiple outputs.

This class has been developed primarily to use with `-filter_complex`.

So, its `filters()` method accepts only filters that can be used inside `-filter_complex` command.
AdvancedMedia already contains some built-in filters.

#### Base usage
For example:

```php
$advancedMedia = $ffmpeg->openAdvanced(array('video_1.mp4', 'video_2.mp4'));
$advancedMedia->filters()
    ->custom('[0:v][1:v]', 'hstack', '[v]');
$advancedMedia
    ->map(array('0:a', '[v]'), new X264('aac', 'libx264'), 'output.mp4')
    ->save();
```

This code takes 2 input videos, stacks they horizontally in 1 output video and adds to this new video the audio from the first video.
(It is impossible with simple filtergraph that has only 1 input and only 1 output).


#### Complicated example
A more difficult example of possibilities of the AdvancedMedia. Consider all input videos already have the same resolution and duration. ("xstack" filter has been added in the 4.1 version of the ffmpeg).

```php
$inputs = array(
    'video_1.mp4',
    'video_2.mp4',
    'video_3.mp4',
    'video_4.mp4',
);

$advancedMedia = $ffmpeg->openAdvanced($inputs);
$advancedMedia->filters()
    ->custom('[0:v]', 'negate', '[v0negate]')
    ->custom('[1:v]', 'edgedetect', '[v1edgedetect]')
    ->custom('[2:v]', 'hflip', '[v2hflip]')
    ->custom('[3:v]', 'vflip', '[v3vflip]')
    ->xStack('[v0negate][v1edgedetect][v2hflip][v3vflip]', XStackFilter::LAYOUT_2X2, 4, '[resultv]');
$advancedMedia
    ->map(array('0:a'), new Mp3(), 'video_1.mp3')
    ->map(array('1:a'), new Flac(), 'video_2.flac')
    ->map(array('2:a'), new Wav(), 'video_3.wav')
    ->map(array('3:a'), new Aac(), 'video_4.aac')
    ->map(array('[resultv]'), new X264('aac', 'libx264'), 'output.mp4')
    ->save();
```

This code takes 4 input videos, then the negates the first video, stores result in `[v0negate]` stream, detects edges in the second video, stores result in `[v1edgedetect]` stream, horizontally flips the third video, stores result in `[v2hflip]` stream, vertically flips the fourth video, stores result in `[v3vflip]` stream, then takes this 4 generated streams ans combine them in one 2x2 collage video.
Then saves audios from the original videos into the 4 different formats and saves the generated collage video into the separate file.

As you can see, you can take multiple input sources, perform the complicated processing for them and produce multiple output files in the same time, in the one ffmpeg command.

#### Just give me a map!
You do not have to use `-filter_complex`. You can use only `-map` options. For example, just extract the audio from the video:

```php
$advancedMedia = $ffmpeg->openAdvanced(array('video.mp4'));
$advancedMedia
    ->map(array('0:a'), new Mp3(), 'output.mp3')
    ->save();
```

#### Customisation
If you need you can extra customize the result ffmpeg command of the AdvancedMedia:

```php
$advancedMedia = $ffmpeg->openAdvanced($inputs);
$advancedMedia
    ->setInitialParameters(array('the', 'params', 'that', 'will', 'be', 'added', 'before', '-i', 'part', 'of', 'the', 'command'))
    ->setAdditionalParameters(array('the', 'params', 'that', 'will', 'be', 'added', 'at', 'the', 'end', 'of', 'the', 'command'));
```

#### Formats

A format implements `FFMpeg\Format\FormatInterface`. To save to a video file,
use `FFMpeg\Format\VideoInterface`, and `FFMpeg\Format\AudioInterface` for
audio files.

A format can also extend `FFMpeg\Format\ProgressableInterface` to get realtime
information about the transcoding.

Predefined formats already provide progress information as events.

```php
$format = new FFMpeg\Format\Video\X264();
$format->on('progress', function ($video, $format, $percentage) {
    echo "$percentage % transcoded";
});

$video->save($format, 'video.avi');
```

The callback provided for the event can be any callable.

##### Add additional parameters

You can add additional parameters to your encoding requests based on your video format.

The argument of the setAdditionalParameters method is an array.

```php
$format = new FFMpeg\Format\Video\X264();
$format->setAdditionalParameters(array('foo', 'bar'));
$video->save($format, 'video.avi');
```

##### Add initial parameters

You can also add initial parameters to your encoding requests based on your video format. This can be expecially handy in overriding a default input codec in FFMpeg.

The argument of the setInitialParameters method is an array.

```php
$format = new FFMpeg\Format\Video\X264();
$format->setInitialParameters(array('-acodec', 'libopus'));
$video->save($format, 'video.avi');
```

##### Create your own format

The easiest way to create a format is to extend the abstract
`FFMpeg\Format\Video\DefaultVideo` and `FFMpeg\Format\Audio\DefaultAudio`.
and implement the following methods.

```php
class CustomWMVFormat extends FFMpeg\Format\Video\DefaultVideo
{
    public function __construct($audioCodec = 'wmav2', $videoCodec = 'wmv2')
    {
        $this
            ->setAudioCodec($audioCodec)
            ->setVideoCodec($videoCodec);
    }

    public function supportBFrames()
    {
        return false;
    }

    public function getAvailableAudioCodecs()
    {
        return array('wmav2');
    }

    public function getAvailableVideoCodecs()
    {
        return array('wmv2');
    }
}
```

#### Coordinates

FFMpeg uses many units for time and space coordinates.

- `FFMpeg\Coordinate\AspectRatio` represents an aspect ratio.
- `FFMpeg\Coordinate\Dimension` represent a dimension.
- `FFMpeg\Coordinate\FrameRate` represent a framerate.
- `FFMpeg\Coordinate\Point` represent a point. (Supports dynamic points since v0.10.0)
- `FFMpeg\Coordinate\TimeCode` represent a timecode.

### FFProbe

`FFMpeg\FFProbe` is used internally by `FFMpeg\FFMpeg` to probe medias. You can
also use it to extract media metadata.

```php
$ffprobe = FFMpeg\FFProbe::create();
$ffprobe
    ->streams('/path/to/video/mp4') // extracts streams informations
    ->videos()                      // filters video streams
    ->first()                       // returns the first video stream
    ->get('codec_name');            // returns the codec_name property
```

```php
$ffprobe = FFMpeg\FFProbe::create();
$ffprobe
    ->format('/path/to/video/mp4') // extracts file informations
    ->get('duration');             // returns the duration property
```

### Validating media files

(since 0.10.0)
You can validate media files using PHP-FFMpeg's FFProbe wrapper.

```php
$ffprobe = FFMpeg\FFProbe::create();
$ffprobe->isValid('/path/to/file/to/check'); // returns bool
```

## License

This project is licensed under the [MIT license](http://opensource.org/licenses/MIT).

Music: "Favorite Secrets" by Waylon Thornton
From the Free Music Archive
[CC BY NC SA](http://creativecommons.org/licenses/by-nc-sa/3.0/us/)

Music: "Siesta" by Jahzzar
From the Free Music Archive
[CC BY SA](https://creativecommons.org/licenses/by-sa/3.0/)

## F21 编码器基准测试
## F21 Encoder benchmarks

使用 [PHP 示例](experiments/f21/example.php)或 [CLI](experiments/f21/benchmark.php) 测量同一参考的吞吐、资源和质量。先读[设备结果与限制](doc/evidence/F21.md)，再比较实际码率、质量和并发。不会自动更改生产配置。
Use the [PHP example](experiments/f21/example.php) or [CLI](experiments/f21/benchmark.php) to measure throughput, resources and quality against one reference. Read [device results and limits](doc/evidence/F21.md) before comparing measured rates, quality and concurrency. Production settings never change automatically.

## F20 硬编和软件重试
## F20 hardware and software retry

清晰 VOD 使用 [F20 调用示例](doc/specs/SDD-20261227-f20-hardware-fallback.md)选择强制软件、严格硬编或有限的软件重试。运行 [设备试跑和质量基准](doc/evidence/F20.md)确认节点能力。
For clear VOD use the [F20 example](doc/specs/SDD-20261227-f20-hardware-fallback.md) to select software, strict hardware or bounded software retry. Run the [device trials and quality benchmark](doc/evidence/F20.md) on the target host.

`hardware_preferred` 仅在交付前、当前 VideoToolbox 编码预检返回 -12908 或 -12915 时允许重新申请软件预算一次。要求实际硬编时用 `hardware_required`，核实 `EncodingReport` 的 `actualBackend` 和 `fallback`。在 Apple M2 Max 上，18 组硬件双档均通过分片独立解码，只有 1 组完全符合固定 GOP。要求精确关键帧集合的应用应运行 `--strict-gop`。
`hardware_preferred` allows one new software admission only on -12908 or -12915 from the current VideoToolbox encode trial before delivery. Use `hardware_required` for mandatory hardware and check `actualBackend` and `fallback` in `EncodingReport`. All 18 hardware ladders on Apple M2 Max passed independent segment decoding; only one had the exact fixed GOP. Run `--strict-gop` if the application requires an exact keyframe set.
