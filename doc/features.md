# 功能台账
# Feature register

这里记录交付进度，[可行性清单](feature-feasibility.md)记录投入建议与实验。两者独立。每项保留一行，不删除、不复用编号，新增取下一个编号。`-` 表示未分配或暂无记录。初始登记不承诺立项或版本。
Track delivery here and investment recommendations and experiments in the [feasibility register](feature-feasibility.md). Keep them independent. Retain one row per ID, never delete or reuse IDs, and allocate the next number. `-` means unassigned or no record yet. Initial registration does not commit to implementation or release.

## 状态和责任
## States and ownership

- `Proposed` 已登记，`Research` 正在验证，`Approved` 维护者批准范围，`Implementing` 开发中，`Review` 等待合并评审，`Merged` 已进入目标线，`Released` 已有可安装版本。SDD 状态只描述规格进度。
- `Proposed` registers a candidate, `Research` tests it, `Approved` means maintainer-approved scope, `Implementing` denotes development, `Review` awaits merge review, `Merged` is integrated and `Released` is installable. SDD status describes specification progress only.
- `Blocked` 等待依赖，`Deferred` 暂缓，`Rejected` 终止。记录原因和复议条件；条件满足后回到 `Research`。评审退回 `Implementing`。小型缺陷按[贡献指南](../CONTRIBUTING.md)简化。
- Use `Blocked` for dependencies, `Deferred` for postponement and `Rejected` to stop. Record reasons and reopening conditions; resume at `Research` when met. Return reviews needing work to `Implementing`. Follow the [contribution guide](../CONTRIBUTING.md) for minor fixes.
- 认领者在同一个 PR 更新负责人、状态、依据和下一步。依据使用相对文档链接或公开 PR、提交链接，无需 Issue。批准起关联 SDD。合并后维护者补实际提交，发布后再补首个可安装标签。每次发布前复查阻塞项与未结验收。
- Claimants update ownership, state, evidence and next step in the same PR. Use relative document links or public PR or commit links; issues are optional. Link an SDD from approval onward. Maintainers add the actual commit after merge and the first installable tag after publication. Review blockers and outstanding tests before every release.
- 两表按编号升序追加，单元格内不用竖线。离开 `Proposed` 后必须有负责人和依据链接。多个依据以空格分隔，规格链接用 `specs/SDD-日期-主题.md`，合并提交链接以 `/commit/提交哈希` 结尾。仅 `Released` 填 `vX.Y.Z` 或 `vX.Y.Z-rc.N`。执行 `node doc/check.mjs`，另人工核对链接内容和状态变更授权。
- Append IDs in order in both tables and avoid pipes inside cells. Beyond `Proposed`, provide an owner and reference link. Separate links with spaces; use `specs/SDD-date-topic.md` for specifications and a URL ending in `/commit/hash` for integration. Only `Released` takes `vX.Y.Z` or `vX.Y.Z-rc.N`. Run `node doc/check.mjs` and manually verify linked content and transition approval.

| ID | 主题 / Topic | 状态 / State | 负责人 / Owner | 依据 / References | 下一步 / Next | 首发 / First tag |
| --- | --- | --- | --- | --- | --- | --- |
| F01 | 环境能力<br>Capabilities | Research | Codex | [SDD](specs/SDD-20261222-f01-runtime-capabilities.md) | 评审试跑范围与接口<br>Review trial scope and API | - |
| F02 | 媒体分析<br>Inspector | Proposed | - | - | 定义探测分级<br>Define probe levels | - |
| F03 | 雪碧图<br>Storyboard | Proposed | - | - | 验证尾页<br>Test partial sheets | - |
| F04 | 质检<br>QC | Proposed | - | - | 设计误报对照<br>Design negative controls | - |
| F05 | 转码计划<br>Planner | Proposed | - | - | 核对 F01/F02<br>Review F01/F02 | - |
| F06 | 封面<br>Covers | Proposed | - | - | 设计盲测<br>Design blind comparison | - |
| F07 | 动态预览<br>Motion previews | Proposed | - | - | 限定时长与体积<br>Bound duration and size | - |
| F08 | 波形<br>Peaks | Proposed | - | - | 构造反相样本<br>Create opposite-phase fixture | - |
| F09 | 元数据<br>Metadata | Proposed | - | - | 明确保留字段<br>List preserved fields | - |
| F10 | 多音轨<br>Audio groups | Proposed | - | - | 检查双语同步<br>Check two-language sync | - |
| F11 | 字幕<br>Subtitles | Proposed | - | - | 验证跨段字幕<br>Test spanning cues | - |
| F12 | 响度<br>Loudness | Proposed | - | - | 复测编码成品<br>Remeasure encoded audio | - |
| F13 | 剪辑<br>Clipping | Proposed | - | - | 对照首尾帧<br>Compare endpoints | - |
| F14 | 章节<br>Chapters | Proposed | - | - | 章节往返测试<br>Round-trip chapters | - |
| F15 | 片头片尾<br>Intros and credits | Proposed | - | - | 评估 F26/F27<br>Assess F26/F27 | - |
| F16 | 智能裁剪<br>Reframing | Proposed | - | - | 建立居中基线<br>Establish centered baseline | - |
| F17 | 画质<br>Quality metrics | Proposed | - | - | 验证错帧拒绝<br>Test misalignment rejection | - |
| F18 | 按片优化<br>Per-title encoding | Proposed | - | - | 建模试编码成本<br>Model trial costs | - |
| F19 | 场景切片<br>Scene cuts | Proposed | - | - | 对照固定 GOP<br>Compare fixed GOPs | - |
| F20 | 硬编<br>Hardware encoding | Proposed | - | - | 验证设备失效<br>Test device loss | - |
| F21 | 基准<br>Benchmarks | Proposed | - | - | 控制质量和并发<br>Control quality and concurrency | - |
| F22 | 色彩<br>HDR and color | Proposed | - | - | 确认参考设备<br>Identify reference devices | - |
| F23 | 生产报告<br>Job reports | Proposed | - | - | 验证脱敏<br>Test redaction | - |
| F24 | 阶段恢复<br>Stage recovery | Proposed | - | - | 确定复用边界<br>Define reuse boundaries | - |
| F25 | 对象存储<br>Object storage | Proposed | - | - | 设计隔离故障测试<br>Design isolated failure tests | - |
| F26 | 视频匹配<br>Video matching | Proposed | - | - | 准备相似片头<br>Prepare similar intros | - |
| F27 | 音频匹配<br>Audio matching | Proposed | - | - | 核对工具授权<br>Check tool licenses | - |
| F28 | 进程恢复<br>Mid-encode resume | Proposed | - | - | 先衡量 F24 剩余损失<br>Measure residual loss after F24 | - |
| F29 | 播放遥测<br>QoE | Proposed | - | - | 定义暂停排除条件<br>Define pause exclusions | - |
| F30 | 共用媒体<br>DASH and CMAF | Proposed | - | - | 验证明文时间轴<br>Verify clear timelines | - |
| F31 | 低延迟直播<br>Live HLS | Proposed | - | - | 等待延迟目标<br>Await latency goals | - |
| F32 | 语音识别<br>Speech recognition | Proposed | - | - | 确认授权样本<br>Identify licensed samples | - |
| F33 | 超分辨率<br>Super-resolution | Proposed | - | - | 定义盲测与成本门槛<br>Define blind tests and cost limits | - |
