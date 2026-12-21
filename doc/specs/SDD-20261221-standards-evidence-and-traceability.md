# SDD：标准、证据与技术决策追踪
# SDD: Standards, evidence and decision traceability

> 状态：Complete
> Status: Complete
> 创建日期：2026-12-21；负责人：媒体与播放器维护者
> Created: 2026-12-21; owner: media and player maintainers
> 关联：[单文件规格](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md)、[编码路径规格](SDD-20261031-codec-dimension-in-object-path.md)
> Related: [single-file specification](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md), [codec path specification](SDD-20261031-codec-dimension-in-object-path.md)

## 1. 背景与问题
## 1. Background and problem

同一个 206 响应可以证明浏览器收到了区间，却无法证明 CDN 只回源了该区间。历史规格中并列出现标准、反例、修复与未完成的部署验收，维护者需要知道每条结论能证明什么。
One 206 response can establish that the browser received a range, but not that the CDN fetched only that range. Historical specifications mix standards, counterexamples, fixes and pending deployment checks. Maintainers need to know what each observation establishes.

## 2. 目标与范围
## 2. Goals and scope

覆盖 V2 的打包、HTTP、播放和存储，保留历史失败样本的意义。本文不修改协议、授权条款或生产环境，不作全标准合规认证。
Cover V2 packaging, HTTP, playback and storage while preserving the meaning of historical failures. This work changes no protocol, license terms or production systems and makes no full conformance claim.

## 3. 用户场景
## 3. User scenarios

升级 hls.js 时从关闭渐进交付的决策找到多 moof 反例；升级存储时从 HTTP 条款找到错配验证器对照；发布时从平台矩阵识别真机缺口。
On an hls.js upgrade, find the multi-moof counterexample behind disabling progressive delivery. On a storage upgrade, follow HTTP clauses to the mismatched validator control. At release time, identify device gaps in the platform matrix.

## 4. 需求与预期行为
## 4. Requirements and expected behavior

- REQ-1：来源有稳定标识、版本或访问基线、官方地址、适用范围和再分发策略。草案、实现和规范必须可区分。
- REQ-1: Identify sources by stable ID, version or access baseline, official URL, scope and redistribution policy. Distinguish drafts, implementations and specifications.
- REQ-2：从 B1 至 B58 与关键 C 系列可追踪到实验条件、预期、观察、边界和复验入口。缺少原始数据时注明，不能补造运行记录。
- REQ-2: Trace B1 through B58 and key C findings to conditions, expectations, observations, limits and rerun entry points. Declare missing raw data; never invent runs.
- REQ-3：每项决策给出替代方案、取舍、证据和复议条件。区分自定义扩展、已知偏差和未测平台。
- REQ-3: Give alternatives, trade-offs, evidence and reconsideration criteria for each decision. Separate custom extensions, known deviations and untested platforms.
- REQ-4：离线检查本地链接、双语结构、来源与证据引用、依赖版本和固定向量；联网核对由维护者显式执行。错误须定位并返回非零状态。
- REQ-4: Check local links, bilingual structure, source and evidence references, dependency versions and the fixed vector offline. Maintainers opt into remote checks. Report locations and exit nonzero on failure.

## 5. API 与兼容性
## 5. API and compatibility

新增 Node 24+ 文档检查命令，独立于 PHP 和播放器构建。现有 SDD 与字节格式路径保持有效。
Add a Node 24+ documentation check independent of PHP and player builds. Existing SDD and byte format paths remain valid.

## 6. 设计
## 6. Design

以[追踪矩阵](../compliance/standards-matrix.md)为入口，短标识连接来源、决策与证据。共用测试条件只维护一处。沿用[冻结的 V2 格式](CTR-HMAC-RECORD-FORMAT-V2.md)，不另写第二份协议。
Start at the [trace matrix](../compliance/standards-matrix.md). Short IDs connect sources, decisions and evidence. Maintain shared test conditions once. Reuse the [frozen V2 format](CTR-HMAC-RECORD-FORMAT-V2.md) rather than duplicating it.

## 7. 验收标准
## 7. Acceptance criteria

- 能从 If-Range 和渐进交付两项决策找到反例、实现及重测方法，并识别尚无自动反例的部分。
- From both If-Range and progressive delivery decisions, locate the counterexample, implementation and retest method, including gaps in automated negative controls.
- 固定向量或 hls.js 版本漂移、断链、重复标识和缺失翻译可被离线检查发现。语义等价仍需人工复核。
- Detect vector or hls.js version drift, broken links, duplicate IDs and missing translations offline. Semantic equivalence still requires human review.

## 8. 验证计划
## 8. Verification plan

运行 `node doc/check.mjs`，在隔离副本注入错误。按证据索引抽查源报告，按需重跑小型互操作测试；网络不可达不改变历史结论。
Run `node doc/check.mjs` and inject errors in an isolated copy. Sample original reports using the evidence index and rerun small interop tests as needed. Network unavailability does not change historical findings.

## 9. 风险与回滚
## 9. Risks and rollback

链接和依赖会变化。若新证据推翻旧结论，保留旧版本与测量条件，新增更正及替代链接。移除检查任务不影响运行时。
Links and dependencies change. If new evidence overturns a conclusion, retain the old version and conditions and add a correction and successor link. Removing the check job has no runtime effect.

## 10. 待决问题
## 10. Open questions

生产 CDN 与手机验收由发布维护者在部署前补录；缺失结果保持待验。
Release maintainers must record production CDN and phone checks before deployment; missing results remain pending.

## 11. 实施记录
## 11. Implementation notes

以 `e0c9f26` 为归档基线。先登记来源与许可，再整理实验、决策和矩阵，最后接入检查。此次归档时间不代表历史测试的执行时间。
Archive baseline: `e0c9f26`. Register sources and rights, curate experiments, decisions and matrices, then add checks. The archive date is not the execution date of historical tests.

首版登记 30 项来源、17 条证据与 11 项决策。七份[摘录](../evidence/observations.json)已与原报告核对 SHA-256 和关键字段；本次复跑 Worker、Loader、恢复及错误分类测试通过。历史浏览器、长片与存储结果沿用既有记录。
First edition: 30 sources, 17 evidence records and 11 decisions. SHA-256 and key fields in seven [extracts](../evidence/observations.json) matched the original reports. Worker, loader, recovery and error classification reruns passed. Browser, long-form and storage results are historical.

[离线检查](../check.mjs)通过并已接入 CI。内存副本注入重复来源、重复证据、错误锚点、缺译、依赖漂移、向量变化、未知来源及无效内存峰值，八项均被拒绝。36 个外部地址中 32 个请求成功；ISO 三处目录查询与版权页返回 403，需人工核实。完成状态仅指文档与检查交付。
The [offline check](../check.mjs) passed locally and is wired into CI. In-memory copies with duplicate sources, duplicate evidence, a bad anchor, missing translation, dependency drift, a modified vector, an unknown source and an invalid memory peak were all rejected. Of 36 external URLs, 32 responded successfully. Three ISO catalog queries and the copyright page returned 403 and require manual review. Completion concerns documentation and checks only.
