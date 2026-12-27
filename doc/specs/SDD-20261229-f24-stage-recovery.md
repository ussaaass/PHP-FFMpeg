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

`WorkflowRunner::executeResumable($plan, $checkpoint, $resume, $runReport)` 返回 WorkflowResult；`WorkflowCheckpoint::status()` 提供快照。仅本地 MP4、无处理步骤、明文 H.264/fMP4 主清单、新目录、独立 AAC。原 execute 不变。空任务显式新建，运行中按顺序验证、规范化、逐档编码和验证、组装、共同验证、发布、完成。失败抛出异常，仅显式恢复。每次新 runId、递增 attempt 和 revision，保留历史。已完成拒绝重做；publishing 只核实原提交，不新建编码尝试。仅持有独占锁时可接管遗留 running。
`WorkflowRunner::executeResumable($plan, $checkpoint, $resume, $runReport)` returns WorkflowResult; `WorkflowCheckpoint::status()` provides a snapshot. Only local MP4, no steps, clear H.264/fMP4 master, new directory and independent AAC. Existing execute stays unchanged. Start explicitly from absent, then verify, normalize, encode and validate each variant, assemble, validate together, publish and complete. Exceptions require explicit resume. Each attempt increments revision and attempt with a new runId and history. Completed rejects replay. Publishing only reconciles the original commit without another attempt. Only the exclusive lock holder may recover abandoned running state.

## 文件与提交
## Files and commits

本地私有根、可信调用方提供独立随机密钥，任务名散列。限长 JSON 加 HMAC，绑定输入字节、流、工具、参数、布局与目标；任何变化整单拒绝。每档完整退出后检查本地引用、解码、流和时间轴，先复制到独立代目录再原子替换状态。重放只按计划重建路径，核对大小、摘要和媒体，再复制至新暂存。未引用代不采用。写满检查、刷新及同盘 rename 不保证断电目录持久性。目录不得由不可信写者共享；锁仅适用于本机。摘要不等于来源认证。报告不含密钥、原始命令、路径或错误详情。
Local private root, independent random caller key, hashed job name. Bounded JSON with HMAC binds input bytes, streams, tools, options, layout and destination; any change rejects the entire job. After exit check local references, decoding, streams and timeline. Copy each variant to a separate generation before atomically replacing state. Rebuild paths from the plan, check size, digest and media, then copy into fresh staging. Ignore orphan generations. Checked writes, flush and same-volume rename do not guarantee directory persistence on power loss. Exclude untrusted writers; locks are host-local. Digests alone do not authenticate origin. Reports exclude keys, raw commands, paths and diagnostics.

仅整组通过原验证后，目标同级暂存目录 rename 为提交点。目标必须不存在，父目录受控。有可信意图时按下文核实，歧义需人工处理。测试覆盖新进程第二档失败、启动记录、同大小篡改、计划冲突、损坏状态和重复完成。
Only after original joint validation does sibling directory rename commit. Require an absent target and controlled parent. Reconcile authenticated intent as below. Ambiguity requires operator review. Tests cover second-variant failure across processes, launch traces, same-size tampering, plan conflicts, damaged state and duplicate completion.

## 第二轮：阶段 5–7
## Round two: stages 5–7

第五个可选参数 `WorkflowControl` 每轮新建。observer 收到已脱敏的数组，按 job、run、attempt、sequence 定序；revision 指向最近一次保存，媒体事件不逐帧写盘。restore 和 validated 标识档位边界。异常观察者本轮断开；信号读取异常或非法值以 signal_failed 失败。观察者和信号均为同步调用，应及时返回，不要重入写接口。
Create a fresh optional fifth argument `WorkflowControl` per attempt. The observer receives redacted arrays ordered by job, run, attempt and sequence. Revision identifies the latest save; media events are not journaled per frame. The restore and validated stages mark rendition boundaries. A throwing observer is detached for this attempt; an invalid or throwing signal reader fails with signal_failed. Both callbacks are synchronous; return promptly and avoid reentrant writes.

进度仅解析 FFmpeg 标准输出 out_time_us，忽略残缺、重复、回退及非数字样本。每档权重为像素数乘输入视频秒数，复用验证通过才计入。单调时钟至少间隔 0.2 秒采样，速率指数平滑系数 0.25；ETA 只估算剩余编码，开始及仅剩验证时为空。每轮从零起算，提交和完成落盘前最多 99.9%。仅 completed 发出 100%。
Read only out_time_us on FFmpeg stdout, ignoring incomplete, duplicate, regressing or nonnumeric samples. Weight by pixels times video seconds. Credit reuse only after revalidation. Sample monotonic time at intervals of at least 0.2 seconds and smooth rate with coefficient 0.25. ETA estimates remaining encoding only; unknown initially and during final validation. Each attempt starts from zero and caps at 99.9% until publication and completion are recorded. Only completed emits 100%.

signal 轮询返回 null、pause 或 cancel；也可调用 pause() 或 cancel()。暂停等待当前档位完整验证，取消和超时终止直属子进程并回收，保留已提交档位。paused、cancelled 和 timed_out 均需显式恢复。发布前最后一次检查通过后进入 publishing，不允许回调撤销提交。整体 timeout 从调用开始，renditionTimeout 从 restore 到检查点提交前，单位秒，默认均无截止。准入前超时不建任务。检查为协作式，进程约 25 ms 轮询，停止宽限 0.5 秒，阻塞文件操作和回调可能延迟响应。只使用直接启动的工具或 exec 包装器。旧 execute 保留原有进程默认值。
The signal reader returns null, pause or cancel; pause() and cancel() also work. Pause drains the current rendition through validation. Cancellation and timeout stop and reap the direct child, retaining committed renditions. Explicitly resume paused, cancelled or timed_out. After the final guard enters publishing, callbacks cannot retract the commit. Overall timeout starts at invocation; renditionTimeout spans restore through precommit. Both are seconds, unlimited by default. Pre-admission timeout creates no job. Checks are cooperative: roughly 25 ms child polling, 0.5 second termination grace, and possible delay during blocking I/O and callbacks. Use direct tools or exec wrappers. Legacy execute keeps original process defaults.

阶段 7 包括本机目标锁与发布核实；阶段 8 增加显式清理与独立阶段时限，见[清理契约](../evidence/F24-matrix.md)。第二轮验收要求单个真实编码进程跨越 60 秒、超过 1024 段后完整保存与恢复，显式短截止仍生效。
Stage 7 includes local target locking and publication reconciliation. Stage 8 adds explicit disposal and phase deadlines, see the [disposal contract](../evidence/F24-matrix.md). Round two requires one real encoder beyond 60 seconds, checkpoint and restore above 1024 segments and effective explicit short deadlines.

每档最多 4096 个两秒片段，播放列表 512 KiB，媒体总量每档 16 GiB，输入视频流时长必须已知且不超过 8192 秒。各上限独立生效，实际清单仍须符合总状态预算。第一轮已签名记录仍按原计划和媒体身份检查。
Limit each rendition to 4096 two-second segments, a 512 KiB playlist and 16 GiB total. Require known video duration at most 8192 seconds. Limits apply independently and the aggregate signed state must still fit. First-round signed records retain their original plan and media checks.

## F23 报告与 F24 尝试
## F23 report and F24 attempt

`executeResumable` 的第四个参数为可选的 [RunReport](../../src/FFMpeg/Format/Hls/RunReport.php)，第五个为独立的 `WorkflowControl`。两者每次调用新建。报告沿用 [F23 schema 1](SDD-20261224-f23-run-reports.md)，它只描述本次调用，不能替代认证检查点。不给报告时结果的 `runReport()` 仍为 null。旧 `execute()` 的开始、成功及异常行为不变。
Argument four of `executeResumable` is the optional [RunReport](../../src/FFMpeg/Format/Hls/RunReport.php); argument five is a separate `WorkflowControl`. Use fresh instances per call. The [F23 schema 1](SDD-20261224-f23-run-reports.md) snapshot describes this invocation only, never the authenticated checkpoint. Omission keeps `runReport()` null. Legacy `execute()` retains its begin, success and exception behavior.

准入前先拒绝已使用的报告（LogicException），探测与信号轮询后在检查点写入前再检查一次。早停、拒绝准入和已完成重试不启动报告，仍是 pending，无新尝试；控制原因查 `reason()` 和 `outcome()`。已准入后只调用一次 begin('workflow')，初态 prepare 在首次观察者通知前可见。只有 running 能切阶段、fail 或 complete，终态不可重用。普通执行和发布核实共用完成逻辑。绑定后异常向外仅提供脱敏 RuntimeException，报告仅保留已采集字段及失败阶段与分类。verify 暂停、取消、超时和信号错误均为 failed/prepare；详细状态、原因和 revision 取 F24。同步观察者应只读报告，不调用内部写方法。终态回调发生在检查点写入后、报告成功快照生成前；调用返回或抛出后读取最终报告。
Reject a used report before admission with LogicException and recheck after probing and signal reads before checkpoint mutation. Early stops, rejected admission and completed replay leave a fresh report pending without a new attempt; consult `reason()` and `outcome()`. Once admitted, begin('workflow') exactly once in prepare before observer delivery. Only running can advance stages, fail or complete. Terminal reports are single-use. Normal execution and reconciliation share finalization. Admitted failures expose a sanitized RuntimeException; only collected fields and failure stage/category enter the report. Verify pause, cancellation, timeout and signal errors map to failed at prepare. F24 holds detailed status, reason and revision. Synchronous observers must treat reports as read-only. The completion callback follows checkpoint persistence and precedes the success snapshot; inspect the final report after return or exception.

目录已经发布不等于本次调用成功。`finish(true)` 核实媒体并持久化 completed 后才生成 success 与结果快照。最终状态写入失败抛错，不返回结果，本次报告为 failed/publish；保留媒体和 publishing 状态。显式恢复用新报告，仅核实并补齐原提交；不能修改原报告。真正退出的进程不保证产生终态报告。
Publication alone does not make the call successful. Only after `finish(true)` verifies media and persists completed may the runner finalize success and attach the snapshot. A failed final save throws without returning a result, records failed at publish and retains media and publishing state. Explicit recovery uses a fresh report to reconcile the same commit without changing the previous report. Process death cannot guarantee a terminal in-memory report.

## 准入、终态与估算范围
## Admission, terminal events and estimate scope

`guard()` 在身份探测前及子进程轮询时读取信号。准入前调用 `cancel()` 或收到 cancel、整体超时、信号异常或非法值分别抛出异常，`outcome()` 为 cancelled、timed_out、failed，`reason()` 为 cancel、timeout、signal_failed。无新任务、尝试或事件，已存在的快照不变。准入后仅由 bind 发送首次 running/verify，随后每次成功写入都发送边界事件，包括仍处于 verify 的终态。以认证快照为准；观察者抛错后停止投递。
`guard()` reads signals before identity probes and during child polling. Pre-admission cancel, overall timeout or invalid/throwing signal abort with `outcome()` cancelled, timed_out or failed and `reason()` cancel, timeout or signal_failed. No new job, attempt or event; existing snapshots stay intact. After admission only bind emits the initial running/verify. Every subsequent successful save emits a boundary, even a terminal verify. Authenticated state is authoritative; a throwing observer is detached.

`interval` 为进度通知间隔（秒，默认 0.2，0 关闭节流）；边界和编码末样本不节流。`percent` 是整体加权值。`renditionPercent`、`stagePercent` 在编码时采用视频时间比例，验证通过显示 100，无法衡量时为 null。每次编码重新采集至少两个有效速率样本；`stageEtaSeconds`、`renditionEtaSeconds` 仅在编码中估算当前编码剩余秒数，不含验证。`etaSeconds` 在 `etaScope=remaining_encoding_at_current_pixel_rate` 时按当前像素速率外推剩余编码，不能预知后续复用，不含探测、复制、验证、提交。复用不提供速率样本。停止及暂停清除 ETA，完成时整体 ETA 为 0。重启核对时按同一 run 和 revision 识别快照，sequence 仅在本次控制器内递增。
`interval` throttles progress in seconds (default 0.2; zero disables throttling). Boundaries and the last encoding sample bypass it. `percent` is weighted overall. `renditionPercent` and `stagePercent` use video time during encoding, show 100 after validation and otherwise null when unknown. Require two rate samples per new encode. `stageEtaSeconds` and `renditionEtaSeconds` cover current encoding only, excluding validation. `etaSeconds` with `etaScope=remaining_encoding_at_current_pixel_rate` projects remaining encoding at this pixel rate, without predicting future reuse, probing, copying, validation or commit. Reuse supplies no rate. Stop and pause clear estimates; completion sets overall ETA to zero. Identify reconciliation snapshots by run and revision; sequence is local to the controller.

## 阶段 7：同机发布协议
## Stage 7: local publication protocol

仅限受控本机 POSIX 文件系统。所有写者先对目标父目录 realpath 与末级名称对应的同级 `.f24-lock-` 文件取非阻塞排他 flock，再锁私有根内的任务。不同根共享目标锁，任务身份仅在同根有效。锁文件常驻，不按 PID 判活，退出关闭描述符。父目录与输入必须可信且稳定，禁止绕过锁的写者、网络挂载、断电可靠性推断。保留既有媒体验证，提交前认证状态绑定 job、run、计划、暂存随机后缀、设备与目录 inode、主清单 inode/大小/摘要及逐档完整清单。最后控制检查后写入 publishing/publish；此后控制不撤回提交。
Controlled local POSIX filesystems only. Cooperating writers take a nonblocking exclusive flock on a permanent `.f24-lock-` sibling keyed by real parent and basename, then the private job lock. Different roots share the target lock, not job identity. Descriptor close releases locks independently of PID. Require stable trusted parents and input; no bypass writers, network mounts or power-loss guarantees. After joint media checks the authenticated intent binds job, run, plan, staging nonce, device and directory inode, master inode/size/hash and full validated inventories. The last control guard precedes publishing/publish; cancellation cannot retract it.

显式恢复先核对输入、工具、计划和签名。目标缺席且原暂存独占匹配时只继续同级 rename；目标存在且原暂存消失时重查目录身份、全部名称、主清单和逐档字节，再写 publishing/published、completed。恢复沿用原 attempt/run，`reconciled=true` 表明没有重编码。最终写入失败保留最近可信状态，重新核对。completed 重试核实后仍拒绝重做。旧意图缺失、两侧同时存在或同时缺失、篡改、链接、其他任务产物或不明情形均冲突，不替换或清理。仅本轮明文目录模式；不支持加密、版本指针或对象存储核对。
Explicit resume checks source, tools, plan and signature. Only a proven stage with absent target can continue sibling rename. With target present and stage gone, verify directory identity, exact names, master and every rendition byte before recording publishing/published and completed. Keep attempt/run; `reconciled=true` denotes no encoding. On final save failure retain the last trustworthy snapshot for recheck. Completed verifies and rejects replay. Missing legacy intent, both sides present or absent, modification, links, foreign output or ambiguity conflict without replacement or deletion. Clear directories only; no encrypted, versioned or object-store reconciliation.

## 审查入口
## Review entry

[复现实验](../evidence/F24.md)。`status()` 中 job 为 jobId 摘要，run 为 runId，revision 为 checkpointRevision，stage 为 stageId，tracks 的 v 前缀后为 renditionId。首次调用之前的输入探测冲突不创建尝试。状态上限 16 MiB、128 次、16 档、每档 4096 段；超限拒绝。失败后由应用保管证据，人工核对无人持锁和发布状态后按清单清理，库不递归删除任务。所有写者必须使用同一目标锁，不能防止合法旧快照整体回滚。工具版本首行摘要不证明二进制相同，需固定部署镜像。
[Reproduction](../evidence/F24.md). In `status()`, job hashes jobId, run represents runId, revision represents checkpointRevision, stage represents stageId and track keys prefix renditionId with v. Input probe conflicts before admission create no attempt. Reject beyond 16 MiB state, 128 attempts, 16 renditions or 4096 segments per rendition. Retain failed evidence. Operators check lock and publication before inventory-based cleanup; no recursive job deletion. All writers must honor the target lock. Whole valid snapshot rollback is not detected. First-line tool version hashes do not prove binary equality; pin the deployment image.

- [F24 第三轮 / Round three](../evidence/F24-matrix.md)：显式释放或放弃、阶段时限，验收中，未发行。
- [F24 round three](../evidence/F24-matrix.md): Explicit release or abandonment and stage deadlines; acceptance pending, unreleased.
