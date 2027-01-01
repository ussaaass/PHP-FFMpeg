# F13 精确裁剪与流复制
# F13 accurate clipping and stream copy

本地候选，基线 82ccaaa3。原始 F13（7d2be7cc）要求用编号 B 帧及脉冲对照复制与重编码。旧 Clip 的输入寻址和百分秒 TimeCode 保持不变。新增 Video 显式入口和独立服务，拒绝排队滤镜。F02 缓存、F04 质量和 F17 指标均不足以证明帧身份，F23 保持独立。
Local candidate on 82ccaaa3. Original F13 (7d2be7cc) calls for numbered B frames and impulses. Preserve legacy input seeking and centisecond TimeCode. Add an explicit Video entry and standalone service; reject queued filters. F02 caching, F04 quality and F17 metrics cannot establish frame identity. Leave F23 independent.

## 时间与证据
## Time and evidence

非负整数有理数，首个显示 PTS 为零。选择 [S,E) 内完整显示帧，EOF 为最后显示时间加末帧时长，越界或空轨拒绝。音频按首采样时刻与采样率计算两端向上取整，取有效交集。末帧可跨过 E。显示 PTS 严格递增，VFR 允许变化。共同平移减 S，输出视频和首采样时间就近量化到毫秒，允许半 tick。帧数、像素与 PCM 字节无容差。
Use nonnegative integer fractions relative to the first displayed PTS. Select whole frames in [S,E); EOF is last display time plus final duration. Reject overrun and empty tracks. Intersect both ceiling sample indices with available audio from its first sample and rate. The final frame may extend past E. Display PTS must increase; VFR spacing may vary. Subtract S on the shared clock; round video and first audio time to milliseconds within half a tick. Exact count, pixels and PCM bytes.

输入和候选的每条音轨均须严格递增。第 i 个解码帧之前累计 `N_i` 个采样，采样率 `R`，毫秒时间戳 `P_i`。以首个时间戳为采样原点，计算整数 `d_i=(P_i-P_0)*R-1000*N_i`。就近量化的共同相位（单位为 1/R 毫秒）必须同时落在所有 `[d_i-R/2,d_i+R/2)` 中。交集非空当且仅当 `max(d)-min(d)<R`。首帧残差为零；任意两帧间隔为整数 tick 时，残差差值为 R 的整数倍，故只能为零。相邻帧和远距离帧均适用。每轨流式保留极值，共用原截止时间。
Require strictly increasing audio timestamps on every input and candidate track. Let `N_i` count samples preceding decoded frame i, `R` be the rate and `P_i` the millisecond timestamp. Anchor selection at the first timestamp and compute integer `d_i=(P_i-P_0)*R-1000*N_i`. Nearest rounding requires a common phase in units of 1/R ms in every `[d_i-R/2,d_i+R/2)`. The intersection is nonempty exactly when `max(d)-min(d)<R`. The first residual is zero. For frames separated by an integral number of ticks the residual difference is a multiple of R, hence must vanish. This covers adjacent and distant frames. Stream just the extrema per track under the original deadline.

相位只用于判定可行性，不推测或移动首采样。毫秒时间戳不能恢复封装前的亚毫秒相位，也不能排除与合法量化完全同形的变化。无法用同一连续时钟解释时立即拒绝，不补静音、不重采样。见[反例与复测](../evidence/F13-clock.md)。
Phase tests feasibility only and never moves the first sample. Millisecond timestamps cannot recover the pre-mux submillisecond phase or distinguish changes identical to legitimate rounding. Reject inconsistent tracks immediately without silence insertion or resampling. See [counterexamples and retests](../evidence/F13-clock.md).

## 路线与发布
## Routes and publication

先试 Matroska 毫秒、H.264 yuv420p、可选 S16 PCM 或 FLAC。复制要求整包、连续解码顺序、独立起点，完整重解码并比对每包载荷和 PTS。重编码从头按显示序号和采样索引选取，FFV1 和 PCM。AUTO 仅在边界、依赖或已证实的复制精度问题时回退一次；进程、时钟、文件或预算错误即终止。COPY_ONLY 不重编码。逐轨显式映射，拒绝无法保真的附加流。
Trial Matroska milliseconds, H.264 yuv420p and optional S16 PCM or FLAC. Copy needs whole packets, contiguous decode order and independent start. Decode fully and compare payload and PTS per packet. Re-encode from the beginning by display and sample index to FFV1 and PCM. AUTO allows one fallback for boundaries, dependencies or demonstrated copy accuracy failures only. Process, clock, file and budget errors terminate. COPY_ONLY never transcodes. Map explicitly and reject unsupported extra streams.

可信本地 POSIX 目录和二进制。单一截止时间、流式解析、身份及全文摘要检查、私有硬链接和原子不覆盖发布。实验以独立源解码、帧号及脉冲为准，另测替换、竞争、超时和长片成本。
Trusted local POSIX directories and tools. One deadline, streaming parsers, identity and full digests, private hard links and atomic no-clobber publication. Test with independent source decode, frame labels and impulses, substitution, races, timeouts and long-form costs.

## 实测后决策
## Decisions after trials

首版采用上述试验组合。[指南](../F13-clipping.md) 列出精确边界；[矩阵](../evidence/F13.md) 记录反例。部分复制需 `noise` 的 `drop` 表达式，4.3.7 仅验证整片复制。时间基为毫秒，较细请求仍先精确选取再量化。保留完整末帧，禁止通过补帧修正时长。
Adopt the trial profile above. See the [guide](../F13-clipping.md) for limits and the [matrix](../evidence/F13.md) for counterexamples. Partial copy needs the `noise` filter's `drop` expression; 4.3.7 qualified only for whole-file copy. Select exactly before quantizing to milliseconds. Keep the final frame whole without filling gaps.
