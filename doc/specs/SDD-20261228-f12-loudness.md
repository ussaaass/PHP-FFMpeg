# F12 两遍响度标准化
# F12 two-pass loudness normalization

2026-12-28，维护者，本地候选，待独立验收，无 PR。基线 `82ccaaa3`。原 F12 只试过单遍。十秒阶梯音以 I/TP/LRA 为 −23/−1/7、−16/−1.5/11、−14/−2/11、−24/−2/7 两遍处理，FLAC 回读 I 依次 −23.03、−16.03、−14.03、−24.03。采用第二组作为工程默认值。
2026-12-28, maintainers, local candidate awaiting independent review, no PR. Base `82ccaaa3`. Earlier F12 trials covered one pass. A ten-second stepped tone at I/TP/LRA −23/−1/7, −16/−1.5/11, −14/−2/11 and −24/−2/7 produced FLAC readings of −23.03, −16.03, −14.03 and −24.03. Use the second engineering default.

## 1. 背景与问题
## 1. Background and problem

固定增益不包含节目门控测量，编码器还能在滤镜之后引入新峰值。目标是让调用方能分别检查原始节目、处理过程和可交付文件。
Fixed gain lacks gated programme measurements. Encoding can introduce new peaks after filtering. Callers need separate observations of source, processing and deliverable.

## 2. 目标与范围
## 2. Goals and scope

Audio 和 Video 显式调用 measureLoudness 或 normalizeLoudness。直接服务处理可信本地单文件。全局流索引选择，默认逐轨全选，允许每轨独立策略。只读原路径，不套用待保存滤镜。普通 save、HLS AudioGain、F23 报告、恢复和存储不变。排除直播、远端、剪辑、混音、降噪、母带、缓存复用及自动重试。
Audio and Video opt in via measureLoudness or normalizeLoudness. The direct service handles trusted local files. Select by global stream index, default all, with separate policies per track. Read the original file without queued filters. Normal save, HLS AudioGain, F23 reports, recovery and storage stay unchanged. Exclude live, remote, editing, mixing, denoising, mastering, cached measurements and automatic retries.

WAV/PCM、FLAC、AAC、MP3、Vorbis、Opus 及 MP4、MKV、WebM 使用受限编码表，所选音轨重编码，其余流复制。固定布局，默认保留速率，Opus 输出 48 kHz，其他速率需显式转换。拒绝未知多声道、封面、附件、数据。比较流顺序、标签、处置、章节、视频属性、复制包内容、起点和长度。任何轨失败整组不发布。
Constrain encoders for WAV/PCM, FLAC, AAC, MP3, Vorbis, Opus and MP4, MKV, WebM. Re-encode selected audio and copy remaining streams. Fix layout and preserve rate by default; Opus output is 48 kHz and other inputs require explicit conversion. Reject unknown multichannel layouts, covers, attachments and data. Check order, tags, dispositions, chapters, video properties, copied packets, starts and lengths. One failure blocks the entire publication.

## 3. 用户场景
## 3. User scenarios

测量不写文件。对白、音乐及混合节目可以采用各自交付目标；多语言视频可仅处理指定语言。调用方需要先保存任何剪辑或混音，再按成品路径调用。[指南](../F12-loudness.md)提供 24 种示例。
Measurement writes nothing. Dialogue, music and mixes can have separate delivery targets. Multilingual video can select one language. Render edits or mixes before passing the resulting file. The [guide](../F12-loudness.md) provides 24 examples.

## 4. 需求与预期行为
## 4. Requirements and expected behavior

逐轨完整 null 分析。限定命名滤镜及唯一平面 JSON，拒绝缺失、重复、损坏和异常数值。负无穷响度用 null 表示，另查解码采样是否全零。数字静音跳过且无文件；门限以下、过短或所需综合增益超过 24 dB 默认拒绝。三遍均以相同单声道语义运行，默认关闭双单声道。无前置处理。第二遍映射 input_i、input_tp、input_lra、input_thresh 和 target_offset 到相应 measured 参数及 offset；实际 normalization_type 决定自动回退、严格线性拒绝或强制动态结果。
Analyze each complete track into null. Require a unique flat JSON object per named filter, rejecting missing, duplicate, damaged and invalid values. Represent negative infinite loudness as null and check for all-zero decoded samples separately. Skip digital silence without output; reject gated, short or excessive required integrated gain (default 24 dB). Use identical mono semantics throughout, dual mono off by default. No preprocessing. Map input_i, input_tp, input_lra, input_thresh and target_offset to measured parameters and offset in pass two. Actual normalization_type determines auto fallback, strict linear refusal or forced dynamic outcome.

二审修订：输入及成品分别完整解码到独立 `ebur128`，使用原轨采样率、布局及同一 dualmono。Dynamic 刷新会重复计入尾段，故成品 `encoded.input_i` 仅诊断。按千分位计算 `abs(encodedReference.integrated − 目标) + 0.011 ≤ 容差`，默认 ±0.5 LU；成品 `encoded.input_tp` 按百分位不得超过上限。LRA 仅控制处理。未获得仪表认证。
Second review: decode the input and encoded file separately through `ebur128` at each track's own rate and layout with matching dualmono. Dynamic flush can double-count the tail, so `encoded.input_i` is diagnostic. Require `abs(encodedReference.integrated − target) + 0.011 ≤ tolerance` at thousandth precision (default ±0.5 LU), and `encoded.input_tp` at or below the ceiling at hundredths. LRA controls processing. No meter certification.

每次调用使用随机命名实例和逐帧标签。流式 stdout 验证连续帧号、每 100 ms 一个有限 I、末尾不足 100 ms 的帧和 astats 数量；保留最后完整读数。stderr 核对路径、流映射及同名唯一摘要，允许一位显示与元数据相差至多 0.051 LU。残片上限 4096 字节，所有进程共享时限。缺能力、冲突或无效数据不回退。0.011 覆盖 0.01 LU 桶宽和三位打印舍入，无法界定所有门控或不同实现的误差。
Use a fresh named instance and per-frame token. Stream stdout, requiring sequential frames, one finite I per complete 100 ms, a partial frame when indicated by astats, and the expected count. Keep the last complete reading. Match stderr path, stream mapping and unique named summary within 0.051 LU of metadata. Partial buffer cap 4096 bytes; shared deadline. No fallback for missing capability, inconsistent identity or invalid data. The 0.011 guard covers bin width and print rounding, without bounding every gating or implementation difference.

`gain` 与 `referenceGain` 分别按首遍和独立 I 计算，均受最大增益限制。Linear 符合条件时在原五参数之后用双精度恒定 `postGain` 修正差值。零 LRA、多于两声道且差异大于 0.3 LU 时也修正布局权重差异。超过目标 LRA、允许 Dynamic、负 offset 幅度超过容差且采样率不变时，从源预演一次绑定滤镜到 null，以目标减 `preview` 的 I 修正，正修正受最大增益限制。预测峰值不足不追加正增益；修正与实际模式不符即拒绝。仅编码一次，最终全部检查不可跳过。
Both `gain` (first pass) and `referenceGain` (independent I) must respect maxGain. For eligible linear processing apply their difference as double-precision constant `postGain` after the original five parameters. Also correct weighting differences over 0.3 LU on zero-LRA tracks with more than two channels. When LRA exceeds target, dynamic is allowed, negative offset magnitude exceeds tolerance and rate is unchanged, preview the bound filter once from source to null. Use target minus `preview` I, limiting positive correction by maxGain. Suppress positive trim without predicted peak headroom. Reject correction on unexpected actual mode. Encode only once and require all final checks.

## 5. 接口与兼容性
## 5. API and compatibility

`LoudnessNormalizer::measure` 和 `normalize` 接受不可变 `LoudnessPolicy` 或全局索引到策略的映射。默认 −16 LUFS、−1.5 dBTP、11 LU、AUTO。格式对象可以携带任意参数，因此本接口只接受有限的编码器、采样率及码率。结果 `LoudnessResult` 与 F23 分离；`LoudnessException` 提供 stage、reason、tracks。使用 F01 清单解析，单独执行限时清单查询和新鲜探测，避免跨任务缓存。F02 信息、F04 静音区间和 AudioGain 各自语义保持独立。
`LoudnessNormalizer::measure` and `normalize` accept immutable `LoudnessPolicy` or a global index map. Defaults are −16 LUFS, −1.5 dBTP, 11 LU, AUTO. Format objects can carry arbitrary options, so this API limits encoder, rate and bitrate choices. `LoudnessResult` is separate from F23; `LoudnessException` exposes stage, reason and tracks. Reuse F01 inventory parsing with timed queries and fresh probes to avoid cross-job caches. F02 information, F04 silent intervals and AudioGain retain their own semantics.

## 6. 设计方案
## 6. Design

FFmpeg 9.1 支持 stats_file；为兼容 4.3.7 统一解析 stderr。每个 `loudnorm@tN` 只接受一个最多 4096 字节的扁平对象，十个字段，拒绝重复键和 NaN。每条非流式管道上限 1 MiB。首遍和第二遍固定双精度与原始速率，用命名 astats 核对样本数、各声道峰值与过零率。没有用户前置效果。逐轨分析后以 `-map 0 -c copy` 为基础覆盖选中流，在一次命令内编码。内部动态重采样可到 192 kHz，末端用 aresample、aformat 和 -ar 固定输出。命令通过参数数组执行。
FFmpeg 9.1 has stats_file; parse stderr consistently for compatibility with 4.3.7. Accept one flat object of at most 4096 bytes per `loudnorm@tN`, with ten fields, rejecting duplicates and NaN. Each buffered pipe is capped at 1 MiB. Pin double precision and native rate before both passes, checking sample count, per-channel peaks and crossing rates with named astats. No user effects precede analysis. After individual analysis override selected streams over `-map 0 -c copy` and encode in one command. Internal dynamic resampling may reach 192 kHz; constrain output with aresample, aformat and -ar. Execute argument arrays.

单调总预算包含进度回调、子进程及分块摘要。限制诊断、流数及探测输出。稳定的可信 POSIX 目录内固定源与暂存描述符、核对身份及 SHA-256，从私有硬链接无覆盖发布，再查正式身份。失败按阶段脱敏、清理本次暂存。排除恶意同权限写者、虚假工具、崩溃清理和掉电持久。验收使用合成样本、故障注入、长时漂移和转码成本对照。
One monotonic budget includes progress callbacks, children and chunked digests. Bound diagnostics, streams and probe data. Pin source and staging descriptors in trusted stable POSIX directories, compare identities and SHA-256, publish without replacement from a private link and check final identity. Redact errors by stage and clean owned staging. Exclude malicious peers, lying tools, crash cleanup and power durability. Qualify with synthetic media, fault injection, drift and transcode benchmarks.

## 7. 验收标准
## 7. Acceptance criteria

综合响度有效且至少 3 秒才进入标准化；正 LUFS 不能作为 measured_I。AUTO 请求线性，允许实际动态回退；LINEAR_ONLY 和 DYNAMIC 要求实际模式一致。保持声道布局及静音声道。复制流逐包摘要包括 PTS、标志及载荷，起止容差 2 ms。重编码轨另加输入输出最大编码延迟预算：AAC 1024、Opus 960、MP3 2304、Vorbis 2048、其余 1 个采样除以相应速率；时长限两倍起止容差。解码样本时长差另限 2 ms 加 2304 除以较低采样率。章节容差 1 ms。
Require measurable integrated loudness and at least three seconds for normalization; positive LUFS cannot enter measured_I. AUTO requests linear and permits dynamic fallback; LINEAR_ONLY and DYNAMIC require the actual mode to match. Preserve layout and silent channels. Packet digests for copies cover PTS, flags and payload, with 2 ms endpoint tolerance. Encoded tracks add the larger input/output delay budget: AAC 1024, Opus 960, MP3 2304, Vorbis 2048 or otherwise one sample divided by the corresponding rate. Duration allows twice the endpoint tolerance. Decoded duration difference is also limited to 2 ms plus 2304 divided by the lower sample rate. Chapter tolerance is 1 ms.

## 8. 验证计划
## 8. Verification plan

运行 PHPUnit `LoudnessTest`、[真实实验](../evidence/F12.md)、[正反矩阵](../evidence/F12-matrix.md)和[性能对照](../evidence/F12-resources.md)。测试预期失败须核对拒绝原因和文件状态。
Run PHPUnit `LoudnessTest`, [media trials](../evidence/F12.md), [positive and negative cases](../evidence/F12-matrix.md) and [benchmarks](../evidence/F12-resources.md). Check rejection causes and filesystem state for expected failures.

## 9. 风险与回滚
## 9. Risks and rollback

源与目标均要求稳定可信的父目录。文件描述符和私有硬链接固定身份，FFmpeg 仍按路径打开。过零率只识别明显错轨。同步调用无法抢占阻塞的回调或内核 I/O。发现不符时停用显式调用，保留原片并复核已发布文件；无需数据迁移。
Both paths require stable trusted parents. Descriptors and a private hard link pin identity; FFmpeg still opens paths. Crossing rates catch only obvious mismatches. Synchronous code cannot preempt blocked callbacks or kernel I/O. Disable explicit calls on discrepancies, keep originals and inspect prior outputs. No migration is needed.

## 10. 待决问题
## 10. Open questions

另行评估有损编码的保守峰值余量、已达标且输出条件相同的跳过策略及外部参考仪表。当前每次从原始输入编码一次，禁止放宽门限。
Evaluate conservative lossy peak headroom, skipping compliant inputs with matching output requirements and external meters separately. Encode once from source without relaxing thresholds.

## 11. 实施记录
## 11. Implementation notes

初审基线 `2d258d7d` 的包首尾和总样本检查遗漏内部空档位置。`MediaCheck::timeline` 在每个选中轨输入及输出上流式读取 FFprobe 解码帧，使用 `best_effort_timestamp`，存在数值 `pts` 时必须一致。解码器已处理 priming、pre-skip 和尾部裁剪；不在每帧重复添加编码延迟。首帧允许非零，后续严格递增。记时间基为 q 秒，帧前累计采样为 N，速率为 R，残差为 `(PTS−PTS0)×q−N/R`。全程残差最大值减最小值不得超过一个 tick（每采样整数 tick 时为零），另留 1 ns 浮点计算误差。时间基粗于 2 ms 拒绝。量化以内的变化不可可靠区分。
At review base `2d258d7d` packet endpoints and total samples missed the location of gaps. `MediaCheck::timeline` streams FFprobe decoded frames on each selected input and output, using `best_effort_timestamp` and requiring any numeric `pts` to agree. The decoder handles priming, pre-skip and end trim. Codec delay is never added per frame. The first timestamp may be nonzero; subsequent values must increase. For tick q seconds, cumulative prior samples N and rate R, residual is `(PTS−PTS0)×q−N/R`. Its global spread must fit one tick (zero for integral ticks per sample), plus 1 ns for arithmetic. Reject ticks above 2 ms. Changes within quantization cannot reliably be resolved.

扫描保留常数个计数器，未完成行上限 4096 字节，复用 Run 的管道与总时限。帧采样总数还须与同轨 astats 一致。任一选中轨或成品不连续均拒绝，复制轨仍用原包摘要。`DigitalSilence` 在块间最多携带 7 字节，按小端 64 位字仅清除符号位，核对全部声道字数及尾块。输入 I 不可测时允许报告最小次正规数的 −6466.12 dBTP，不允许进入第二遍。不保证识别任意同频错轨或通道交换，见[复测](../evidence/F12.md)。
The scan uses constant state, a 4096-byte partial-line cap and the shared Run pipes and deadline. Frame sample totals must match astats on the same track. Reject any selected discontinuous input or output; copied streams retain packet digests. `DigitalSilence` carries at most seven bytes, clears only the sign bit of each little-endian 64-bit word and checks the final word count across channels and end alignment. Unmeasurable I permits reporting −6466.12 dBTP for the minimum subnormal without entering pass two. Arbitrary same-frequency substitutions or swaps may escape detection. See [retests](../evidence/F12.md).

F12 独立于 F08 和 F09，本地实现完成，待独立验收。进度按轨报告，编码与标准化共享阶段，最终以无覆盖发布完成为准。
F12 is independent of F08 and F09. Local implementation complete, pending independent review. Progress counts tracks, encoding shares the normalization phase, and completion requires no-clobber publication.
