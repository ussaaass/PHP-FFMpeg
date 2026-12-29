# SDD：F08 音频波形峰值
# SDD: F08 Waveform Peaks

> 状态：本地开发，等待独立审查
> Status: Local development; pending independent review

## 1. 背景与用户场景
## 1. Background and user scenarios

现有 `Audio::waveform()` 通过 `showwavespic` 生成图片，尺寸、颜色和混音滤镜保持原样。F08 为预览、可视化和检测提供分声道数据。
Existing `Audio::waveform()` renders images with `showwavespic`; sizing, colors and downmix filters are unchanged. F08 exposes separate channel data for previews, visualization and inspection.

## 2. 目标与范围
## 2. Goals and scope

支持可读的本地音频或视频文件、固定的解码音频几何参数、单声道至多声道、POSIX 上的 PHP 8.0+ 和 FFmpeg/FFprobe。
Support readable local audio or video files, fixed decoded audio geometry, mono through multichannel, and PHP 8.0+ with FFmpeg/FFprobe on POSIX.

首版不包含远端对象、变采样率或布局轨道、媒体容器时间轴对齐、编辑器、播放器、响度、频谱、节拍、识别或缓存服务。
The first version excludes remote objects, tracks with changing rate or layout, container timeline alignment, editors, players, loudness, spectra, beats, recognition and cache services.

## 3. 行为与公共 API
## 3. Behavior and public API

- `Audio::waveformPeaks()`、`Video::waveformPeaks()` 和 `WaveformPeaks::open()` 返回分析对象。使用 `PeakOptions::perSecond()` 或 `PeakOptions::frames()`；默认每秒 100 窗，分辨率不得超过每秒帧数。
- `Audio::waveformPeaks()`, `Video::waveformPeaks()` and `WaveformPeaks::open()` return an analysis. Use `PeakOptions::perSecond()` or `PeakOptions::frames()`; the default is 100 windows per second and must not exceed frames per second.
- 选择第一个音轨，或指定 FFprobe 的全局流索引。元数据保存采样率、声道数、可识别布局、按解码顺序的声道位置、分辨率和源时间偏移（如果可用）。不猜测布局；没有名称时使用从零开始的声道索引。
- Select the first audio stream or specify its global FFprobe stream index. Metadata records sample rate, channel count, recognized layout, channel positions in decode order, resolution and source offset when available. Do not guess a layout; use zero-based channel indices when labels are unavailable.
- 一个 sample 是单个声道的数值，一个 sample frame 是同一采样位置的所有交错声道。窗口有零基索引、起始帧、实际帧数、起止秒和按声道的带符号 `min`/`max`。如需绝对峰值，取 `max(abs(min), abs(max))`。
- A sample is one channel value; a sample frame contains all interleaved channels at one sample position. Windows contain a zero-based index, start frame, actual frame count, start/end seconds and signed `min`/`max` for each channel. For an absolute peak use `max(abs(min), abs(max))`.
- 使用 FFmpeg `pcm_f64le` 标称满幅单位。带符号整数输入按 `2^(bits-1)` 缩放，负满幅为 `-1.0`，正整数满幅略小于 `1.0`。有限浮点超幅值保留，NaN/Inf 报错。无按文件或声道自动增益、削波或补零。
- Use FFmpeg `pcm_f64le` nominal full-scale units. Signed integer input is scaled by `2^(bits-1)`; negative full scale is `-1.0` and integer positive full scale is slightly below `1.0`. Preserve finite float overs, reject NaN/Inf, and do not apply per-file or per-channel gain, clipping or zero padding.
- 每秒 `W` 窗的边界是 `floor(k*sampleRate/W)`，实现用商和余数逐窗累积，避免乘积溢出；固定 `N` 帧使用 `k*N`。最后一个不完整窗只含实际样本。第零帧是解码器实际交付的首帧；解码器处理编码延迟和 padding，不按容器时长裁切、不填时间戳间隙、不指定重采样。源起始时间仅供参考。
- For `W` windows per second the boundary is `floor(k*sampleRate/W)`, implemented with quotient and remainder carry to avoid product overflow; exact `N`-frame windows use `k*N`. A partial last window contains only actual samples. Frame zero is the first frame emitted by the decoder; decoder delay and padding rules apply, with no duration-based cut, timestamp gap filling or explicit resampling. Source start time is informational.
- `windows()` 是单次 Generator，每次调用创建独立解码。成功耗尽后 `getReturn()` 给出 schema 1 完成摘要（实际帧数、窗数和 PCM 字节数）。`consume()` 支持回调返回 `false` 或抛出，负责立即清理；保留暂停的 Generator 时子进程仍存活，释放最后一个引用才清理。`collect()` 显式收集全部窗口并支持 JSON；流消费者可自行发 NDJSON，只有收到完成摘要才可标记成功。无文件导出。
- `windows()` is a one-shot Generator; each call runs an independent decode. On successful exhaustion `getReturn()` gives a schema 1 completion summary (actual frames, window count and PCM bytes). `consume()` cleans up immediately when a callback returns `false` or throws. A retained suspended Generator owns a live child until its final reference is released. `collect()` explicitly stores all windows and supports JSON; streaming clients can emit NDJSON and signal success only after receiving the completion summary. No file export.

## 4. 设计与错误
## 4. Design and errors

复用 Driver 的二进制路径和默认时限。有限大小的 FFprobe JSON 决定音轨和几何参数。FFmpeg PCM 通过无 shell 的 `proc_open` 直接读取，两个非阻塞管道同时排空；固定读取块和 stderr 尾缓冲，不用 Symfony 累积输出，也不产生 PCM 临时文件。
Reuse Driver binary paths and default timeout. Bounded FFprobe JSON establishes track and geometry. Read FFmpeg PCM directly with shell-free `proc_open`, draining two nonblocking pipes; bounded reads and stderr tail avoid Symfony output accumulation and PCM temporary files.

启动、探测、非零退出、超时、PCM 对齐和非有限值错误以 RuntimeException 报告。超时以单个进程的墙钟计，含迭代挂起时间，恢复迭代时检查。失败不会返回摘要或交付尚未满的尾窗口；之前收到的窗口仍是未完成数据。无法要求 FFmpeg 识别所有成功解码的截断媒体。
Startup, probe, nonzero exit, timeouts, PCM alignment and nonfinite values raise RuntimeException. The wall timeout is per process, includes time suspended, and is checked on resumption. A failure returns no summary and withholds the incomplete tail; already delivered windows are provisional. FFmpeg cannot be required to detect every truncated file that it successfully decodes.

## 5. 验证与验收
## 5. Verification and acceptance

A01～A30、十种封装或编码、窗口漂移及 24 组时长/声道/分辨率对照（各测流式与完整收集）均使用独立样本或解码基准。另测收集、提前退出及异常、PHP 与子进程 RSS、首窗、读入字节和临时磁盘。核心验收是每个样本只计一次、尾窗不失真、流式内存不随原始 PCM 字节数线性增长。
Use independent fixtures or decode references for A01–A30, ten container/codec rows, drift and 24 duration/channel/resolution groups (each in stream and collect modes). Also measure collection, early exit and exceptions, PHP and child RSS, first-window latency, bytes read and scratch disk. Every sample must be accounted for once, tails must remain intact, and streaming memory must not grow linearly with PCM size.

## 6. 风险、兼容与实施记录
## 6. Risks, compatibility and implementation notes

原有图像和媒体接口不变；不增加强制依赖。F01 过滤器清单适合选功能，不能证明时序或精度。原生 `asetnsamples` + `astats` + `ametadata` 可打印整数帧窗口和真实尾窗，但在实测中将 `0.12345678` 报为 `0.123457`，且单个固定窗大小不能实现有理分辨率。PCM 实验保留超幅值与精度，因此使用 PCM。
Existing image and media APIs are unchanged; there are no new mandatory dependencies. F01 filter inventory identifies available features but cannot establish timing or precision. Native `asetnsamples` + `astats` + `ametadata` emitted fixed integer windows and a real tail but reported `0.12345678` as `0.123457` on trial, and one fixed window size cannot implement rational resolution. PCM retained overs and precision, so it was selected.

## 7. 回退与实施状态
## 7. Rollback and implementation status

调用方可停止调用新接口，继续用既有图片接口；没有配置、数据库和持久状态迁移。正式验收需独立核对 [A01–A30 和媒体矩阵](../evidence/F08.md)、[48 组资源测量](../evidence/F08-performance.md)及两套串行全量回归，重点核对子进程回收和尾窗。
Callers can stop using the new API and keep using the existing image API. There is no configuration, database or persistent state migration. Independent acceptance should review the [A01–A30 and media matrix](../evidence/F08.md), [48 resource groups](../evidence/F08-performance.md) and both serial full suites, with close attention to child cleanup and final windows.

剩余决定是独立审查结论。Windows 和时变声道布局是范围限制，没有未决的默认行为。发布和部署不属于这次本地变更。
Independent review is the remaining decision. Windows and changing channel layouts are scope restrictions, with no undecided default behavior. Release and deployment are outside this local change.
