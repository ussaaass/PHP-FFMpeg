# 代理工作约定
# Agent working agreement

- 先读[贡献指南](CONTRIBUTING.md)、[许可附加条款](LICENSE-ADDITIONS)和适用的 [Claude 限制](CLAUDE.md)。按[功能台账](doc/features.md)定位任务，查相关 SDD、ADR、证据和当前源码。可行性建议不授予开发权限。
- Read the [contribution guide](CONTRIBUTING.md), [license addendum](LICENSE-ADDITIONS) and applicable [Claude restrictions](CLAUDE.md). Locate work in the [feature register](doc/features.md) and check relevant SDDs, ADRs, evidence and live source. Feasibility recommendations do not authorize implementation.
- 有 `.jj/` 时先运行 `jj --no-pager status`、`jj --no-pager log -n 5` 与 `jj --no-pager bookmark list --all-remotes`。所有版本写操作通过 JJ，Git 只读。纯 Git 克隆先核对工作区和暂存区。按路径复核并拆分变更，禁止覆盖并行工作或移动公开标签。
- With `.jj/`, inspect `jj --no-pager status`, `jj --no-pager log -n 5` and `jj --no-pager bookmark list --all-remotes`. Mutate history only through JJ; Git is read-only. In Git-only clones check worktree and index first. Review and split by path. Preserve concurrent work and published tags.
- 只改授权范围内的文件。提交、推送、发布、历史恢复和远端设置遵循用户授权；本地开发不隐含远端授权。未获批准不得修改冻结协议、固定向量、上游依赖、共享服务或业务数据。
- Stay in scope. Respect user authorization for commits, pushes, releases, history recovery and remote settings. Local work does not authorize remote changes. Do not modify frozen protocols, fixed vectors, upstream dependencies, shared services or business data without approval.
- 在隔离目录使用合成样本；不记录密钥、签名地址和原始日志。运行 `node doc/check.mjs` 和影响范围内的测试。交付时区分实测、推断、跳过、受阻和未覆盖，报告书签、提交与是否已推送。
- Use synthetic samples in isolation. Keep keys, signed URLs and raw logs out of records. Run `node doc/check.mjs` and affected tests. Distinguish observed, inferred, skipped, blocked and untested results. Report bookmarks, commits and push status.
