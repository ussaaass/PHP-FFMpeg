# F25：RustFS 1.1.0 严格 Multipart 复验
# F25: strict Multipart replay on RustFS 1.1.0

[发行记录](https://github.com/rustfs/rustfs/releases/tag/1.1.0)包含 [PR #9814](https://github.com/rustfs/rustfs/pull/9814)。该修改把已记录的逐片摘要经 `PartInfo` 传给 `ListParts`，并序列化到 XML。版本号不能替代服务能力探测。
The [release](https://github.com/rustfs/rustfs/releases/tag/1.1.0) includes [PR #9814](https://github.com/rustfs/rustfs/pull/9814), which carries recorded checksums through PartInfo to ListParts XML. Probe the actual service.

本次目标为 Linux ARM64 `rustfs/rustfs@sha256:502109e401e377cb4bfb3fd3e2980aebaadbe21fd9db859deb967030107e6af7`，`rustfs --version` 源码 `6fcef9a75995e4e97ac5c65b07c06ab853b0b8af`。客户端 PHP 8.5.13、AWS SDK for PHP 3.415.6、Guzzle 8.9.1、curl 8.24.0；不重试，显式临时凭据。本地环回、4 CPU、3 GiB、256 PID、独立匿名卷。仅适用于这个组合；未测生产网络、跨节点故障或长期运行。
The pinned Linux ARM64 image, revision and client versions above identify the local loopback test. No retries; temporary explicit credentials, four CPUs, 3 GiB and 256 PIDs. No multi-node or long-running qualification.

[协议实验](../../experiments/f25/rustfs-multipart.php)核对 8 次发起、6 个会话、2 个预期拒绝、6 个错误摘要被拒、18 页、24/24 次分片观测。全页与分页重复观察同一片，不能算成 24 个不同分片。原始 XML、SDK、片号、长度、ETag 和源片 SHA-256 必须一致。C12 返回 `InvalidPartOrder`，会话仍在。C01–C20 的协议对照不替代生产上传。
The [protocol probe](../../experiments/f25/rustfs-multipart.php) checks initiation, bad digests, pagination, raw XML, SDK parsing and source digests. The 24 observations include repeated parts. C12 preserves the session. Protocol controls do not qualify the production path.

[1.0.4 历史对照](F25-rustfs.md)保留原判定。缺逐片摘要时不能用 ETag、大小或最终下载代替；`strictMultipart: false` 在远程发起前拒绝 Multipart，允许已提交的只读复验。不得用本实验自动打开生产配置。
Keep the [1.0.4 negative control](F25-rustfs.md). Never substitute an ETag, length or final download for missing part checksums. Disable Multipart explicitly on unqualified deployments; committed snapshots may still be reverified.

从仓库根目录运行，传入独立 SDK 的绝对 autoload 路径和权限 0700 的私有父目录。入口打印新建目录。串行执行两次，前一实例清理退出 0 后才启动后一实例。也可用 `native` 一次执行，检查器只传一个目录。
Use a private parent and an absolute SDK autoloader. Run sequentially after successful cleanup, or run native once and pass a single result directory.

```sh
export F25_DOCKER_CONTEXT=desktop-linux
F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh "$sdk" "$parent" native-perf
F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh "$sdk" "$parent" native-core
python3 experiments/f25/rustfs-summary.py "$core" "$perf"
```

`workerSpan` 从首个生产进程启动前至最后一个返回，包含源摘要、严格提交、完整 GET 和末次 HEAD；并行时可能与其它任务的源生成和审计重叠。独立 GET 及跨片 Range 另启进程。整批时间还包含源生成、审计及源文件释放。各阶段按请求与响应边界计时，GET 包括流消费至末次 HEAD 发出。RSS 是单进程高水位，临时目录按请求边界采样，服务端 `du` 是批后累计占用。不可把这些数字解释为纯网络速度、瞬时磁盘峰值或容量承诺。
The worker window includes production verification and can overlap sibling generation and audit. Separate processes perform independent downloads and ranges. Batch time includes fixture work. GET includes consumption up to final HEAD dispatch. RSS is per process, temporary disk is sampled and server disk is cumulative.

## 资格判定
## Qualification

**在本文固定范围内，正式严格 Multipart、进程恢复和完整回读通过。** 强制关闭开关的反例在阈值处不发请求、不写新检查点。已提交对象关闭开关后可只读复验。原始 `capabilities.ndjson`、`multipart.ndjson`、`transfer.ndjson`、`ownership.ndjson`、`large.ndjson` 和 `media-live-audit.out` 对应不同证据，不能以一个协议探针替代生产路径。
**The production strict Multipart path, recovery and readback passed in this pinned scope.** Explicit opt-out blocked initiation without requests or checkpoint creation and still allowed read-only verification of committed objects. Protocol records do not substitute for production transfer, ownership, large-object and media evidence.

## 客户端回归
## Client regressions

同一工作副本的生产源码未改。Storage 125 项 / 959 个断言，F23/F24 在两套 FFmpeg 下各 34 / 666，工作流扩展 58 / 762，VOD 与 Multipart 70 / 691。SDK smoke 11 次请求；完整读回 45 / 234、快照 21 / 131、首次 HEAD 33 / 182（71 个进程调用）；Range 61 / 69。整体、单对象、阶段、阶段错误、请求、GET、PUT、取消、暂停、观察器十种注入各在独立进程恢复。首次漏设测试密钥失败，另建私有目录用随机密钥重跑。Q6 19/19，历史媒体完整性 18 项。
Production sources are unchanged. F23/F24 passed 34 tests and 666 assertions on each build. Storage, extended workflow and VOD/Multipart counts are tests/assertions. SDK figures are cases/requests except smoke (requests) and first HEAD (71 worker invocations). Each of ten deadline/control cases resumed separately. The initial missing test key was corrected in a fresh private run. Q6 passed 19/19 and the historical integrity replay covered 18 media cases.

默认与 ffmpeg-full 串行 PHPUnit 各 1,030 项，断言 4,996 / 4,995，各跳过 8 项，逐名逐原因与原基线相同（七项缺 ProcessBuilder，一项禁用远程探测）。Composer 严格验证和两个依赖目录的平台要求均通过。
Sequential default and ffmpeg-full runs each had 1,030 tests, 4,996 / 4,995 assertions and the same eight baseline skips by name and reason (seven ProcessBuilder, one remote probe). Strict Composer validation and both platform checks passed.

## 核心入口与回读
## Core entry and readback

`native-core`、`cleanup.out` 均为 0。生产路径：16 MiB 以下 PUT，等于阈值即切换为 Multipart。下列对象在生产端完成源 SHA-256、逐片证据及完整 GET、最终 HEAD 和 `verified` 保存后，另启 PHP 进程重新 GET 并逐段对照源文件。每个对象的源、持久收据和独立 GET 三方一致。
Both the core entry and cleanup exited zero. PUT is below the threshold only. Every listed production upload passed the part checks, full readback and final HEAD before a verified receipt. A separate PHP worker checked a fresh GET and ranges against the source. All three SHA-256 values agreed.

| Bytes | Part MiB | SHA-256 |
| ---: | ---: | --- |
| 16777216 | 5 | `7a1c36e432a22faad19dd3829bd005311c0064187589cd72d4ab3f4ed4a25615` |
| 16777217 | 5 | `922d70162b73c481e8409d68586477fad835bc2cf43e8839e3c2756c0a17fa09` |
| 33554432 | 5 | `d6684d72d76ee453aa453c710e1d071f667e712806f19ebcdf2a8f5aa62bd41a` |
| 67108864 | 5 | `b6408e9227f4514f4316c841770b57bf2b4cc6b8f687c80787413428d43c959a` |
| 134217728 | 5 | `c19d8e609962cebc0acde9f8020efdb8aef3f06352d7d5fb618b7a30fe4198e2` |
| 268435456 | 5 | `ebc0426a1fac5eae68a31c4473a05ce3b2af743dda2210952eb2ce936573f648` |
| 1073741824 | 32 | `697afd116149e380aa4c8ae5ece74f8389bf75cafbd19d4820ecbc1915502b01` |

1 GiB 使用 32 片；API 39.326 秒，worker 39.363 秒，独立 GET 加 Range 9.942 秒。源哈希 18.007 秒，UploadPart 累计 5.845 秒，ListParts 0.003 秒，Complete 0.022 秒，流式 GET 5.864 秒，末次 HEAD 0.002 秒。PHP 峰值 30 MiB，RSS 57.72 MiB，spool 及可见分配各 32 MiB。核心入口卷末次采样 2,236,968 KiB。
The 1 GiB run used 32 parts. API/worker/independent audit took 39.326/39.363/9.942 seconds. Source hashing, UploadPart, ListParts, Complete, streaming GET and final HEAD timings above are not an exhaustive partition. PHP/RSS peaked at 30/57.72 MiB; spool and visible allocation reached 32 MiB each. Final core volume sample: 2,236,968 KiB.

## 恢复与故障
## Recovery and faults

M01～M04 跨 PHP 进程，源文件 10,485,777 字节。保存后退出与收到服务端片响应、尚未落盘退出分别覆盖本地和远端领先。M04 本地 0 片仍能通过远端摘要复用第一片。下表最后三列为恢复进程计数。
M01–M04 use different PHP workers and a 10,485,777-byte source. M04 reused the first remote part before it was recorded locally. Last three columns count only the resumed worker.

| Job | PID: first / status / resume | Saved parts | Reused B | Submitted B | Retransmitted B |
| --- | --- | ---: | ---: | ---: | ---: |
| m01 | 92098 / 92102 / 92104 | 1 | 5242880 | 5242897 | 0 |
| m02 | 92108 / 92110 / 92112 | 2 | 10485760 | 17 | 0 |
| m03 | 92118 / 92124 / 92128 | 3 | 10485777 | 0 | 0 |
| m04 | 92132 / 92134 / 92136 | 0 | 5242880 | 5242897 | 0 |
| m06-mp | 92588 / 92590 / 92592 | 3 | 0 | 0 | 0 |
| m07-mp | 92601 / 92606 / 92608 | 3 | 0 | 0 | 0 |

M05 在远端 Create 成功、本地尚未获得 ID 时退出 71。`initiating` 不能领养；恢复和放弃均无请求，独立清点仍有一个未完成会话。M06 退出 74，恢复同一会话 `HEAD → ListParts → Complete → HEAD → GET → HEAD`，零新片；已提交意图路径不累计 `reusedBytes`。M07 Complete 收到 200 后客户端模拟丢响应。M07～M14、M24～M28 以及下列三个附加故障恢复时均只读 `HEAD → GET → HEAD`。M14 中间还由第二进程短读 7 字节，第三进程完成。每个成功任务总共一次 Create、三次 UploadPart、一次 Complete；失败尝试没有收据或 100%。
M05 exited 71 after Create with no durable ID. Resume and abandon sent no requests; the orphan remained visible. M06 exited 74 and relisted the same session, without new parts or reuse accounting. M07 dropped a successful Complete response. Resumes after commitment only read the object. M14 adds a second process with a seven-byte short read before the third succeeds. Each successful task has one Create, three part submissions and one Complete across processes. No failed attempt reported completion.

| Job | Exit | Reason / stage | Durable state | Snapshot | PID: first / resume | Last state |
| --- | ---: | --- | --- | --- | --- | --- |
| m08-mp | 0 | checkpoint_io / checkpoint | completing | 0 | 92354 / 92375 | verified |
| m09-mp | 76 | — / — | verifying | 1 | 92394 / 92416 | verified |
| m10-mp | 78 | — / — | verifying | 1 | 92422 / 92453 | verified |
| m11-mp | 0 | short_read / verify | verifying | 1 | 92469 / 92489 | verified |
| m12-mp | 77 | — / — | verifying | 1 | 92497 / 92501 | verified |
| m13-mp | 80 | — / — | verifying | 1 | 92507 / 92540 | verified |
| m14-mp | 0 | paused / request | verifying | 1 | 92544 / 92575 | verified |
| m27-mp | 0 | deadline / verify | verifying | 1 | 92579 / 92583 | verified |
| m06-mp | 74 | — / — | completing | 0 | 92588 / 92592 | verified |
| m07-mp | 0 | — / — | completion_unknown | 0 | 92601 / 92608 | verified |
| m24-mp | 0 | paused / request | verifying | 1 | 92614 / 92642 | verified |
| m25-mp | 0 | cancelled / request | verifying | 1 | 92646 / 92650 | verified |
| m26-mp | 0 | deadline / request | verifying | 1 | 92654 / 92682 | verified |
| m28-mp | 76 | — / — | verifying | 0 | 92691 / 92700 | verified |
| final-timeout-mp | 0 | deadline / verify | verifying | 1 | 92704 / 92708 | verified |
| save-mp | 0 | checkpoint_io / checkpoint | verifying | 1 | 92712 / 92716 | verified |
| exit-head-mp | 79 | — / — | verifying | 0 | 92726 / 92740 | verified |
| m29-mp | 0 | paused / request | verifying | 1 | 92744 / 92749 | conflict |
| m30-mp | 0 | paused / request | verifying | 1 | 92751 / 92756 | verifying |

M24 暂停、M25 取消、M26 可控单调钟在第二次 HEAD 成功后超整体时限，另有 PUT 墙钟对照。M27 核验阶段超时，M28 可信快照写前退出。附加用例分别在最终 HEAD、保存 verified、首次可信 HEAD 响应后中断。M29 换版 200 后冲突；M30 消失 404 留在 verifying，二者各只发一次 HEAD，没有回执或重写。人工退出、短读、丢响应、字段剥离与时钟均由客户端注入。
M24 pauses, M25 cancels, M26 advances a monotonic clock after the second HEAD with a separate wall-clock PUT control. M27 expires verification and M28 exits before the snapshot. Extras interrupt final HEAD, verified persistence and first trusted HEAD. Replacement (M29, 200) and removal (M30, 404) each issued only one HEAD and returned no receipt. Faults are client injections against live storage.

M15～M16 变长和等长替换均拒绝。M17 会话被取消后返回 `missing_upload/ListParts`，不重建。M18 等长错片重传 5,242,880 字节，总提交 10,485,777 字节；M19 在真实 ListParts 响应里受控移除三个摘要，`part_mismatch/complete`；恢复未篡改响应后复用全部三片。M19 不是原生缺字段。
M15–M16 reject changed sources including equal-length mutation. M17 refuses a missing session without recreation. M18 retransmitted 5,242,880 bytes of 10,485,777 submitted. M19 suppressed three real checksums in the client, failed closed and reused all parts on an unmodified replay. This is not a native omission.

M20 同一检查点持锁，resume、cleanup 和 abort 三次 `busy`，零请求。M21～M22 真实 PUT 和 Multipart 两写者各一胜一负，条件 Complete 为 200 / 412，后到者仅 HEAD。M23 错作用域、目标和桶均拒绝放弃。核对远端会话后只 Abort 归属 ID；丢 Abort 响应记 `abort_unknown`，远端会话确已消失。verifying、verified 均受保护，释放本地记录后独立回读仍一致。销毁前四个桶的未完成会话数为 1、0、0、2，包含协议反例及故障残留；卷整体销毁未扩大生产清理权限。
M20 returned busy without I/O for three lock contenders. M21–M22 exercised both production writers, including one 200 and one 412 for conditional Complete and HEAD-only late refusal. M23 rejected wrong scope, target and bucket. Only owned sessions were aborted. A lost Abort reply remained unknown despite remote absence. Protected states blocked cleanup and local release preserved the verified object. Before teardown the four buckets held 1/0/0/2 sessions including negative controls. Anonymous-volume removal confers no production deletion authority.

### 条件与协议对照
### Conditional and protocol controls

E009 过期 `If-Range` 返回 200、完整 36 字节，区别于 1.0.4 的 206。不能把 200 交付给只接受精确 206 的读取器。S32 通过 20 轮；另有五轮条件 Complete 竞争与 ABA。C02、03、05、06、07、16、17、18 为 `InvalidPart`；C10、12 为 `InvalidPartOrder`；C13、14 为 `NoSuchUpload`；C15、19、20 为 412。除 C14、15、19、20 外，上述失败在恢复正确参数后完成；C19、20 仍有活动会话。
Stale If-Range returned the full 36 bytes (200 versus 206 on 1.0.4). Do not deliver that as a validated partial response. S32 passed 20 rounds, alongside five conditional completion races and ABA. The error groups above distinguish part errors, ordering, absent IDs and precondition failures. C19 and C20 retained active uploads.

## 媒体与范围读取
## Media and ranges

V1～V6 各 52 个对象、6 份清单及 current，独立下载逐项核对长度、源和清单 SHA-256、引用闭包与收据。六档版本的三条视频轨均为 750 帧，音频样本非空。318 个不可变上传，7 次指针写入，V3/V4 竞争、条件回滚、ABA、丢响应、检查点失败、V5 被取代、V6 修订 6。独立审计 319 个当前资产键，桶内另有探针。历史截断及旧库存拒绝另有独立断言。
Each of six versions has 52 objects plus a manifest. Independent GETs checked lengths, digests, references and receipts; three tracks per version had 750 frames and nonempty audio. There were 318 immutable uploads, seven pointer writes and 319 current asset keys including the pointer. Races, rollback, ABA, response loss, checkpoint recovery and supersession ended at V6 revision six. Retained sessions checked 52 objects each; legacy truncation and inventory rejection are separate assertions.

真实 Range 21 条记录。10,485,777 字节对象跨界读 `(5242879, 2)` 和 `(5242877, 5242887)` 各一个 GET，尾片 17 字节；另测过期 If-Match、要求当前版、本地越界零请求、线上 416 和换版后固定历史版本。范围夹具由 SDK 写入，正式上传另有逐对象跨片 Range。
The 21 live Range records include two one-request boundary crossings, a 17-byte tail, stale If-Match, current-only policy, local rejection, wire 416 and a historical version after replacement. The dedicated fixture uses SDK writes; production transfers also have independent boundary checks.

### 媒体计数说明
### Media counts

本轮六版本演练中固定的 V1、V2 会话各读 52 个对象、37,055 个 Range（21,138,643 和 21,183,394 字节）；两版各三条播放列表经 ffprobe 逐条计帧并由 ffmpeg `-xerror` 解码。另一项 `legacy.out` 是历史格式旧库存，V2 读 13 个对象、7,610 个 Range。两组计数不合并。独立完整性实验共 18 例，输入源、签名摘要、恢复文件和发布后释放均断言。
The live retained V1 and V2 sessions each read 52 objects in 37,055 ranges (21,138,643 and 21,183,394 bytes respectively). Each of the six restored playlists passed frame counting and strict decoding. The distinct legacy inventory session covered 13 objects in 7,610 ranges. A separate 18-case integrity replay checked the source, recorded digests, recovery and local release.

## 适用范围与失败对照
## Scope and negative controls

只认可固定 ARM64 镜像、显式凭据、相同配置及实测 SDK 的严格生产路径。镜像多架构索引 `sha256:2b7ab5b97481d4670de29826b09999ec809ad94e1825cec39642023477742620`，平台摘要见上文。上游补丁中 `PartInfo` 透传已记录字段，`ListParts` 输出 `ChecksumSHA256`；不证明任意端点、其它架构、分布式节点、服务重启或任意代理的行为。未调整生产实现或默认值。部署前核实同一端点的逐片 SHA-256、强条件 Complete、可读回的元数据、严格 HEAD/GET 和固定版本 Range；1.0.4 保留显式关闭。不得按版本字符串选择放宽校验。
Qualification is specific to the pinned ARM64 combination and measured SDK. The index digest above is distinct from the platform digest. The upstream change exposes recorded part checksums. It does not validate other endpoints, architectures, clustering, service restarts or intermediaries. No production implementation or defaults changed. Require positive per-part proof, conditional completion, metadata, strict readback and pinned ranges; keep 1.0.4 disabled.

先前大对象轮次的 143 来自操作者主动发 TERM，不能归类为内存不足或服务端校验失败。该轮缺独立 GET。此次首轮性能退出 1：Docker 默认上下文在运行中指向另一引擎，批后 `du` 和退出清理找不到容器。142 批中的 126 批 Multipart 共 464 个任务、71 GiB，仅作中断记录。经核对原引擎 ID、运行标签和挂载后只移除归属容器及其匿名卷，复验端口。后续入口固定本地 Unix socket 对应 context。运行期间不改全局 Docker 配置。另一次核心预检在错误引擎无镜像，未建容器。
The historical exit 143 came from explicit TERM, not evidence of OOM or protocol failure. It lacked an independent GET. The first performance run exited 1 after a context change hid the container from disk sampling and cleanup. Exclude its 126 Multipart batches (464 workers, 71 GiB). The owner label, ID and volume were checked on the original engine before removal and port verification. Another preflight found no image on the other engine. The runner now pins a local context without changing global configuration.

## 正式批次与核对
## Formal batches and checks

`native-core` 与 `native-perf` 串行各退出 0，清理各退出 0，25 个脚本散列清单一致。统一检查器退出 0。[32 组及 PUT 对照](F25-resources.md)中生产窗口吞吐 22.15～84.70 MiB/s；最大值来自 256 MiB、32 MiB 片、8 任务。单 worker PHP 峰值 30 MiB、RSS 57.91 MiB；末批服务端 79,359,720 KiB。不能据此推断每个部署都应选 8 并发。
Both serial entries and cleanups exited zero. All 25 script hashes matched. The combined checker passed. The [matrix and PUT controls](F25-resources.md) show production-window throughput from 22.15 to 84.70 MiB/s. The highest observation used 256 MiB, 32 MiB parts and eight tasks. Peak PHP/RSS was 30/57.91 MiB per worker; final server usage was 79,359,720 KiB. This is not a universal concurrency recommendation.
