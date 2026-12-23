# R5：RC.2 候选本地复验
# R5: RC.2 local candidate replay

2026-12-23，候选 `a2db01851fa97c78c42b8feccf0e2ca15de59843`，父提交 `81130239caf51e9b862050cadf8dadbf5af78211`。本记录在候选之外维护。开始复验时工作树和暂存区均无差异。
2026-12-23, candidate `a2db01851fa97c78c42b8feccf0e2ca15de59843`, parent `81130239caf51e9b862050cadf8dadbf5af78211`. This record is maintained outside the candidate. The working tree and index were clean at the start of verification.

```text
root   705f1d99b8d00fbdc1c2c5c09be3ff249e66f1f4
src    612865d7fc4d805a25cae98e84dc8f5d3609e44d
player 853eb75dd6a5be11c0065d0d37df7e5239507e16
tests  7c6da2a5313a748f4b9e0c004482302eb420cbcd
doc    190e03c92db7896c541cbb3197006e480d7bee74
```

## 功能与兼容性
## Functionality and compatibility

`node doc/evidence/vod-review.mjs` 的 19 项检查全部通过，含构建、类型检查、V2、UMP、Chrome 实播、网络和播放器离线安装。标准输出 SHA-256（含末尾换行）：`ce98435fbb2478a22628a6418efc63940995aa00017a4e29c0f330bae93c43c9`。工具及输入与修复后预审一致。
All 19 checks in `node doc/evidence/vod-review.mjs` passed, including build, types, V2, UMP, Chrome playback, networking and offline player installation. Stdout SHA-256 including the trailing newline: `ce98435fbb2478a22628a6418efc63940995aa00017a4e29c0f330bae93c43c9`. Tools and inputs match the post-fix pre-review.

```text
Node v26.15.0 / npm 11.21.3 / FFmpeg and FFprobe 9.1
hls.js 1.7.3 / TypeScript 5.9.3 / Chrome 159.0.8154.113
SHA-256
c10267917523486ac18e273c58264b78704efc74da1f4ab301867146a57818f6  player/package-lock.json
599aa788328f533de2148e193b08f09396378a7c97b3005f46ed61452e73e3ce  doc/vectors/CTR-HMAC-V2-001.json
f3019cface39647b07ef16218d54076bd3f5f3e7e36cae0af36292d25d05b483  player/test/ump-protection.php
92f1f75ec2a12ed93807fdfc8f96660406679c34b207f2141f5e3e793504059a  player/test/ump-protection.mjs
```

PHP 8.5.13、PHPUnit 10.5.67：全量 686 项、2274 个断言，零失败。跳过 9 项：7 项缺少旧 ProcessBuilder、1 项未检测到 PHPUnit 二进制、1 项禁用远程探测。严格专项 37 项、269 个断言，无跳过；与全量重叠。
PHP 8.5.13 and PHPUnit 10.5.67: 686 tests, 2274 assertions and zero failures. Nine skips: seven missing legacy ProcessBuilder, one undetected PHPUnit binary and one disabled remote probe. The strict subset passed 37 tests and 269 assertions without skips and overlaps the full run.

```sh
vendor/bin/phpunit --no-progress --display-skipped --do-not-cache-result
vendor/bin/phpunit --do-not-cache-result --no-progress --fail-on-skipped --fail-on-empty-test-suite --filter 'VodTest|CtrHmacV2Test|UnifiedMediaProtectionTest|VodRecoveryTest'
```

相对 RC.1，V2 加密目录、V2 Worker、V2 分片 Loader、固定向量、Composer 清单、播放器锁文件和两份许可证无差异。完整仓库的文档与空白检查通过。
The V2 encryption directory, V2 Worker, V2 fragment loader, fixed vector, Composer manifest, player lockfile and both licenses match RC.1. Documentation and whitespace checks passed in the full checkout.

## 独立安装与归档
## Isolated installation and archive

Composer 2.11.4 严格校验和平台检查通过。空项目使用本地 VCS 仓库，约束为 `dev-feat/vod-incremental-packaging#a2db01851fa97c78c42b8feccf0e2ca15de59843`。首次离线安装因 Git 缓存缺失中止；保留锁文件并允许本地克隆后安装成功。锁文件来源、安装目录 HEAD 和 Composer 运行时引用已核对。
Composer 2.11.4 strict validation and platform checks passed. An empty project used the local VCS repository with `dev-feat/vod-incremental-packaging#a2db01851fa97c78c42b8feccf0e2ca15de59843`. The first offline install stopped on a Git cache miss. Allowing the local clone with the same lockfile succeeded. The lock source, installed HEAD and Composer runtime reference were verified.

独立安装中以真实 fMP4 验证 V2：三片分别输出三个对象或一个含三个媒体范围的对象。归档 README 的明文示例处理 7.56 秒音视频，得到两个回执及主、视频、音频三份清单。安装目录与归档的 `src` 逐文件一致。
Real fMP4 in the isolated install produced three V2 objects or one object with three media ranges. The archived README clear example processed 7.56 seconds of audio and video and returned two receipts plus master, video and audio playlists. Installed and archived `src` files matched byte for byte.

本地 `git archive --format=zip` 的提交注释与 CRC 校验通过，403 个文件，SHA-256 `3b2819f766a17e00bd78b25180dba0cf01c2e350fbb19ee50754072d8095c298`。按名称检查未发现测试目录、依赖目录、报告目录或常见媒体文件。此摘要仅对应本地 ZIP。
The local `git archive --format=zip` commit comment and CRC checks passed, with 403 files and SHA-256 `3b2819f766a17e00bd78b25180dba0cf01c2e350fbb19ee50754072d8095c298`. A filename check found no test, dependency or report directories or common media files. This digest applies only to the local ZIP.

**未通过：归档内的文档链接检查。** 解压后运行 `node doc/check.mjs` 报告 16 处指向 5 个已排除测试文件的链接。RC.1 对照报告 2 处。完整测试和证据复查应使用 Git 检出。保留 `tests/` 排除规则；发行前决定是否修正文档引用或明确披露归档限制。
**Failed: documentation links inside the archive.** Running `node doc/check.mjs` after extraction reported 16 links to five excluded test files. The RC.1 control reported two. Use a Git checkout for the complete tests and evidence review. Keep the `tests/` exclusion and decide before release whether to revise the references or explicitly disclose the archive limitation.

**后续复测通过，仅限本地归档。** 工作副本快照 `733f12867b6128163a590364198da35d67f4b035` 修正检查器报告的 16 处引用及历史规格中的另外 16 处。逐条比对原路径和固定提交的 Git 文件对象，6 个目标均与候选内容相同。新 ZIP 通过 CRC 检查，未包含 `tests/`，解压后 `node doc/check.mjs` 通过。原候选归档保持不变。
**Follow-up passed for the local archive only.** Working snapshot `733f12867b6128163a590364198da35d67f4b035` corrected the 16 reported references and 16 more in historical specifications. Each original path was compared with its pinned Git blob; all six targets matched the candidate. The new ZIP passed CRC checks, excluded `tests/` and passed `node doc/check.mjs` after extraction. The original candidate archive is unchanged.

旧测试和向量引用 `81130239`，新增测试引用 `a2db0185`。推送后需确认 GitHub 能访问这两个提交及文件；若改写候选历史，应重新核对链接。离线运行测试仍需完整检出。
Legacy tests and vectors reference `81130239`; new tests reference `a2db0185`. Verify GitHub access to both commits and their files after push. Recheck links if the candidate history is rewritten. Offline test execution still requires a full checkout.

后续范围见 [Q7 确认记录](Q7-independent-review.md)。分支及标签 CI、远程精确标签安装和 GitHub 归档仍待完成。候选提交变化后重新绑定复验。
See the [Q7 confirmation](Q7-independent-review.md) for the subsequent decision. Branch and tag CI, remote exact-tag installation and GitHub archive verification remain pending. Repeat verification against any replacement candidate.
