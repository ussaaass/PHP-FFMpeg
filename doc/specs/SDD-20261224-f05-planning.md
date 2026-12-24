# F05：逐轨转码建议
# F05: Per-track transcoding advice

状态：Approved。2026-12-24，维护者评审，基线 `ffc8963e`。`VodTranscoder::explain` 仅分析不可变本地输入，不修改计划、恢复绑定或已有预览，不运行编码器或交付对象。省略调用即可回滚。
Status: Approved. 2026-12-24, maintainer review, baseline `ffc8963e`. `VodTranscoder::explain` inspects immutable local inputs without changing the plan, recovery binding or existing preview. It runs no encoder and delivers no objects. Omit the call to roll back.

使用 `ladder` 排除升档。对计划副本优先尝试流复制，沿用现有元数据、预算、完整包时间轴、GOP 和 IDR 预检。严格复制失败仍抛异常。按输出 ID 报告 `copy` 或 `encode`、原因、编码器与线程数。汇总为重新封装、部分转码或完整转码；缺失关键输入参数或不连续数据沿用原有拒绝行为。
Use `ladder` to exclude upscaling. Try stream copy on a plan snapshot using existing metadata, budgets, full packet timeline, GOP and IDR checks. Strict copy failures still throw. Report `copy` or `encode`, reason, encoder and threads by output ID. Summarize as remux, partial or full transcode. Missing essential inputs or discontinuities retain existing rejection behavior.

可选 `targetCodecs` 为设备声明的编码格式列表（`h264`、`hevc`、`aac`），`inventory` 来自 F01 `inspect()`。缺失证据返回 `null`，明确不支持时列出阻碍。清单不能保证硬编可用；不验证设备档次、级别或实际播放。线程预算沿用调用方配置，不根据瞬时负载改变。建议不自动生效，切轨与拖动验收前禁止自动复用已发布产物。
Optional `targetCodecs` lists device codec support (`h264`, `hevc`, `aac`); `inventory` comes from F01 `inspect()`. Missing evidence yields `null`; explicit mismatches produce blockers. Listings cannot guarantee hardware availability. Device profile, level and playback remain unverified. Respect configured thread budgets without reacting to transient load. Advice never applies automatically. No automatic published artifact reuse before switching and seeking validation.

运行 `vendor/bin/phpunit --filter 'Explain|CopyPreservesEveryVideoAndAudioPacket'` 验证长 GOP、音频不匹配、设备限制、严格复制、线程和原计划不变。
Run `vendor/bin/phpunit --filter 'Explain|CopyPreservesEveryVideoAndAudioPacket'` for long GOPs, audio mismatch, target limitations, strict copy, threads and plan immutability.
