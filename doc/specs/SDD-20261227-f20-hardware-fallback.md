# F20 硬件编码与降级
# F20 hardware encoding and fallback

状态：完成。首版范围为 VideoToolbox 清晰 VOD。基线为集成提交 2de3764c。仅在可信不可变本地输入、独占未发布对象空间、独占计划和恢复记录上调用。默认 run 和受保护布局沿用 v2 行为。
Status: Complete. The first scope covers clear VideoToolbox VOD. Integration base 2de3764c. Use immutable trusted local inputs, an exclusive unpublished namespace, exclusive plans and journals. Existing run and protected layouts retain v2 behavior.

## 运行策略
## Execution policy

software 强制软件编码。hardware_required 要求显式选择硬件后端，试跑失败抛错。hardware_preferred 仅对严格 VideoToolbox 编码预检首次会话失败 -12908 或 -12915 允许一次软件重试。共享硬解管线涉及输入解码，继续严格拒绝。禁止内部软件回退。硬件策略要求至少一条实际编码的视频轨。
software forces software encoding. hardware_required needs an explicit hardware backend and propagates trial failures. hardware_preferred admits one software retry only for the primary strict VideoToolbox encode trial session error -12908 or -12915. Shared hardware decode pipelines remain strict because they involve source decoding. Disable internal software fallback. Hardware policies require an encoded video track.

只有当前工作实例内部产生的试跑异常才能重试。试跑在恢复绑定、编码和交付之前。原尝试 finally 归还预算，下一尝试克隆配置、重编计划、按新成本重新申请，并沿用同一外层截止时间。调用方须提供独立任务 ID、准确工作集和额外 CPU 开销。预算不足直接拒绝。失败后不得复用已交付的命名空间。
Only the exact trial exception created by this worker permits retry. Trials precede restore binding, encoding and delivery. Release capacity in finally, clone configuration, compile and admit again against the new cost under the same outer deadline. Supply a unique job ID, working set and CPU overhead. Reject insufficient capacity. Never reuse a namespace containing delivered objects for a new job.

无日志或全新空数组日志可切换。首次试跑在打开日志前结束，只有实际尝试绑定编码设置。已有记录、可迭代但未知内容、恢复编码均禁止切换。取消、超时、输入损坏、参数、权限、文件、认证、校验、运行中断和交付失败向上抛出。保持严格关键帧和分片检查。加密入口沿用既有严格行为。
Switch only with no journal or a fresh empty array journal. The failed trial ends before journal opening, so only the admitted execution binds settings. Existing records, unknown iterables and encoding restarts prevent switching. Propagate cancellation, timeout, input, parameter, access, filesystem, authentication, verification, execution and delivery failures. Preserve strict keyframe and segment validation. Protected entry points retain strict behavior.

## 可运行示例
## Runnable example

在库根目录运行以下 PHP 文件，传入同目录可读的 input.mp4（25 fps、至少 720p 的 SDR）。每个版本使用全新的内存回执接收器。演示只计算校验值，业务系统需要持久存储并在成功后发布。
Run the following PHP file from the library root with a readable input.mp4 (25 fps, at least 720p SDR). Each version uses a fresh receipt sink. This example computes checksums. Applications must persist objects and publish after success.

```php
<?php
require 'vendor/autoload.php';

use FFMpeg\Capabilities\FFMpegCapabilities;
use FFMpeg\Format\Hls\Vod\{EncodingReport, SealedObjectSink, TranscodeBudget, TranscodePlan, VodTranscoder};

$worker = new VodTranscoder(videoBackend: 'videotoolbox');
$budget = new TranscodeBudget(1, 4, 16, 2, 0, 268435456, 134217728);
foreach (['software', 'hardware_required', 'hardware_preferred'] as $policy) {
    $plan = TranscodePlan::create(bin2hex(random_bytes(8)))->source('input.mp4')
        ->segmentDuration(3.2)->video('top', 'h264', 720, 2500000);
    $sink = new class(134217728) extends SealedObjectSink {
        protected function submit(string $objectId, $stream): array
        {
            $hash = hash_init('sha256');
            $length = hash_update_stream($hash, $stream);
            return ['lengthBytes' => $length, 'sha256' => hash_final($hash)];
        }
        protected function discard(): void {}
    };
    $report = new EncodingReport();
    try {
        $result = $worker->runWithPolicy($plan, $sink, $policy, $budget, 'local', 67108864, 1, $report);
    } catch (Exception $failure) {
        fwrite(STDERR, get_class($failure).PHP_EOL);
    }
    $data = $report->jsonSerialize();
    echo json_encode([$data['actualBackend'], $data['hardwareFailure'], $report], JSON_THROW_ON_ERROR), PHP_EOL;
}
$probe = new FFMpegCapabilities();
echo json_encode($probe->videoTrials(['hevc_vaapi'], '/dev/dri/renderD129'), JSON_THROW_ON_ERROR), PHP_EOL;
```

每次使用新的 EncodingReport。attempts 包含独立的 F23 运行快照、预算和后端。encodeMs 为编码阶段墙钟时间，含封装与背压。retryCount 计已准入重试次数；准入失败见 admissionPending。诊断仅保留状态码、试跑轨道组和受控字段。业务方应使用公开轨道标识。
Use a fresh EncodingReport per invocation. attempts contains independent F23 snapshots, budgets and backends. encodeMs measures wall time including packaging and backpressure. retryCount counts admitted retries. Check admissionPending for blocked admission. Diagnostics retain status codes, trial track groups and selected fields. Use public track identifiers.

## 设备范围与复验
## Device scope and replay

VideoToolbox 的 H.264 仅试 8 位硬编。其他 H.264 后端也请求 10 位以验证实际回读。HEVC 和 AV1 试 8、10 位 4:2:0。软件覆盖 libx264、libx265 和 libsvtav1。VideoToolbox 仅 H.264 与 HEVC 进入 VOD。NVENC、AMF、QSV、VAAPI 仅探测。VAAPI 通过渲染节点选择设备，NVENC 可指定 GPU 序号，其他后端使用进程默认设备。按机器隔离运行，不推断物理卡身份。编码清单、参数、会话、回读和 VOD 验收独立记录。
Trial VideoToolbox AVC at 8 bits, other AVC paths at both depths and HEVC and AV1 at 8 and 10 bits in 4:2:0. Software includes libx264, libx265 and libsvtav1. Only VideoToolbox AVC and HEVC enter hardware VOD. NVENC, AMF, QSV and VAAPI have probes only. VAAPI selects a render node. NVENC accepts a GPU ordinal. Other paths use process defaults. Isolate hosts and verify physical device identity independently. Separate inventory, parameters, session, readback and VOD evidence.

查看[验证记录](../evidence/F20.md)。使用现有 F17 比较器，保留格式、色彩和逐帧配对校验。回滚时继续使用原 run 入口。
See [validation records](../evidence/F20.md). Use F17 with strict format, color and frame pairing. Roll back by using the original run entry point.

## 验收判据
## Acceptance criteria

`device` 要求硬编任务实际使用 VideoToolbox。`compat` 可容忍指定的严格试跑不可用或缺少编码器，首选硬编仍须交付合格结果；降级另计。`paired` 还要求每组有有效 F17 对照。`passed` 表示任务通过各必需阶段；码率未配对的尝试可以通过媒体审核但不计入 `accepted`。`partial` 是保留未匹配尝试、设备缺失或回退的汇总，须同时核对 `modePassed`、`ratePairs` 和 `qualityPairs`。
`device` requires actual VideoToolbox for hardware jobs. `compat` tolerates designated strict trial unavailability or missing encoders, but preferred jobs must still deliver valid media; count fallbacks separately. `paired` additionally requires an eligible F17 pair per group. A `passed` job met its required stages. A rate miss can pass media audit without counting as `accepted`. A `partial` summary retains unmatched attempts, missing devices or fallbacks. Inspect `modePassed`, `ratePairs` and `qualityPairs` together.

双档以实际初始化区和每片视频数据独立解码，检查时间戳、首帧 IDR、分片长度、档间切点和音频终点。普通模式允许片内额外 IDR；`--strict-gop` 还要求完整关键帧序列相同。反序、分离与最高档隔离只选择实验布局，不改变公共策略。`--verify` 根据记录重算，不证明原始文件真实或报告未经整体伪造。
Decode every rendition fragment independently with its actual initialization bytes. Check timestamps, leading IDRs, durations, common cuts and audio endpoints. Ordinary acceptance permits extra inner IDRs; `--strict-gop` also requires the exact keyframe sequence. Reverse, separate and isolated layouts are experimental choices only. `--verify` recomputes consistency from records; it cannot authenticate source bytes or detect a wholly fabricated report.

## 运行约束
## Operating limits

可信 FFmpeg、FFprobe 与本地设备由运维指定。进程默认设备可能随驱动改变。命令行告警独立写入标准错误。容量拒绝、用户取消和未知会话诊断均需调用方处理。保护布局和生产发布仍须使用原有认证、发布和恢复约束。短片质量分与可见 CPU 数量不等于并发保证。
Operators select trusted FFmpeg, FFprobe and local devices. Driver updates can change defaults. CLI warnings use stderr. Callers handle capacity refusal, cancellation and unknown session diagnostics. Keep current authentication, publication and recovery requirements for protected layouts and production releases. Short-clip quality and visible CPU counts do not guarantee concurrency.

试跑依据包括 [VideoToolbox 的 FFmpeg 参数](https://ffmpeg.org/doxygen/trunk/videotoolboxenc_8c_source.html)、[NVENC 选卡参数](https://ffmpeg.org/doxygen/trunk/nvenc__h264_8c_source.html)、[硬件设备选项](https://ffmpeg.org/ffmpeg.html)和 [AMF 指南](https://github.com/GPUOpen-LibrariesAndSDKs/AMF/wiki/FFmpeg-and-AMF-HW-Acceleration)。本地 SDK 的 VTErrors.h 将两个允许重试的状态分别定义为找不到编码器和编码器暂不可用。版本改变时先核对试跑诊断和回读结果。
Trials use [VideoToolbox options](https://ffmpeg.org/doxygen/trunk/videotoolboxenc_8c_source.html), [NVENC adapter options](https://ffmpeg.org/doxygen/trunk/nvenc__h264_8c_source.html), [hardware device arguments](https://ffmpeg.org/ffmpeg.html) and the [AMF guide](https://github.com/GPUOpen-LibrariesAndSDKs/AMF/wiki/FFmpeg-and-AMF-HW-Acceleration). The local VTErrors.h identifies encoder absence and temporary unavailability. Recheck diagnostics and readback on version changes.

## 离线报告的一致性边界
## Offline report consistency limits

复核按报告头重建任务，检查 25 fps、3.2 秒、80 帧 GOP、8 位、双线程和计划清单。普通 schema 3 与带包时间的墙钟 schema 2 共用计时和轨道核对。按最终尝试编码毫秒数重算帧率和倍速，核对输入时长与墙钟顺序，按本次目标、档序和实际后端核对视频及音频设置。预检失败时不要求尚不存在的轨道，回退核对末次软件尝试。旧版缺少包时间的记录仅支持原有范围的核对。
Replay rebuilds the schedule and checks 25 fps, 3.2 seconds, an 80-frame GOP, eight bits, two threads and the manifest. Ordinary schema 3 and packet-timed wall schema 2 share timing and track checks. Recompute fps and speed from the final encode milliseconds, check input duration and clock ordering, and compare video and audio settings against the current target, track order and actual backend. A rejected trial need not have tracks. On retry check the final software attempt. Older records without packet timing retain limited replay.

F20 对每条画质记录独立核对清单 `bt709/tv`：矩阵必须为 `bt709`，范围必须为 `tv`。原色和传递特性各自允许 `bt709` 或 F17 记录的 `unknown`。即使两侧声明一致，也不能与清单冲突。
F20 checks each quality record against `bt709/tv` independently. The matrix must be `bt709` and the range `tv`. Primaries and transfer may each be `bt709` or F17’s `unknown`. Agreement between renditions cannot override the manifest.

按 F17 的半开窗口检查覆盖和帧数，从分段均值重算分段低分位与全片均值。PSNR 在误差域按帧加权，零误差表示为 `inf`。跳过 VMAF 时不允许附带其分数，也不能计入有效画质配对。帧级低分位不能由均值还原。环境和设备名称属于声明，JSONL 内部一致性不能证明硬件身份、源媒体真伪、实际输出像素或逐帧测量真实性。需要这些保证时须对原始媒体独立核验。
Check coverage and frame counts in half-open F17 windows. Rebuild the low percentile of segment means and pooled means. Weight PSNR by frames in the error domain, representing zero error as `inf`. Skipped VMAF must have no scores and cannot qualify a quality pair. Frame percentiles cannot be reconstructed from means. Environment and device names are declarations. Internal JSONL consistency cannot authenticate hardware, media bytes, output pixels or per-frame measurements. Those claims require independent inspection of the original media.
