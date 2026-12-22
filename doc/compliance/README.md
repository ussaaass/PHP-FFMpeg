# 如何维护一条结论
# Maintaining a claim

从[矩阵](standards-matrix.md)选一行，沿来源编号查[条款](../standards/SOURCES.md)，沿 ADR 查取舍，沿 E 编号查反例。版本变更时记录旧结果、新输入和复验结论，更新[平台](compatibility-matrix.md)与[偏差](known-deviations.md)。新行模板：来源 ID、条款与实现链接、决策链接、证据链接、状态。
Choose a [matrix](standards-matrix.md) row. Follow source IDs to [clauses](../standards/SOURCES.md), ADRs to trade-offs and E IDs to counterexamples. On upgrades record the old result, new input and retest outcome, updating [platforms](compatibility-matrix.md) and [deviations](known-deviations.md). Row template: source IDs, clause and implementation link, decision link, evidence link, status.

仓库根使用 Node 24+，无需安装依赖。第一条在 CI 运行，第二条额外请求登记表和授权页中的外链；超时、限流或拒绝访问须人工复核。
Use Node 24+ at the repository root without installing dependencies. CI runs the first command. The second also requests external links in the register and rights page; manually review timeouts, throttling or denied access.

```sh
node doc/check.mjs
node doc/check.mjs --online
```

[功能台账](../features.md)与[可行性清单](../feature-feasibility.md)检查编号连续性、两表一致性、引用和状态所需字段。离线检查不访问提交或标签，不判断审批是否成立。`--online` 只额外检查标准来源与授权外链。
The [feature register](../features.md) and [feasibility register](../feature-feasibility.md) checks cover sequential IDs, matching sets, references and state-specific fields. Offline validation does not query commits or tags or establish approval. `--online` adds only external standard source and rights checks.

检查范围为本体系的 Markdown、两处导航入口、编号锚点、矩阵引用、双语结构、报告摘要、固定向量和 hls.js 版本。仅支持行内链接及简单英文锚点；不检查历史 SDD 全文。检查不能判定译文等义、条款现行性、原始报告真实性或实验是否通过。更新依赖时保留历史观测，复核 [E001](../evidence/README.md#e001) 后更新来源版本；向量变更须先审查格式。
Checks cover this collection's Markdown, both navigation entries, ID anchors, matrix references, bilingual structure, report extracts, fixed vector and hls.js version. Use inline links and simple English anchors; historical SDD bodies are outside scope. Checks cannot establish translation equivalence, current legal or technical status, raw report authenticity or experimental success. Preserve historical observations on upgrades and update the source version after reviewing [E001](../evidence/README.md#e001). Review the format before changing vectors.
