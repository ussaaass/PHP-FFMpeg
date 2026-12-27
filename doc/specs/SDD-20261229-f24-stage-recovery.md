# F24 阶段恢复、进度与取消
# F24 Stage recovery, progress and cancellation

## 审查与范围（阶段 1–4）
## Audit and scope (stages 1–4)

历史需求要求分离暂存和恢复。`WorkflowRunner::executePlan` 验证输入和目标，规范化快启，探测音频与 GOP，`buildArguments` 用 split 和可选 asplit 一次编码多档，重写 CODECS、验证媒体，再重命名或加密发布。finally 清理失败暂存。共享进程退出前没有独立提交点。F23 的 RunReport 记录摘要和阶段，不证明文件仍有效。
The historical requirement separates staging from recovery. `WorkflowRunner::executePlan` verifies inputs and targets, normalizes faststart, probes audio and GOP, and builds one split/optional asplit command. It rewrites CODECS, validates media and renames or encrypts. Finally removes failed staging. No independent commit exists before shared process exit. F23 RunReport records digests and phases, not proof of current files.

`VodTranscoder` 准备计划与预算，分组或独立运行管道，检查 fMP4 时间轴、取消与截止，通过交付端记录对象。RecoveryJournal 核对来源、配置、对象及回执；F20 策略只允许受限预检回退。F24 不读写该日志，不接管保护、共享硬解、版本切换或 F21。F25 负责远端续传，F28 才研究编码中途恢复。
`VodTranscoder` prepares plans and budgets, runs grouped or independent pipes, checks fMP4 timelines, cancellation and deadlines, and delivers objects. RecoveryJournal checks source, settings, objects and receipts. F20 limits fallback to eligible preflight failures. F24 never consumes or updates that journal or takes over protection, shared hardware decode, version switching or F21. Remote transfer belongs to F25 and mid-encode recovery to F28.

## 契约和状态
## Contract and states

`WorkflowRunner::executeResumable($plan, $checkpoint, $resume, $runReport)` 返回 WorkflowResult；`WorkflowCheckpoint::status()` 提供快照。仅本地 MP4、无处理步骤、明文 H.264/fMP4 主清单、新目录、独立 AAC。原 execute 不变。空任务显式新建，运行中按顺序验证、规范化、逐档编码和验证、组装、共同验证、发布、完成。失败抛出异常，仅显式恢复。每次新 runId、递增 attempt 和 revision，保留历史。完成及 publishing 均拒绝重进。仅持有独占锁时可接管遗留 running。
`WorkflowRunner::executeResumable($plan, $checkpoint, $resume, $runReport)` returns WorkflowResult; `WorkflowCheckpoint::status()` provides a snapshot. Only local MP4, no steps, clear H.264/fMP4 master, new directory and independent AAC. Existing execute stays unchanged. Start explicitly from absent, then verify, normalize, encode and validate each variant, assemble, validate together, publish and complete. Exceptions require explicit resume. Each attempt increments revision and attempt with a new runId and history. Completed and publishing reject reentry. Only the exclusive lock holder may recover abandoned running state.

## 文件与提交
## Files and commits

本地私有根、可信调用方提供独立随机密钥，任务名散列。限长 JSON 加 HMAC，绑定输入字节、流、工具、参数、布局与目标；任何变化整单拒绝。每档完整退出后检查本地引用、解码、流和时间轴，先复制到独立代目录再原子替换状态。重放只按计划重建路径，核对大小、摘要和媒体，再复制至新暂存。未引用代不采用。写满检查、刷新及同盘 rename 不保证断电目录持久性。目录不得由不可信写者共享；锁仅适用于本机。摘要不等于来源认证。报告不含密钥、原始命令、路径或错误详情。
Local private root, independent random caller key, hashed job name. Bounded JSON with HMAC binds input bytes, streams, tools, options, layout and destination; any change rejects the entire job. After exit check local references, decoding, streams and timeline. Copy each variant to a separate generation before atomically replacing state. Rebuild paths from the plan, check size, digest and media, then copy into fresh staging. Ignore orphan generations. Checked writes, flush and same-volume rename do not guarantee directory persistence on power loss. Exclude untrusted writers; locks are host-local. Digests alone do not authenticate origin. Reports exclude keys, raw commands, paths and diagnostics.

仅整组通过原验证后，目标同级暂存目录 rename 为提交点。目标必须不存在，父目录受控。发布状态不明需人工核实，不自动重发。测试覆盖新进程第二档失败、启动记录、同大小篡改、计划冲突、损坏状态和重复完成。
Only after original joint validation does sibling directory rename commit. Require an absent target and controlled parent. Ambiguous publication requires manual reconciliation, never automatic replay. Tests cover second-variant failure across processes, launch traces, same-size tampering, plan conflicts, damaged state and duplicate completion.

## 后续设计，尚不可用
## Future design, unavailable

阶段 5–9 才提供按尝试排序的事件、按已处理时长和分辨率加权的进度、单调时间平滑速度 ETA（样本不足为空，提交前低于 100%）、边界暂停、取消回收、全局与档位截止、显式清理、跨任务发布冲突和崩溃核对。暂停和超时可从完整边界恢复，取消默认保留但不自动重启。测试需注入并发、超时、回调异常、旧版本及提交前后崩溃。
Stages 5–9 reserve ordered per-attempt events, duration and resolution weighted progress, monotonic smoothed speed ETA (unknown without samples, below 100% before commit), boundary pause, cancellation and reaping, overall and rendition deadlines, explicit cleanup, target arbitration and crash reconciliation. Pause and timeout resume from complete boundaries; cancellation retains evidence without automatic restart. Test concurrent access, timeout, callback failure, old versions and crashes around commit.

## 审查入口
## Review entry

[复现实验](../evidence/F24.md)。`status()` 中 job 为 jobId 摘要，run 为 runId，revision 为 checkpointRevision，stage 为 stageId，tracks 的 v 前缀后为 renditionId。首次调用之前的输入探测冲突不创建尝试。状态上限 1 MiB、128 次、16 档、每档 1024 段；超限拒绝。失败后由应用保管证据，人工核对无人持锁和发布状态后按清单清理，库不递归删除任务。仅支持受控的单发布者，不能防止合法旧快照整体回滚。工具版本首行摘要不证明二进制相同，需固定部署镜像。
[Reproduction](../evidence/F24.md). In `status()`, job hashes jobId, run represents runId, revision represents checkpointRevision, stage represents stageId and track keys prefix renditionId with v. Input probe conflicts before admission create no attempt. Reject beyond 1 MiB state, 128 attempts, 16 renditions or 1024 segments per rendition. Retain failed evidence. Operators check lock and publication before inventory-based cleanup; no recursive job deletion. Require a controlled single publisher. Whole valid snapshot rollback is not detected. First-line tool version hashes do not prove binary equality; pin the deployment image.
