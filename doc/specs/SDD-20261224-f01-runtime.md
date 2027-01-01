# F01：工具与 CPU 能力
# F01: Tool and CPU capabilities

F12 使用 `FFMpegCapabilities::inventoryNames` 解析实际二进制 `-filters`，要求 `loudnorm`、`aresample`、`aformat`、`astats`、`ebur128`、`ametadata` 和 `volume`。缺少时以 `capabilities/missing_<name>` 终止。清单不能确认参数兼容性；实跑仍须支持三位 I 元数据、dualmono、命名实例和双精度增益。见 [F12](SDD-20261228-f12-loudness.md)。
F12 parses the selected binary's `-filters` with `FFMpegCapabilities::inventoryNames`. The seven filters above are mandatory for F12. Absence gives `capabilities/missing_<name>`. Inventory cannot guarantee options: actual runs require three-decimal I metadata, dualmono, named instances and double-precision gain. See [F12](SDD-20261228-f12-loudness.md).

状态：Approved。2026-12-24，维护者评审，基线 RC.3 `907d3186`。从研究提交 `7d2be7cc` 选取清单解析与试跑对照。
Status: Approved. 2026-12-24, maintainer review, baseline RC.3 `907d3186`. Inventory parsing and trial controls derive from research commit `7d2be7cc`.

本地 macOS、FFmpeg 9.1 实测 JPEG 和 VideoToolbox 回读通过，未列出 libwebp；物理核和逻辑核均为 12。模拟进程覆盖同版本设备变化，模拟 Linux 文件覆盖 0.5 和 1.5 核配额。
Local macOS FFmpeg 9.1 passed JPEG and VideoToolbox readback and did not list libwebp. Both physical and logical counts were 12. A simulated process covers same-version device changes; Linux fixtures cover quotas of 0.5 and 1.5 CPUs.

为 F03 和 F20 区分工具声明与实测。`(new FFMpeg\Capabilities\FFMpegCapabilities())->inspect()` 每次从受信任本地命令读取版本、编码器、解码器、滤镜和硬件加速方式。格式不明或枚举进程失败抛异常，不缓存，不触发自动选型。
Distinguish advertised and measured support for F03 and F20. `(new FFMpeg\Capabilities\FFMpegCapabilities())->inspect()` reads version, encoders, decoders, filters and acceleration methods from a trusted local command on each call. Invalid inventory or enumeration failure throws. No cache or automatic selection.

`inspect(true)` 对列出的 MJPEG、libwebp、H.264 VideoToolbox 编码一帧 320×180 合成画面并回读，硬编禁止软件回退。`listed` 表示声明，状态为 `missing`、`untested`、`passed` 或 `failed`。逐进程限时，失败报告阶段和原因，省略错误原文。成功仅覆盖该试跑链路。
`inspect(true)` encodes and reads back one synthetic 320×180 frame for listed MJPEG, libwebp and H.264 VideoToolbox encoders with software fallback disabled for hardware. `listed` records advertisement; states are `missing`, `untested`, `passed` or `failed`. Processes have individual deadlines. Failures expose stage and reason without raw diagnostics. Success applies only to that pipeline.

`(new FFMpeg\Capabilities\CpuCapacity())->inspect()` 独立读取 macOS 核数或 Linux 可见拓扑、进程亲和性与标准挂载的 cgroup v2 可见配额。未知或未发现有限配额时返回 `null`。容器可能隐藏上级限制；不推断安全并发数，不改变编码线程。其他平台和非标准挂载暂不保证识别。
`(new FFMpeg\Capabilities\CpuCapacity())->inspect()` independently reads macOS core counts or Linux visible topology, process affinity and visible quotas on standard cgroup v2 mounts. Unknowns and absent finite quotas return `null`. Containers can hide parent limits. No concurrency guarantee or thread changes. Other platforms and nonstandard mounts are outside coverage.

运行 `vendor/bin/phpunit --filter 'FFMpegCapabilitiesTest|CpuCapacityTest'`。验收真实 JPEG 回读、模拟设备失败、超时、换版本、空帧、错误清单和小数配额。停止调用即可回滚。
Run `vendor/bin/phpunit --filter 'FFMpegCapabilitiesTest|CpuCapacityTest'`. Check real JPEG readback, simulated device failure, timeout, version replacement, empty frames, malformed inventory and fractional quotas. Roll back by omitting the calls.

## F20 试跑
## F20 trials

新增 H.264、HEVC、AV1 的 NVENC、AMF、QSV、VAAPI 和 CPU 软件编码试跑，以及 HEVC VideoToolbox。VAAPI 使用 Linux 默认节点 /dev/dri/renderD128。单帧回读只验证当前默认路径，设备归属、吞吐和 HLS 分片需单独验证。
Trials cover H.264, HEVC and AV1 via NVENC, AMF, QSV, VAAPI and software (libx264, libx265, libsvtav1), plus HEVC VideoToolbox. VAAPI targets /dev/dri/renderD128. Verify device identity, throughput and HLS segmentation separately.

受限 macOS 若 sysctl 退出失败，可用 getconf 查询在线逻辑核，物理核保持未知。F20 使用 videoTrials 单独报告 8 与 10 位编码和解码证据，原有 inspect 返回格式保持兼容。
On restricted macOS a nonzero sysctl exit permits getconf to report online logical processors. Physical cores stay unknown. F20 videoTrials separates 8-bit and 10-bit encoding and readback while preserving the inspect result shape.
