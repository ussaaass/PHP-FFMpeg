# SDD：F23 可复现运行报告
# SDD: F23 reproducible run reports

> 状态：Approved
> Status: Approved
> 创建日期：2026-12-24
> Created: 2026-12-24
> 负责人及人工评审：项目维护者
> Owner and human reviewer: project maintainer
> 关联 issue / PR：无
> Related issue / PR: none

## 1. 背景与问题
## 1. Background and problem

基线为 RC.3 `907d3186`。[续转实验](../evidence/recovery-consistency.md)表明，同一输入的回执差异需要结合编码配置和检查点位置解释。
The baseline is RC.3 `907d3186`. The [recovery experiments](../evidence/recovery-consistency.md) show why receipt differences on the same source require both encoder settings and checkpoint positions for diagnosis.

## 2. 目标与范围
## 2. Goals and scope

在现有执行入口按需记录输入摘要、工具版本、配置、阶段耗时、产物及失败分类。应用决定是否持久化。报告不保证字节复现，不保存完整命令，不参与恢复授权或调度。
Capture source digest, tool versions, settings, stage times, artifacts and failure categories on demand at existing entry points. Applications own persistence. Reports provide no byte reproducibility guarantee, store no complete commands and have no role in recovery authorization or scheduling.

## 3. 用户场景
## 3. User scenarios

用 `sourceSha256` 确认同源，比较 `runtime`、`tools` 和 `settings`，再看 `elapsedMs` 与 `artifacts`。同一输入改变目标码率时，查 `settings.tracks[0].requested.bitrate`。
Confirm identical input with `sourceSha256`, compare `runtime`, `tools` and `settings`, then inspect `elapsedMs` and `artifacts`. For a target bitrate change on the same input, check `settings.tracks[0].requested.bitrate`.

## 4. 需求与预期行为
## 4. Requirements and expected behavior

每次创建一个 [RunReport](../../src/FFMpeg/Format/Hls/RunReport.php)。`schema=1`，状态从 `pending` 到 `running` 再到 `success` 或 `failed`。复用抛出 `LogicException`。失败仅保留已采集字段与 `failure.stage/category`，原异常继续抛出。
Create a new [RunReport](../../src/FFMpeg/Format/Hls/RunReport.php) per call. Schema 1 moves from `pending` to `running`, then `success` or `failed`. Reuse throws `LogicException`. Failures retain only collected fields and `failure.stage/category`, and rethrow the original exception.

## 5. API 与兼容性
## 5. API and compatibility

`VodTranscoder::run()` 和 `runExperimentalProtected()` 末尾增加可选 `report`，返回数组不变。`WorkflowRunner::execute()` 接受可选 `runReport`，`WorkflowResult::runReport()` 默认返回 `null`。原有结果、异常及命令摘要可能包含路径，导出时仅序列化报告。
`VodTranscoder::run()` and `runExperimentalProtected()` append an optional `report` and retain their result arrays. `WorkflowRunner::execute()` accepts optional `runReport`; `WorkflowResult::runReport()` defaults to `null`. Existing results, exceptions and command summaries may contain paths. Serialize only the report for export.

```php
$report = new \FFMpeg\Format\Hls\RunReport();
try {
    $result = $runner->run($plan, $sink, report: $report);
} finally {
    $snapshot = json_encode($report, JSON_THROW_ON_ERROR);
}
```

## 6. 设计方案
## 6. Design

按声明顺序记录 VOD 轨道、分辨率、时间基、编码器、线程分配、复制回退代码和前瞻设置。`nextSequence` 表示检查点后的下一片，`firstSequence` 表示重启时指定的首片，`seekSeconds` 是实际请求的跳转值。未指定为 `null`。完成轨道标为 `completed`。按轨统计分片；按封闭顺序保存对象长度和 SHA-256，跨进程完成顺序可能变化。
Record VOD tracks in declaration order with resolution, timescale, encoder, thread allocation, copy fallback code and lookahead setting. `nextSequence` follows the checkpoint, `firstSequence` is the explicit restart sequence and `seekSeconds` is the requested seek offset. Unspecified values are `null`. Finished tracks use `completed`. Count segments by track; retain object lengths and SHA-256 in sealing order, which can vary across processes.

工作流记录各档参数、内置变换、文件数和描述符存在性。自定义步骤仅标记 `custom`。报告省略路径、业务标识、密钥、元数据、工具横幅及异常文本。版本仅提取数字，未知为 `null`；VOD 额外探测失败时记录警告代码。
Workflow records rendition settings, built-in transforms, file count and descriptor presence. Custom steps use only `custom`. Reports omit paths, business IDs, keys, metadata, tool banners and exception text. Versions retain numeric components only, or `null` when unknown. Failed extra VOD probes add warning codes.

## 7. 验收标准
## 7. Acceptance criteria

同源同参数两次设置相同，仅改码率可定位差异。保护任务和自定义工作流的模拟敏感值不得出现在 JSON 中。恢复位置与执行结果一致，全部完成时进程数为零。失败阶段可读，原异常及清理行为保留。
Identical settings on the same source must compare equal, and a bitrate-only change must be identifiable. Simulated private values in protected jobs and custom workflows must stay out of JSON. Recovery positions must match execution and completed jobs start zero processes. Failure stages remain readable with original exceptions and cleanup preserved.

## 8. 验证计划
## 8. Verification plan

在仓库根运行 `vendor/bin/phpunit --filter 'VodRecoveryTest|WorkflowRunReportTest|WorkflowTest'`，再运行完整 PHPUnit 和 `node doc/check.mjs`。
Run `vendor/bin/phpunit --filter 'VodRecoveryTest|WorkflowRunReportTest|WorkflowTest'` at the repository root, followed by full PHPUnit and `node doc/check.mjs`.

## 9. 风险与回滚
## 9. Risks and rollback

假定源不可变。开启报告可能增加一次全文件读取，日志任务复用已验证摘要；VOD 两次版本查询各限五秒，计入任务时限。回执随对象数增长，指纹可关联内容，应限制访问。省略报告即可停用，无检查点或媒体迁移。
Sources must be immutable. Reporting may add a full file read; journaled jobs reuse the verified digest. Both VOD version queries have individual five-second limits and consume job time. Receipts scale with object count. Fingerprints allow content correlation; restrict access. Omit the report to disable it without migrating checkpoints or media.

## 10. 待决问题
## 10. Open questions

独立编码库版本、CPU 配额和并发建议留给 [F01、F05、F21](../evidence/features-after-rc3.md)。本次无强制单线程降级。
Encoder library versions, CPU quotas and concurrency guidance remain with [F01, F05 and F21](../evidence/features-after-rc3.md). This change introduces no forced single-thread fallback.

## 11. 实施记录
## 11. Implementation notes

`feat/f23-run-reports` 已接入两类执行器。本地已验证真实 H.264 转码、受保护输出、模拟失败与脱敏，待人工评审。
`feat/f23-run-reports` integrates both executors. Local tests cover real H.264 transcoding, protected output, simulated failures and redaction. Human review is pending.

本机 PHP 8.5.13，12 秒 720p25 `testsrc2` 转 360p H.264、700 kb/s、2 秒分片、单线程、无日志、内存接收。开关各预热一次，交替顺序各测五次。关闭中位 1112.9 ms，开启含 JSON 序列化中位 1178.9 ms（+5.9%）。12 次的 7 个回执全部相同。单线程用于隔离编码差异；短片开销不能外推至长片、冷缓存或并发任务。
Local PHP 8.5.13, 12 seconds of 720p25 `testsrc2` to 360p H.264 at 700 kb/s, two-second segments, one thread, no journal, in-memory sink. Warm each mode once, then alternate ordering for five runs each. Median time was 1112.9 ms off and 1178.9 ms on including JSON serialization (+5.9%). All seven receipts matched across 12 runs. One thread isolated encoding variation. This short clip cannot predict long, cold-cache or concurrent workloads.
