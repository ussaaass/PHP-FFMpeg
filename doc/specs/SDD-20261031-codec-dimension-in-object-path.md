# SDD：CTR-HLS V2 对象路径的 codec 维度
# SDD: Codec Dimension in CTR-HLS V2 Object Paths

> 状态：Review
> Status: Review
> 创建日期：2026-10-31
> Created: 2026-10-31
> 负责人：维护者
> Owner: Maintainer
> 关联 issue / PR：无（承接 [SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md](SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md) 的 REQ-URI-1）
> Related issue / PR: None (revises REQ-URI-1 of [SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md](SDD-20261020-hls-ctr-hmac-v2-no-sidecar.md))

## 1. 背景与问题
## 1. Background and problem

V2 SDD 的 REQ-URI-1 把未签名对象路径定义为 `/media/{assetIdHex}/{keyId}/{shortEdgePixels}/{versionId}/{md5Prefix}-{sequence5}.m4s`，其中没有 codec 维度。
REQ-URI-1 of the V2 SDD defines the unsigned object path as `/media/{assetIdHex}/{keyId}/{shortEdgePixels}/{versionId}/{md5Prefix}-{sequence5}.m4s`, with no codec dimension.

`MediaPlaylistPackager::packageRenditions()` 进一步以 `shortEdgePixels` 作为 rendition 的唯一键强制去重，重复时抛出 `InvalidArgumentException`。
`MediaPlaylistPackager::packageRenditions()` additionally enforces deduplication by using `shortEdgePixels` as the sole rendition key, throwing `InvalidArgumentException` on duplicates.

两者叠加的后果是：同一资产、同一 `keyId`、同一 `versionId` 下，H.264 1080p 与 HEVC 1080p 无法共存。
The combined consequence is that H.264 1080p and HEVC 1080p cannot coexist under the same asset, `keyId`, and `versionId`.

即使绕过唯一性检查，两条 rendition 的文件名也完全相同（`md5Prefix` 输入不含 codec），独占写入会拒绝覆盖，而返回的 playlist 映射会静默丢弃其中一条。
Even when the uniqueness check is bypassed, both renditions produce identical filenames (`md5Prefix` does not include the codec), exclusive writes refuse to overwrite, and the returned playlist map silently drops one of them.

静默丢弃比抛出异常更危险：打包成功、对象数量正常、日志无异常，只有 master playlist 少了一条档位。
Silent loss is more dangerous than a thrown exception: packaging succeeds, object counts look normal, logs show no error, and only the master playlist is missing one ladder entry.

这不是可选优化。Linux Chromium 与 Android Chrome 没有 HEVC 解码能力，`MediaSource.isTypeSupported` 直接返回 false，因此 H.264 回退档必须存在；而 HEVC 又承担高码率档的带宽节省。
This is not an optional optimization. Linux Chromium and Android Chrome have no HEVC decoding capability and `MediaSource.isTypeSupported` returns false, so an H.264 fallback ladder must exist, while HEVC carries the bandwidth savings for high-bitrate renditions.

当前唯一可行的规避方式是让两条阶梯在分辨率上错开（例如 HEVC 从 1440p 起）。
The only viable workaround today is to stagger the two ladders by resolution (for example, HEVC starting at 1440p).

对于最高只有 1080p 的片源，这等于无法同时提供两种 codec。
For sources whose maximum resolution is 1080p, this means the two codecs cannot both be offered.

## 2. 目标与范围
## 2. Goals and scope

### 目标
### Goals

- G1：对象路径引入 codec 段，使 `(videoCodec, shortEdgePixels)` 相同的组合不再冲突。
- G1: Introduce a codec segment in the object path so that identical `(videoCodec, shortEdgePixels)` combinations no longer collide.
- G2：`packageRenditions()` 以 `(videoCodec, shortEdgePixels)` 为唯一性键，并保证返回值包含全部 rendition。
- G2: Make `packageRenditions()` use `(videoCodec, shortEdgePixels)` as its uniqueness key and guarantee that the return value contains every rendition.
- G3：不改变 CTR-HMAC V2 的记录字节格式与 40 字节前导布局，播放器无需改动。
- G3: Leave the CTR-HMAC V2 record byte format and 40-byte preamble layout unchanged, requiring no player changes.
- G4：未知或非法 codec 标识必须明确失败，不得推断或回退默认值。
- G4: An unknown or invalid codec identifier must fail explicitly; it must never be inferred or defaulted.

### 不在本次范围
### Out of scope

- 在前导保留字节中增加 codec 绑定；该改动触及冻结字节格式，需要独立的新版本。
- Adding codec binding to the reserved preamble bytes; that change touches the frozen byte format and requires a separate new version.
- 一输入多输出（多个 `HlsOutput`）的公开 API 设计，由独立 SDD 处理。
- The public one-input-multiple-output (multiple `HlsOutput`) API design, handled by a separate SDD.
- `-tag:v hvc1` 缺失的修复；属于独立缺陷修复，不改变路径契约。
- Fixing the missing `-tag:v hvc1`; that is an independent defect fix and does not change the path contract.
- 已打包对象的迁移或双路径兼容读取；V2 尚未用于生产媒体，不提供兼容层。
- Migrating already-packaged objects or dual-path compatible reads; V2 is not used for production media yet, so no compatibility layer is provided.
- 音频轨道的唯一性设计（多语言、多音频 codec）。
- Uniqueness design for audio tracks (multiple languages, multiple audio codecs).

## 3. 用户场景
## 3. User scenarios

打包 worker 从一份 1080p 片源产出 H.264 阶梯与 HEVC 阶梯，两者共用同一个 `KeyMaterial`，作为同一次发布写入。
A packaging worker produces an H.264 ladder and an HEVC ladder from one 1080p source, sharing a single `KeyMaterial` and published as one release.

播放端拿到的 master playlist 同时声明两种 codec，hls.js 按 `isTypeSupported` 过滤掉不可用的档位，ABR 只在可用档位间切换。
The master playlist received by the player declares both codecs; hls.js filters out unsupported levels via `isTypeSupported`, and ABR switches only among available levels.

运维需要按 codec 前缀清理某次发布的 HEVC 产物，而不影响同分辨率的 H.264 对象。
Operations needs to purge the HEVC artifacts of a release by codec prefix without touching H.264 objects at the same resolution.

## 4. 需求与预期行为
## 4. Requirements and expected behavior

- **REQ-CODEC-1：** 未签名对象路径格式改为 `/media/{assetIdHex}/{keyId}/{videoCodec}/{shortEdgePixels}/{versionId}/{md5Prefix}-{sequence5}.m4s`；`videoCodec` 段位于 `keyId` 与 `shortEdgePixels` 之间。
- **REQ-CODEC-1:** The unsigned object path becomes `/media/{assetIdHex}/{keyId}/{videoCodec}/{shortEdgePixels}/{versionId}/{md5Prefix}-{sequence5}.m4s`; the `videoCodec` segment sits between `keyId` and `shortEdgePixels`.

- **REQ-CODEC-2：** `videoCodec` 只接受白名单字面量 `h264` 与 `hevc`，小写，且不得包含算法状态或加密状态标记。
- **REQ-CODEC-2:** `videoCodec` accepts only the whitelisted literals `h264` and `hevc`, in lowercase, and must not contain algorithm-state or encryption-state markers.

- **REQ-CODEC-3：** rendition 的唯一性键是 `(videoCodec, shortEdgePixels)`；同一键重复出现时必须抛出 `InvalidArgumentException`，异常消息包含 codec 与短边像素值。
- **REQ-CODEC-3:** The rendition uniqueness key is `(videoCodec, shortEdgePixels)`; a duplicate key must raise `InvalidArgumentException` with both the codec and the short-edge pixel value in the message.

- **REQ-CODEC-4：** `packageRenditions()` 的返回值必须包含全部输入 rendition 的 playlist 路径，按 codec 分组，任何 rendition 不得被覆盖或丢弃。
- **REQ-CODEC-4:** The `packageRenditions()` return value must include the playlist path of every input rendition, grouped by codec, and no rendition may be overwritten or dropped.

- **REQ-CODEC-5：** `md5Prefix` 的哈希输入保持 `{assetIdDecimal}-{shortEdgePixels}-{sequence}`，不含 codec；跨 codec 的文件名允许相同，由 codec 路径段区分。
- **REQ-CODEC-5:** The `md5Prefix` hash input remains `{assetIdDecimal}-{shortEdgePixels}-{sequence}` without the codec; identical filenames across codecs are allowed and distinguished by the codec path segment.

- **REQ-CODEC-6：** 播放器不得依赖对象路径结构；本变更不要求播放器或 Worker 侧任何改动。
- **REQ-CODEC-6:** The player must not depend on object path structure; this change requires no player or Worker-side modification.

- **REQ-CODEC-7：** 打包器不得从文件名、playlist 内容或 `md5Prefix` 推断 codec；未显式提供时立即失败。
- **REQ-CODEC-7:** The packager must not infer the codec from filenames, playlist contents, or `md5Prefix`; it fails immediately when the codec is not supplied explicitly.

- **REQ-CODEC-8：** 打包输出目录布局改为 `renditions/{videoCodec}/{shortEdgePixels}/`，同一 codec 的不同短边值互不覆盖。
- **REQ-CODEC-8:** The package output layout becomes `renditions/{videoCodec}/{shortEdgePixels}/`, so distinct short-edge values within one codec never overwrite each other.

### 错误与边界情况
### Errors and edge cases

- 重复 `(videoCodec, shortEdgePixels)` 必须在写入任何对象之前失败，不得留下部分产物。
- A duplicate `(videoCodec, shortEdgePixels)` must fail before any object is written, leaving no partial artifacts.
- 未知 codec 字面量（例如 `av1`、`H264`、`hevc-1080`）一律拒绝，不做大小写归一化，避免同一 codec 因拼写分裂成两条路径。
- Unknown codec literals (for example `av1`, `H264`, `hevc-1080`) are rejected without case normalization, preventing one codec from splitting into two paths by spelling.
- 空 rendition 列表、单 rendition 调用、以及同一 codec 多个短边值的现有行为保持不变。
- Existing behavior for empty rendition lists, single-rendition calls, and multiple short-edge values within one codec remains unchanged.
- 打包中途失败时，暂存目录与已写入的部分产物必须整体清理，行为与现状一致。
- On mid-package failure, the staging directory and any written partial artifacts must be cleaned up entirely, as today.

## 5. API 与兼容性
## 5. API and compatibility

`MediaPlaylistPackager::package()` 增加必填参数 `string $videoCodec`，位置在 `$versionId` 之后、`$shortEdgePixels` 之前，与路径段顺序一致。
`MediaPlaylistPackager::package()` gains a required `string $videoCodec` parameter, positioned after `$versionId` and before `$shortEdgePixels` to mirror the path segment order.

`MediaPlaylistPackager::packageRenditions()` 的每个 rendition 项新增必填键 `videoCodec`，返回值中的 `playlists` 改为 `[videoCodec => [shortEdgePixels => playlistPath]]`。
Each rendition item of `MediaPlaylistPackager::packageRenditions()` gains a required `videoCodec` key, and the returned `playlists` becomes `[videoCodec => [shortEdgePixels => playlistPath]]`.

这是破坏性变更，不提供兼容层；仓库内 5 处调用点（4 处单元测试、1 处验收脚本）同步更新。
This is a breaking change with no compatibility layer; the 5 in-repository call sites (4 unit tests, 1 acceptance script) are updated in the same change.

对外发布时必须把该变更写入变更日志，并标注路径契约不兼容。
On any external release, this change must be recorded in the changelog and marked as a path-contract incompatibility.

支持范围不变：PHP `^8.0 || ^8.1 || ^8.2 || ^8.3 || ^8.4 || ^8.5`，FFmpeg 与播放器版本要求不变。
The supported range is unchanged: PHP `^8.0 || ^8.1 || ^8.2 || ^8.3 || ^8.4 || ^8.5`, with unchanged FFmpeg and player version requirements.

CTR-HMAC V2 记录字节格式、前导布局与 profile 名称 `phpffmpeg-ctr-hmac-v2` 均不变。
The CTR-HMAC V2 record byte format, preamble layout, and profile name `phpffmpeg-ctr-hmac-v2` are all unchanged.

## 6. 设计方案
## 6. Design

### 6.1 codec 段的位置
### 6.1 Position of the codec segment

codec 段放在 `keyId` 之后、`shortEdgePixels` 之前。
The codec segment is placed after `keyId` and before `shortEdgePixels`.

理由是三个运维动作的实际成本：按 codec 清理是前缀删除（一次操作），按分辨率清理需要枚举 codec（多次操作），而按发布版本清理两种排法都是前缀删除。
The rationale is the real cost of three operational actions: purging by codec is a single prefix delete, purging by resolution requires enumerating codecs, and purging by release version is a prefix delete under either arrangement.

在同一资产下，"某次发布只保留 H.264" 是比"只保留 1080p"更常见的需求。
Under one asset, "keep only H.264 for this release" is a more common need than "keep only 1080p".

被否决的替代方案：
Rejected alternatives:

| 方案<br>Option | 否决理由<br>Reason rejected |
| --- | --- |
| 放在 `shortEdgePixels` 之后<br>After `shortEdgePixels` | 按 codec 清理需要枚举所有分辨率<br>Purging by codec requires enumerating every resolution |
| 复用 `versionId`（如 `release-1-hevc`）<br>Reuse `versionId` (e.g. `release-1-hevc`) | 同一发布被拆成两个版本，回滚与清理语义错乱；且零代码改动会掩盖契约缺失<br>Splits one release into two versions, corrupting rollback and purge semantics; zero-code workaround hides the missing contract |
| 只改文件名，不改目录<br>Change only the filename, not the directory | 唯一性仍由 `shortEdgePixels` 决定，`packageRenditions()` 依旧拒绝<br>Uniqueness is still keyed by `shortEdgePixels`, so `packageRenditions()` still rejects |
| 把 codec 编进 `assetId`<br>Encode the codec into `assetId` | 违反 REQ-URI-2 对 `assetId` 是调用方标识的定义，并破坏单资产单密钥<br>Violates REQ-URI-2's definition of `assetId` as a caller identifier and breaks one-asset-one-key |

### 6.2 参数类型的选择
### 6.2 Choice of parameter type

打包器接受字符串并自行按白名单校验，不引入 `Workflow\Value\VideoCodec` 值对象。
The packager accepts a string and validates it against its own whitelist, without importing the `Workflow\Value\VideoCodec` value object.

`Encryption\CtrHmacV2` 目前不依赖 `Workflow` 命名空间，反向引用会形成加密层依赖编排层的分层倒置。
`Encryption\CtrHmacV2` currently has no dependency on the `Workflow` namespace, and a reverse reference would invert the layering so that encryption depends on orchestration.

编排层调用时传入 `$output->videoCodec()->value()`，保持单向依赖。
The orchestration layer passes `$output->videoCodec()->value()`, preserving a one-way dependency.

### 6.3 唯一性键与返回结构
### 6.3 Uniqueness key and return structure

唯一性检查在写入暂存目录之前完成，键为 `$videoCodec . '/' . $shortEdgePixels`。
The uniqueness check runs before writing the staging directory, keyed by `$videoCodec . '/' . $shortEdgePixels`.

暂存子目录与合并目标目录都使用同一复合键，避免同分辨率的两条 rendition 争用同一目录。
Both the staging subdirectory and the merge target directory use the same composite key, preventing two same-resolution renditions from contending for one directory.

返回的 `playlists` 采用嵌套结构，调用方可以按 codec 直接取到该 codec 的整条阶梯，不需要解析复合键。
The returned `playlists` is nested so callers can obtain a full ladder for one codec directly, without parsing a composite key.

### 6.4 与前导的关系（已知限制）
### 6.4 Relationship to the preamble (known limitation)

前导的 14 字节 HKDF context 是 `assetId(8) + keyId(2) + shortEdgePixels(2) + sequence(2)`，不含 codec。
The 14-byte HKDF context in the preamble is `assetId(8) + keyId(2) + shortEdgePixels(2) + sequence(2)`, without the codec.

因此 H.264 与 HEVC 在同一短边、同一序号上的对象具有相同的 context 字节；密钥不会重复，因为 salt 是每对象独立的 CSPRNG `contentId`。
Therefore H.264 and HEVC objects at the same short edge and sequence share identical context bytes; keys do not repeat because the salt is a per-object CSPRNG `contentId`.

理论后果是把一个 codec 的对象放到另一个 codec 的路径下时，认证与解密仍然通过，只在 MSE append 时失败。
The theoretical consequence is that placing an object of one codec under the other codec's path still passes authentication and decryption, failing only at MSE append time.

该风险由 REQ-URI-8 的签名覆盖完整对象 URI 来缓解：跨 codec 替换需要另一条合法签名的 URL。
This risk is mitigated by REQ-URI-8 requiring signatures over the complete object URI: cross-codec substitution needs another validly signed URL.

本 SDD 不修改前导；把 codec 写入保留字节属于字节格式变更，列入待决问题。
This SDD does not modify the preamble; writing the codec into the reserved bytes is a byte-format change and is listed under open questions.

## 7. 验收标准
## 7. Acceptance criteria

- [ ] 同一 `assetId`、`keyId`、`versionId` 下，`h264/720` 与 `hevc/720` 可在一次 `packageRenditions()` 调用中同时打包成功，对象路径不同。
- [ ] Under one `assetId`, `keyId`, and `versionId`, `h264/720` and `hevc/720` package successfully in one `packageRenditions()` call with distinct object paths.
- [ ] 返回的 `playlists` 包含全部输入 rendition，数量等于输入数量，且可按 codec 与短边值定位。
- [ ] The returned `playlists` contains every input rendition, with a count equal to the input count, addressable by codec and short-edge value.
- [ ] 重复的 `(videoCodec, shortEdgePixels)` 抛出 `InvalidArgumentException`，且不留下部分产物。
- [ ] A duplicate `(videoCodec, shortEdgePixels)` raises `InvalidArgumentException` and leaves no partial artifacts.
- [ ] 未知 codec 字面量（含大写与带分辨率后缀的写法）抛出 `InvalidArgumentException`。
- [ ] Unknown codec literals (including uppercase and resolution-suffixed forms) raise `InvalidArgumentException`.
- [ ] playlist 中的分片 URI 前缀符合 REQ-CODEC-1，且不含 `ctr`、`encrypted` 等标记。
- [ ] Segment URIs in the playlist match REQ-CODEC-1 and contain no `ctr` or `encrypted` markers.
- [ ] 更新断言后全量 PHPUnit 通过，播放器包无需改动且其测试全绿。
- [ ] The full PHPUnit suite passes after updating assertions, and the player package needs no changes while its tests stay green.
- [ ] 验收脚本产出的双 codec 产物可由现有播放器分别播放 H.264 与 HEVC 档位。
- [ ] Dual-codec artifacts from the acceptance script can be played at both the H.264 and HEVC levels by the existing player.

## 8. 验证计划
## 8. Verification plan

1. 单元测试：扩展 `tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php`，覆盖双 codec 共存、重复键、未知 codec 与路径断言。
1. Unit tests: extend `tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php` to cover dual-codec coexistence, duplicate keys, unknown codecs, and path assertions.
2. 全量回归：在 Docker 开发环境中执行 `vendor/bin/phpunit`。
2. Full regression: run `vendor/bin/phpunit` in the Docker development environment.
3. 验收脚本：扩展 `experiments/hls-ctr-v2-acceptance/package-fixtures.php`，用同一 `KeyMaterial` 打包 H.264 与 HEVC 阶梯并输出 master playlist。
3. Acceptance script: extend `experiments/hls-ctr-v2-acceptance/package-fixtures.php` to package H.264 and HEVC ladders with one `KeyMaterial` and emit a master playlist.
4. 播放验证：Docker Chromium 播放 H.264 档，macOS Chrome 播放 HEVC 档，确认路径与解密均正常。
4. Playback verification: play the H.264 level in Docker Chromium and the HEVC level in macOS Chrome, confirming paths and decryption.
5. 路径检查：核对对象 URI 前缀、`CODECS` 属性与文件名，确认两个 codec 的对象互不覆盖。
5. Path inspection: verify object URI prefixes, `CODECS` attributes, and filenames, confirming that objects of the two codecs never overwrite each other.

## 9. 风险与回滚
## 9. Risks and rollback

- 路径契约不兼容：变更前打包的对象 URL 全部失效；由于 V2 尚未用于生产媒体，影响限于实验产物。
- Path contract incompatibility: object URLs packaged before the change all become invalid; since V2 is not used for production media, the impact is limited to experimental artifacts.
- 清理脚本与 CDN 前缀规则按旧结构硬编码时会漏删或误删，需要同步更新。
- Cleanup scripts and CDN prefix rules hard-coded to the old layout may under- or over-delete and must be updated together.
- 调用方遗漏 `videoCodec` 会从"静默丢失一条档位"变为"启动即失败"，这是有意收紧。
- Callers omitting `videoCodec` move from "silently losing a ladder entry" to "failing at startup", which is intentional tightening.
- 回滚方式是回退对应提交并重新打包；不涉及数据迁移，也不需要回写已发布对象。
- Rollback is reverting the relevant commit and re-packaging; no data migration is involved and no published objects need rewriting.

## 10. 待决问题
## 10. Open questions

- [ ] 一输入多输出（多个 `HlsOutput`）的公开 API 与执行模型，需要独立 SDD；本 SDD 只提供其路径前提。
- [ ] The public API and execution model for one input with multiple `HlsOutput` values needs a separate SDD; this SDD only provides its path prerequisite.
- [ ] `-tag:v hvc1` 缺失是否随本变更一起修复，还是单独提交；由维护者决定。
- [ ] Whether the missing `-tag:v hvc1` is fixed alongside this change or in a separate commit; the maintainer decides.
- [ ] 是否把 codec 写入前导保留字节以完成对象身份绑定；该改动需要新版本字节格式。
- [ ] Whether to write the codec into the reserved preamble bytes for full object-identity binding; that change requires a new byte-format version.
- [ ] 音频轨道（多语言、多音频 codec）的唯一性维度是否复用同一路径段，或另设独立维度。
- [ ] Whether audio-track uniqueness (multiple languages, multiple audio codecs) reuses the same path segment or needs its own dimension.

## 11. 实施记录
## 11. Implementation notes

实施后补充实际完成情况、验证结果、偏差及相关提交链接。
To be completed after implementation with what was done, verification results, deviations, and related commit links.
