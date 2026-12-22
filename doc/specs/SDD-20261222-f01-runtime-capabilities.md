# F01：FFmpeg 运行环境能力探测
# F01: FFmpeg runtime capability detection

状态：Review，2026-12-22。研究负责人：Codex。基线 `7afa08f4`，见[功能台账](../features.md)和[初评](../feature-feasibility.md)。
Status: Review, 2026-12-22. Research owner: Codex. Baseline `7afa08f4`; see the [register](../features.md) and [assessment](../feature-feasibility.md).

## 问题与边界
## Problem and scope

F03 需要识别 JPEG 与 WebP，F20 需要知道硬件编码能否启动。[现有驱动](../../src/FFMpeg/Driver/FFMpegDriver.php)提供版本信息，同版本的构建选项、驱动和设备权限仍可能不同。仅检查版本或编码器名称会误导调用方。
F03 needs JPEG and WebP detection; F20 needs to know whether hardware encoding starts. The [existing driver](../../src/FFMpeg/Driver/FFMpegDriver.php) reports versions, but builds, drivers and device access can differ at the same version. Version or encoder names alone can mislead callers.
本轮仅研究 FFmpeg CLI。无用户媒体、联网、持久化或自动选型，不改变驱动、FFprobe、播放器和协议。研究脚本不属于公开 PHP API。
This study covers the FFmpeg CLI only. It needs no user media, network, persistence or automatic selection. It leaves drivers, FFprobe, player and protocols unchanged. Research scripts are outside the public PHP API.

## 行为与验收
## Behavior and acceptance

1. 默认仅枚举版本、编码器、解码器、滤镜及硬件加速方法。解析明确的节标题并排除图例，兼容两列和三列滤镜标志。枚举失败须给出错误，不能当成空清单；硬件方法允许有效空表。
   By default enumerate version, encoders, decoders, filters and acceleration methods only. Require section headers, exclude legends and accept two- and three-flag filter rows. Enumeration failure must surface as an error. Only a valid acceleration list may be empty.
2. 仅显式选择试跑。固定 320×180 合成输入，JPEG、WebP、H.264 VideoToolbox 各编码一帧，硬编禁用软件回退。要求进程成功、非空产物、回读能解出预期尺寸的一帧。回读失败独立归因，不断言编码器一定不可用。
   Trials are opt-in. Encode one synthetic 320×180 frame with JPEG, WebP and H.264 VideoToolbox, disabling software fallback for hardware. Require process success, nonempty output and one decoded frame of expected dimensions. Report readback failure separately; it cannot prove the encoder itself is unavailable.
3. `listed` 仅记录声明；`untested` 未运行，`missing` 未列出，`passed` 通过这条固定链路，`failed` 试跑失败。报告阶段、原因和退出码，不输出原始错误、路径和媒体。枚举异常退出 1，单项失败保留报告，调用方检查目标项。
   `listed` records advertisement only. `untested` means no trial, `missing` means absent, `passed` means this exact pipeline worked, and `failed` means a trial failed. Report stage, reason and exit code without raw errors, paths or media. Inventory errors exit 1; individual failures retain the report. Consumers must check their target.
4. 使用受信任的本地可执行文件、参数数组和逐进程超时。每次重新枚举，不跨调用缓存。模拟版本变化、缺失、空输出、超时及非零退出。未来若缓存，必须区分二进制内容、设备、驱动、试跑参数并提供失效策略。
   Use a trusted local executable, argument arrays and per-process deadlines. Re-enumerate on every call without cross-call caching. Simulate replacement, absence, empty output, timeouts and nonzero exits. Any future cache must distinguish binary content, device, driver and trial parameters and support invalidation.

## 本机结果
## Local results

2026-12-22，macOS、PHP 8.5.13、FFmpeg 9.1：枚举 191 个编码器、532 个解码器、483 个滤镜和 `videotoolbox`。默认两项已列出但未测；显式试跑后 JPEG（7770 字节）和 VideoToolbox H.264（3806 字节）回读通过。`libwebp` 未列出，跳过试跑。字节数仅是本次观测。
2026-12-22, macOS, PHP 8.5.13, FFmpeg 9.1: listed 191 encoders, 532 decoders, 483 filters and `videotoolbox`. Two listed encoders were untested by default. Explicit JPEG (7770 bytes) and VideoToolbox H.264 (3806 bytes) trials passed readback. `libwebp` was absent and skipped. Byte counts are observations only.
以 `/usr/bin/false` 替代工具，枚举报 `version: nonzero_exit`，退出码 1。[真实工具测试](../../tests/FFMpeg/Functional/RuntimeCapabilitiesExperimentTest.php)要求 JPEG 回读通过，不要求 WebP 或 GPU。模拟进程覆盖设备失败与超时，不能替代跨平台验证。
Substituting `/usr/bin/false` produced `version: nonzero_exit` and exit code 1. The [real binary test](../../tests/FFMpeg/Functional/RuntimeCapabilitiesExperimentTest.php) requires JPEG readback but neither WebP nor a GPU. Simulated device failures and timeouts still need cross-platform validation.

## 复验与评审
## Reproduction and review

在仓库根安装 Composer 依赖后运行[原型](../../experiments/f01/probe.php)和[回归测试](../../tests/FFMpeg/Unit/RuntimeCapabilitiesExperimentTest.php)。最后一条命令从受信任路径指定 FFmpeg，路径按机器替换。
After installing Composer dependencies at the repository root, run the [prototype](../../experiments/f01/probe.php) and [regression tests](../../tests/FFMpeg/Unit/RuntimeCapabilitiesExperimentTest.php). Replace the trusted FFmpeg path in the last command for your machine.

```sh
php experiments/f01/probe.php
vendor/bin/phpunit --filter RuntimeCapabilitiesExperimentTest
php experiments/f01/probe.php --trial /opt/homebrew/bin/ffmpeg
```

评审建议：公开接口分开提供只读清单与显式试跑；不提供将两者混合的 `supports()`。在新增平台验证清单解析和失败分类之前，不自动参与转码决策。F20 另测显卡选择、持续负载、质量和并发。
Review proposal: expose a read-only inventory and explicit trials separately, without a conflated `supports()` method. Avoid automated encoding decisions until listing formats and failure classification are verified on additional platforms. F20 covers device selection, sustained load, quality and concurrency separately.
