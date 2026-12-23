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

这不是可选优化。部分浏览器环境与设备不具备 HEVC 解码能力（实际支持以目标设备的 `MediaSource.isTypeSupported()` 和真实播放结果为准），因此 H.264 回退档必须存在；而 HEVC 可用于支持设备的高码率档带宽优化。
This is not an optional optimization. Some browsers and devices lack HEVC decoding (actual support must be verified via `MediaSource.isTypeSupported()` and real playback on the target device), so an H.264 fallback ladder must exist, while HEVC provides bandwidth savings on capable devices.

当前唯一可行的规避方式是让两条阶梯在分辨率上错开（例如 HEVC 从 1440p 起）。
The only viable workaround today is to stagger the two ladders by resolution (for example, HEVC starting at 1440p).

对于最高只有 1080p 的片源，这等于无法同时提供两种 codec。
For sources whose maximum resolution is 1080p, this means the two codecs cannot both be offered.

## 2. 目标与范围
## 2. Goals and scope

### 目标
### Goals

- G1：对象路径引入 codec 段，使相同短边像素值、不同 `videoCodec` 的档位可以共存；相同 `(videoCodec, shortEdgePixels)` 复合键必须拒绝。
- G1: Introduce a codec segment in the object path so different `videoCodec` renditions may share a short-edge value; identical `(videoCodec, shortEdgePixels)` composite keys must be rejected.
- G2：`packageRenditions()` 以 `(videoCodec, shortEdgePixels)` 为唯一性键，并保证返回值包含全部 rendition。
- G2: Make `packageRenditions()` use `(videoCodec, shortEdgePixels)` as its uniqueness key and guarantee that the return value contains every rendition.
- G3：不改变 CTR-HMAC V2 的记录字节格式与 40 字节前导布局；仅路径变化本身不要求播放器运行时代码或 Worker 解析路径。
- G3: Leave the CTR-HMAC V2 record byte format and 40-byte preamble layout unchanged; the path change alone requires no path parsing by player runtime code or the Worker.
- G4：未知或非法 codec 标识必须明确失败，不得推断或回退默认值。
- G4: An unknown or invalid codec identifier must fail explicitly; it must never be inferred or defaulted.

### 不在本次范围
### Out of scope

- 在前导保留字节中增加 codec 绑定；该改动触及冻结字节格式，需要独立的新版本。
- Adding codec binding to the reserved preamble bytes; that change touches the frozen byte format and requires a separate new version.
- 一输入多输出（多个 `HlsOutput`）的公开 API 设计，由独立 SDD 处理。
- The public one-input-multiple-output (multiple `HlsOutput`) API design, handled by a separate SDD.
- 通用 FFmpeg 及其他非 V2 输出的 `-tag:v hvc1` 行为不变；**V2 打包契约**（多文件 V2 与单文件 V2）内统一强制 `hvc1`、拒绝 `hev1`（详见 REQ-CODEC-9）。
- Changing `-tag:v hvc1` for general FFmpeg or other non-V2 outputs; **V2 packaging contracts** (both multi-file V2 and single-file V2) enforce `hvc1` and reject `hev1` (see REQ-CODEC-9).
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

- **REQ-CODEC-1：** 未签名对象路径格式改为 `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/{md5Prefix}-{sequence5}.m4s`（方案 A：优先按发布版本 `versionId` 前缀回滚与清理）；`videoCodec` 段位于 `versionId` 与 `shortEdgePixels` 之间。
- **REQ-CODEC-1:** The unsigned object path becomes `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/{md5Prefix}-{sequence5}.m4s` (Option A: release-first prefix for rollback and cleanup); the `videoCodec` segment sits between `versionId` and `shortEdgePixels`.

- **REQ-CODEC-2：** `videoCodec` 只接受白名单字面量 `h264` 与 `hevc`，小写，且不得包含算法状态或加密状态标记。
- **REQ-CODEC-2:** `videoCodec` accepts only the whitelisted literals `h264` and `hevc`, in lowercase, and must not contain algorithm-state or encryption-state markers.

- **REQ-CODEC-3：** rendition 的唯一性键是 `(videoCodec, shortEdgePixels)`；同一键重复出现时必须抛出 `InvalidArgumentException`，异常消息包含 codec 与短边像素值。
- **REQ-CODEC-3:** The rendition uniqueness key is `(videoCodec, shortEdgePixels)`; a duplicate key must raise `InvalidArgumentException` with both the codec and the short-edge pixel value in the message.

- **REQ-CODEC-4：** `packageRenditions()` 的返回值必须包含全部输入 rendition 的 playlist 路径，按 codec 分组，任何 rendition 不得被覆盖或丢弃。
- **REQ-CODEC-4:** The `packageRenditions()` return value must include the playlist path of every input rendition, grouped by codec, and no rendition may be overwritten or dropped.

- **REQ-CODEC-5：** `md5Prefix` 的哈希输入保持 `{assetIdDecimal}-{shortEdgePixels}-{sequence}`，不含 codec；跨 codec 的文件名允许相同，由 codec 路径段区分。
- **REQ-CODEC-5:** The `md5Prefix` hash input remains `{assetIdDecimal}-{shortEdgePixels}-{sequence}` without the codec; identical filenames across codecs are allowed and distinguished by the codec path segment.

- **REQ-CODEC-6：** 仅路径变化不要求播放器运行时代码或 Worker 解析对象路径。
- **REQ-CODEC-6:** The path change alone does not require player runtime code or the Worker to parse object paths.

- **REQ-CODEC-7：** 打包器不得从文件名、playlist 内容或 `md5Prefix` 推断 codec；未显式提供时立即失败。
- **REQ-CODEC-7:** The packager must not infer the codec from filenames, playlist contents, or `md5Prefix`; it fails immediately when the codec is not supplied explicitly.

- **REQ-CODEC-8：** 打包输出目录布局改为 `renditions/{videoCodec}/{shortEdgePixels}/`，同一 codec 的不同短边值互不覆盖。
- **REQ-CODEC-8:** The package output layout becomes `renditions/{videoCodec}/{shortEdgePixels}/`, so distinct short-edge values within one codec never overwrite each other.

- **REQ-CODEC-9（V2 双布局 `init` 封装校验矩阵 — C7、C12）：** 多文件 V2 与单文件 V2 共用媒体封装校验规则，首版**仅接受 `h264 → avc1` 与 `hevc → hvc1`**，明确拒绝 `avc3`、`hev1`、未知类型及双向声明不匹配。必须存在**唯一可识别的视频轨**，首版拒绝无视频轨、多个视频轨及多个视频 sample description（不影响独立音频轨）。校验必须解析真实 MP4 视频轨 `stsd` sample entry（不以文件名、任意字节文本或 master 声明代替；不推断、不静默改写标签）。三层分工：(1) 转码层生成合规媒体；(2) 打包层校验真实 `init` 视频轨 sample entry 与显式 `videoCodec` 一致性；(3) master 生成层核对完整 `CODECS`。该约束仅限 V2 打包契约，不缩小通用 `HevcCodecStringResolver`，也不扩大至通用 FFmpeg 及其他非 V2 输出。
- **REQ-CODEC-9 (V2 dual-layout `init` container validation matrix — C7, C12):** Multi-file V2 and single-file V2 share container validation rules, accepting **only `h264 → avc1` and `hevc → hvc1`** initially and rejecting `avc3`, `hev1`, unknown types, and mismatches in either direction. Exactly **one recognizable video track** is required; zero video tracks, multiple video tracks, and multiple video sample descriptions are rejected initially (independent audio tracks are unaffected). Validation must inspect the actual MP4 video-track `stsd` sample entry (never filenames, arbitrary byte strings, or master declarations; no inference or silent rewriting). Three-layer ownership: (1) transcoder emits compliant media; (2) packager validates `init` video-track sample entry against explicit `videoCodec`; (3) master generator checks full `CODECS`. Scoped strictly to V2 packaging contracts; do not narrow the general `HevcCodecStringResolver` or affect non-V2 outputs.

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

`MediaPlaylistPackager::package()` 增加必填参数 `string $videoCodec`（建议位于 `$versionId` 之后、`$shortEdgePixels` 之前，与方案 A 路径段顺序一致）。本 SDD 迁移完成后作为[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) 的统一兼容性基线；多文件仍为默认布局。
`MediaPlaylistPackager::package()` gains a required `string $videoCodec` parameter (positioned after `$versionId` and before `$shortEdgePixels` to match Option A's path segment order). Once migrated, this contract serves as the compatibility baseline for the [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md); multi-file remains the default layout.

`MediaPlaylistPackager::packageRenditions()` 的每个 rendition 项新增必填键 `videoCodec`，返回值中的 `playlists` 改为 `[videoCodec => [shortEdgePixels => playlistPath]]`。
Each rendition item of `MediaPlaylistPackager::packageRenditions()` gains a required `videoCodec` key, and the returned `playlists` becomes `[videoCodec => [shortEdgePixels => playlistPath]]`.

这是破坏性变更，不提供兼容层；仓库内调用点（`tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php` 5 处、`experiments/hls-ctr-v2-acceptance/package-fixtures.php` 2 处，以及打包器内部调用）同步更新。
This is a breaking change with no compatibility layer; all in-repository call sites (`tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php` 5 calls, `experiments/hls-ctr-v2-acceptance/package-fixtures.php` 2 calls, plus the internal packager call) are updated in the same change.

对外发布时必须把该变更写入变更日志，并标注路径契约不兼容。
On any external release, this change must be recorded in the changelog and marked as a path-contract incompatibility.

支持范围不变：PHP `^8.0 || ^8.1 || ^8.2 || ^8.3 || ^8.4 || ^8.5`，FFmpeg 与播放器版本要求不变。
The supported range is unchanged: PHP `^8.0 || ^8.1 || ^8.2 || ^8.3 || ^8.4 || ^8.5`, with unchanged FFmpeg and player version requirements.

CTR-HMAC V2 记录字节格式、前导布局与 profile 名称 `phpffmpeg-ctr-hmac-v2` 均不变。
The CTR-HMAC V2 record byte format, preamble layout, and profile name `phpffmpeg-ctr-hmac-v2` are all unchanged.

## 6. 设计方案
## 6. Design

### 6.1 路径段顺序（方案 A：`versionId` 在前）
### 6.1 Path segment order (Option A: `versionId` first)

统一采用 `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/`，与[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) 对齐。
Standardize on `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/`, aligned with the [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md).

按发布版本回滚、清理整次发布的全部 codec 与短边时，只需按 `{versionId}/` 单一前缀定位对象集合（注意：单一前缀可定位集合，但不保证一次请求完成物理删除）。
When rolling back or purging every codec and short edge of a release, a single `{versionId}/` prefix locates the entire object set (note: a prefix identifies a set but does not guarantee single-request deletion).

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

理论后果是若发生发布内容与路径声明不一致且未被打包校验拦截，跨 codec 对象可能通过认证与解密；该问题应由打包层内容一致性校验与 URI 签名共同防护，不能假设所有 MSE 实现均会拒绝不匹配内容。
If published content mismatches its path declaration and escapes packager validation, a cross-codec object could still pass authentication and decryption. Prevent this with packager consistency checks and URI signing rather than assuming every MSE implementation rejects mismatched content.

该风险由 REQ-URI-8 的签名覆盖完整对象 URI 来缓解：跨 codec 替换需要另一条合法签名的 URL。
This risk is mitigated by REQ-URI-8 requiring signatures over the complete object URI: cross-codec substitution needs another validly signed URL.

本 SDD 不修改前导；把 codec 写入保留字节属于字节格式变更，列入待决问题。
This SDD does not modify the preamble; writing the codec into the reserved bytes is a byte-format change and is listed under open questions.

## 7. 验收标准
## 7. Acceptance criteria

- [ ] 同一 `assetId`、`keyId`、`versionId` 下，`h264/720` 与 `hevc/720` 可在一次 `packageRenditions()` 调用中同时打包成功，对象路径不同。
- [ ] Under one `assetId`, `keyId`, and `versionId`, `h264/720` and `hevc/720` package successfully in one `packageRenditions()` call with distinct object paths.
- [ ] 返回的 `playlists` 包含全部输入 rendition；以 `h264/360`、`h264/720`、`hevc/720` 为例，返回 **2 个 codec 分组、3 个叶子**，逐项核对键、playlist 文件和引用对象。
- [ ] The returned `playlists` contains every input rendition; for `h264/360`, `h264/720`, and `hevc/720`, it returns **2 codec groups and 3 leaves**, verifying each key, playlist file, and referenced object.

- [ ] 复合键预检优先于创建暂存目录与读取媒体：尾部重复键在创建暂存目录前抛含 `h264`/`720` 的 `InvalidArgumentException`（零写入）；首项缺失 + 末项键重复仍先报重复键。
- [ ] Composite-key preflight precedes staging creation and media reads: a trailing duplicate throws `InvalidArgumentException` naming `h264`/`720` before staging is created (zero writes); a missing first source combined with a trailing duplicate still reports the duplicate first.

- [ ] 混合 master 验收（C9）：固定 `assetId=42`、`keyId=7`、`versionId=release-1` 同批打包 H.264（360/720/1080）与 HEVC（720/1080），单一 master 含 5 条变体且分别解析到正确清单与对象；支持 HEVC 的环境可分别选播两种 720 档，不支持时验证 H.264 回退。
- [ ] Mixed-master acceptance (C9): Under `assetId=42`, `keyId=7`, and `versionId=release-1`, one batch packages H.264 (360/720/1080) and HEVC (720/1080) into one master with 5 variants resolving to their own playlists and objects; HEVC-capable environments play both 720 variants separately, and others fall back to H.264.

- [ ] 多文件 V2 与单文件 V2 均按矩阵校验 `init` 视频轨 `stsd` sample entry（接受 `h264 → avc1`、`hevc → hvc1`；拒绝 `avc3`、`hev1`、未知类型、双向错配、截断、无视频轨、多视频轨与多视频 sample description，允许独立音频轨；REQ-CODEC-9、C11、C12）。
- [ ] Both multi-file V2 and single-file V2 validate the `init` video-track `stsd` sample entry per matrix (accepting `h264 → avc1` and `hevc → hvc1`; rejecting `avc3`, `hev1`, unknown types, mismatches in either direction, truncation, zero/multiple video tracks, and multiple video sample descriptions while allowing independent audio tracks; REQ-CODEC-9, C11, C12).
- [ ] 重复的 `(videoCodec, shortEdgePixels)` 抛出 `InvalidArgumentException`，且不留下部分产物。
- [ ] A duplicate `(videoCodec, shortEdgePixels)` raises `InvalidArgumentException` and leaves no partial artifacts.
- [ ] 未知 codec 字面量（含大写与带分辨率后缀的写法）抛出 `InvalidArgumentException`。
- [ ] Unknown codec literals (including uppercase and resolution-suffixed forms) raise `InvalidArgumentException`.
- [ ] playlist 中的分片 URI 前缀符合 REQ-CODEC-1，且不含 `ctr`、`encrypted` 等标记。
- [ ] Segment URIs in the playlist match REQ-CODEC-1 and contain no `ctr` or `encrypted` markers.
- [ ] 更新断言后全量 PHPUnit 通过；仅路径变化不要求播放器运行时代码或 Worker 解析路径（验收脚本与 `v2-browser.mjs` 须按混合 master 与新路径同步更新）。
- [ ] The full PHPUnit suite passes after updating assertions; the path change alone requires no path parsing by player runtime code or the Worker (the fixture script and `v2-browser.mjs` must be updated for the mixed master and new paths).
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

- 路径契约不兼容：新打包路径与旧路径不同；旧 URL 是否继续可用取决于旧对象保留期限、路由和签名有效期，路径规范变更不会自动撤销已发布 URL。
- Path contract incompatibility: newly packaged paths differ from legacy ones; whether old URLs stay reachable depends on object retention, routing, and signature lifetime, and renaming does not automatically revoke published URLs.
- 清理脚本与 CDN 前缀规则按旧结构硬编码时会漏删或误删，需要同步更新。
- Cleanup scripts and CDN prefix rules hard-coded to the old layout may under- or over-delete and must be updated together.
- 既有 `packageRenditions()` 已按短边拒绝重复项且旧 API 无必填 codec；“静默丢失”仅是绕过去重并继续使用一维映射时的假设后果，并非当前正常调用结果。迁移后旧签名调用、缺少 `videoCodec` 数组键与重复复合键均会明确失败。
- The legacy `packageRenditions()` already rejects duplicate short edges and has no required codec; silent loss is a hypothetical consequence of bypassing deduplication while retaining the flat map, not normal current behavior. After migration, old-signature calls, missing `videoCodec` keys, and duplicate composite keys all fail explicitly.
- 回滚方式是回退对应提交并重新打包；不涉及数据迁移，也不需要回写已发布对象。
- Rollback is reverting the relevant commit and re-packaging; no data migration is involved and no published objects need rewriting.

## 10. 待决问题
## 10. Open questions

- [ ] 一输入多输出（多个 `HlsOutput`）的公开 API 与执行模型，需要独立 SDD；本 SDD 只提供其路径前提。
- [ ] The public API and execution model for one input with multiple `HlsOutput` values needs a separate SDD; this SDD only provides its path prerequisite.
- [x] **V2 双布局 `hvc1` 约束（已拍板：C7）**：多文件 V2 与单文件 V2 统一强制 `hvc1`、拒绝 `hev1`；标签生成修复作为独立前置项，不扩大至通用 FFmpeg 及其他非 V2 输出。
- [x] **V2 `hvc1` policy for both layouts (Decided: C7):** Both multi-file V2 and single-file V2 enforce `hvc1` and reject `hev1`; tag generation is a separate prerequisite and does not extend to general FFmpeg or non-V2 outputs.
- [ ] 是否把 codec 写入前导保留字节以完成对象身份绑定；该改动需要新版本字节格式。
- [ ] Whether to write the codec into the reserved preamble bytes for full object-identity binding; that change requires a new byte-format version.
- [ ] 音频轨道（多语言、多音频 codec）的唯一性维度是否复用同一路径段，或另设独立维度。
- [ ] Whether audio-track uniqueness (multiple languages, multiple audio codecs) reuses the same path segment or needs its own dimension.

- [x] **V2 AVC / HEVC sample entry 校验矩阵（已拍板：C12）**：首版仅接受 `h264 → avc1`、`hevc → hvc1`，拒绝 `avc3`、`hev1`、未知类型、双向错配、无/多视频轨及多视频 sample description（允许独立音频轨）。
- [x] **V2 AVC / HEVC sample entry matrix (Decided: C12):** Initially accept only `h264 → avc1` and `hevc → hvc1`; reject `avc3`, `hev1`, unknown types, mismatches in either direction, zero/multiple video tracks, and multiple video sample descriptions (independent audio tracks allowed).

## 11. 实施记录
## 11. Implementation notes

**当前状态（严格区分三态）：**
**Current status (three distinct states):**
- **设计已确认**：全部决策（含方案 A、`videoCodec`、复合键、`C7`、`C12`）已写入正文并完成四轮复核收口。
- **Design confirmed:** All decisions (Option A, `videoCodec`, composite keys, `C7`, and `C12`) are incorporated into the body after four review rounds.
- **代码已实现**：**阶段 1 已完成**（新增 `InitVideoCodecValidator.php`，迁移 `MediaPlaylistPackager::package()` / `packageRenditions()` 至版本优先路径与复合键前置预检，同步迁移 `CtrHmacV2Test.php` 与 `experiments/hls-ctr-v2-acceptance/package-fixtures.php`；未改动 Workflow 或播放器运行时代码）。
- **Implemented in code:** **Phase 1 complete** (added `InitVideoCodecValidator.php`, migrated `MediaPlaylistPackager::package()` / `packageRenditions()` to version-first paths and upfront composite-key preflight, and migrated `CtrHmacV2Test.php` and `experiments/hls-ctr-v2-acceptance/package-fixtures.php`; Workflow and player runtime untouched).
- **测试已通过**：**部分通过**——宿主 PHP `8.5.13` + PHPUnit `11.5.57`（借用工作区 `netflix/vendor/bin/phpunit` 与临时 PSR-4 bootstrap，因 `PHP-FFMpeg/vendor/` 未在宿主安装）执行 `CtrHmacV2Test.php`：**`OK (7 tests, 58 assertions)`**，无弃用或警告。`PHP-FFMpeg` 独立 Docker 全量 PHPUnit、混合 master 浏览器与 RustFS 验收**尚未执行**。
- **Tests passed:** **Partial** — `CtrHmacV2Test.php` passed on host PHP `8.5.13` + PHPUnit `11.5.57` (using workspace `netflix/vendor/bin/phpunit` with a temporary PSR-4 bootstrap because `PHP-FFMpeg/vendor/` is not installed on host): **`OK (7 tests, 58 assertions)`**, zero deprecations or warnings. The standalone `PHP-FFMpeg` Docker full PHPUnit suite, mixed-master browser playback, and RustFS acceptance have **not yet been run**.

## 12. 联合复评意见（2026-12-20，待维护者处理）
## 12. Joint review (2026-12-20, pending maintainer response)

建议保留显式 codec、复合唯一键与嵌套返回结构。以下为与[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md)联合静态评审的意见，尚未批准，也不代表已通过运行验收。
Keep the explicit codec, composite uniqueness key, and nested result. These static review comments cover both this document and the [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md); they are pending approval and do not constitute runtime acceptance.

### 12.1 实施前统一契约
### 12.1 Contracts to align before implementation

- [x] **C1 · P0 · 兼容性基线（§5）** — 已合入正文（先完成 codec 契约迁移，作为单文件 SDD 基线，多文件保持默认）。
- [x] **C1 · P0 · Compatibility baseline (§5)** — Incorporated into body (codec contract migrates first as the single-file baseline; multi-file remains default).

- [x] **C2 · P1 · 路径顺序（§3、§6.1）** — 已合入正文（两份 SDD 统一采用方案 A：`/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/`）。
- [x] **C2 · P1 · Path order (§3, §6.1)** — Incorporated into body (both SDDs adopt Option A: `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/`).

- [x] **C3 · P1 · HEVC 责任边界（§2、§10）** — 已与单文件 SDD REQ-1a 统一为三层分工（转码层产出 `hvc1`、打包器校验 `init` sample entry、master 生成方核对完整 `CODECS`）。
- [x] **C3 · P1 · HEVC ownership (§2, §10)** — Aligned with single-file SDD REQ-1a three-layer ownership (transcoder emits `hvc1`, packager validates `init` sample entry, master generator checks full `CODECS`).

### 12.2 修订与验收清单
### 12.2 Revision and acceptance checklist

- [x] **C4 · P1 · 唯一性（G1、REQ-CODEC-3、§7）** — 测试覆盖 `h264/360`、`h264/720`、`hevc/720` 及末尾重复键零写入。
- [x] **C4 · P1 · Uniqueness (G1, REQ-CODEC-3, §7)** — Tests cover `h264/360`, `h264/720`, `hevc/720`, and trailing duplicate zero-write.

- [x] **C5 · P1 · 迁移清单（§5、§7、§8）** — 已修正 §5 调用点清单（5 处测试 + 2 处验收脚本 + 打包器内部调用），验收改用单一资产/密钥/发布版本与混合 master。
- [x] **C5 · P1 · Migration inventory (§5, §7, §8)** — Updated §5 call-site inventory (5 test calls + 2 fixture calls + internal packager call); acceptance uses one asset/key/release with a mixed master.

- [x] **C6 · P2 · 事实边界（§1、§6.4、§9）** — 已记录：浏览器能力以实际设备 `MediaSource.isTypeSupported()` 为准；路径规范变更不会自动撤销已发布旧 URL。
- [x] **C6 · P2 · Scope of claims (§1, §6.4, §9)** — Noted: browser capability depends on device `MediaSource.isTypeSupported()`; a new path convention does not automatically revoke published URLs.

## 13. 第三轮复核：上一轮落实情况与源码差距（2026-12-20）
## 13. Third review: follow-up status and implementation gaps (2026-12-20)

复核基线：当前工作区的两份 `Review` 文档，源码 `a9b6745`。保留第 12 节原始勾选记录。下文的“已落实”仅指正文已有一致、可执行的要求；“部分落实”表示仍有矛盾或缺失。测试计划、已有测试和实际通过是三种不同状态。
Baseline: both working-tree SDDs in `Review`, with source at `a9b6745`. The original §12 checkmarks are preserved. “Incorporated” below means the normative text gives consistent, actionable requirements; “partial” means contradictions or omissions remain. Planned tests, existing tests, and passing results are distinct states.

**结论：** 保留方案 A、显式 codec 和复合键。C1、C2 已落实；C3、C4、C5 部分落实；C6 仍只在复评记录中更正。建议先修正文义，再按 codec 契约迁移、单文件扩展的顺序实施。高码率播放限制另见[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) §13.2，影响两种布局。
**Conclusion:** Retain Option A, explicit codecs, and composite keys. C1 and C2 are incorporated; C3, C4, and C5 are partial; C6 is corrected only in the review record. Reconcile the text first, migrate the codec contract, then add single-file support. The high-bitrate playback limit in §13.2 of the [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) affects both layouts.

### 13.1 逐项核对 C1 至 C6
### 13.1 Verification of C1 through C6

**C1 · 已落实到设计，尚未迁移调用方（§5）。** 两份 SDD 都以 codec 迁移后的接口为基线。“多文件仍为默认”只承诺布局，不承诺旧 PHP 签名和一维返回结构继续可用。当前 [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 的 `package()` 仍为 5 个参数，`packageRenditions()` 仍以短边为键。发布说明应同时列出新增必填参数、数组必填键、嵌套读取示例和路径变化。
**C1 · Incorporated in design; callers not migrated (§5).** Both SDDs take the post-migration codec API as their baseline. “Multi-file remains the default” applies to layout only, not the old PHP signature or flat return map. In the current [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php), `package()` still takes five arguments and `packageRenditions()` still keys by short edge. Release notes should cover the new required argument, required array key, nested lookup example, and path change.

**C2 · 已落实到设计，尚未改写路径（REQ-CODEC-1、§6.1）。** 两种布局共享 `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/`，区别在末级文件名。现有 `package()` 的 `$prefix` 仍为 `{keyId}/{shortEdgePixels}/{versionId}/`。验收应分别核对磁盘相对路径、清单中的根相对 URI、签名后请求的 pathname；不能只检查两个文件名是否不同，跨 codec 同名是允许的。
**C2 · Incorporated in design; path generation unchanged (REQ-CODEC-1, §6.1).** Both layouts share `/media/{assetIdHex}/{keyId}/{versionId}/{videoCodec}/{shortEdgePixels}/` and differ in the leaf filename. The current `package()` still ends `$prefix` with `{keyId}/{shortEdgePixels}/{versionId}/`. Verify the relative disk path, root-relative playlist URI, and signed request pathname separately. Different filenames are not required across codecs.

**C3 · 部分落实（§2、§10、§12 与单文件 REQ-1a）。** 单文件正文已明确三层分工；本文 §2 将 `-tag:v hvc1` 修复排除在外，§10 仍待决定是否一并修复，§12 却声明已统一。现有 [HevcCodecStringResolver](../../src/FFMpeg/Format/Hls/Workflow/HevcCodecStringResolver.php) 接受 `hev1` 和 `hvc1`，不能据此证明输出满足单文件要求。需区分“由哪个任务生成标签”和“在哪种布局下必须拒绝不合规输入”。
**C3 · Partial (§2, §10, §12 versus single-file REQ-1a).** The single-file body assigns three responsibilities. Here §2 excludes the `-tag:v hvc1` fix, §10 leaves its inclusion open, and §12 claims alignment. The existing [HevcCodecStringResolver](../../src/FFMpeg/Format/Hls/Workflow/HevcCodecStringResolver.php) accepts both `hev1` and `hvc1`, so its success does not establish single-file compliance. Distinguish the task that produces the tag from the layouts that must reject nonconforming inputs.

**C4 · 部分落实（G1、REQ-CODEC-3、§6.3、§7）。** G1 仍写成“相同组合不再冲突”，与重复键必须拒绝相反。§7 的“数量等于输入数量”没有区分分组数和叶子数。§12 声称已覆盖末尾重复键零写入，但 [CtrHmacV2Test](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 仍断言 `$multi['playlists'][360]` 和 `[720]`，现有打包器在循环内逐档检查并立即写入。失败后清理干净不能证明从未写入。
**C4 · Partial (G1, REQ-CODEC-3, §6.3, §7).** G1 still allows identical combinations, contrary to duplicate rejection. The count in §7 does not distinguish groups from leaves. §12 claims zero writes for a trailing duplicate, but [CtrHmacV2Test](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) still asserts `$multi['playlists'][360]` and `[720]`, and the packager checks and writes one rendition at a time. Cleanup after failure does not prove that no writes occurred.

**C5 · 部分落实（§5、§7、§8）。** §5 已列出 5 处 PHP 测试调用、2 处验收脚本调用和打包器内部调用。§7 仍要求“播放器包无需改动”，应限定为“仅路径变化不要求播放器运行时代码或 Worker 解析路径”。[打包脚本](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) 仍将 HEVC 单独发布；[浏览器验收服务](../../player/test/v2-browser.mjs) 仍按不同资产选择目录、读取旧 `renditions/{edge}` 路径并分别提供两个 master。分别播放成功无法证明同一发布能同时保留两档。
**C5 · Partial (§5, §7, §8).** §5 now lists five PHP test calls, two fixture calls, and the internal packager call. Narrow “no changes to the player package” in §7 to “the path change alone requires no path parsing by player runtime code or the Worker.” The [fixture script](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) still publishes HEVC separately. The [browser acceptance server](../../player/test/v2-browser.mjs) still selects directories by asset, reads the old `renditions/{edge}` path, and serves separate masters. Independent playback cannot establish coexistence in one release.

**C6 · 正文未落实（§1、§6.4、§9）。** §1 仍按平台断言没有 HEVC 能力，§6.4 仍断言不匹配只会在 MSE append 时失败，§9 仍称旧 URL 全部失效。请分别描述运行时能力探测与实际播放结果、发布内容与声明的一致性检查、旧对象和路由保留期限。不能由 URI 授权推导媒体一定可解码，也不能由改名推导旧 URL 立即失效。
**C6 · Not incorporated in the body (§1, §6.4, §9).** §1 still rules out HEVC by platform, §6.4 still predicts failure only at MSE append, and §9 still declares all old URLs invalid. Document runtime capability probes and actual playback, consistency checks between published content and declarations, and retention of legacy objects and routes separately. URI authorization does not establish decodability, and renaming does not immediately invalidate old URLs.

### 13.2 建议修订与可核验的关闭条件
### 13.2 Suggested revisions and verifiable closure criteria

- [ ] **C7 · P1 · 固定 HEVC 前置条件。** 建议标签生成修复独立提交，列为单文件 HEVC 验收前置项。转码方输出 `hvc1`，打包方检查真实视频轨 sample entry，master 生成方核对完整 `CODECS`。明确多文件是否也强制执行；分别记录合规输入、`hev1` 输入和 master 声明不一致的预期结果及责任方。
- [ ] **C7 · P1 · Set the HEVC prerequisite.** Deliver tag generation separately and make it a prerequisite for single-file HEVC acceptance. The transcoder emits `hvc1`, the packager inspects the actual video track sample entry, and the master generator checks the complete `CODECS` value. State whether multi-file also enforces this policy. Record expected results and owners for conforming input, `hev1`, and a mismatched master declaration.

- [ ] **C8 · P1 · 修正 G1 并验证预检顺序。** G1 建议改为“相同短边、不同 codec 可共存；相同复合键必须拒绝”。输入 `h264/360`、`h264/720`、`hevc/720`，应返回 2 组、3 个叶子；逐项核对键、playlist 文件和引用对象。尾部追加第二个 `h264/720`，应在创建暂存目录前抛出含 `h264` 与 `720` 的 `InvalidArgumentException`。另用“首项文件缺失、末项键重复”验证复合键预检优先于读取媒体，并单独验证中途失败清理。
- [ ] **C8 · P1 · Correct G1 and test preflight order.** Use “different codecs may share a short edge; identical composite keys must be rejected.” For `h264/360`, `h264/720`, and `hevc/720`, expect two groups and three leaves; verify each key, playlist file, and referenced object. Append a second `h264/720` and expect `InvalidArgumentException` naming `h264` and `720` before staging directory creation. Combine a missing first source with a trailing duplicate to check that key preflight precedes media reads, and test mid-package cleanup separately.

- [ ] **C9 · P1 · 混合 master 验收。** 固定 `assetId=42`、`keyId=7`、`versionId=release-1`，同一批次打包 H.264 的 360/720/1080 和 HEVC 的 720/1080。验证一个 master 有 5 条变体且每条能解析到正确的清单和对象。支持 HEVC 的环境分别选播两种 720 档；不支持时验证 H.264 回退。记录实际选中 codec、分辨率、播放结果和测试环境，不能用能力探测代替播放成功。
- [ ] **C9 · P1 · Mixed-master acceptance.** Use `assetId=42`, `keyId=7`, and `versionId=release-1` in one batch with H.264 at 360/720/1080 and HEVC at 720/1080. Verify one master contains five variants, each resolving to its own playlist and objects. On HEVC-capable devices play both 720 variants individually; otherwise verify H.264 fallback. Record the selected codec, resolution, playback result, and environment. A capability probe alone is not a playback pass.

- [ ] **C10 · P2 · 同步正文与证据。** 修正 §1、§6.4、§7、§9 的绝对表述。将 §12 中尚未实现的“测试已覆盖”改为“已纳入验证计划”，实际执行后再在 §11 填入提交、命令、结果及未覆盖环境。本轮仅静态核对本篇相关源码，未执行 PHPUnit、混合 master 浏览器或 RustFS 验收。
- [ ] **C10 · P2 · Reconcile claims and evidence.** Correct absolute statements in §1, §6.4, §7, and §9. Change unimplemented coverage claims in §12 to “included in the verification plan,” then record commits, commands, outcomes, and untested environments in §11 after execution. This review statically checked the source relevant to this SDD; PHPUnit, mixed-master browser playback, and RustFS acceptance were not run.

## 14. 第四轮复核：源码迁移与测试缺口（2026-12-20）
## 14. Fourth review: source migration and test gaps (2026-12-20)

复核基线为当前 `Review` 正文和源码 `a9b6745`。C1 至 C10 的主要设计要求已写入正文，尤其是 G1、REQ-CODEC-9、§7 的叶子计数、零写入预检和混合 master。以下为实施前静态核对结果，尚未修改源码或执行验收。C7 的双布局 HEVC 决策已确认；下文的 AVC 支持范围仍是建议。
This review compares the current `Review` text with source at `a9b6745`. The main design requirements of C1 through C10 now appear in the body, notably G1, REQ-CODEC-9, and the leaf counts, zero-write preflight, and mixed master in §7. The findings below are from static inspection before implementation; no source changes or acceptance runs were made. C7 is settled for HEVC in both layouts; the AVC scope below remains a proposal.

### 14.1 C11 · P1 · 现有 init 测试数据无法验证真实视频轨
### 14.1 C11 · P1 · Current init fixtures cannot exercise real video tracks

**源码与影响。** [CtrHmacV2Test.php](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 的 `testMediaPlaylistPackagingRewritesUrisAndPreservesClearInitializationMap()` 将 `clear-init` 和 `clear-init-360` 写入 `init.mp4`（第 68、87 行），第 81 行还直接断言字符串相等。`testMediaSequenceFilenameBoundariesAndOverflow()` 第 111 行写入 `init`。这些字节没有 MP4 视频轨或 sample entry。现有 [MediaPlaylistPackager::package()](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 直接复制 MAP 文件；实施 REQ-CODEC-9 后，仅补 `videoCodec` 参数会让成功用例在路径、序号及发布断言之前失败。
**Source and impact.** In [CtrHmacV2Test.php](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php), `testMediaPlaylistPackagingRewritesUrisAndPreservesClearInitializationMap()` writes `clear-init` and `clear-init-360` to `init.mp4` (lines 68 and 87) and asserts literal equality at line 81. `testMediaSequenceFilenameBoundariesAndOverflow()` writes `init` at line 111. None contains an MP4 video track or sample entry. The existing [MediaPlaylistPackager::package()](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) copies the MAP file directly. Once REQ-CODEC-9 is enforced, merely adding `videoCodec` would stop positive cases before their path, sequence, and publication assertions.

**错误优先级。** 同一边界测试第 121 行构造的 `65536` 源清单还缺少 `EXT-X-MAP`，但预期 `OutOfRangeException`。若先验证 MAP，测试会因另一个错误退出。序号溢出用例应提供合法 MAP、可解析 init 及匹配的 codec；另测缺失 MAP。与此不同，§7 的“首项缺失、末项重复”刻意包含两项错误，须保留以验证批次复合键预检优先。
**Error precedence.** The `65536` playlist at line 121 of the boundary test also lacks `EXT-X-MAP`, yet expects `OutOfRangeException`. Checking MAP first would stop the test for a different reason. Supply a valid MAP, parseable init, and matching codec for the overflow case, and test a missing MAP separately. In contrast, the §7 case with a missing first input and trailing duplicate deliberately combines two errors to demonstrate batch key preflight priority.

- [ ] **C11 关闭条件：** 为单档和多档测试共用小型、真实或结构合规的 AVC、HEVC init 样本，记录来源或生成步骤。多文件对比源与输出 init 的完整字节，单文件对比还原后的 init。保留多文件序号 `17`、`65535` 成功及 `65536` 溢出断言；分别验证截断、缺少视频轨、缺少 sample entry、`hev1`、声明与实际轨道不符时的预期错误及暂存清理。不得为伪样本增加生产代码例外。
- [ ] **C11 closure:** Share small real or structurally valid AVC and HEVC init fixtures across single- and multi-rendition tests, documenting their source or generation. Compare the entire source init with the copied multi-file init and the recovered single-file init. Retain multi-file success at sequences `17` and `65535` and overflow at `65536`. Separately verify expected errors and staging cleanup for truncation, missing video tracks, missing sample entries, `hev1`, and declaration mismatches. Do not introduce production exceptions for dummy fixtures.

### 14.2 C12 · P1 · 明确 AVC sample entry 的支持范围
### 14.2 C12 · P1 · Define supported AVC sample entries

**待确认的输入契约。** REQ-CODEC-2 的 `h264`、`hevc` 是调用参数和路径值，REQ-CODEC-9 校验的是 init 中视频轨的实际封装类型。后者只明确了 HEVC 的 `hvc1` 和 `hev1`。建议先核对现有生产方是否输出 `avc3`；若无兼容需求，首版仅接受 `h264 → avc1` 与 `hevc → hvc1`。如需支持 `avc3`，应显式列入支持矩阵并补真实播放用例。这里限定的是 V2 输入范围，不是判定 `avc3` 本身无效。
**Input contract to confirm.** The `h264` and `hevc` values in REQ-CODEC-2 are API and path identifiers. REQ-CODEC-9 checks the actual video sample entry in init and currently specifies only `hvc1` and `hev1` for HEVC. Check whether existing producers emit `avc3`. If compatibility is unnecessary, initially accept only `h264 → avc1` and `hevc → hvc1`. If `avc3` is needed, list it explicitly and add real playback coverage. This defines the V2 input scope, not the validity of `avc3` itself.

- [ ] **C12 关闭条件：** 在 REQ-CODEC-9 和 §7 同步列出两种布局的接受与拒绝矩阵，包括 `avc3`、未知类型和双向错配。按视频轨的 sample description 检查实际类型，不以文件名、任意字节中的标签文本或 master 声明代替。明确无视频轨、多个视频轨或多个描述时的处理。现有 [HevcCodecStringResolver](../../src/FFMpeg/Format/Hls/Workflow/HevcCodecStringResolver.php) 可解析两种 HEVC 标签，不应为了 V2 收窄通用解析器或改变非 V2 输出。
- [ ] **C12 closure:** Document the acceptance and rejection matrix for both layouts in REQ-CODEC-9 and §7, including `avc3`, unknown types, and mismatches in both directions. Inspect the video track’s sample description, not a filename, a tag string anywhere in the bytes, or the master declaration. Define handling for zero or multiple video tracks and multiple descriptions. The existing [HevcCodecStringResolver](../../src/FFMpeg/Format/Hls/Workflow/HevcCodecStringResolver.php) parses both HEVC tags; do not narrow the general resolver or change non-V2 outputs for this V2 policy.

### 14.3 C13 · P2 · 使正文准确反映现有行为
### 14.3 C13 · P2 · Align the wording with current behavior

- [ ] **C13 关闭条件：** REQ-CODEC-6 建议沿用 G3 的限定：“仅路径变化不要求播放器运行时代码或 Worker 解析路径”。§9 应说明旧 `packageRenditions()` 已按短边拒绝重复项，旧 API 尚无必填 codec；“静默丢失”是绕过去重后继续使用一维映射的假设后果，并非当前正常调用的结果。迁移说明应分别说明旧签名调用失败、缺少数组键及重复复合键的行为。
- [ ] **C13 closure:** Qualify REQ-CODEC-6 as G3 does: “The path change alone does not require player runtime code or the Worker to parse paths.” In §9, state that the old `packageRenditions()` already rejects duplicate short edges and the old API has no required codec. Silent loss is a hypothetical consequence of bypassing deduplication while retaining the flat map, not a normal result today. Distinguish calls using the old signature, missing array keys, and duplicate composite keys in the migration notes.

## 15. 三次提交联合代码评审（2026-12-20）
## 15. Joint code review of three commits (2026-12-20)

基线 `a9b6745..ee4283c`：`726d5a6` 引入 codec 路径和校验器，`d7e236b` 将同一校验器用于单文件，`ee4283c` 实现区间加载。以下行号均指 `ee4283c`。复合键预检、版本优先路径与嵌套返回值已实现；阶段 1 发现的缺失 MAP、空 sample entry 和测试样本问题在阶段 3 末仍存在。单文件另有输入与播放契约差异，见[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) §15。
Baseline `a9b6745..ee4283c`: `726d5a6` added codec paths and validation, `d7e236b` reused the validator for single-file packaging, and `ee4283c` added range loading. All line references are at `ee4283c`. Composite-key preflight, version-first paths, and nested results are implemented. The missing MAP, empty sample entries, and fixture issues found in phase 1 persist through phase 3. See §15 of the [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) for additional input and playback discrepancies.

### 15.1 C14 · P1 · 多文件发布未要求首片具有有效 MAP（已复现）
### 15.1 C14 · P1 · Multi-file publication does not require a valid MAP for the first segment (reproduced)

在 [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 的 `package()` 第 57 至 67 行，只有遇到 MAP 才调用 `assertMatchesCodec()`。媒体 URI 分支不检查此前是否成功解析过 MAP，第 100 行最终检查也只看 ENDLIST、未配对的 EXTINF 与对象数。`packageRenditions()` 第 152 行调用同一入口。相比之下，单文件分支第 366 至 398 行已经拒绝缺失或迟到的 MAP。
In [MediaPlaylistPackager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php), `package()` lines 57 to 67 call `assertMatchesCodec()` only on a MAP. The media URI branch does not require a prior validated MAP, and the final check at line 100 only covers ENDLIST, dangling EXTINF, and object count. `packageRenditions()` calls this same entry at line 152. In contrast, lines 366 to 398 already reject missing or late MAPs in single-file mode.

复现：准备可读的 `seg.m4s`，清单依次只有 `#EXTM3U`、`#EXTINF:5,`、`seg.m4s`、`#EXT-X-ENDLIST`。分别用单档 `hevc/720` 和批次内唯一一档 `h264/720` 打包，两个输出目录均成功发布。没有任何视频轨可供比对，声明的 codec 却已进入发布路径。仅在清单末尾检查 MAP 存在也不能保证首片受该 MAP 覆盖。
Reproduction: provide a readable `seg.m4s` and a playlist containing only `#EXTM3U`, `#EXTINF:5,`, `seg.m4s`, and `#EXT-X-ENDLIST` in order. Both a standalone `hevc/720` and a batch containing only `h264/720` were published. The declared codec entered the release path without any video track to compare. A final MAP presence check alone would still allow the first segment to precede its MAP.

- [ ] **C14 关闭条件：** 多文件首个媒体 URI 前必须已验证适用的 init。明确后续 MAP 切换是否支持；若支持，逐个验证新 MAP。测试缺失、迟到、声明错配、第二档无 MAP 和合规明文 init 原样复制。失败不得发布部分批次，且不应把单文件专用序号限制带入多文件。
- [ ] **C14 closure:** Require a validated applicable init before the first multi-file media URI. Specify whether later MAP changes are supported and validate every replacement if allowed. Test absent, late, and mismatched MAPs, a missing MAP in rendition two, and byte-preserving clear init copies. Never publish a partial batch or apply the single-file sequence limit to multi-file mode.

### 15.2 C15 · P1 · 两种布局都能接受不完整的视频描述（已复现）
### 15.2 C15 · P1 · Both layouts accept incomplete video descriptions (reproduced)

[InitVideoCodecValidator](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) 第 44 至 53 行只要求一个 `moov`；第 197 至 207 行核对 `stsd.entry_count` 后仅返回 FourCC。保持外层 box 长度和 `vide` 层级正确，将唯一条目设为长度 8 的 `avc1` 或 `hvc1`（仅 box 头，零载荷），两个匹配声明均通过。此时连视频描述固定字段都不存在。另见第 57 至 66 行：`mdia` 或 `hdlr` 数量异常时跳过整轨，无法可靠地区分损坏轨与已识别的独立音频轨。
[InitVideoCodecValidator](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) lines 44 to 53 require only one `moov` at the top level. Lines 197 to 207 check `stsd.entry_count` and return only the FourCC. With consistent enclosing sizes and `vide` hierarchy, a sole eight-byte `avc1` or `hvc1` entry (header only, no payload) passes its matching declaration. Even the fixed video description fields are absent. Separately, lines 57 to 66 skip tracks with unexpected `mdia` or `hdlr` counts, which does not reliably distinguish malformed tracks from recognized independent audio.

跨端对照：同一合成 `moov` 带 `ftyp` 时，PHP 打包后 Node Loader 返回 128 字节 init；只移除 `ftyp`，PHP 仍发布，但 [Loader](../../player/src/v2-fragment-loader.js) 第 188 至 210、514 行拒绝该 init。属于发布前即可识别的输入错误，当前却要等到客户端起播才暴露。此对照只验证解析与回调，不证明样本可解码。
Cross-component control: with `ftyp` present, PHP packaged the synthetic `moov` and the Node loader returned 128 init bytes. Removing just `ftyp` still allowed publication, but [loader](../../player/src/v2-fragment-loader.js) lines 188 to 210 and 514 rejected that init. An input error detectable before publication only surfaces at startup. This comparison tests parsing and callbacks, not decodability.

- [ ] **C15 关闭条件：** 对齐 PHP 与 Loader 的 `ftyp`、`moov` 要求；拒绝不完整的 VisualSampleEntry，检查固定字段后的 `avcC` 或 `hvcC` 配置是否存在、边界是否有效。区分结构损坏和明确的非视频轨。分别测试空条目、固定字段截断、缺失或截断配置、缺 `ftyp`、额外损坏轨及正常音视频双轨。应在发布前报错，无需让打包器承担完整解码。
- [ ] **C15 closure:** Align the PHP and loader requirements for `ftyp` and `moov`. Reject incomplete VisualSampleEntry structures and check for a properly bounded `avcC` or `hvcC` after the fixed fields. Distinguish malformed tracks from known non-video tracks. Test empty entries, truncated fields, missing or truncated configuration, missing `ftyp`, an extra malformed track, and valid video plus audio. Fail before publication without requiring full decoding by the packager.

### 15.3 C16、C17 · 集成验收缺口
### 15.3 C16 and C17 · Integration coverage gaps

- [ ] **C16 · P1 · 正向样本尚不能验证真实封装。** [PHP 测试](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 第 427 行的 `buildTrackBox()` 给每种条目填 8 个零字节，截断测试使用 `not-an-mp4`。这能测类型分类，却不能证明条目完整。保留合成负例，增加由 FFmpeg 产生的小型 `avc1`、`hvc1` 正例及生成说明。以真实正例逐项删减字段并同步外层长度，断言错误来自目标字段。两个布局都要核对恢复的 init 与源字节相等。
- [ ] **C16 · P1 · Positive fixtures do not establish real container compatibility.** `buildTrackBox()` at line 427 of the [PHP tests](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) fills each entry with eight zero bytes; the truncation test uses `not-an-mp4`. This tests type classification, not entry completeness. Retain synthetic negatives and add small FFmpeg-produced `avc1` and `hvc1` positives with generation instructions. Remove individual fields from valid samples, updating enclosing sizes, and assert the intended field fails. Compare recovered init bytes with the source in both layouts.

- [ ] **C17 · P1 · 新产物与旧浏览器路由不一致（静态核对）。** [打包脚本](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) 仍按资产 42、43 分开发档。新 H.264 批次的 720 清单位于 `h264/renditions/h264/720/`，而 [浏览器服务](../../player/test/v2-browser.mjs) 第 105、119 行从 `h264/renditions/720/` 读取清单和 init。使用全新输出目录验证，避免残留文件掩盖路径错误。建议消费打包返回映射，核对每个变体的清单、MAP 与媒体实际可读；另按 C9 验收同资产、同版本五档混合 master 和 H.264 回退。此项针对提交快照，后续验收脚本改动须另行复核。
- [ ] **C17 · P1 · New artifacts and old browser routes disagree (static inspection).** The [fixture script](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) still publishes assets 42 and 43 separately. The new 720 H.264 batch playlist lives under `h264/renditions/h264/720/`, but [browser server](../../player/test/v2-browser.mjs) lines 105 and 119 read the playlist and init under `h264/renditions/720/`. Use a fresh output directory so stale files cannot mask the mismatch. Consume the packager’s returned map and check that each variant’s playlist, MAP, and media are readable. Separately verify C9’s five-variant mixed master for one asset and version, including H.264 fallback. This finding concerns the commit snapshot; later acceptance script changes need separate review.

## 16. 修复复核：5a23f2f（2026-12-20）
## 16. Fix verification: 5a23f2f (2026-12-20)

**C14 已修复；C15、C16 部分落实；C17 仍未解决。** [多文件打包器](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) 第 70 行已在首个媒体 URI 前要求有效 MAP。校验器已要求 `ftyp`、唯一 `mdia` 和 `hdlr`、78 字节固定字段及唯一非空配置 box。复跑 `CtrHmacV2Test.php` 为 10 项、121 个断言通过。真实五档正例及跨端比对见[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) §16；这次临时实验尚不是仓库内的自动回归。
**C14 fixed; C15 and C16 partial; C17 open.** The [multi-file packager](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) now requires a valid MAP before the first media URI at line 70. The validator requires `ftyp`, unique `mdia` and `hdlr`, 78 fixed bytes, and one nonempty configuration box. `CtrHmacV2Test.php` passed 10 tests and 121 assertions. See §16 of the [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) for five real renditions and cross-component byte comparisons. This temporary experiment is not an automated repository regression yet.

- [ ] **C18 · P1 · 配置 box 非空不等于配置记录完整（C15、C16）。** [校验器](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) 第 115 至 125 行只检查配置数量与非空。对 FFmpeg 9.1 生成的两份 720p init，仅将 `avcC` 的 46 字节或 `hvcC` 的 2,596 字节载荷清零，保留所有 box 长度，两个输入仍通过。此时连配置版本都不正确。[测试构造器](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) 第 487、489 行的两个正例配置也各仅 5 字节。建议检查配置版本、最低固定长度及内部数组声明长度是否越界；以真实正例派生全零、截断和长度不符的负例，分别验证两个布局在发布前失败。无需在打包器内解码视频。
- [ ] **C18 · P1 · Nonempty configuration boxes need not contain complete records (C15, C16).** The [validator](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) lines 115 to 125 check only count and nonempty payload. Zeroing only the 46-byte `avcC` or 2,596-byte `hvcC` payload of two FFmpeg 9.1 720p inits while preserving all box sizes still passed both checks, even with invalid configuration versions. Both positive configurations in the [test builder](https://github.com/ussaaass/PHP-FFMpeg/blob/81130239caf51e9b862050cadf8dadbf5af78211/tests/FFMpeg/Unit/Format/Hls/Encryption/CtrHmacV2Test.php) lines 487 and 489 are just five bytes. Check configuration version, minimum fixed length, and internal array bounds. Derive zeroed, truncated, and inconsistent-length negatives from real positives and require rejection before publication in both layouts. Video decoding is not required in the packager.

- [ ] **C17 跟进 · P1 · 新脚本与浏览器入口仍未接通。** [生成器](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh) 输出 `{codec}-{edge}/index.m3u8`，无 480 档；[打包脚本](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) 第 8 至 23 行仍消费旧演示目录的 `abrt-480p.m3u8` 等。即便手动打包，[浏览器服务](../../player/test/v2-browser.mjs) 第 106、120 行仍缺 codec 目录，第 112 行将 MAP 一律改到独立 init，第 267、278 行要求首个 Range 带 `If-Range`，与单文件首次请求相反。保留旧布局用例，新增从生成目录到同一发布五档 master 的独立用例；按打包返回映射加载，单文件 MAP 保留同一对象与区间，分别断言首次请求和续传。用空输出目录跑通后再关闭 C17。
- [ ] **C17 follow-up · P1 · The new generator is still disconnected from browser acceptance.** The [generator](../../experiments/hls-ctr-v2-acceptance/generate-500ms-media.sh) emits `{codec}-{edge}/index.m3u8` without a 480 rendition. The [fixture script](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) lines 8 to 23 still consumes legacy demo files including `abrt-480p.m3u8`. Even after manual packaging, [browser server](../../player/test/v2-browser.mjs) lines 106 and 120 omit the codec directory, line 112 always rewrites MAP to a separate init, and lines 267 and 278 require `If-Range` on the first Range, contrary to single-file initial requests. Keep the legacy case and add a separate generator-to-five-variant-master case for one release. Use returned playlist paths, preserve the single-file MAP object and range, and assert initial and resumed requests separately. Close C17 after a clean-directory run.

## 17. 修复复核：b1220d5 与 9da722d（2026-12-20）
## 17. Fix verification: b1220d5 and 9da722d (2026-12-20)

**C18 原问题已修复。** [校验器](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) 已检查配置版本、固定长度及声明的 SPS、PPS、HEVC 数组和 NAL 长度。`CtrHmacV2Test.php` 复跑 10 项、125 个断言通过，包含全零与截断负例。真实 30 fps 五档从生成器经[打包脚本](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) 成功生成两种布局的混合 master，均为两组五档，单文件 5 对象、多文件 10 对象。这验证了结构检查与路径映射，不等同于独立解码或浏览器播放。
**The original C18 defect is fixed.** The [validator](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) now checks configuration versions, fixed lengths, and declared SPS, PPS, HEVC array and NAL lengths. `CtrHmacV2Test.php` passed 10 tests with 125 assertions, including zeroed and truncated negatives. Five real 30 fps renditions passed from generator through the [fixture packager](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) to mixed masters for both layouts, with two groups and five variants each, five single-file objects and ten multi-file objects. This verifies structural checks and path mapping, not independent decoding or browser playback.

- [ ] **C19 · P1 · master 声明与实际轨道不一致（已复现）。** `package-fixtures.php` 第 53 至 59、78 至 95 行只从返回映射获取清单路径，分辨率、完整 `CODECS` 和带宽都取固定表。用 9 秒、320×240、25 fps、无音频的 `testsrc2` 输入生成五档并以 `single` 打包。360 档实际为 480×360，`avcC` 对应 `avc1.640015`，无音轨；master 却写 640×360 和 `avc1.64001e,mp4a.40.2`。另一个 30 fps 含音频样本的 360 档两个 4 秒媒体区间按发布字节折算分别为 600,056 和 646,764 bit/s，平均 623,410，声明仍为 500,000。错误声明会影响能力筛选及 ABR 估算。
- [ ] **C19 · P1 · Master declarations disagree with the tracks (reproduced).** `package-fixtures.php` lines 53 to 59 and 78 to 95 use the returned map only for playlist paths; resolution, complete `CODECS`, and bandwidth come from constants. Generate five renditions from a nine-second, 320×240, 25 fps silent `testsrc2` input and package with `single`. The 360 rendition is 480×360 with `avc1.640015` from `avcC` and no audio. The master advertises 640×360 and `avc1.64001e,mp4a.40.2`. In another 30 fps sample with audio, the two four-second 360 media ranges measured 600,056 and 646,764 bit/s from published bytes, averaging 623,410 versus the declared 500,000. Inaccurate declarations affect capability filtering and ABR estimates.

**C19 关闭条件：** 从实际 init 和发布清单生成或核对分辨率、视频与音频 codec、峰值及平均带宽。若仅支持固定验收输入，生成前明确拒绝不符的宽高比和音轨，仍须核实编码级别。增加 4:3 无音频和 16:9 带音频两组回归，并验证 master 与 manifest 一致。独立分片声明见[单文件 SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) §17 B31。
**C19 closure:** Derive or verify resolution, video and audio codecs, peak and average bandwidth from actual init and published playlists. If only fixed fixtures are supported, reject unsupported aspect ratios and audio layouts before generation and still verify codec levels. Cover silent 4:3 and 16:9 with audio, checking master and manifest consistency. See [single-file SDD](SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) §17 B31 for segment independence.

- [ ] **C17 · P1 · 生成到打包已接通，浏览器仍未接通（静态核对）。** [浏览器服务](../../player/test/v2-browser.mjs) 第 70、88 至 113、121、132 行仍按两个资产和旧 master、480 档、`abrt-*` 文件、独立 init 及 `h264/`、`hevc/` 资产根读取。新输出只有一份 `master.m3u8`、`manifest.json`、`renditions/{codec}/{edge}/index.m3u8` 和统一的 `media/`。直接指定新输出根也无法匹配旧路径。应增加读取实际 manifest 的浏览器场景，并将第 278 行的 `If-Range` 必填断言限定到续传；保留旧双资产用例时也要保留其可重建的输入。用全新目录分别验证两种布局的首播、选档、回退及 Seek。
- [ ] **C17 · P1 · Generation and packaging now connect, but the browser does not (static inspection).** The [browser server](../../player/test/v2-browser.mjs) at lines 70, 88 to 113, 121, and 132 still expects two assets, legacy masters, a 480 rendition, `abrt-*` files, separate init and `h264/` and `hevc/` asset roots. New output has one `master.m3u8`, `manifest.json`, `renditions/{codec}/{edge}/index.m3u8`, and a shared `media/` tree. Pointing the server at the new root cannot resolve legacy paths. Add a browser case reading the actual manifest and restrict the line 278 `If-Range` requirement to resumptions. Retain reproducible inputs for any legacy two-asset case. Verify startup, selection, fallback, and seeking from clean directories for both layouts.
