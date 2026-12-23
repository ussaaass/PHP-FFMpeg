# R6 至 R9：RC.2 候选复验与发行记录
# R6 through R9: RC.2 verification and release record

发布提交为 `126f8a2a`，见下文 R8 和 R9。R6 的摘要和安装结果仅对应首轮文档更新后的 `19d0f0ae`。
The released commit is `126f8a2a`, recorded under R8 and R9 below. The R6 digests and installation results describe `19d0f0ae` after the initial documentation update.

## R6 初始候选
## R6 initial candidate

2026-12-23，以下记录在候选之外维护。[负责人确认](Q7-independent-review.md)适用于 [R5](R5-rc2.md) 的实现；最终候选仅追加文档及文档检查变更。`src`、`player`、`tests`、Composer 清单、归档规则和 Q6 脚本均未变化。
2026-12-23. This record is maintained outside the candidate. The [owner decision](Q7-independent-review.md) covers the [R5](R5-rc2.md) implementation. The final candidate adds only documentation and documentation checks. `src`, `player`, `tests`, the Composer manifest, archive rules and Q6 script are unchanged.

```text
candidate  19d0f0aed56e2d3d4c5d4f8afe131032f7fc0a2a
tree       289e17cfb398f4948cb7abb6dfb1212d0c85abc4
parent     a2db01851fa97c78c42b8feccf0e2ca15de59843
SHA-256
ce98435fbb2478a22628a6418efc63940995aa00017a4e29c0f330bae93c43c9  Q6 stdout
79c97614c5bbc0c12c47694787d0e325a8e15b4d588a6b59efdb38fbfcb95e10  local git archive --format=zip
```

按 R5 命令复验，Q6 通过 19/19，工具和报告摘要一致。PHPUnit 全量 686 项、2274 个断言，零失败，仍有 R5 所列 9 项跳过。严格专项 37 项、269 个断言，无跳过。
Using the R5 commands, Q6 passed 19/19 with identical tools and report digest. PHPUnit ran 686 tests with 2274 assertions, zero failures and the same nine skips as R5. The strict subset passed 37 tests with 269 assertions and no skips.

Composer 严格校验通过。独立本地 VCS 安装通过平台检查，运行时引用与候选一致。ZIP 通过 CRC 检查，排除了 `tests/`，解压后文档检查通过，`src` 与安装目录逐文件一致。远程链接、CI、标签安装与 GitHub 归档仍待验证。
Composer strict validation passed. An isolated local VCS installation passed platform checks and resolved the candidate at runtime. The ZIP passed CRC checks, excluded `tests/` and passed documentation checks after extraction. Its `src` matched the installation byte for byte. Remote links, CI, tag installation and GitHub archives remain unverified.

## R7 分支复验
## R7 branch replay

[首次 CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51325215064) 在 PHP 8.2 最低依赖组合失败。Ubuntu 24.04 的 FFprobe 6.1.1 漏报 AAC 分片首包时长并将 896 采样的尾包报告为 1024。`126f8a2af716fff47f4dccf0da5c68879fcd34c6` 在该场景按容器样本表核对自动计时的 AAC 管道。32 处远程链接的 6 个目标已通过 GitHub API 核对。
The [first CI run](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51325215064) failed on PHP 8.2 with lowest dependencies. Ubuntu 24.04 FFprobe 6.1.1 omitted the first AAC packet duration per fragment and reported 1024 samples for an 896-sample tail. `126f8a2af716fff47f4dccf0da5c68879fcd34c6` checks automatically timed AAC pipes against container samples in this case. The GitHub API confirmed all six targets of the 32 remote links.

[修复后 CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51327283846) 通过 15/15。本地 PHPUnit 687 项、2279 个断言、9 项跳过，分片编码器专项 12 项、175 个断言、无跳过。Q6 通过 19/19，摘要同上。R6 审批仍绑定原实现；新候选发行前须复核差异并重新验证安装与归档。
[CI after the fix](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51327283846) passed 15/15. Local PHPUnit ran 687 tests with 2279 assertions and nine skips. The fragment encoder suite passed 12 tests with 175 assertions and no skips. Q6 passed 19/19 with the digest above. R6 approval remains bound to the earlier implementation. Review the change and repeat installation and archive checks before releasing the new candidate.

## R8 候选确认与本地标签验证
## R8 candidate confirmation and local tag checks

2026-12-23，负责人确认将 `126f8a2af716fff47f4dccf0da5c68879fcd34c6` 作为新候选，沿用 R6 实验范围。相对原候选，仅变更自动计时 AAC 探测、相关测试及规格。V2 加密目录、Worker、Loader 和固定向量与 RC.1 一致。分支 CI 的提交已核对。按提交导出的本地和 GitHub ZIP 各有 404 个文件，本地解压后文档检查通过。
On 2026-12-23 the owner confirmed `126f8a2af716fff47f4dccf0da5c68879fcd34c6` as the replacement candidate within the R6 experimental scope. Changes cover automatic AAC timing, related tests and the specification. V2 encryption, Worker, Loader and fixed vector match RC.1. Branch CI ran on this commit. Local and GitHub commit ZIPs each contained 404 files. Documentation checks passed in the extracted local ZIP.

独立临时克隆内的带注释标签 `v2.0.0-rc.2` 指向上述候选，标签对象为 `08a82b8f3cb2cd0988732d87e176579970487b47`。本地 VCS 精确版本安装通过。仅推送该标签，GitHub 确认标签对象及提交一致，[标签 CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51329884114) 通过 15/15。
The annotated `v2.0.0-rc.2` tag in a separate temporary clone points to this candidate, with tag object `08a82b8f3cb2cd0988732d87e176579970487b47`. Local exact-version VCS installation passed. Only this tag was pushed. GitHub confirmed the tag object and commit, and [tag CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51329884114) passed 15/15.

独立空项目使用 `https://github.com/ussaaass/PHP-FFMpeg.git` 安装 `php-ffmpeg/php-ffmpeg:2.0.0-rc.2`，锁文件和运行时均指向上述提交。平台检查、自动加载及真实 fMP4 多文件和单文件 BYTERANGE 封装通过。GitHub 标签 ZIP 与本地归档逐文件一致，解压后文档检查通过，安装目录 `src` 与归档一致。未创建 GitHub Release。
A fresh project installed `php-ffmpeg/php-ffmpeg:2.0.0-rc.2` from `https://github.com/ussaaass/PHP-FFMpeg.git`. The lockfile and runtime resolved the commit above. Platform checks, autoloading and real fMP4 packaging in multi-file and single-file BYTERANGE layouts passed. The GitHub tag ZIP matched the local archive file for file, passed documentation checks after extraction and matched the installed `src`. No GitHub Release was created.

## R9 源码预发行
## R9 source prerelease

2026-12-23 12:21:14 UTC，使用现有带注释标签发布 [v2.0.0-rc.2](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0-rc.2)。GitHub 回读确认 `isPrerelease=true`、`isDraft=false`、`isLatest=false`，发布目标与标签均指向 `126f8a2af716fff47f4dccf0da5c68879fcd34c6`。双语发布页提供 RC.2 安装配置，标签内 README 仍示范 RC.1。`master` 保持 `81130239`。未公开发布 npm 包，生产准入仍待完成。
On 2026-12-23 at 12:21:14 UTC, [v2.0.0-rc.2](https://github.com/ussaaass/PHP-FFMpeg/releases/tag/v2.0.0-rc.2) was published using the existing annotated tag. GitHub confirmed `isPrerelease=true`, `isDraft=false` and `isLatest=false`. The release and tag both resolve to `126f8a2af716fff47f4dccf0da5c68879fcd34c6`. The bilingual release page provides the RC.2 installation configuration while the tagged README still illustrates RC.1. `master` remains at `81130239`. The npm package remains private and production admission is pending.

## 发布后主分支验证
## Post-release verification on master

2026-12-24，`master` 从 `81130239` 快进至 `126f8a2a`。[首轮 CI](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51580770802/attempts/1) 的 PHP 8.5 稳定依赖组合中，`VodRecoveryTest::testVideoSeekPreservesFractionalFpsGrid` 在启用与关闭 seek 恢复时得到不同的低清轨对象长度和 SHA-256。本地单项复跑通过 6 个断言，差异原因未确认。
On 2026-12-24 `master` advanced from `81130239` to `126f8a2a`. In the PHP 8.5 stable dependency job of the [first CI run](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51580770802/attempts/1), `VodRecoveryTest::testVideoSeekPreservesFractionalFpsGrid` observed different low-rendition object lengths and SHA-256 values when resuming with and without seeking. The isolated local replay passed six assertions. The cause remains unconfirmed.
