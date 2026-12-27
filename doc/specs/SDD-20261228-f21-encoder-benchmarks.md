# F21 编码器基准测试
# F21 Encoder benchmarks

## 1. 背景与问题
## 1. Background and problem

F21 固定参考内容、预热、并发和质量条件。预设是编码器私有参数，单次 FPS 不能决定选型。
F21 fixes the reference, warm-up, concurrency and quality conditions. Presets are encoder-specific. One FPS sample cannot select an encoder.

## 2. 目标与范围
## 2. Goals and scope

仅测本地无声视频。F01 试编码和回读，F17 比较，F20 严格 VideoToolbox 参数和单调度器预算。不提供回退、生产选型或调度服务。
Measure local silent video only. F01 trials and reads back, F17 compares, F20 supplies strict VideoToolbox options and single-scheduler accounting. No fallback, production selection or scheduling service.

## 3. 用户场景
## 3. User scenarios

同一机器逐组运行软件 AVC、HEVC 和严格 Apple 硬编。比较固定配置、净码率或指定画质下的开销。
Run software AVC, HEVC and strict Apple hardware groups serially on one machine. Compare cost at fixed settings, payload rate or specified quality.

## 4. 需求与预期行为
## 4. Requirements and expected behavior

每份报告一个本地或合成参考，静态、运动、高运动或固定种子纹理。720/1080/2160p，25 或 30 fps，1–60 秒，8 位 SDR。最多 4 种编码器、并发 1/2/4、2 次预热、10 次测量、6 个不同候选码率、320 个任务、16 GiB 暂存和 3600 秒。拒绝无效计划。
One local or generated reference per report: still, motion, fast or seeded texture. 720/1080/2160p, 25 or 30 fps, 1–60 seconds, eight-bit SDR. At most four encoders, widths 1/2/4, two warm-ups, ten repetitions, six distinct candidate rates, 320 jobs, 16 GiB staging and 3600 seconds. Reject invalid plans.

## 5. API 与兼容性
## 5. API and compatibility

`FFMpeg\Benchmark\BenchmarkPlan` 接收选项数组，`EncoderBenchmark::run` 接收计划及可选取消回调，返回 `BenchmarkReport`。PHP 8.0 起使用独立命名空间。保留 F17 的 18000 帧限制和模型，不替换缺失指标。
`FFMpeg\Benchmark\BenchmarkPlan` takes options. `EncoderBenchmark::run` takes a plan and optional cancellation callback and returns a `BenchmarkReport`. Isolated namespace on PHP 8.0+. Preserve F17’s 18000-frame bound and model. Never substitute missing metrics.

## 6. 设计
## 6. Design

父进程统一准入，独立 FFmpeg 进程并发；记录单调区间交集、排队和批次墙钟。初始化与封装并入编码，探测、生成、检查与质量分计。子进程 CPU 秒和 RSS 字节与 PHP 分列，采样同时求和而非叠加历史峰值。缺失为 null。校准和预热不入统计。按帧与时间加权吞吐，另报逐轮总体标准差、CV 和最近秩百分位。严格使用同源同轴同色且对齐的 F17 结果；净码率默认 ±5%，画质按指定绝对容差，枚举候选而非假设单调性。
Parent admission controls separate FFmpeg processes. Record monotonic overlap, queue and batch wall time. Initialization and mux are included in encoding. Probe, generation, checks and quality are separate. Separate child CPU seconds and RSS bytes from PHP. Sum simultaneous samples, never historical peaks. Missing is null. Exclude calibration and warm-ups. Weight throughput by frames and elapsed time; also report population deviation, CV and nearest-rank percentiles per round. Require same reference, timeline, color and verified F17 alignment. Payload tolerance defaults to ±5%, quality uses absolute tolerance. Enumerate candidates without assuming monotonicity.

## 7. 验收标准
## 7. Acceptance criteria

版本化 JSONL 按计划记录头、校准、预热、观测、组汇总和末行汇总。复算任务、时间、码率、质量和统计。退出 0 通过，1 完整但未通过，2 输入或证据非法。取消、超时停止新任务并回收活动任务，保留未执行位置。
Versioned JSONL records header, calibration, warm-ups, observations, group summaries and terminal summary in plan order. Replay identities, timing, rates, quality and statistics. Exit 0 passes, 1 complete but not accepted, 2 invalid input or evidence. Cancellation and deadlines stop admission, reap active jobs and retain unstarted slots.

## 8. 验证计划
## 8. Verification plan

先用无 GPU 测试覆盖异常和篡改，再验证短片和真实并发，最后串行回归。
Exercise faults and tampering without GPU, then verify short clips and real overlap before serial regressions.

## 9. 风险与回滚
## 9. Risks and rollback

准入不是操作系统预留。采样可能漏峰，共享页可能重复。复核不证明设备或媒体真实性。停止调用即可回滚。
Admission is not an OS reservation. Sampling may miss peaks or double count shared pages. Replay cannot authenticate devices or media. Stop calling the API to roll back.

## 10. 待决问题
## 10. Open questions

其他厂商仅探测，不将试跑视为正式实测。
Other vendors are probe-only; a trial is not a benchmark.

## 11. 实施记录
## 11. Implementation notes

[设备证据](../evidence/F21.md)
[Device evidence](../evidence/F21.md)

## 启动失败和设备选择
## Launch failures and device selection

`f21/1` 的 `launch` 只记录 `start`、`queueNs`、`lastLive`、`end` 和 `error`，其中 `lastLive == start`。`attemptNs` 是启动尝试耗时。没有退出码、资源、媒体、画质或实际后端。`processesStarted` 只统计启动成功的子进程；峰值、跨度和有效宽度排除启动失败。全未启动时跨度和峰值为零，有效宽度和吞吐为空。其他进程照常回收并保留结果。完整但未通过的报告运行和复核均退出 1；非法参数或矛盾证据退出 2，通过退出 0。
In `f21/1`, `launch` records only `start`, `queueNs`, `lastLive`, `end` and `error`, with `lastLive == start`. `attemptNs` measures the launch attempt. No exit code, resources, media, quality or actual backend are attributed. `processesStarted` counts only children that started. Peak, span and effective width exclude launch failures. With no starts, span and peak are zero and effective width and throughput are null. Other children are reaped and their results retained. Complete but unaccepted runs and replays exit 1; invalid options or contradictory evidence exit 2; success exits 0.

`--profile=device` 固定选择 x264、x265 和两种严格 VideoToolbox，与 `--encoders` 互斥，顺序无关。自选列表请省略配置名。`--matrix` 默认使用两种软件编码器、1/2/4 路、5 轮；设备配置替换默认列表，显式列表、并发和轮数优先于矩阵默认值。`--quick` 与 `--matrix` 互斥。零会话或设备不可用时不能用软件通过代替硬编。`--verify` 只可搭配 `--format`。
`--profile=device` selects x264, x265 and both strict VideoToolbox encoders. It conflicts with `--encoders` in either order. Omit the profile for a custom list. `--matrix` defaults to both software encoders, widths 1/2/4 and five repeats. The device profile replaces the default list; explicit lists, widths and repeats override matrix defaults. `--quick` conflicts with `--matrix`. Software passes cannot substitute for zero sessions or unavailable hardware. Only `--format` may accompany `--verify`.
