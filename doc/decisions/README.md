# 为什么这样做？
# Why these choices?

以下是 `e0c9f26` 已采用决策的回顾记录。[矩阵](../compliance/standards-matrix.md)提供来源和实现。新决策沿用此模板：问题、选择与放弃的方案、代价、证据、复议条件。被替代时保留原编号并链接后继。
These retrospective records describe decisions in use at `e0c9f26`. The [matrix](../compliance/standards-matrix.md) locates sources and implementation. Template: problem, choice and rejected option, cost, evidence and reconsideration condition. Preserve superseded IDs and link successors.

### ADR-0001
**无旁车。** 不再为每片另取 V1 JSON，改用[冻结的 V2 记录](../specs/CTR-HMAC-RECORD-FORMAT-V2.md)。减少对象依赖，代价是专用播放器。需要原生 HLS 时另评发布格式，保留 [E017](../evidence/README.md#e017) 互操作基线。
**No sidecar.** Replace V1 per-segment JSON with [frozen V2 records](../specs/CTR-HMAC-RECORD-FORMAT-V2.md). Fewer object dependencies require a dedicated player. Revisit the release format for native HLS while retaining the [E017](../evidence/README.md#e017) interop baseline.

### ADR-0002
**分开编码和发布。** FFmpeg 生成明文，PHP 验证并暂存，避免自定义复用器；多一次本地读写换来独立重试。只有替代流程能重现 [E016](../evidence/README.md#e016) 的失败清理与原子发布才考虑合并。
**Separate encoding and publication.** FFmpeg produces clear files; PHP validates and stages them instead of a custom muxer. Extra local I/O buys independent retries. Consider merging only if the alternative preserves [E016](../evidence/README.md#e016) cleanup and atomic publication.

### ADR-0003
**按档合并。** 精确 Range 可用时推荐每档一个对象减少对象数，多文件仍为默认兼容路径。若 CDN 整体回源或对象超限，依 [E008](../evidence/README.md#e008)、[E011](../evidence/README.md#e011) 重新选布局。
**Consolidate per level.** Prefer one object per level to reduce object count where exact ranges work; multi-file remains the compatibility default. Revisit with [E008](../evidence/README.md#e008) and [E011](../evidence/README.md#e011) if CDN fetches whole objects or size limits intervene.

### ADR-0004
**保留序号。** 单文件 init 用 65535，不移动源媒体序号；损失一个媒体编号以区分 init 和媒体。超出 0–65534 时拒绝，若需更长序列先重审格式和 [E017](../evidence/README.md#e017)，不回绕。
**Reserve a sequence.** Use 65535 for single-file init instead of shifting source media numbers. Spend one media value to distinguish init. Reject outside 0–65534; revisit format and [E017](../evidence/README.md#e017) before longer sequences, never wrap.

### ADR-0005
**路径包含编码。** 只用短边会碰撞，采用编码与短边复合键，发布方须更新路径。新增编码或同编码同高度多码率时先扩展唯一性模型并复验 [E005](../evidence/README.md#e005)。
**Codec-qualified paths.** Short edge alone collides. Key by codec and short edge, requiring publisher changes. For new codecs or same-codec same-height bitrates revisit uniqueness and [E005](../evidence/README.md#e005).

### ADR-0006
**整片交付。** 因 [E001](../evidence/README.md#e001) 默认 `progressive:false`，牺牲早追加并增加整片预算。升级后须同时通过明文连续性、[E002](../evidence/README.md#e002) 字节对照和双布局跨片播放，才能重议渐进默认值。
**Whole segments.** [E001](../evidence/README.md#e001) led to `progressive:false`, delaying append and requiring a segment budget. Reconsider progressive defaults after upgrade only with continuous clear playback, [E002](../evidence/README.md#e002) byte parity and cross-segment playback in both layouts.

### ADR-0007
**两种时间尺度。** 验收素材目标为四秒逻辑片、约半秒视频单元，按绝对同步点切，不固定每片单元数。允许帧量化误差；换帧率或编码器时复跑 [E004](../evidence/README.md#e004)。
**Two timescales.** Target four-second logical segments and roughly half-second video units for fixtures. Cut at absolute sync points rather than a fixed unit count. Allow frame quantization; rerun [E004](../evidence/README.md#e004) on frame rate or encoder changes.

### ADR-0008
**有界缓冲。** 采用 16 秒前向目标与 30 秒后向保留，替代旧长缓冲，减少未播放读取但缩短断网余量。调整时同时比较 [E006](../evidence/README.md#e006) 和 [E007](../evidence/README.md#e007)，不能只看内存。
**Bounded buffer.** Replace long buffering with a 16-second forward target and 30-second history. Fewer unplayed reads reduce outage headroom. Compare both [E006](../evidence/README.md#e006) and [E007](../evidence/README.md#e007) before tuning, not just memory.

### ADR-0009
**验证对象版本。** [E009](../evidence/README.md#e009) 说明仅信 206 会接受失配响应。强 ETag、总长、边界和不可变 URL 一起检查，代价是排除缺失验证器的源。更换存储时重测并发与失配，再评估等效版本保证。
**Verify versions.** [E009](../evidence/README.md#e009) shows that trusting 206 alone accepts mismatches. Require strong ETag, total length, bounds and immutable URLs, excluding origins without validators. Retest concurrency and mismatch on storage changes before considering equivalent guarantees.

### ADR-0010
**看能力，不猜机型。** 按运行时接口和实播选档，不维护 UA 清单。异步预测可能晚到一次请求；真机结果与 [E013](../evidence/README.md#e013) 不一致时重审首选策略。
**Probe capabilities.** Use runtime APIs and playback rather than UA lists. An asynchronous prediction may arrive a request late. Reconsider startup if physical devices contradict [E013](../evidence/README.md#e013).

### ADR-0011
**有限恢复。** 每次加载一次重建、可用时一次 HEVC 转 AVC，代价是回退解除手动锁档。避免无限重试；若新平台出现误超时或覆盖暂停，按 [E012](../evidence/README.md#e012)、[E014](../evidence/README.md#e014) 复核十秒活动期限和事件顺序。
**Bound recovery.** One reset per load and one HEVC-to-AVC fallback where possible avoid retry loops at the cost of releasing manual selection on fallback. For premature deadlines or lost pauses revisit the ten-second active deadline and ordering with [E012](../evidence/README.md#e012) and [E014](../evidence/README.md#e014).
