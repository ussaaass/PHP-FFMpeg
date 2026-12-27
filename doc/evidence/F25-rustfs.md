# F25 第三轮：隔离 RustFS 验收
# F25 round three: isolated RustFS qualification

[F25 RustFS 1.1.0 严格 Multipart 复验](F25-native.md)：以下阻塞结论针对 1.0.4；1.1.0 固定组合已通过严格 Multipart 与恢复。
[F25 RustFS 1.1.0 strict Multipart replay](F25-native.md): The blocked result below applies to 1.0.4. The pinned 1.1.0 combination passed strict Multipart and recovery.


**结论：部分通过。** RustFS 1.0.4 上，正式 F25 通过了所测 PUT、严格 Range、六版本资产发布和旧会话复验。生产 Multipart **未通过部署资格**：`ListParts` 不返回每片 SHA-256。正式实现停在 `part_mismatch`，没有 Complete、公开验证收据或 100% 进度。本轮没有改生产逻辑，也没有将成功的裸 SDK Complete 当作正式 Multipart 上传成功。
**Result: partial qualification.** The production F25 path passed the tested PUT, strict Range, six-version publication and retained sessions on RustFS 1.0.4. Production Multipart **is not qualified for deployment**: `ListParts` omits per-part SHA-256. The implementation stops with `part_mismatch` before Complete, a verified receipt or 100% progress. Production logic is unchanged; a successful raw SDK Complete does not establish a successful production Multipart upload.

环境：macOS 27.2 arm64，12 逻辑核心、96 GiB 内存、APFS。Docker 29.10.2，RustFS `1.0.4` linux/arm64，二进制提交 `46337942d55f3a8e6a97b147ca98d9ea8115555d`，本地镜像 ID `sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2`。PHP 8.5.13，AWS SDK 3.415.6，Guzzle 8.9.1，libcurl 8.24.0，FFmpeg/FFprobe 9.1。新容器仅绑定 `127.0.0.1:19045`，限制 4 CPU、3 GiB 内存、256 PID，使用独立匿名卷、随机临时凭据和四个本轮空桶。未接入业务服务、凭据、公网或系统默认 AWS 凭据链。
Environment: macOS 27.2 arm64, 12 logical cores, 96 GiB RAM, APFS. Docker 29.10.2; RustFS 1.0.4 linux/arm64, binary commit `46337942d55f3a8e6a97b147ca98d9ea8115555d`, local image ID `sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2`. PHP 8.5.13, AWS SDK 3.415.6, Guzzle 8.9.1, libcurl 8.24.0, FFmpeg/FFprobe 9.1. A new container bound only to `127.0.0.1:19045`, with four CPUs, 3 GiB RAM, 256 PIDs, a dedicated anonymous volume, random temporary credentials and four new buckets. No business service, credentials, public endpoint or default AWS credential chain was used.

## 服务端能力
## Server capabilities

下面是独立 SDK 请求，来源 `capabilities.ndjson` 和 `races.ndjson`。成功状态不等于生产资格；条件不符、竞争结果和独立 GET 一并核对。
These are direct SDK requests from `capabilities.ndjson` and `races.ndjson`. Successful status alone does not establish production qualification; negative conditions, races and independent GETs were also checked.

| 编号 / ID | 观测 / Observation | 结论 / Result |
| --- | --- | --- |
| S01 | 容器二进制输出 `rustfs 1.0.4` / Container binary reports `rustfs 1.0.4` | `passed_real_storage` |
| S02 | AWS SDK 3.415.6、Guzzle 8.9.1、libcurl 8.24.0 / AWS SDK 3.415.6, Guzzle 8.9.1, libcurl 8.24.0 | `passed_real_storage` |
| S03–S05 | PUT、HEAD、GET 均 200，GET 字节与输入一致 / PUT, HEAD and GET 200, GET matches source | `passed_real_storage` |
| S06–S08 | 36 字节、ETag 与自定义 metadata 可见 / 36 bytes, ETag and custom metadata returned | `passed_real_storage` |
| S09–S12 | 条件新建和匹配更新 200；重复新建和错误 ETag 412，内容未被覆盖 / Conditional create and matching update 200; duplicate create and wrong ETag 412 without overwrite | `passed_real_storage` |
| S13–S14 | Create 和 UploadPart 200 / Create and UploadPart 200 | `passed_real_storage` |
| S15 | `ListParts` 200，SDK 返回片号、ETag、十进制字符串 Size，**无 `ChecksumSHA256`** / `ListParts` 200 returns number, ETag and decimal Size, **no `ChecksumSHA256`** | `unsupported_capability`（正式分块对账 / production reconciliation） |
| S16–S17 | 首次 Complete 200，竞争目标 412；另五轮三方同步请求每轮恰有一次 200 / Initial Complete 200, existing target 412; exactly one 200 per round in five three-writer races | `passed_real_storage`（独立 SDK / direct SDK） |
| S18 | Abort 204，随后 ListParts 404 `NoSuchUpload` / Abort 204 followed by ListParts 404 `NoSuchUpload` | `passed_real_storage` |
| S19 | UploadPart 响应回显正确 SHA-256；错误摘要 400 / Correct UploadPart SHA-256 echoed; wrong digest 400 | `passed_real_storage` |
| S20 | 对象返回 `COMPOSITE` 带 `-1` 后缀；该值不能当原文件 SHA-256；ListParts 无片摘要 / Object checksum is `COMPOSITE` with `-1` suffix; not the source SHA-256; ListParts omits per-part checksums | `unsupported_capability`（完整分块证据 / complete part evidence） |
| S21–S22 | 新桶未开启，显式启用回读 `Enabled` / New bucket unset; explicit enable reads back `Enabled` | `passed_real_storage` |
| S23–S24 | PUT 返回 UUID；使用实际 `VersionId` 读到旧正文 / PUT returns UUID; GET with that `VersionId` returns old bytes | `passed_real_storage` |
| S25 | 未启用桶 HEAD 无头；暂停版本桶 PUT 无头、紧接 HEAD 有字面 `null`；不把两者等同 / Unversioned HEAD omits header; suspended bucket PUT omits it but HEAD has literal `null`; they remain distinct | `passed_real_storage`（观测 / observation） |
| S26–S28 | Range 206、准确 `Content-Range`，越界 416 / Range 206 with exact Content-Range; out of bounds 416 | `passed_real_storage` |
| S29–S30 | Range 正确条件 206，错误 ETag 412，固定旧 VersionId 返回旧片段 / Matching condition 206, wrong ETag 412, pinned old VersionId returns old slice | `passed_real_storage` |
| S31 | PUT 后立即 HEAD 和 GET 可见 / Immediate HEAD and GET after PUT | `passed_real_storage`（本机单实例 / single local instance） |
| S32 | 20 轮条件 PUT：5 轮首次创建、15 轮更新；每轮 2 或 3 写者，仅一个成功 / 20 conditional PUT races: five creates and fifteen updates, two or three writers each, one success per round | `passed_real_storage` |
| S33–S34 | 内容改变 ETag 不同；同内容 PUT 在版本桶 ETag 相同、VersionId 不同 / Changed content changes ETag; same-content PUTs in a versioned bucket share ETag but have distinct VersionIds | `passed_real_storage` |
| S35 | 完成、中止后 ListParts 404；条件 Complete 失败的会话仍存在 / Completed and aborted UploadIds return ListParts 404; failed conditional Complete remains listed | `passed_real_storage` |
| E009 | 通过 SDK 配置错误的 `If-Range` 并观测到 206；原始轨迹没有记录发送的该请求头。F25 使用 `If-Match` 和版本条件 / SDK configured with a mismatched `If-Range` observed 206; the historical trace did not record the outgoing header. F25 uses `If-Match` and version conditions | `not_tested`（服务端 If-Range 尚未独立确认 / server handling not independently confirmed） |

## 正式 API
## Production API

- PUT：0、1、20、65,536、1 MiB、5 MiB、5 MiB+1、10,485,777、15,728,657、16 MiB−1 共 10 组，均使用固定收据完整读回；独立 SDK GET 再核对 SHA-256。16 MiB、16 MiB+1、64 MiB、256 MiB 走 Multipart，均在最后 ListParts 后保留 `uploading`；生产 Complete 次数为零。`transfer.ndjson` 记录独立 PID、请求、摘要、片号、远端回执、进度和检查点状态。
- PUT: 0, 1, 20, 65,536, 1 MiB, 5 MiB, 5 MiB+1, 10,485,777, 15,728,657 and 16 MiB−1 passed full readback and a separate SDK GET digest. At 16 MiB, 16 MiB+1, 64 MiB and 256 MiB, Multipart stopped after the last ListParts, retained `uploading` and made zero production Complete requests. `transfer.ndjson` records independent PIDs, requests, digests, part numbers, remote acknowledgements, progress and checkpoint status.
- Multipart：首片、第二片、末片落盘后退出，以及首片被服务接受但尚未落盘时退出。恢复使用同一个 UploadId，复用 0 字节，每次再提交 10,485,777 字节；其中实际重复 5,242,880、10,485,760、10,485,777、5,242,880 字节。Create 已接收而客户端退出时，恢复维持 `initiating`，没有认领或新建会话。条件 Complete 的真实服务实验独立记录；依赖正式 Complete 的故障保持 `blocked`。
- Multipart: workers exit after the first, second and final persisted parts, and after the server accepts the first part but before its local save. Recovery retains the UploadId and reuses zero bytes. Each run submits 10,485,777 bytes, of which 5,242,880, 10,485,760, 10,485,777 and 5,242,880 respectively are retransmissions. After an exit following accepted Create, resume stays `initiating` without adopting or creating a session. Real direct conditional Complete has separate evidence; faults that require production Complete remain `blocked`.
- HEAD：PUT 2,397 字节，客户端在真实第二次 HEAD 返回后暂停、取消或延后 280 ms 以超过时限，检查点保留 `verifying`，没有 GET；换进程只读回原对象，`HEAD → GET → HEAD`。真实对象被独立测试入口换版或移除后只 HEAD，分别留在 `conflict` 和 `verifying`，不重传。捕获实际 PUT 成功后丢弃响应得到 `completion_unknown`，恢复也只读。延迟和响应丢失发生在客户端；未模拟真实丢包。
- HEAD: for 2,397-byte PUTs, the client pauses, cancels or waits 280 ms past budget after the real verification HEAD. The checkpoint retains `verifying`, with no GET. A fresh process reads the original with `HEAD → GET → HEAD`. Replacing or removing the owned object through the test admin path yields HEAD only, `conflict` or `verifying` respectively, and no retransmission. Dropping an actual successful PUT response gives `completion_unknown`; recovery is read-only. Delay and response loss are client-side, with no actual packet loss.
- Range：正式 `ObjectReader` 验证 7 个实际范围与独立源切片相同，包括单字节、完整 16 MiB−1、跨 5 MiB 偏移和更长片段。偏移跨越只是 PUT 正文，不算真实 Multipart 跨片。越界回调零字节；固定旧 VersionId 可读，要求 current 时换版 `conflict`。人为构造的畸形响应仍归原 SDK handler 回归。
- Range: the production `ObjectReader` matches seven real ranges against independent source slices, including single bytes, the full 16 MiB−1 object and spans across the 5 MiB offset. This offset is within a PUT object; no production multipart cross-part read is claimed. Bounds failures deliver zero bytes. A pinned old VersionId remains readable and requiring current produces `conflict`. Malformed responses remain covered by the separate SDK handler.
- Abort：正式 API 对一片已上传的任务确认 `aborted`；两片后实际 Abort 204、客户端丢失确认，返回 `abort_unknown`，不重发 DELETE。并发持有 checkpoint 时，恢复、Abort、清理均 `busy`，未发送远端请求；错 target/scope 为 `cleanup_protected`，同长源变更为 `identity_conflict`。
- Abort: one incomplete part was abandoned and reported `aborted`; for two parts, the server returned 204 and the client discarded it, producing `abort_unknown` with no second DELETE. Concurrent resume, abort and cleanup returned `busy` while the upload held the same checkpoint and sent no requests. Wrong target/scope returned `cleanup_protected`; a same-length changed source returned `identity_conflict`.

## 媒体与并发
## Media and contention

30 秒、1280×720、25 FPS、750 帧、H.264/AAC，三档分别 640×360、960×540、1280×720。V1–V6 使用独立内容与真实 F24 `executeResumable()`，从认证检查点封存、恢复清单后发布。V2 中断时 `current` 仍为 V1；新进程恢复并在核实后发布。V1/V2 会话各恢复 52 个文件、实际 SHA-256 和 52 次 Range；每会话三档真实解码各 750 帧。V3/V4 使用相同旧条件，V4 赢得修订 3，V3 恢复仍冲突。回滚 V1 获得新的 ETag、提交身份和修订 4；另一个对象上的 A→B→A 检测确认旧 A 条件返回 412。V5 真正写入指针后客户端丢失响应，成功读回调和；V6 在真实成功响应后本地日志保存失败，新进程恢复至修订 6，只有一次 V6 指针 PUT。历史无证明的已替换尝试仍由文件替身回放验证，不和已确认的 `superseded` 混淆。
The inputs are 30 seconds, 1280×720, 25 FPS, 750 frames, H.264/AAC, with 640×360, 960×540 and 1280×720 renditions. V1–V6 have independent source content and use F24 `executeResumable()`, followed by manifest sealing, restoration and publication. V2 interruption leaves V1 current; a new process verifies and publishes V2. Both retained sessions restore 52 files each, check SHA-256 and make 52 Range reads; all three renditions per session decode 750 frames. V3/V4 use the same old condition; V4 wins revision 3 and V3 still conflicts after resume. Rollback to V1 gets a new ETag, commit and revision 4. An independent A→B→A probe rejects stale A with 412. V5 loses the response after a real pointer write and reconciles by reading back. V6 fails local journal save after real success; recovery reaches revision 6 with only one V6 pointer PUT. The separate fixture replay covers superseded attempts with no historical proof, distinct from confirmed `superseded`.

媒体流程 104.19 秒、2,736 请求（1,724 HEAD、325 PUT、687 GET），318 次不可变对象写入、7 次指针尝试、无 DELETE。另以独立 SDK 下载服务端对象并用 `asset-audit.py` 复核六份清单、312 个文件的摘要、收据、引用和最终 `current`。2,736 不包含离线审计前的独立 SDK 下载和旁路指针采样。真实多写者媒体为同一主机独立 PHP 进程；20 轮服务端 PUT 和五轮 Complete 是同机 SDK 并发连接；没有跨主机认证。
The media replay took 104.19 s and issued 2,736 requests (1,724 HEAD, 325 PUT, 687 GET), with 318 immutable writes, seven pointer attempts and no DELETE. A separate SDK download and `asset-audit.py` verified the digests, receipts and references of six manifests and 312 media files plus final `current`. The 2,736 count excludes the independent download and pointer samples. Media writers are independent PHP processes on one host; the 20 PUT and five Complete races use concurrent connections from one host. Cross-host qualification was not performed.

## 复跑和销毁
## Replay and disposal

从仓库根运行：`F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh "$sdk_autoload" "$private_parent"`。只在明确允许创建和销毁隔离容器时执行。入口要求本地镜像与空闲端口，不读取已有业务凭据。原始工件目录为 `f25-round3-3LzELl`，包括 `container-scope`、`server-version.out`、`transfer.ndjson`、`range-live.ndjson`、`ownership.ndjson`、`races.ndjson`、`media-live-audit.out`、`perf.ndjson` 和 `cleanup.out`。
Run from the repository root: `F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh "$sdk_autoload" "$private_parent"`. Invoke only when authorized to create and destroy an isolated container. The entry point requires the local image and a free port; it does not use existing business credentials. Original artifacts are in `f25-round3-3LzELl`, including `container-scope`, `server-version.out`, `transfer.ndjson`, `range-live.ndjson`, `ownership.ndjson`, `races.ndjson`, `media-live-audit.out`, `perf.ndjson` and `cleanup.out`.

本轮为获授权的单个实例分批执行各真实实验；新增入口整合了这些步骤，已检查脚本语法和调用顺序，尚未作为单条命令从头重跑。新的 If-Range 用例额外记录传给 HTTP 传输层的两个允许字段，供独立复审确认。
The individual live experiments ran in batches on the one authorized instance. The new launcher combines those steps; its syntax and invocation order were checked, and it has not been rerun from scratch as a single command. The revised If-Range probe records two allowlisted fields at the HTTP handoff for independent review.

隔离存储最终清点 398 个当前对象、407 个对象版本、40 个未完成 UploadId、无删除标记。服务端 `/data` 末次约 3,148,612 KiB，含失败分块、保留版本及服务开销，非峰值。按授权销毁该容器和独占数据卷；核实两者不存在，环回端口可以重新绑定，移除临时凭据文件。生产 Abort/cleanup 没有获得管理删除权限。
Final inventory: 398 current objects, 407 object versions, 40 incomplete UploadIds and no delete markers. The final `/data` snapshot was about 3,148,612 KiB including failed parts, retained versions and service overhead; it is not a peak. The owned container and volume were destroyed and confirmed absent, the loopback port could be rebound, and the temporary credential file was removed. No administrative delete permissions were added to production Abort/cleanup.

见[磁盘与性能](F25-resources.md)、[第三轮故障矩阵](F25-matrix.md#round-three-live-storage)与[完整回归记录](F25.md#round-three-regression)。
See [disk and performance](F25-resources.md), [the round-three fault matrix](F25-matrix.md#round-three-live-storage) and [full regression results](F25.md#round-three-regression).

## Multipart P1 补充验收
## Multipart P1 follow-up

正式 Multipart 仍未通过部署验收。RustFS 1.0.4 的 [`build_list_parts_output`](https://github.com/rustfs/rustfs/blob/46337942d55f3a8e6a97b147ca98d9ea8115555d/rustfs/src/storage/s3_api/multipart.rs) 只填 ETag、时间、编号和大小；`..Default::default()` 留空逐片摘要。原始 XML 和 AWS PHP SDK 3.415.6 解析一致。普通与版本化桶中，隐式类型、显式 `COMPOSITE`、省略创建算法共六组，分别测试不分页和逐片分页，均没有逐片 SHA-256。`SHA256 + FULL_OBJECT` 在两类桶均返回 400 `InvalidArgument`。坏 UploadPart 摘要返回 400 `BadDigest`；正确回执返回请求的摘要。[S3 ListParts](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListParts.html) 和 [S3 CompleteMultipartUpload](https://docs.aws.amazon.com/AmazonS3/latest/API/API_CompleteMultipartUpload.html) 是 API 对照。
Production multipart remains unqualified. RustFS 1.0.4 [`build_list_parts_output`](https://github.com/rustfs/rustfs/blob/46337942d55f3a8e6a97b147ca98d9ea8115555d/rustfs/src/storage/s3_api/multipart.rs) maps the ETag, timestamp, number and size into `Part`, leaving the checksum at its default. The allowlisted wire XML and AWS PHP SDK 3.415.6 agree. None of six working combinations (implicit type, explicit `COMPOSITE` or omitted Create algorithm; unversioned and versioned buckets) returned per-part SHA-256, including explicit pagination. `SHA256 + FULL_OBJECT` returned 400 `InvalidArgument` in both buckets. Incorrect UploadPart checksums returned 400 `BadDigest`; valid receipts returned the request checksum. See [S3 ListParts](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListParts.html) and [S3 CompleteMultipartUpload](https://docs.aws.amazon.com/AmazonS3/latest/API/API_CompleteMultipartUpload.html).

C06/C16 证明被测实例会在 Complete 拒绝明确给出的错误摘要，C16 使用现行 ETag 配旧摘要。C08/C09 也证明服务会接受缺失及混合摘要；C11 接受按清单省略一个已有片并占用键。凭 ListParts 的编号、大小、ETag 不能建立当前分块的 SHA-256 身份。正式路径仍要求提交前获得完整对账证明，不采用兼容模式。`strictMultipart: false` 是能力关闭开关，默认仍严格；新任务在网络请求和写入检查点前报 `unsupported_multipart`。已有 `uploading` 检查点保留且不重传；已提交对象可只读复核，已有归属证明的会话仍可 Abort。`f25/1`、`f25/2` 和存储绑定不变。
C06/C16 reject explicitly wrong checksums in Complete; C16 combines the current ETag with a stale checksum. C08/C09 accept omitted or mixed checksums, and C11 accepts omission of an existing part and occupies the key. The number, size and ETag from `ListParts` do not independently establish each current part's SHA-256 identity. Production still requires complete reconciliation before committing. The `strictMultipart: false` capability setting fails new jobs with `unsupported_multipart` before any remote request or checkpoint write. An in-progress checkpoint is retained without retransmission. Read-only verification of existing commits and abort of owned sessions remain available. The default stays strict; `f25/1`, `f25/2` and storage binding are unchanged.

| 实验 / Probe | 初始 Complete、对象和会话 / Initial Complete, object and session |
| --- | --- |
| C01、C04 | 同片重传、错误摘要的替换被拒后，原清单各成功一次；正文一致，会话消失。 / Identical resend and rejected bad-checksum replacement: original manifest succeeds, original body, session consumed. |
| C02、C03、C05、C07、C16–C18 | 短片或同长度替换、旧/坏 ETag、对账后换片、当前 ETag 配旧摘要及独立 PHP 写者：400 `InvalidPart`，未写入目标，会话保留；恢复原片后在同 UploadId Complete 并核实正文。 / Stale manifest or incorrect ETag: 400, no key, same upload remains recoverable. |
| C06 | 显式错误摘要：400 `InvalidPart`，目标仍空，原会话可恢复。 / Wrong checksum: 400, key absent and the same session recoverable. |
| C08、C09、C11、C12 | 省略/混用摘要、缺清单片、重复编号分别被接受；C11 正文为第一片加短尾，其他三例正文等于原源。 / The server accepts omitted/mixed checksums, an omitted manifest part and duplicate entries. C11 commits first part plus short tail. |
| C10 | 乱序：400 `InvalidPartOrder`，目标仍空，原会话可恢复。 / Unsorted: 400, no key, same upload recoverable. |
| C13–C15 | 错 UploadId 保留原会话，Abort 后无会话；两个无效 Complete 返回 404。已提交重放返回 412，原正文不变。 / Invalid ID preserves original session; aborted ID is gone; both return 404. Replay after commit returns 412 and preserves the body. |
| C19、C20 | 竞争会话先提交或 PUT 先占用键：412，获胜正文不变，失败会话可 Abort。 / Competing Complete or earlier PUT wins; 412 with unchanged winner, losing session can be aborted. |

对照脚本 `experiments/f25/sdk-multipart-evidence.php` 通过真实 SDK 和受控 HTTP handler 重放 10,485,777 字节。摘要齐全时三片、一次 Complete、两次恢复零重传，且每次回读完整正文；仅省略 ListParts 摘要时三次各传三片，共 31,457,331 字节，无 Complete 或验证收据。禁用后新任务无请求，上传中的检查点字节不变，已验证任务只发 HEAD/GET/HEAD。真实服务阶段见本页及[故障矩阵](F25-matrix.md)。
The SDK handler replay uses a 10,485,777-byte source. With checksums present it uploads three parts, completes once and reads the full body on each invocation; two resumes submit zero bytes. Omitting only ListParts checksums transmits 31,457,331 bytes across three invocations, with zero Completes and zero verified receipts. With the capability disabled, a new job emits no HTTP requests, an uploading checkpoint stays byte-for-byte intact, and a verified job sends only HEAD/GET/HEAD. See the [fault matrix](F25-matrix.md) for the separate live results.

本次一键入口以相对路径从空实例完整退出 0，继承 `PYTHONOPTIMIZE=2` 时仍启用断言。绝对路径运行分别验证实际 Docker 启动失败（1）、中途退出（42）及 1 GiB 对照（0）；所有实例均完成归属检查及清理。最终清点 426 个对象、436 个版本、0 个删除标记和 2 个未完成会话（条件 Complete 失败对照与 M05 丢失 Create 回执），均随私有实例和匿名卷销毁。端口可重新绑定。新证据保存在 `f25-rustfs-fix-O9QXTu`：完整运行 `f25-isolated-ClqtyV`，1 GiB `f25-isolated-KkZ8Tw`；先前失败记录仍保留。
The one-command run used relative paths and exited zero from a fresh instance, with assertions active despite inherited `PYTHONOPTIMIZE=2`. Absolute-path runs exercised actual Docker start failure (1), a mid-run exit (42) and the 1 GiB control (0). All owned instances passed cleanup. Final inventory was 426 objects, 436 versions, zero delete markers and two unfinished uploads (the rejected conditional Complete control and M05 lost Create acknowledgement). The private instance and anonymous volume were removed, and the port could be rebound. New evidence is in `f25-rustfs-fix-O9QXTu`, with `f25-isolated-ClqtyV` for the one-command run and `f25-isolated-KkZ8Tw` for 1 GiB. Earlier failures are retained.

正式 `ObjectReader` 直接读取裸 SDK 创建的 5 MiB + 5 MiB + 17 字节真实 Multipart 对象：命中两片和三片、短尾及 10,485,777 字节全部内容，顺序及提交给消费者的字节数匹配。替换当前版本后仍可按旧 VersionId 和 ETag 读取；失配 `If-Match`、要求当前版本和越界都零交付，裸请求确认服务端 416。六版本独立核实 312 个媒体文件和六份清单；当前指针为 V6、修订 6，旧 V1/V2 三档各解码 750 帧。该结果与正式 Multipart 上传阻塞分别判定。
Production `ObjectReader` read a real 5 MiB + 5 MiB + 17-byte multipart fixture created by the raw SDK. Two- and three-part spans, the short tail and all 10,485,777 bytes were delivered once in order. After replacement it could read the pinned version using its VersionId and ETag; stale `If-Match`, require-current and out-of-bounds reads delivered zero bytes, and a raw request confirmed the service's 416. The independent media audit verified 312 files and six manifests. The current pointer is V6 at revision 6, and all three renditions for each retained V1/V2 session decoded to 750 frames. These results are separate from production multipart upload qualification.
