# 贡献指南
# Contributing to this fork

本仓维护 PHP 媒体库和浏览器播放器。应用负责调度、凭据和业务策略。贡献前阅读上游 [MIT](LICENSE) 与 [Fork 附加条款](LICENSE-ADDITIONS)，核对工具限制、贡献来源和授权。不确定能否分发时先与维护者确认。
This repository maintains a PHP media library and browser player. Applications own scheduling, credentials and business policy. Read upstream [MIT](LICENSE) and the [fork addendum](LICENSE-ADDITIONS) before contributing. Check tool restrictions, provenance and permissions. Resolve uncertain distribution rights with the maintainer first.

## 选择工作
## Choose work

1. 先查[功能台账](doc/features.md)与[可行性清单](doc/feature-feasibility.md)。新功能由维护者分配下一个 F 编号，并在同一变更登记问题、受益人、成本、依赖、最小实验和停止条件。缺陷、纯维护和上游同步可直接用复现步骤、提交或 PR 追踪。
   Start with the [feature register](doc/features.md) and [feasibility assessment](doc/feature-feasibility.md). The maintainer assigns the next F number. Record the problem, beneficiaries, cost, dependencies, smallest experiment and stop criteria together. Bugs, maintenance and upstream syncs can use reproductions, commits or PRs directly.
2. 贡献者认领后说明负责人、目标、非目标和验收条件。研究采用小样本、对照和反例；可以决定停止。影响公开 API、媒体格式、跨模块行为或用户功能时，先复制 [SDD 模板](doc/SDD_TEMPLATE.md)，按[规格流程](doc/README.md)登记评审。维护者确认范围和兼容性后才进入实现。
   On claiming work, record owner, goals, exclusions and acceptance criteria. Research with small samples, controls and counterexamples; stopping is valid. For public APIs, media formats, cross-module behavior or user features, copy the [SDD template](doc/SDD_TEMPLATE.md) and register a review under the [specification process](doc/README.md). Implement after maintainer approval of scope and compatibility.
3. 一个 PR 解决一个可独立验证的问题。维护者核对证据、许可、兼容性和回退，确认目标提交 CI 通过再合并；单人维护时记录自审结果。依赖中的 PR 标明基线及合并顺序。合并与发布分别记录。
   Limit a PR to one independently verifiable problem. The maintainer checks evidence, licenses, compatibility, rollback and passing CI on the intended revision before merging. Record self-review for solo maintenance. Identify the base and merge order of stacked PRs. Track merge and publication separately.

## 分支与版本控制
## Branches and version control

- `origin` 是 Fork，`upstream` 只读。`master` 保持可发布，使用短分支，无常驻 `develop`。普通 Git 克隆可用 `git switch -c feat/f01-runtime-capabilities origin/master`。同一工作区选择一个写入口，有 `.jj/` 时仅用 JJ 写版本历史，Git 只读核对。
- `origin` is the fork; `upstream` is read-only. Keep `master` releasable with short branches and no permanent `develop`. Git-only clones can use `git switch -c feat/f01-runtime-capabilities origin/master`. Choose one writer per checkout. With `.jj/`, use JJ for history mutations and Git for read-only inspection.
- 名称采用 `类型/小写短横线主题`。研究与功能用 `research/f01-…`、`feat/f01-…`；维护用 `fix/`、`refactor/`、`perf/`、`docs/`、`test/`、`ci/`。提交标题用 `type(scope): summary`，正文说明动机、F 编号、验证和破坏性变化。按职责拆分，避免混入无关格式化。
- Name branches `type/lower-kebab-topic`. Use `research/f01-…` and `feat/f01-…` for research and features; use `fix/`, `refactor/`, `perf/`, `docs/`, `test/`, `ci/` for maintenance. Use `type(scope): summary` subjects. Explain motivation, F ID, checks and breaking changes in the body. Split by responsibility and avoid unrelated formatting.
- `sync/upstream-<version>` 从 Fork 主线建立。核对共同祖先、许可和完整差异，保留上游父提交与 Fork 测试，在合并前复核冲突结果。不要让本地 `master` 同时跟踪两个远端。仅在维护线确有需要时，从已验证标签创建 `release/2.0`，仅收稳定性修复；`hotfix/` 从受影响维护线分出，修复同步回主线。
- Base `sync/upstream-<version>` on the fork mainline. Check ancestry, licenses and full differences. Preserve the upstream parent and fork tests; review conflict resolutions before merging. Never track both remotes with local `master`. Only when parallel maintenance is needed, branch `release/2.0` from a verified tag for stabilization only. Start `hotfix/` on the affected maintenance line and propagate fixes back to mainline.

### JJ 示例
### JJ example

本地可选 JJ 0.48。首次在 Git 克隆根目录核对忽略项与身份后运行一次 `jj git init --colocate`，按需运行 `jj bookmark track master@origin`。JJ 会自动快照；仅在 `@` 干净、无其他任务时开始下例，否则使用独立工作区。
JJ 0.48 is optional. In a Git clone root, inspect ignored files and identity before running `jj git init --colocate` once. Run `jj bookmark track master@origin` if needed. JJ snapshots automatically. Start this example only with a clean, unoccupied `@`; otherwise use a separate workspace.

```sh
jj --no-pager status
jj --no-pager bookmark list --all-remotes
jj --no-pager git fetch --remote origin
jj --no-pager new master@origin
```

编辑、验证后按路径提交。`jj commit` 留下新的 `@`，所以书签指向 `@-`。继续开发时核对目标再用 `bookmark set` 前移。只推送已批准的具名书签，推送前检查完整祖先差异。
After editing and testing, commit by path. `jj commit` leaves a new `@`, so bookmark `@-`. On subsequent commits verify the target before advancing with `bookmark set`. Push only an approved named bookmark after inspecting the entire outgoing range.

```sh
jj --no-pager diff --stat
jj --no-pager commit -m 'docs: document build prerequisites' CONTRIBUTING.md
jj --no-pager bookmark create docs/build-prerequisites -r @-
jj --no-pager diff --from master@origin --to docs/build-prerequisites
jj --no-pager git push --remote origin --bookmark docs/build-prerequisites --dry-run
```

## 开发与验证
## Development and verification

参考 [Docker 指南](doc/DOCKER.md) 或在独立克隆中安装 PHP 8.0 至 8.6、Composer、FFmpeg、FFprobe 和 Node 24。先执行下列准备和检查；已有依赖的共享工作区不要重复安装或清空依赖。
Follow the [Docker guide](doc/DOCKER.md) or provision PHP 8.0 to 8.6, Composer, FFmpeg, FFprobe and Node 24 in an isolated clone. Use the setup and checks below. Avoid reinstalling or clearing existing dependencies in shared workspaces.

```sh
composer install
composer validate --no-check-publish
node doc/check.mjs
npm --prefix player ci
npm --prefix player run check
npm --prefix player run build
```

- PHP 兼容最低版本，保持已有 PSR-4 命名空间、公开签名、异常及默认行为。使用参数数组，校验输入路径、协议、超时和退出状态；失败不得发布半成品。运行 `vendor/bin/phpunit`，PHPUnit 9 用 `vendor/bin/phpunit -c phpunit-9.xml.dist`。增加成功与失败回归，注明跳过项。
- Target the PHP floor. Preserve PSR-4 namespaces, public signatures, exceptions and defaults. Use argument arrays; validate paths, protocols, timeouts and exit status. Never publish partial results. Run `vendor/bin/phpunit`, or `vendor/bin/phpunit -c phpunit-9.xml.dist` for PHPUnit 9. Cover positive and negative cases and disclose skips.
- 播放器沿用 ESM，同步类型声明，验证取消、释放、错误和兼容回退。按影响运行 `npm --prefix player run` 下的 `test:v2-worker`、`test:v2-loader`、`test:v2-recovery` 及[浏览器验收](player/README.md)。[冻结协议](doc/specs/CTR-HMAC-RECORD-FORMAT-V2.md)与固定向量不得为通过测试而更改。
- Keep player ESM exports and type declarations aligned. Test cancellation, disposal, errors and fallbacks. As applicable run `test:v2-worker`, `test:v2-loader`, `test:v2-recovery` via `npm --prefix player run` and [browser acceptance](player/README.md). Never change the [frozen protocol](doc/specs/CTR-HMAC-RECORD-FORMAT-V2.md) or fixed vectors to make a test pass.
- CI 检查文档和 Ubuntu FFmpeg 下 PHP 的最低及稳定依赖组合。播放器、硬件、真实设备或 CDN 的结论需要单独验证。使用合成或获授权素材。不要公开提交凭据、签名地址、原始日志、大型媒体或未经授权的第三方全文。
- CI checks docs and lowest/stable PHP dependency sets with Ubuntu FFmpeg. Player, hardware, physical devices and CDN claims need separate evidence. Use synthetic or licensed fixtures. Exclude credentials, signed URLs, raw logs, large media and unlicensed third-party text.

## 写作与发布
## Writing and releases

- 新规范、架构决策与研究记录逐行中文后接等义英文，标题、限制、状态和反例同样翻译。表格同格用 `<br>`，代码和标识符可共用。保留历史原文；变更用有日期的补充和替代链接。相对链接优先，引用符号或配置键，避免仅靠行号。
- Pair Chinese lines with equivalent English for new specifications, decisions and research, including headings, limitations, status and counterexamples. Use `<br>` in cells and share code and identifiers. Preserve historical text; add dated updates and supersession links. Prefer relative links and symbols or configuration keys over bare line numbers.
- [标准](doc/standards/README.md)记录出处与版本，SDD 写可验收行为，[ADR](doc/decisions/README.md)解释取舍与复议条件，[证据](doc/evidence/README.md)给出环境、命令、样本、单位、实测结果与局限。区分规范要求、静态推断、实测及待验收。行为变化同步示例、[追踪矩阵](doc/compliance/standards-matrix.md)与 [Unreleased](CHANGELOG.md)。
- [Standards](doc/standards/README.md) capture provenance and editions. SDDs define testable behavior. [ADRs](doc/decisions/README.md) explain tradeoffs and reconsideration. [Evidence](doc/evidence/README.md) records environment, commands, samples, units, results and limits. Distinguish requirements, inference, observations and pending checks. Update examples, the [trace matrix](doc/compliance/standards-matrix.md) and [Unreleased](CHANGELOG.md) with behavior changes.
- Fork 独立采用 SemVer。主、次、补丁分别对应破坏性变更、兼容功能和兼容修复。遵循[发布清单](doc/specs/SDD-20261221-fork-releases.md)，区分 `vX.Y.Z-rc.N` 和 `vX.Y.Z`。JJ 0.48 的 `tag set` 无注释选项；需带注释标签时在独立纯 Git 发布克隆中对已核验提交操作。不得移动公开标签。
- The fork uses independent SemVer: major for breaking changes, minor for compatible features and patch for compatible fixes. Follow the [release checklist](doc/specs/SDD-20261221-fork-releases.md), distinguishing `vX.Y.Z-rc.N` from `vX.Y.Z`. JJ 0.48 `tag set` lacks an annotation option. Use a separate Git-only release clone at the verified commit for annotated tags. Never move public tags.
