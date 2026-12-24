# Q7 独立评审记录
# Q7 Independent review record

状态：2026-12-23 负责人确认 A、B，C 仅限 `v2.0.0-rc.2` GitHub 实验性源码预发行。D、E 待验收。未授权注册标识、冻结协议、公开发布 npm 包或生产发行。
Status: on 2026-12-23 the owner approved A and B and limited C to the `v2.0.0-rc.2` experimental GitHub source prerelease. D and E remain open. Identifier registration, protocol freeze, public npm distribution and production release are outside the approval.

2026-12-24 补记：项目负责人已批准 UMP，指定 RustFS 为部署验收环境。[E019](E019-rustfs-deployment-surrogate.md) 记录通过范围。保留下列 RC.2 评审原文。后续[源码发行准备](../releases/v2.0.0-readiness.md)与正式协议准入分别审批，尚无独立审计报告。
Addendum, 2026-12-24: the owner approved UMP and selected RustFS for deployment acceptance. [E019](E019-rustfs-deployment-surrogate.md) records the verified scope. The original RC.2 review follows. [Source release](../releases/v2.0.0-readiness.md) and production profile approval remain separate. No independent audit report has been received.

2026-12-24 [正式发行审批](../releases/v2.0.0-readiness.md)：项目负责人批准 `v2.0.0` 稳定源码随附 UMP（C1）。UMP 的协议和 API 保持实验状态，未授予生产协议准入或独立审计结论。
2026-12-24 [release decision](../releases/v2.0.0-readiness.md): the owner approved shipping UMP with the stable `v2.0.0` source (C1). Its protocol and APIs remain experimental. Production profile approval and an independent audit remain outstanding.

## 1. 评审绑定
## 1. Review binding

| 字段 | 内容 |
| --- | --- |
| 候选提交 / Candidate | `a2db01851fa97c78c42b8feccf0e2ca15de59843` |
| Q6 候选复验 / Candidate replay | [R5](R5-rc2.md) 19/19；SHA-256 `ce98435fbb2478a22628a6418efc63940995aa00017a4e29c0f330bae93c43c9` |
| V2 兼容基线 | `81130239caf51e9b862050cadf8dadbf5af78211` |
| 规格 | `SDD-20261222-vod-sdk-review.md`、`SDD-20261222-ump-security.md` |
| 评审人 / Reviewer | 项目负责人本人 / Project owner |
| 评审日期 / Review date | 2026-12-23 |
| 项目负责人 / Owner | 同一人 / Same person |
| 工具和输入变化 / Tools and inputs | 与修复后预审一致 / Match post-fix pre-review |

作出结论前必须记录候选提交、Q6 输出、基线、评审人、日期、负责人以及任何工具或输入变化。
The candidate, Q6 output, baseline, reviewer, date, owner and any tool or input change must be recorded before a decision.

### 本地预检记录
### Local preflight record

以下为修复前基线，Q6 标准输出 SHA-256：`ee866e609504aef34b33e65c73b6a1c0af8bf299155e6341955cb77cf1c9f028`。
The following baseline predates the fixes. Q6 stdout SHA-256: `ee866e609504aef34b33e65c73b6a1c0af8bf299155e6341955cb77cf1c9f028`.

本地 JJ 快照 `d24104df0eb6777217ac327c2ae1596c59dd6095`，Git 树 `ac761def6410a54a5faa04bc989c9262f6f7060f`。该快照包含 Q6 脚本，不包含本表。相对上述 RC，`src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/`、`player/src/v2-record-worker.js`、`player/src/v2-fragment-loader.js` 和 `doc/vectors/CTR-HMAC-V2-001.json` 无差异。根入口另有 AAC 导出。
Local JJ snapshot `d24104df0eb6777217ac327c2ae1596c59dd6095`, Git tree `ac761def6410a54a5faa04bc989c9262f6f7060f`. It includes the Q6 script and predates this form. Relative to the RC above, `src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/`, `player/src/v2-record-worker.js`, `player/src/v2-fragment-loader.js` and `doc/vectors/CTR-HMAC-V2-001.json` are unchanged. The root entry adds AAC exports.

在仓库根依次运行以下命令。使用 [Q6 脚本](vod-review.mjs)的标准输出原始字节（含末尾换行）计算 SHA-256，排除标准错误中的进度信息。当前复验使用 Node 26.15.0、npm 11.21.3、PHP 8.5.13、FFmpeg/FFprobe 9.1、hls.js 1.7.3、TypeScript 5.9.3、PHPUnit 10.5.67，19 项全部通过。工具变化会改变报告摘要；应逐项对比工具、输入和结果。脚本不记录源码版本，须另行核对候选提交和干净工作树。
Run these commands sequentially at the repository root. Compute SHA-256 over the [Q6 script](vod-review.mjs) stdout bytes including the final newline, excluding progress on stderr. The current replay used Node 26.15.0, npm 11.21.3, PHP 8.5.13, FFmpeg/FFprobe 9.1, hls.js 1.7.3, TypeScript 5.9.3 and PHPUnit 10.5.67, with all 19 checks passing. Tool changes affect the digest; compare tools, inputs and outcomes individually. The script omits source identity, so check the candidate commit and clean tree separately.

```sh
node doc/evidence/vod-review.mjs
vendor/bin/phpunit --no-progress --fail-on-skipped --fail-on-empty-test-suite --filter 'VodTest|CtrHmacV2Test|UnifiedMediaProtectionTest'
vendor/bin/phpunit --no-progress --fail-on-skipped --fail-on-empty-test-suite tests/FFMpeg/Functional/VodRecoveryTest.php
```

PHPUnit 10.5.67 在 PHP 8.5.13 上分别通过 25 项、177 个断言和 9 项、83 个断言，均无跳过。前组与 Q6 专项重叠。恢复证据见[功能测试](https://github.com/ussaaass/PHP-FFMpeg/blob/a2db01851fa97c78c42b8feccf0e2ca15de59843/tests/FFMpeg/Functional/VodRecoveryTest.php)，不涵盖整机掉电后未封闭上传的持久化。
PHPUnit 10.5.67 on PHP 8.5.13 passed 25 tests with 177 assertions and 9 tests with 83 assertions respectively, without skips. The first group overlaps Q6. The [functional tests](https://github.com/ussaaass/PHP-FFMpeg/blob/a2db01851fa97c78c42b8feccf0e2ca15de59843/tests/FFMpeg/Functional/VodRecoveryTest.php) cover recovery but exclude persistence of open uploads across host power loss.

## 2. 必审范围
## 2. Required scope

评审人必须独立检查以下内容，并逐项引用源码、固定向量或可复现实验，不得仅引用测试通过：
The reviewer must independently inspect each item below and cite source, fixed vector or reproducible experiment rather than relying only on passing tests:

- AES-256-CTR 等长保护、HMAC-SHA-256 认证、HKDF 用途隔离、nonce 管理、标签验证和失败时明文交付边界。
- Equal-length AES-256-CTR protection, HMAC-SHA-256 authentication, HKDF purpose separation, nonce management, tag verification and the plaintext delivery boundary on failure.
- 媒体上下文、对象路径、轨道、序号、偏移和长度的认证绑定，以及描述文件的 release、revision、mapping 和 custom 绑定。
- Authentication binding for media context, object path, track, sequence, offset and length, plus descriptor binding for release, revision, mapping and custom data.
- 修订 1/2 的显式协商、AAD、拒绝自动探测、拒绝降级、重复键、深度、容量、序号、对象连续性和总长度限制。
- Explicit revision 1/2 negotiation, AAD, rejection of auto-detection and downgrade, duplicate keys, depth, capacity, sequence, object continuity and total-length limits.
- 授权期限、代次、清单摘要、完整 URL、强 ETag、Range、重定向、取消、迟到回调、续期和版本回退。
- Grant expiry, generation, playlist digests, complete URLs, strong ETags, ranges, redirects, cancellation, late callbacks, renewal and release rollback.
- Worker 初始化、传输所有权、终止、错误关闭、密钥缓冲清理、媒体长度限制和并发内存风险。
- Worker initialization, transfer ownership, termination, error closure, key-buffer clearing, media length limits and aggregate memory risk.
- PackagingSession 的失败回执、恢复日志、原密文复用、取消、远端对象清理责任和未发布版本约束。
- PackagingSession failure receipts, recovery journal, ciphertext reuse, cancellation, remote-object cleanup responsibility and unpublished-version constraints.

## 3. 必须回答的问题
## 3. Required questions

评审结论必须回答每个问题：接受、拒绝、接受但限于实验，或列为未决，并给出理由和证据。
The decision must classify every question as accept, reject, accept for experiment only, or open, with rationale and evidence.

1. 认证组合是否满足目标威胁模型？若不满足，是否明确禁止生产使用？
1. Does the authentication composition meet the target threat model? If not, is production use explicitly prohibited?
2. 是否证明 nonce、tag、密钥用途和 release 绑定不会产生跨对象或跨版本混淆？
2. Is cross-object and cross-release confusion prevented for nonce, tag, key purpose and release binding?
3. 错钥、错版、错轨、错偏移、截断、损坏、过期和旧代次是否对受影响单元始终零明文交付？
3. Do wrong-key, wrong-release, wrong-track, wrong-offset, truncation, corruption, expiry and stale-generation cases always deliver zero plaintext for the affected unit?
4. 描述文件和播放器边界是否足以阻止未授权清单、对象、Worker 或资源消耗？
4. Are descriptor and player boundaries sufficient to prevent unauthorized playlists, objects, Workers or resource consumption?
5. 哪些结论只在 PHP 8.5、Chrome 159、macOS 或 hls.js 1.7.3 上成立？
5. Which conclusions hold only on PHP 8.5, Chrome 159, macOS or hls.js 1.7.3?
6. 实验格式是否可以注册、冻结或发行？若不能，阻断条件和复审触发条件是什么？
6. May the experimental format be registered, frozen or released? If not, what blocks it and what triggers re-review?

## 4. 结论和门槛
## 4. Decision and gates

### 内部预审发现（不构成独立结论）
### Internal pre-review findings (not an independent decision)

修复后本地 Q6 复验：19 项检查全部通过，Chrome `159.0.8154.113`，其余工具版本与上述基线一致。标准输出 SHA-256：`ce98435fbb2478a22628a6418efc63940995aa00017a4e29c0f330bae93c43c9`。`src`、`player`、`tests` 和复验脚本与下列快照一致。
Post-fix local Q6 replay: all 19 checks passed with Chrome `159.0.8154.113` and the other tool versions listed above. Stdout SHA-256: `ce98435fbb2478a22628a6418efc63940995aa00017a4e29c0f330bae93c43c9`. The `src`, `player` and `tests` trees and replay script match the snapshot below.

修复后全量 PHPUnit：686 项、2274 个断言，零失败；9 项跳过（7 项缺少 ProcessBuilder、1 项未探测到 PHPUnit 二进制、1 项禁用远程探测）。全量不满足零跳过门槛。恢复专项严格复跑 9 项、83 个断言，无跳过。
Post-fix full PHPUnit run: 686 tests, 2274 assertions, zero failures; nine skips (seven missing ProcessBuilder, one undetected PHPUnit binary, one disabled remote probe). The full suite does not meet a zero-skip gate. Strict recovery replay: nine tests, 83 assertions, no skips.

本地快照 `1286a058367a757d15cffc68912a93148c1cb1b0`：严格 PHP 专项 28 项、186 个断言，无跳过。[互操作测试](../../player/test/ump-protection.mjs)覆盖空对象、8 层、256 项、65536 字节、`__proto__` 自有属性和递归冻结。PHP 单测另验三项预算各超一及两处默认拒绝显式 nonce。
Local snapshot `1286a058367a757d15cffc68912a93148c1cb1b0`: strict PHP subset, 28 tests and 186 assertions without skips. [Interoperability tests](../../player/test/ump-protection.mjs) cover empty objects, eight levels, 256 entries, 65536 bytes, an own `__proto__` property and recursive freezing. PHP tests also exceed each budget by one and check both default explicit nonce rejections.

建议保留实验限制。需要人工确认的兼容性取舍：旧实验描述超出新预算时读回会失败；修订 1 的普通 JSON 解码会合并重复键，PHP 关联数组会丢失空对象与空列表的区别，两端重编码数字的字节数也可能不同。仅使用受控 SDK 写入的描述。固定向量开关公开可选，无跨进程唯一性登记。负责人须确认调用方式、运行环境和可接受的残余风险。
Recommendation: retain experimental restrictions. Compatibility decisions for review: older experimental descriptors outside the new budgets fail on read. Revision 1 JSON decoding collapses duplicate keys, PHP associative decoding loses the empty object/list distinction, and re-encoded numeric byte counts can differ. Use only descriptors from controlled SDK writers. Vector mode is publicly selectable and there is no cross-process uniqueness registry. The owner must confirm usage, runtime assumptions and acceptable residual risk.

1. **代码级收敛：修订 1 的 `custom` 约束已统一。** [PHP `MetaDescriptor`](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/MetaDescriptor.php) 和 [JS `openUmpMeta()`](../../player/src/ump-protection.js) 现在都限制对象根、标量类型、8 层深度、256 个容器项和 64 KiB UTF-8 JSON；JS 结果也会冻结。此前发现的 32 层 PHP 解码失败不再由输入路径触发。独立评审仍须核对 PHP/JS 对边界值和恶意键名的等价行为。
1. **Code-level convergence: revision 1 `custom` constraints are now aligned.** [PHP `MetaDescriptor`](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/MetaDescriptor.php) and [JS `openUmpMeta()`](../../player/src/ump-protection.js) now enforce an object root, scalar types, eight levels of depth, 256 container items and 64 KiB of UTF-8 JSON; the JS result is frozen as well. The previously observed 32-level PHP decoding failure is no longer reachable through the accepted input path. The independent reviewer must still check equivalent PHP/JS behavior at boundaries and for hostile key names.

2. **代码级收敛：生产封装路径拒绝显式 nonce。** [UnitProtector](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/UnitProtector.php) 和 [MetaDescriptor](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/MetaDescriptor.php) 默认只接受随机 nonce；固定向量必须显式创建测试模式实例。`sealCompact()` 没有显式 nonce 入口。解封装仍接受存储的 nonce，这是读取协议所必需的。独立评审须确认测试模式构造器不会暴露给生产装配，以及随机源和密钥/版本边界满足目标威胁模型。
2. **Code-level convergence: production sealing rejects explicit nonces.** [UnitProtector](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/UnitProtector.php) and [MetaDescriptor](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/MetaDescriptor.php) now accept only random nonces by default; fixed vectors require an explicitly constructed test-mode instance. `sealCompact()` has no explicit nonce entry point. Opening still accepts the stored nonce, which is required by the format. The independent reviewer must verify that test-mode construction is not exposed by production assembly and that the random source and key/release boundaries meet the target threat model.

3. **限制：PHP 密钥对象不是内存擦除方案。** [KeyMaterial](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/KeyMaterial.php) 防止调试和序列化泄漏，但 `bytes()` 必须返回字符串给 OpenSSL/HKDF，PHP 字符串副本的生命周期不受对象控制。Q3 的 `SensitiveParameter` 只减少异常参数泄漏。评审结论应明确运行时内存、核心转储、交换区和日志的部署假设。
3. **Limitation: the PHP key object is not a memory-erasure mechanism.** [KeyMaterial](../../src/FFMpeg/Format/Hls/Encryption/UnifiedMediaProtection/KeyMaterial.php) prevents diagnostic and serialization disclosure, but `bytes()` must return a string to OpenSSL/HKDF and the lifetime of PHP string copies is outside the object's control. Q3's `SensitiveParameter` only reduces exception-argument disclosure. The review must state deployment assumptions for runtime memory, core dumps, swap and logs.

### 负责人技术判断（仅限 RC.2 实验范围）
### Project owner technical decisions (RC.2 experimental scope only)

1. nonce 在封装时生成，不按每次播放重新生成。播放器读取已保存的 nonce；同一不可变 release 的每个媒体单元使用保存的 nonce，`meta.bin` 使用自己的 GCM nonce。媒体派生密钥绑定 release、track、object、offset、length 和 kind，因此不同物理单元不会因共同主密钥而共享同一派生密钥。重复 nonce 的风险仍要求生产封装默认随机，固定向量只在测试模式使用。
1. Nonces are generated during packaging, not regenerated for every playback. The player reads the stored nonce; each media unit in one immutable release has its stored nonce, and `meta.bin` has its own GCM nonce. Media derivation binds release, track, object, offset, length and kind, so different physical units do not share a derived key merely because they share a master key. The repeated-nonce risk still requires random nonces by default in production and test mode for fixed vectors.

2. PHP 无法保证所有临时字符串物理擦除是已接受的运行时限制。部署责任是限制 core dump、交换区、日志和调试输出，并保护打包进程及密钥入口。该限制不改变认证结果，但意味着 SDK 不能承诺进程内存级别的密钥保密。
2. The inability of PHP to guarantee physical erasure of every temporary string is an accepted runtime limitation. Deployment must restrict core dumps, swap, logs and diagnostics, and protect the packaging process and key entry point. This does not change authentication results, but the SDK cannot promise process-memory-level secrecy.

3. 负责人判断 AES-CTR、HMAC-SHA-256 和 HKDF 的组合满足当前目标威胁模型，前提是密钥入口受控、生产封装不复用 nonce、认证成功前不交付明文，且 HTTPS、授权服务和受控打包环境假设成立。
3. The owner judges the AES-CTR, HMAC-SHA-256 and HKDF composition sufficient for the current threat model, provided key entry is controlled, production packaging does not reuse nonces, plaintext is not delivered before authentication, and the HTTPS, authorization-service and controlled-packaging assumptions hold.

4. 每个不可变 release 使用独立的 release 上下文；媒体的 track、object、offset、length 和 kind 参与派生与认证绑定，`meta.bin` 的 release、revision 和 AAD 参与认证。所有对象放在同一目录或数据库中不改变这些绑定，但存储层仍必须保证对象标识唯一、不能把一个 release 的映射指向另一个 release，并正确执行访问控制。
4. Each immutable release has its own release context; media track, object, offset, length and kind participate in derivation and authentication binding, while `meta.bin` release, revision and AAD participate in authentication. Co-locating all objects in one directory or database does not change these bindings, but storage must still ensure unique object identifiers, prevent one release's mapping from pointing to another release and enforce access control.

5. `meta.bin` 和密钥由服务端授权后提供。授权过期时，新的客户端不能取得描述文件或密钥，因此不能开始新的解密会话；但已经交付到客户端的密钥、密文或明文不能被服务端撤回，现有 Worker 也不能仅靠删除服务端文件立即停止。这是“阻止新授权”的语义，不是已交付数据的撤回保证。
5. `meta.bin` and the key are provided by the server after authorization. When authorization expires, a new client cannot obtain the descriptor or key and cannot start a new decryption session; data, ciphertext or keys already delivered to a client cannot be recalled by the server, and deleting the server file alone cannot immediately stop an existing Worker. This is a block on new authorization, not a recall guarantee for delivered data.

6. 描述和媒体可以共同存放在目录或数据库中。安全边界来自认证绑定、不可变 release 标识、对象唯一性、服务端授权和读取时的完整性验证，不来自目录隔离本身。数据库方案必须保存完整对象标识、范围、长度、nonce、tag、release 和版本关系，不能只保存裸字节和可变路径。
6. Descriptors and media may be stored together in a directory or database. The security boundary comes from authenticated bindings, immutable release identifiers, object uniqueness, server authorization and integrity verification at read time, not from directory separation alone. A database design must retain full object identity, ranges, lengths, nonces, tags, release and version relationships rather than only raw bytes and mutable paths.

7. 资源上限是防止恶意或损坏描述在 Worker 中制造过量解析和内存工作的边界：完整描述文件最多 4 MiB，修订 1/2 的 `custom` 最多 64 KiB、8 层和 256 项，映射最多 50000 个单元，init 单元最多 1 MiB，媒体单元最多 64 MiB。负责人判断正常版本的 `meta.bin` 通常约 4 KiB，因此 4 MiB 是宽裕的总文件上限；长视频和多轨版本的描述大小主要由全量映射决定，不能用 4 KiB 作为所有版本的硬假设。它们限制单次描述和单元，不是整台服务的并发配额；并发会话、请求速率、总 Worker 数和总内存仍由调用方或部署平台限制。
7. Resource limits prevent a malicious or corrupt descriptor from causing excessive parsing and memory work in the Worker: the complete descriptor is capped at 4 MiB, revision 1/2 `custom` at 64 KiB, eight levels and 256 items, mappings at 50000 units, init units at 1 MiB and media units at 64 MiB. The owner judges a normal `meta.bin` to be about 4 KiB, making 4 MiB a generous total-file ceiling; long and multi-track releases are mainly sized by the full mapping and should not assume 4 KiB for every release. These cap one descriptor and its units, not the service-wide concurrency quota; callers or the deployment platform must still limit concurrent sessions, request rates, total Workers and aggregate memory.

| 项目 | 结论 | 证据或未决事项 |
| --- | --- | --- |
| 评审方式 | 项目负责人兼任评审人 | 未取得第三方审计意见 |
| PHP / JS / Worker 互操作 | 接受已测范围 | [R5](R5-rc2.md) |
| C：保护格式和授权 | 仅批准 RC.2 实验性源码预发行 | 不延伸到正式版 |
| D：播放器和设备 | 保持未勾选 | 外部音画、移动设备和设备预算仍待验收 |
| E：真实部署 | 保持未勾选 | 真实存储、CDN、发布切换和清理仍待部署方验收 |
| 注册实验标识 | 禁止 | 须另行批准 |
| 冻结新协议 | 禁止 | 直到独立结论和未决项关闭或获明确豁免 |
| 生产发行 | 禁止 | 直到 C、D、E 均获授权 |

独立评审人记录结论后，项目负责人必须签署评审范围和适用性。包括 Q6 在内的内部复验不能替代该签署。
The project owner must sign the scope and applicability after the independent reviewer records a decision. An internal replay, including Q6, cannot replace that signature.

### R6 候选评审（限定范围批准）
### R6 candidate review (limited approval)

依据 [R5 复验](R5-rc2.md)，负责人在下列六项边界内接受 `a2db0185` 的实验实现。归档链接、文档检查和评审记录作为后续提交，须核对运行时代码未变并重新复验。实现或协议变化须复审。
Based on the [R5 replay](R5-rc2.md), the owner accepts the experimental implementation at `a2db0185` within the following six limits. For the follow-up archive links, documentation checks and review records, verify unchanged runtime code and repeat the replay. Implementation or protocol changes require renewed review.

1. 威胁模型：沿用负责人对受控封装、HTTPS 和授权服务的假设。终端取得的内容不可撤回，PHP 不保证物理擦除。
1. Threat model: retain the owner's assumptions about controlled packaging, HTTPS and authorization. Delivered content cannot be recalled and PHP cannot guarantee physical erasure.
2. 版本隔离：保留每个不可变版本一份完整 `meta.bin`、单独持久化的 `MediaIndex` 和默认随机 nonce。固定向量开关仅供测试。
2. Release isolation: retain one complete `meta.bin` per immutable release, a separately persisted `MediaIndex` and random nonces by default. Reserve the vector option for tests.
3. 失败交付：核对 Q6 负例和恢复专项的覆盖范围。现有测试只证明所覆盖的失败场景，未作所有环境的零明文保证。
3. Failure handling: review Q6 negative cases and recovery coverage. Tests establish behavior in the cases exercised, without a universal zero-plaintext guarantee.
4. 授权与资源：密钥可由 CDN 签名 URL 交付，须在缓存命中前校验授权。保留完整描述 4 MiB 和全轨 50000 单元双上限。并发和总内存由部署方控制。
4. Authorization and resources: signed CDN URLs may deliver keys if authorization precedes cache hits. Retain both the 4 MiB descriptor cap and the 50000-unit cap across tracks. Deployment controls concurrency and aggregate memory.
5. 支持范围：本地证据限 R5 工具及平台；移动设备、外部音画测量及生产部署仍属 D、E 待验收项。
5. Support scope: local evidence is limited to the R5 tools and platform. Mobile devices, external A/V measurements and production deployment remain pending under D and E.
6. 发行范围：批准 A、B 接口与交付设计；C 仅限 RC.2 实验性源码预发行。保持 V2 不变。分支与标签 CI、远程安装和 GitHub 归档检查仍须通过。
6. Release scope: A and B interfaces and delivery design are approved; C is limited to the RC.2 experimental source prerelease. Preserve V2. Branch and tag CI, remote installation and GitHub archive checks must still pass.

## 5. 确认记录
## 5. Confirmation record

2026-12-23，项目负责人本人兼任评审人，在项目对话中明确确认上述 R6 范围。实现代理仅记录决定。未提供独立第三方审计报告或可验证的数字签名。
On 2026-12-23 the project owner, also acting as reviewer, explicitly confirmed the R6 scope in the project conversation. The implementing agent recorded the decision. No independent third-party audit report or verifiable digital signature was supplied.

记录不得包含生产密钥、签名 URL、个人数据、大型媒体、原始日志或未授权的标准全文。
Do not include production keys, signed URLs, personal data, large media, raw logs or unauthorized copies of standards.
