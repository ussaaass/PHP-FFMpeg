# SDD：统一媒体保护的信任边界与验收
# SDD: Trust boundaries and acceptance for unified media protection

> 状态：Draft。创建日期：2026-12-22。起草：Codex。负责人及独立评审人待指定。关联 Issue / PR：无。
> Status: Draft. Created: 2026-12-22. Drafted by Codex. Owner and independent reviewer unassigned. Related issue / PR: none.

## 1. 背景与问题
## 1. Background and problem

[主规格](SDD-20261222-unified-media-protection.md)要求媒体等长、每版本一份加密描述、随机访问及完整性。§11.6 的明文实验只验证结构。本文提出信任和交付条件，不分配新格式标识或批准线格式、公开接口和生产施工。
The [parent specification](SDD-20261222-unified-media-protection.md) requires equal lengths, one encrypted descriptor per release, random access and integrity. Its clear experiment in §11.6 tests structure only. This proposal defines trust and delivery conditions without assigning a profile identifier or approving a wire format, public interface or production work.

## 2. 目标与范围
## 2. Goals and scope

信任打包环境、授权服务及应用交付的播放器和 Worker。假设缓存、清单、描述和媒体可能过期、混版或被替换。HTTPS 是传输前提。已受控的终端、授权后录制、流量分析和可用性保证不在范围内。浏览器交付的密钥不能承诺对终端用户保密。
Trust the packager, authorization service and application-delivered player and worker. Allow for stale, mixed or substituted caches, playlists, descriptors and media. Require HTTPS. Compromised endpoints, recording after authorization, traffic analysis and availability guarantees are out of scope. Keys delivered to a browser cannot be guaranteed secret from its user.

## 3. 用户场景与可信输入
## 3. Scenarios and trusted inputs

建议应用通过已认证且禁止共享缓存的播放授权响应指定唯一格式、结构修订、不可变发布标识、授权期限、取钥方式、描述和清单入口及允许的来源。客户端能力声明只用于服务端选择，不能扩大授权。版本为不透明值，按授权范围精确匹配，不按字符串排序。标识须在该信任域内唯一，不能依赖业务资产编号。
Propose an authenticated playback grant excluded from shared caches specifying one profile, schema revision, immutable release ID, expiry, key source, descriptor and playlist entry points and allowed origins. Client capabilities guide server selection without expanding authorization. Match opaque releases exactly within the grant scope, never by lexical order. Require uniqueness within that trust domain independent of business asset IDs.

清单可动态生成。建议授权响应绑定所选清单集合的稳定映射，逐项确定变体、音频组、轨道、init、序号、时间与对象范围；也可由已认证描述承载关联。签名续期仅更新已授权定位信息。禁止依赖未验证的清单自行声明轨道身份，或简单删除全部查询参数。不能唯一映射时拒绝交付。§11.6 的长度表单独不足以校验清单时间和轨道选择，关联编码及体积待评审。
Playlists may be dynamic. Bind stable mappings for the selected playlist set through the grant or authenticated descriptor, covering variants, audio groups, tracks, init, sequences, timing and object ranges. Signature renewal only updates authorized locations. Never rely on unverified playlist declarations for track identity or indiscriminately strip query parameters. Reject ambiguous mappings. The §11.6 length table alone cannot validate playlist timing or track selection. Association encoding and cost remain open.

## 4. 格式协商与兼容性
## 4. Profile negotiation and compatibility

1. 旧客户端只发放已授权且确有对应产物的 V2 信息，否则返回不兼容。保留[冻结格式](CTR-HMAC-RECORD-FORMAT-V2.md)及两种布局。禁止把新媒体配上旧格式名。
   Issue V2 information to legacy clients only for authorized existing V2 renditions; otherwise report incompatibility. Preserve the [frozen format](CTR-HMAC-RECORD-FORMAT-V2.md) and both layouts. Never label new media as legacy.
2. 新入口先检查授权、格式和修订。明确 V2 时委托原入口；新路径仅在审批、实现及能力匹配后可用。缺失、未知、实验标识或无共同格式时，在取钥和媒体请求前失败。禁止按扩展名、媒体内容或失败结果猜测格式。
   A future entry point checks the grant, profile and revision first. Delegate explicit V2 to the original entry point. Enable a new path only after approval, implementation and capability matching. Reject missing, unknown, experimental or incompatible profiles before requesting keys or media. Never infer formats from extensions, media bytes or failures.
3. 格式、描述修订、发布标识、后台索引版本及本地会话代次各自独立。不得用 SDK 版本代替任一项。现有调用不新增必填项，新路径不要求旧 `assetId`、`keyId` 或视频尺寸。
   Keep profile, descriptor revision, release ID, backend index version and local session generation independent. SDK versions replace none of them. Existing calls gain no required fields. The new path requires no legacy `assetId`, `keyId` or video dimensions.

## 5. 密钥与媒体交付
## 5. Keys and media delivery

1. 每作品一个外部主密钥入口。打包端为新发布分配唯一上下文，隔离描述、媒体及认证用途。重试只可复用已封闭的相同字节；输入变化、上下文丢失或无法证明唯一性时废弃尝试，重新分配。换主密钥生成新版本。密钥及明文不得进入持久缓存、索引、KV、诊断或日志。
   Provide one external master-key source per work. Allocate a unique context per release and separate descriptor, media and authentication purposes. Retry only identical sealed bytes. Abandon attempts on input changes, lost context or uncertain uniqueness and allocate anew. Rotate master keys through a new release. Exclude keys and plaintext from persistent caches, indexes, KV, diagnostics and logs.
2. 同一授权和会话代次合并初始化。并行取钥与获取一份 `meta.bin`，下载时限制实际字节数。先限制外层长度和资源占用，再验证整份描述的真实性及预期上下文，校验内部结构后才能公开只读 KV 或使用映射。正常切档、切轨、拖动和续读不再取钥或描述。
   Coalesce initialization within one grant and generation. Fetch the key and one `meta.bin` concurrently, bounding actual bytes received. Limit outer lengths and resources, authenticate the complete descriptor against the expected context and validate its structure before exposing read-only KV or using mappings. Normal level changes, track switches, seeks and resumes require no further key or descriptor fetches.
3. 候选方案以完整 init 或逻辑片为独立认证单元。CTR 媒体与明文逐单元等长，保护信息置于描述。验证必须关联预期格式、发布、轨道、单元类型、媒体序号（仅媒体）、对象、起点、长度及内容。融合 init 仍独立验证。合法重复拖动允许重新读取同一单元；拒绝用它替换其他单元。
   Propose independently authenticating each complete init or logical segment. CTR media preserves each clear unit length with protection data in the descriptor. Bind verification to expected profile, release, track, unit kind, media sequence where applicable, object, offset, length and contents. Verify fused init separately. A repeated seek may reread the same unit; reject substitution for any other unit.
4. 保留 hls.js 默认网络加载与取消，关闭渐进交付。范围请求核对 206、起止、总长和实际字节；仅同一不可变对象可拼接续读。ETag 只辅助一致性。整单元验证完成前禁止通过进度、成功、错误或迟到回调暴露明文。上传块、CDN 切片和网络重试边界不决定认证单元。
   Preserve default hls.js networking and cancellation with progressive delivery off. Check 206, endpoints, total and actual bytes on range requests. Combine resumed bytes only for the same immutable object. ETags assist consistency only. No progress, success, error or late callback may expose plaintext before complete unit verification. Upload parts, CDN slices and network retries do not define authentication units.

## 6. 会话与错误处理
## 6. Session and error handling

以会话代次隔离并发结果，提交回调时复核代次及授权期限。换版、撤销通知、过期或销毁时停止新交付、取消请求、终止 Worker、释放敏感引用并丢弃迟到结果；重新授权创建新代次。不得承诺撤回已经交付的数据或即时清除运行时内存。撤销通知的可达性和最长授权窗口由部署方明确。
Isolate concurrent results by generation and recheck generation and expiry at delivery. On replacement, revocation notice, expiry or disposal, stop new delivery, abort requests, terminate the worker, release sensitive references and discard late results. Reauthorization creates a new generation. Do not promise to retract delivered bytes or instantly erase runtime memory. Deployments must specify revocation reachability and maximum grant lifetime.

仅临时网络故障允许有限重试。范围、对象版本或映射不符时丢弃已收数据并停止当前交付；密钥、描述或媒体认证失败终止会话。超限拒绝，取消不重试。外部仅报告阶段和错误类别。任何错误不得自动切换旧版或明文。
Allow bounded retries only for transient network failures. On range, object version or mapping mismatch discard received bytes and stop delivery. Terminate the session on key, descriptor or media authentication failure. Reject excess resource use and never retry cancellation. Report only stage and error category externally. No error may automatically switch to legacy or clear playback.

## 7. 验收与验证计划
## 7. Acceptance and verification plan

- 以[索引契约](SDD-20261222-vod-tracks-grouping-incremental.md)的四种布局为基线，覆盖融合及独立 init、共享 AAC、纯音频和多编码。逐对象逐单元核对长度、偏移与 BYTERANGE，解密回读逐字节相同。每个正常冷会话各一次取钥和描述请求。
- Use all four [index contract](SDD-20261222-vod-tracks-grouping-incremental.md) layouts with fused and separate init, shared AAC, audio-only and multiple codecs. Check lengths, offsets and BYTERANGE for each object and unit and compare decrypted bytes exactly. Require one key and one descriptor request per normal cold session.
- 负例包括错钥、整版回放、错轨、错序、同长度替换、截断、错误范围、续读换版、授权到期和销毁竞态。记录失败阶段、KV 暴露次数及失败单元交付字节数。描述失败时 KV 暴露必须为零，失败单元交付必须为零。另测合法签名更新和重复拖动。
- Negative cases include wrong keys, entire stale releases, wrong tracks or sequences, equal-length substitution, truncation, bad ranges, version changes during resume, grant expiry and disposal races. Record failure stage, KV exposures and bytes delivered for failed units. Require zero KV exposures on descriptor failure and zero bytes delivered for failed units. Also exercise valid signature renewal and repeated seeks.

## 8. 发布与回退
## 8. Publication and rollback

上传完成、对象版本固定、描述与索引一致且播放器已支持后，原子切换授权端发布指针。回退必须由授权端重新选择允许的旧发布并签发新授权；旧文件可访问不代表仍获授权。保留旧对象到既有授权和续读窗口结束。未封闭或上传失败的版本不得对外可见。
Atomically switch the grant service release pointer only after uploads finish, object versions are pinned, descriptor and index agree and players support the release. Rollback requires the service to select an allowed older release and issue a fresh grant. Reachable old objects confer no authorization. Retain them through outstanding grant and resume windows. Never expose unsealed or failed uploads.

## 9. 独立评审与待决问题
## 9. Independent review and open decisions

2026-12-23，[R6 确认](../evidence/Q7-independent-review.md)仅允许 RC.2 在 GitHub 源码预发行中包含实验实现。以下正式准入问题仍保留。
On 2026-12-23 the [R6 decision](../evidence/Q7-independent-review.md) allowed the experimental implementation only in the RC.2 GitHub source prerelease. The production admission questions below remain open.

Q7 预审收紧实验接口：修订 1 的 `custom` 在创建保护会话、封装及读回时检查根映射、最多 8 层容器、累计 256 项和重编码 JSON 65536 字节；播放器递归冻结。旧实验输入可能被拒绝。PHP 的 `protect()` 和 `seal()` 默认生成随机 nonce，仅固定向量构造时使用 `allowExplicitNonce: true`。线上字节布局和冻结 V2 保持不变。
Q7 pre-review tightens experimental APIs: revision 1 `custom` requires a root map, up to eight container levels, 256 entries total and 65536 re-encoded JSON bytes at protected session creation, sealing and reading. The player freezes recursively. Older experimental inputs may be rejected. PHP `protect()` and `seal()` generate random nonces by default; use `allowExplicitNonce: true` at construction only for fixed vectors. The wire layout and frozen V2 remain unchanged.

当前结论：实验实现已隔离加入施工分支，但仍不可注册格式或进入生产发布。[Q7 独立评审记录](../evidence/Q7-independent-review.md)用于填写评审人、日期、规格修订、证据、未决风险和接受或拒绝结论。仍需确认算法组合及唯一性证明、描述关联编码、授权新鲜度策略、资源上限、跨语言固定向量、实际保护开销及播放器交付边界。实验实现使用 `phpffmpeg-ump-experimental-aes256ctr-hmac256`，仅用于互操作和失败关闭测试。
Current decision: an isolated experimental implementation is now on the construction branch, but it is not eligible for profile registration or production release. Use the [Q7 independent review record](../evidence/Q7-independent-review.md) to record reviewer, date, specification revision, evidence, outstanding risks and acceptance or rejection. Algorithm composition and uniqueness justification, descriptor association encoding, grant freshness policy, resource bounds, cross-language vectors, measured protection overhead and player delivery boundaries remain open. The experimental implementation uses `phpffmpeg-ump-experimental-aes256ctr-hmac256` only for interoperability and fail-closed tests.

实验描述修订 2 设计：仅显式选择，保留修订 1 默认行为及冻结 V2。沿用认证外壳，修订字节参与 AAD，禁止自动探测和降级。明文为小端 uint32 头长、UTF-8 JSON `[profile,versionId,tracks,custom]` 和连续 52 字节记录（小端 uint32 长度、完整 16 字节 nonce、完整 32 字节标签）。轨道为 `[trackId,firstSequence,counts]`，按组从零生成 `versionId/trackId/N.m4s`，每轨首单元为 init，按组累加长度。非连续编号或任意对象名不得使用此修订。媒体认证输入、对象字节、清单和旧向量不变。
Experimental descriptor revision 2 design: explicit opt-in only, retaining revision 1 defaults and frozen V2. Reuse the authenticated envelope with the revision byte in AAD; no detection or downgrade. Plaintext is a little-endian uint32 header length, UTF-8 JSON `[profile,versionId,tracks,custom]` and consecutive 52-byte records (little-endian uint32 length, full 16-byte nonce and full 32-byte tag). Each track is `[trackId,firstSequence,counts]`; generate `versionId/trackId/N.m4s` from zero, use the first unit per track as init and sum lengths per group. Noncontiguous numbering and arbitrary object names are ineligible. Media authentication inputs, object bytes, playlists and old vectors stay unchanged.

## 10. 已验证基线
## 10. Verified baseline

2026-12-22：[V2 校验器](../../player/src/playback-info.js)只接受 `phpffmpeg-ctr-hmac-v2`。[会话入口](../../player/src/playback-session.js)在请求前校验。[隔离测试](../../player/test/ump-meta-contract.mjs)通过模拟请求验证：缺少标识、`ump-clear-lab` 和未知格式均为零请求、零启动回调；合法 V2 各一次。仅验证旧入口，未验证新路径。
2026-12-22: the [V2 validator](../../player/src/playback-info.js) accepts only `phpffmpeg-ctr-hmac-v2`. The [session entry point](../../player/src/playback-session.js) validates before requesting. An [isolated test](../../player/test/ump-meta-contract.mjs) with mocked requests observed zero requests and startup callbacks for missing, `ump-clear-lab` and unknown profiles and one each for valid V2. This verifies the old entry point only; the proposed path remains untested.

复验命令在仓库根执行，五项均通过。
Run from the repository root to reproduce. All five passed.

```sh
npm --prefix player run test:ump-contract
npm --prefix player run test:playback-info
npm --prefix player run test:playback-session
npm --prefix player run test:v2-loader
npm --prefix player run test:v2-worker
```

## 11. 动态清单关联实验
## 11. Dynamic playlist binding experiment

2026-12-22：在仓库根运行 `npm --prefix player run test:ump-binding`。[浏览器实验](../../player/test/ump-playlist-binding.mjs)从已验证的按字节分组 MediaIndex 选择一个视频变体和一条默认音轨。PHP 重建媒体清单，JS 重建主清单。可信测试端为每个选定的绝对清单地址提供预期文本的 SHA-256 摘要，并单独提供预期版本和授权代次。每次选择共三个摘要，原始摘要合计 96 字节，不含地址、授权封装和传输编码。
2026-12-22: run `npm --prefix player run test:ump-binding` from the repository root. The [browser experiment](../../player/test/ump-playlist-binding.mjs) selects one video variant and one default audio track from the validated byte-grouped MediaIndex. PHP rebuilds media playlists and JS rebuilds the master. The trusted harness supplies a SHA-256 digest of the expected text per selected absolute playlist URL plus a separately expected release and grant generation. Three digests per selection total 96 raw bytes excluding addresses, grant framing and transport encoding.

Chrome 159.0.8154.113 和 hls.js 1.7.3 下，实验 `pLoader` 包装默认加载器，在成功回调前核对最终地址及返回文本重新编码为 UTF-8 后的摘要。原生媒体请求保留 Range。两个不同端口的回环 HTTP 服务模拟两个跨源媒体站点，精确匹配完整查询参数；`epoch` 仅模拟地址续期。四个新页面依次验证站点 A 的 180p 中文轨、同站续期、站点 B 的同一组合和站点 B 的 360p 英文轨。各页均收到对应宽度的首帧，两个轨道的 init 与首片请求均命中预期站点、对象及字节范围。
In Chrome 159.0.8154.113 with hls.js 1.7.3 the experimental `pLoader` wraps the default loader and checks the final URL and digest of returned text re-encoded as UTF-8 before the success callback. Native media requests retain Range. Two loopback HTTP servers on different ports simulate cross-origin media sites with exact query matching; `epoch` only simulates address renewal. Four fresh pages checked 180p with Chinese audio at site A, renewal there, the same combination at site B and 360p with English audio at site B. Each received a frame of the expected width. Both tracks requested init and the first segment from the expected site, objects and ranges.

15 个反例均拒绝：过期代次、错版、未登记入口、主清单替换音轨地址、音频组或视频地址，以及子清单回放、对象替换、时长、序号、init 偏移、媒体偏移、同长度音轨标识替换、旧地址代次及错误发布参数。入口或主清单失败时无媒体请求；子清单失败时对应轨道无媒体请求，已验证的另一轨可并发请求。
All 15 negative cases were rejected: stale generation, wrong release, unlisted entry, master audio URI, group or video URI substitution, and child playlist replay, object changes, duration, sequence, init offset, media offset, equal-length audio ID substitution, stale address generation and wrong release parameter. Entry or master failures made no media requests. Child failures made none for the affected track; a verified sibling could load concurrently.

取舍：授权服务可按实际发放的清单集合绑定文本，无需复制逐片时间表到 `meta.bin`。任何文本更改（包括地址续期和换行变化）都要重发对应摘要。仅当授权来源可信且生成器正确时才有意义，不能证明媒体字节真实或抵御授权整体回放。未验证真实签名、CDN、同会话热切换、重定向策略、整片播放或密文；本实验没有实现正式授权服务。
Tradeoff: a grant service could bind the actual playlist texts issued without duplicating per-segment timelines in `meta.bin`. Every text change, including URL renewal and line endings, requires a refreshed digest. This relies on a trusted grant source and correct renderer and cannot authenticate media bytes or prevent replay of an entire grant. Real signatures, CDNs, in-session switching, redirect policy, full playback and ciphertext remain untested. No production grant service was implemented.
