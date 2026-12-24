# Fork 发布与回退
# Fork releases and rollback

状态：Complete，2026-12-21。首个候选版本为 `v2.0.0-rc.1`。
Status: Complete, 2026-12-21. The first candidate is `v2.0.0-rc.1`.

## 目标与边界
## Goals and scope

下游需要可重复安装的基线。Fork 独立采用语义化版本；不兼容变更升主版本，兼容功能升次版本，兼容修复升补丁版本。
Consumers need a reproducible baseline. The fork versions independently using SemVer: major for breaking changes, minor for compatible features and patch for compatible fixes.
软件版本不决定媒体协议或私有播放器包版本。仅发布 GitHub 源码，不发布 npm 包或替换 Packagist 上游包。
Software versions do not determine the media protocol or private player package version. Publish GitHub source only, without publishing to npm or replacing the upstream Packagist package.

## 源码与协议准入
## Source and protocol approval

按[发行审批记录](../releases/v2.0.0-readiness.md)，稳定源码可以包含明确标为实验性的 UMP。独立安全评审、移动真机及物理同步可在源码发行后继续，不作为该范围的前置条件。发行前须披露未验证项并取得负责人单独批准。正式 UMP 协议、播放器及部署的生产支持仍按 [Q7](SDD-20261222-vod-sdk-review.md#q7-independent-review-and-release-admission) 分项验收。
Under the [release approval](../releases/v2.0.0-readiness.md), stable source may include explicitly experimental UMP. Independent review, mobile hardware and physical sync checks may continue after source publication. Disclose outstanding items and obtain separate owner approval before release. Production support for the UMP profile, player and deployments remains subject to the separate [Q7 checks](SDD-20261222-vod-sdk-review.md#q7-independent-review-and-release-admission).

## 发布检查清单
## Release checklist

按[安全政策](../../SECURITY.md)核对 GitHub 私密报告入口和报告处理负责人；入口不可用时记录缺口并通知管理员。社区评审在发行后持续进行。发行说明应分别列出已验证范围、未决风险与独立审计状态。发布源码不自动批准 UMP 正式协议。
Follow the [security policy](../../SECURITY.md) to verify GitHub private reporting and identify the maintainer handling reports. Record any unavailable channel and notify the administrator. Community review continues after release. Distinguish verified scope, open risks and independent audit status in release notes. Source distribution does not automatically approve a production UMP profile.

1. 核对上游标签和提交、合并历史、许可证边界与未提交变更。记录兼容性、已知限制和升级步骤到变更日志与双语发布说明。
   Verify the upstream tag and commit, merge history, license scope and uncommitted work. Document compatibility, limitations and upgrades in the changelog and bilingual notes.
2. 验证 Composer、PHPUnit、文档检查、播放器构建及受影响的回归测试。检查归档内容，排除密钥、测试媒体、原始报告和依赖目录。
   Validate Composer, PHPUnit, documentation, player build and affected regressions. Inspect archives for keys, test media, raw reports and dependency directories and exclude them.
3. 确认候选提交的分支 CI 通过。在确切提交创建带注释标签，仅推送该标签，再检查标签 CI。
   Require passing branch CI on the candidate commit. Create an annotated tag at that exact commit, push only that tag and check tag CI.
4. 在空项目中按 README 的 VCS 配置锁定精确版本；验证锁文件的仓库和提交、自动加载及两种布局入口。核对 GitHub 源码归档。
   Pin the exact version in an empty project using the README VCS configuration. Verify the locked repository and commit, autoloading and both layout entry points. Check the GitHub source archive.
5. 候选版标记为预发行，核对页面、标签与提交；发布结果以 GitHub Release 和对应 Actions 记录为准。正式版另行审批，先复核[外部验收](../compliance/compatibility-matrix.md)和下游集成。
   Mark candidates as prereleases and verify the page, tag and commit. GitHub Releases and matching Actions runs record publication outcomes. Stable releases require separate approval after reviewing [external acceptance](../compliance/compatibility-matrix.md) and downstream integration.

## 故障与回退
## Failure and rollback

检查失败时停止发布。已公开标签不得移动；修复后递增候选编号。下游恢复上一次验证过的 Composer 清单和锁文件，执行 `composer install`，并同步恢复配套播放器及 Worker。
Stop publication on failed checks. Never move a public tag; increment the candidate number after fixes. Restore the last verified Composer manifest and lockfile, run `composer install`, and redeploy the matching player and Worker.
媒体回退使用原有不可变版本，旧会话结束前保留其引用的对象。不得用相同版本标识覆盖对象。
Roll media back to a previous immutable version and retain referenced objects until old sessions finish. Never overwrite objects under the same version identifier.

## 流程验收
## Process acceptance

已建立安装示例、变更日志、归档规则与上述检查清单。首次本地预检：PHP 8.6 下 PHPUnit 共 597 项，1,445 个断言，跳过 9 项，零失败；Composer 校验、文档检查、播放器构建、Worker 与恢复测试通过。
The installation example, changelog, archive rules and checklist are in place. Initial local preflight: PHPUnit on PHP 8.6 ran 597 tests with 1,445 assertions, nine skips and no failures; Composer validation, documentation checks, player build, Worker and recovery tests passed.
每版发布结果独立记录在 [Releases](https://github.com/ussaaass/PHP-FFMpeg/releases) 与 [Actions](https://github.com/ussaaass/PHP-FFMpeg/actions/workflows/test.yaml)。
Per-version results are recorded separately in [Releases](https://github.com/ussaaass/PHP-FFMpeg/releases) and [Actions](https://github.com/ussaaass/PHP-FFMpeg/actions/workflows/test.yaml).
