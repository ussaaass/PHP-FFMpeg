# 安全政策 / Security policy

## 私密报告 / Private reporting

登录 GitHub 后，使用[私密报告表单](https://github.com/ussaaass/PHP-FFMpeg/security/advisories/new)，或在[本仓库的 Security 页面](https://github.com/ussaaass/PHP-FFMpeg/security)选择 **Report a vulnerability**。如暂时无法提交，请保留报告，勿在公开 Issue、PR、讨论或提交中披露细节。

Sign in to GitHub and use the [private reporting form](https://github.com/ussaaass/PHP-FFMpeg/security/advisories/new), or select **Report a vulnerability** on [Security for this fork](https://github.com/ussaaass/PHP-FFMpeg/security). If you cannot submit the report, keep it private. Do not disclose details in public issues, pull requests, discussions or commits.

请提供受影响的标签或提交、组件、运行环境、预期行为、实际结果和影响。仅附脱敏的最小示例。不要提交密钥、令牌、签名 URL、个人信息、原始日志或私有媒体。

Include the affected tag or commit, component, environment, expected behavior, observed result and impact. Use a minimal, redacted example. Omit keys, tokens, signed URLs, personal data, raw logs and private media.

## 范围 / Scope

本政策适用于 `ussaaass/PHP-FFMpeg` 的 PHP SDK、HLS/VOD 封装、播放器和 Worker。请注明使用 CTR-HMAC V2、UMP 或明文路径。旧版本也可报告，是否回移修复由维护者逐案说明。仅涉及上游或第三方依赖的问题请按相应项目的安全政策报告。

This policy covers the PHP SDK, HLS/VOD packaging, player and Workers in `ussaaass/PHP-FFMpeg`. Identify the CTR-HMAC V2, UMP or clear-media path. Reports about older versions are welcome; maintainers decide backports case by case. Report upstream-only or dependency-only issues under the respective project's security policy.

## 处理与披露 / Handling and disclosure

1. 维护者在私密报告中确认收到，核对影响范围、严重程度和受影响版本，并告知报告人下一步。
   Maintainers acknowledge the report privately, assess impact, severity and affected versions, and explain the next step to the reporter.
2. 维护者私下准备修复或缓解措施，复验受影响的 PHP、播放器及 Worker 路径，并检查已发布媒体的兼容性。无法确认时，说明原因及所需补充信息。
   Maintainers prepare a fix or mitigation privately, retest affected PHP, player and Worker paths and check compatibility with published media. If unconfirmed, they explain why and what information is missing.
3. 与报告人协调披露时间和署名意愿。确认需要公开通知时，通过[安全公告](https://github.com/ussaaass/PHP-FFMpeg/security/advisories)和[发行记录](https://github.com/ussaaass/PHP-FFMpeg/releases)说明影响、受影响版本、修复版本或缓解措施、升级与回退步骤。使用新版本交付修复，不移动公开标签。
   Coordinate disclosure timing and credit with the reporter. When public notice is warranted, use [security advisories](https://github.com/ussaaass/PHP-FFMpeg/security/advisories) and [release notes](https://github.com/ussaaass/PHP-FFMpeg/releases) to document impact, affected versions, fixes or mitigations, upgrade and rollback steps. Ship fixes in new versions and leave public tags intact.

## 社区评审 / Community review

欢迎在 [MIT](LICENSE) 和 [fork 附加许可](LICENSE-ADDITIONS) 各自适用的范围内持续评审源码、规格和测试。普通文档或兼容性建议可以提交公开 PR。社区反馈和负责人批准均不能作为独立安全审计证明。本项目尚未取得 UMP 独立安全审计报告。UMP 保留实验入口；UMP 和 CTR-HMAC V2 均非 DRM。

Ongoing review of source, specifications and tests is welcome under the applicable [MIT license](LICENSE) and [fork addendum](LICENSE-ADDITIONS). Public pull requests are welcome for ordinary documentation or compatibility feedback. Community feedback and owner approval do not establish an independent audit. The project has no independent security audit report for UMP. UMP retains experimental entry points. Neither UMP nor CTR-HMAC V2 provides DRM.
