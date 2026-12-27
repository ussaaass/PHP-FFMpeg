# F25 分轮故障矩阵
# F25 fault matrix by round

[F25 RustFS 1.1.0 严格 Multipart 复验](F25-native.md)：以下旧矩阵按轮次保留。1.1.0 核心复验覆盖 M01～M30。M19 是客户端剥离字段；M21～M22 使用生产 Multipart；M24～M30 有独立 Multipart 记录。
[F25 RustFS 1.1.0 strict Multipart replay](F25-native.md): Historical rows below retain their original scope. The 1.1.0 replay covers M01–M30 including injected omission (M19), competing production commits (M21–M22) and independent Multipart verification faults (M24–M30).


第一轮的 `执行` 表示在本地用测试替身验证了指定场景；SDK 行使用已安装的官方 PHP SDK 和 HTTP 替身。没有任何新生产源码的真实 S3/RustFS 复验。第一轮没有发布媒体、更新指针、中止或删除远端资源。
In round one, `Executed` means the specified scenarios ran locally with test substitutes. SDK rows use the installed official PHP SDK with an HTTP substitute. No production-path test against real S3 or RustFS ran. Round one did not publish media, move a pointer, abort or delete remote resources.

| 编号 / IDs | 范围 / Coverage | 执行边界 / Execution boundary |
| --- | --- | --- |
| A01–A06 | 小对象、正常分段、恰好一/两片、17 字节尾片、零字节 / Small Put, multipart, exact one/two parts, 17-byte tail and empty object | 执行：跨进程 PHP worker，独立从替身文件计算 SHA-256 / Executed: PHP worker and independent digest of the fixture object |
| A07–A10 | 软链接源、对象及分块预算、可选 SDK 缺失 / Symlink source, object and part budgets, missing optional SDK | 执行：超限计划无需巨型文件；另用 HTTP 替身测试 SDK 3.415.6 / Executed: over-budget plan without huge files; SDK 3.415.6 exercised separately with an HTTP substitute |
| B01–B08 | 首/次/末片失败、重试耗尽、服务已写后退出 / First, second and last part failure, retry exhaustion, exit after remote write | 执行：进程退出、模拟 transport error；真实网络超时与丢包待测 / Executed: process exits and simulated transport errors; real socket timeout and packet loss pending |
| B09–B10 | 分片长度/内容证据 / Part length and content evidence | 执行：同长度错误摘要、少 1 字节以及缺片均会重传；另核对官方 SDK 长度解析 / Executed: wrong same-length digest, one-byte-short part and missing part all cause retransmission; SDK length parsing checked separately |
| C01–C06 | 跨 PHP 进程、状态保存前退出、持锁进程 SIGKILL / Cross-process resume, exit before part checkpoint, killing lock owner | 执行：新进程复用证据匹配片，无需重传确认首片；没有对 PHP 退出时仍在运行的真实远端请求作承诺 / Executed: new processes reuse proof-matched parts; remote requests surviving process exit were not modeled |
| C07–C10 | 会话消失、分页、重复、超额 / Missing session, pagination, duplicates and extras | 执行：缺失会话、乱序两片页、1001 条合成页、循环与重复标记、超出三片计划的第四片；未复验远端真实 Abort 生命周期 / Executed: missing session, shuffled two-part pages, 1001 synthetic part entries, looping and duplicate markers, and a fourth part outside a three-part plan; no live Abort lifecycle test |
| D01–D10 | 源与计划、Bucket、Key、Endpoint、清单 / Source, plan, bucket, key, endpoint and manifest | 执行：同大小/保留 mtime 修改、发送时突变、源路径移位后同字节恢复、恢复身份错配、分块或阈值变化、可信清单不符；自定义完整性策略无入口 / Executed: same-size and same-mtime changes, mutation during upload, identical bytes after moving the source, identity mismatch, part/threshold change and trusted manifest mismatch; no custom integrity strategy |
| E01–E10 | 状态截断、MAC、schema、分块形状和原子替换 / State truncation, MAC, schema, part shape and atomic replacement | 部分：截断、错 MAC、签名有效的 schema 和坏编号、模拟最终 rename 失败；偏移无独立字段，其他非法组合待单独测试 / Partial: truncation, bad MAC, signed invalid schema/number and simulated final rename failure. Offsets are derived; separate tests for the remaining invalid combinations are pending. |
| F01–F10 | Complete/Put、响应丢失、保存失败、重复执行与冲突 / Complete and Put, lost response, failed save, replay and conflicts | 执行：完成前退出、远端提交后退出、响应丢失、最终 rename 失败、同长度坏内容、同名外部对象、SDK HTTP 200 内嵌错误；没有第二次新建/覆盖 / Executed: exit before dispatch and after remote completion, lost response, failed final rename, wrong same-length bytes, foreign object, SDK HTTP 200 embedded error; no duplicate create or overwrite |
| G01–G06 | 并发及锁归属 / Concurrency and lock scope | 部分：同任务进程竞争和 SIGKILL 后恢复；在 Complete 前模拟另一任务抢占目标；不同主机和真实服务未验证 / Partial: same-task contention and SIGKILL handover; simulated a competing winner at Complete; no multi-host real-service test |
| H01–H05 | 清理限制 / Cleanup boundary | 本轮没有 Abort/Delete；丢失 Create 响应留一个替身悬挂会话并禁止随机接管；拥有证明的清理、重试、恢复与通知后续实施 / No Abort or Delete in this round; lost Create left one fixture session without arbitrary adoption; owned cleanup and recovery remain |

环境与复跑命令见[第一轮证据](F25.md)。延后项目包括 AWS/RustFS 真实验收、跨部署竞争、真实 ENOSPC/断电、PHP 8.0 实机、服务端超时边界、业务媒体、远端 Range、版本化发布、旧会话和可归属回收。
See [round-one evidence](F25.md) for the environment and commands. Pending: real AWS/RustFS, multi-deployment contention, actual ENOSPC/power loss, a PHP 8.0 runtime, live endpoint timeouts, business footage, Range, versioned publication, old sessions and owned disposal.

## 首轮独立审查修复
## Round-one independent review fixes

以下 A/B 编号属于独立审查修复，与上面的原始验收矩阵相互独立。Receipt 指 `ObjectReceiptTest`，Worker 指 `ObjectUploadTest` 的新 PHP 进程和持久文件替身，SDK 指 `sdk-readback.php` 通过真实 AWS SDK 生成并解析、由本地 handler 截获的请求。各路径断言异常或收据、请求轨迹及相关字节计数；SDK 核对流关闭，Worker 用后续进程核对检查点与锁释放。
The A/B IDs below cover the review fixes and are separate from the original acceptance matrix. Receipt means `ObjectReceiptTest`; Worker means `ObjectUploadTest` with fresh PHP processes and a persistent file substitute; SDK means real AWS SDK requests constructed and parsed through `sdk-readback.php` and intercepted by its local handler. Checks cover outcomes, request traces and byte counts where applicable; SDK checks stream closure and Worker checks the checkpoint and lock handover in fresh processes.

| ID | 核实内容 / Scenario | 执行 / Executed |
| --- | --- | --- |
| A01 | 不同实例逐字段等值 / Distinct instances with equal fields | Receipt |
| A02–A03 | 长度、ETag、marker 和缺失最终 HEAD / Length, ETag, marker, and absent final HEAD | Receipt, Worker, SDK |
| A04–A05 | GET、最终 HEAD 的 `1`→`01` / `1`→`01` at GET or final HEAD | Worker, SDK |
| A06–A07 | `0`/`00`、指数样式及长数字 / `0`/`00`, exponent-like and long numeric strings | Receipt, SDK |
| A08–A09 | 缺失与 S3 `null` 分别工作且互不相等 / Missing and S3 `null` each work and differ | Receipt, SDK |
| A10–A11 | 空或非法版本、逐字保留 URL 编码版本 / Empty or invalid ID; exact URL-encoded ID | Receipt, SDK |
| A12 | 普通换版对照 / Ordinary replacement control | SDK |
| A13 | Multipart 最终换版 / Replacement after multipart | Worker, SDK |
| A14 | 已验证任务恢复时拒绝版本不同的初始 HEAD / Verified task rejects a different resumed HEAD | Worker |
| A15 | 短读后拒绝换版、不消费错版数据 / Reject version change after short read before consuming wrong-version data | Worker, SDK |
| B01–B02 | 一次/两次短 EOF，再从零读成功 / One or two short EOFs then full read from byte zero | Worker, SDK |
| B03–B04 | 重试耗尽或禁止重试，报 `short_read` / Exhausted or disabled retries raise `short_read` | Worker, SDK |
| B05–B06 | Put 与 Multipart 新进程续验，片号与提交次数不变 / Fresh Put and multipart readback; unchanged part numbers and commit counts | Worker; fresh Put also SDK |
| B07–B08 | 完成响应丢失后只读续验；观察提交后对象缺失也不重写 / Lost completion followed by read-only verification; observed commit never rewritten after disappearance | Worker |
| B09 | 已验证任务短读只保留历史收据 / Short recheck preserves historical receipt only | Worker |
| B10 | 完整错误摘要及短读后错误摘要终态 / Wrong full digest, including after a short attempt, is terminal | Worker, SDK |
| B11–B12 | 超长、206、Content-Range、非法头 / Oversized, 206, Content-Range and malformed headers | Worker, SDK |
| B13–B14 | 空读未 EOF、流异常、墙钟超时 / Empty read before EOF, stream failure and elapsed deadline | SDK |
| B15 | 408、5xx、429 及 `SlowDown` 的恢复 / Recovery from 408, 5xx, 429 and `SlowDown` | SDK |
| B16 | 404/412 为冲突，401/403 不重试 / 404/412 conflict; 401/403 not retried | SDK |
| B17 | 零字节完整核实 / Full verification for a zero-byte object | Worker, SDK |
| B18 | 计数包含丢弃读取、关闭流、释放锁、无重复写 / Discarded bytes counted, streams closed, locks released, no duplicate writes | Worker, SDK |

## 跨进程快照独立复审
## Cross-process snapshot re-review

以下编号来自本次复审任务。Worker 指 Storage PHPUnit 的独立 PHP 进程；SDK 指 `sdk-readback.php … snapshots` 的实际 SDK 子进程。上表保留上一次复审的编号和证据。
IDs below refer to this re-review. Worker means independent PHP processes in Storage PHPUnit; SDK means the real SDK child processes in `sdk-readback.php … snapshots`. The previous review IDs and evidence remain above.

| ID | 实际覆盖 / Executed coverage |
| --- | --- |
| A01–A05 | 同版本继续；`1`→`01`、`1`→`2`、`100`→`1e2`、缺失→字符串 `null` 拒绝 / Same version resumes; four forms of replacement rejected (Worker, SDK) |
| A06–A09 | HEAD 的 ETag、marker、长度变化在 GET 前拒绝；头相同时仍核实全量 SHA-256 / HEAD ETag, marker and length mismatches stop before GET; matching headers still require full SHA-256 (Worker) |
| A10–A11 | 两次独立短读，第三进程同版本成功或换版冲突 / Two child processes short-read, then a third succeeds on the same version or rejects replacement (Worker) |
| B01–B04 | 单片同版本、单片及三片换版、Complete 响应丢失后观察并固定 / Single part same version, single/three-part replacement, first observation after lost Complete (Worker, SDK) |
| B05 | SDK Complete 响应有版本，原子保存失败不发 HEAD/GET；保留旧意图，重新观察，已有对象只读 / Versioned SDK Complete response, failed save makes no HEAD/GET; previous intent remains and a visible object is observed read-only (SDK) |
| B06–B10 | 恢复只发 HEAD 或 HEAD/GET/HEAD；无 Create、UploadPart、Complete、Abort、PUT 或删除；文件 inode 和全量摘要不变 / Read-only resume; no writes, abort or delete; file inode and digest unchanged (Worker, SDK, three-part replay) |
| C01–C05、C12–C13 | 快照保存前后、中途 GET、最终 HEAD 前、最终 HEAD 后退出；快照及 verified 保存失败；旧文件完整，连续短读保留身份；快照保存失败时已落盘的提交身份仍生效 / Exit before/after snapshot save, during GET, before/after final HEAD; failed snapshot/verified save, prior file intact, repeated short reads keep identity; persisted commit identity still applies if snapshot save fails (Worker, SDK) |
| C06–C11 | 错误 HMAC、版本类型、缺失/多余字段、计划长度、run、非法阶段组合 / Invalid MAC, version type, missing/extra fields, plan length, run and illegal phase combinations (Worker) |
| D01–D10 | 真实状态改写成严格旧 schema 的测试夹具：ready、initiating、uploading、completing、completion_unknown；拒绝 verifying；verified 同版/换版；conflict 原文件不变；认证失败和迁移失败 / Legacy-format fixtures using actual states: ready, initiating, uploading, completing, completion_unknown; verifying rejected; verified same/replaced; conflict unchanged; authentication and migration failures (Worker and legacy MAC replay) |
| E01–E04 | PUT、Complete 响应版本约束第一次 HEAD，换版或提交 ETag 不匹配不读取 / PUT and Complete response version constrains first HEAD; no read on version or commit ETag mismatch (SDK) |
| E05–E08 | 提交响应缺版本、响应丢失、已知版本后短读、缺失头及字符串 `null` 的条件读取；已保存提交证据跨首次 HEAD 503 保留 / Missing version, lost response, known version followed by short read, absent/literal null conditional GET; saved commit evidence survives first HEAD 503 (SDK) |
| F01–F10 | 严格身份、同次重试换版、最终 HEAD、短读重试及耗尽恢复、禁重试、空对象、错误摘要、超长体；读取异常、流墙钟超时及 GET 408/503 后新进程拒绝换版 / Strict identity, replacement during retry or final HEAD, short retry/exhaustion, zero retries, empty objects, wrong digest and oversized bodies; stream exception, deadline and GET 408/503 followed by cross-process replacement rejection (Worker, SDK) |

## 第二轮实测范围
## Round-two exercised coverage

| 编号 / IDs | 实验与边界 / Experiment and scope |
| --- | --- |
| R01–R08、R14–R29、R35–R40 | `sdk-range.php` 检查实际请求、范围、退回完整 200、换版、短读、超长、重复头、响应编码和错误重试。数据由独立源字节切片比对。/ Checks actual requests, exact ranges, ignored Range, version changes, short/overlong bodies, duplicate headers, encoding and retry. Successful data is compared with independent source slices. |
| R09–R13、R30–R33 | `ObjectReaderTest` 与范围预算检查覆盖非法整数、溢出、取消、回调失败及当前对象换版。暂存设计使网络错误不能发生在调用方收到首块之后。/ Unit coverage for invalid integers, overflow, cancellation, callback failure and current-object replacement. Network failure cannot happen after the first consumer chunk under the spool contract. |
| P01–P06、P07–P11、P15–P16、P20–P25、P29–P33、P38–P39 | `asset-media.py` 记录首次发布、恢复、故障拒绝、并发、回滚与旧会话。实测范围以报告中列出的场景为准；本表编号包括相邻的共享路径。/ The media replay records initial publication, resumption, rejection, competition, rollback and old sessions. Only scenarios listed in the evidence count as observed; adjacent IDs may share a path. |
| C01–C08、C15–C16、C29–C33、C38 | 进度、范围及 Abort 单元和 SDK 夹具。成功 Abort 后复查原 upload；丢失确认不产生成功或第二次 DELETE。/ Progress, Range and abort unit and SDK fixtures. Check the original upload after acknowledged abort; lost acknowledgement does not lead to success or another DELETE. |

下表记录本轮实际观测的断言。上表按功能路径索引，不能作为逐编号通过统计。
The table below records assertions actually observed in this round. The table above indexes feature paths and does not count individual IDs as passed.

| 检查面 / Area | 通过的故障与结果 / Observed failures and outcomes |
| --- | --- |
| Range 请求与响应 / Range requests and responses | 独立原始切片比对首尾、单字节、跨分块和整对象；拒绝省略或重复的关键头、宽松长度、非 identity、多区间和漂移的版本。/ Compare independent source slices for first, last, one-byte, cross-part and full-object ranges. Reject missing or duplicate critical headers, non-canonical lengths, non-identity encoding, multiple ranges and version drift. |
| Range 控制 / Range control | 取消或截止前不交付失败尝试；断流和空读未到 EOF 只在交付前恢复；消费端 `false` 只交付第一块，回调抛错不重试。/ No failed attempt is delivered on cancellation or deadline. Restart interrupted or stalled reads before delivery. A false return stops after the first chunk; a throwing consumer is not retried. |
| 资产准入与建立 / Asset admission and building | 缺失任一文件类型、同长坏分片、篡改封存、单对象或清单 503 均保住旧指针；新进程复验已确认对象。/ Missing files of each kind, same-length corruption, tampered inventory and object or manifest 503s leave the prior pointer intact. A new process rechecks confirmed objects. |
| 提交与恢复 / Commit and recovery | 同一条件的两个进程恰有一个成功；分别模拟条件写入前后日志保存失败、提交响应丢失和进程退出。没有历史证明的旧任务返回 `publication_unknown`。/ Exactly one of two processes with the same condition succeeds. Separate cases simulate journal save failures before and after a conditional write, a lost submission response and a worker exit. An old attempt without history remains `publication_unknown`. |
| 会话与回滚 / Sessions and rollback | V1/V2 旧会话 SHA-256、Range 和解码；回滚使用新的指针身份；只读审计覆盖六个版本和竞争失败对象。/ V1/V2 old sessions pass SHA-256, Range and decoding checks. Rollback creates a new pointer identity. An independent read-only audit includes all six versions and the losing candidate. |
| 上传及处置 / Upload and disposal | 取消后复用确认片，只传剩余一字节；终态 observer 失败不再提交；活动锁拒绝清理；错误目标拒绝 Abort；丢失 Abort 响应不将 `NoSuchUpload` 当作确认。/ Reuse a confirmed part after cancellation and send just the remaining byte. A terminal observer error does not repeat the commit. An active lock blocks cleanup; a wrong target blocks abort. A missing upload after lost abort acknowledgement does not prove success. |
| 截止时间 / Deadlines | 独立 PHP 检查整体、指定阶段及单对象时钟；非预算阶段、新建对象不继承前一对象的已耗时间。SDK Range 测试让读取延迟，并确认失败时流会关闭。/ An isolated PHP check covers overall, stage and per-object clocks. An unbudgeted stage and a newly created object do not inherit elapsed time from the earlier stage or object. The SDK Range test delays the read and verifies that the stream closes on failure. |

第二轮的矩阵尚未逐格关闭。测试覆盖指针提交前后日志保存失败、历史提交不可见和旧会话保留。未实测内容包括实际请求阻塞取消时限、跨主机服务行为，以及涉及删除的部分场景；远端版本删除按契约不提供。完整实测范围见[报告](F25.md)。
Round two does not close each matrix cell. The fixture covers journal failures before and after pointer submission, unavailable commit history and retention of old sessions. Unexercised areas include cancellation latency of blocked requests, cross-host service behavior and some disposal cases. There is no remote version deletion API. See the [report](F25.md) for the exercised scope.

## 第二轮独立审查修复实测
## Round-two independent-review fix coverage

下列记录对应本轮新增回归，按实际断言列出；既有矩阵的 R/P/C 或前轮 A/B/C 编号不据此自动关闭。见[原始实验与复审命令](F25.md#round-two-independent-review-fixes)。
The following records list the assertions exercised in this fix. Existing R/P/C or earlier A/B/C matrix entries are not implicitly closed. See the [replays and review commands](F25.md#round-two-independent-review-fixes).

| 范围 / Area | 实测 / Observed | 限制 / Limit |
|---|---|---|
| A：覆盖与历史 / Coverage and legacy | 实际历史源码生成三档截断、旧完整媒体；缺源和同大小变更；新版针对部分视频、音频和所有档音频截断失败；短静音、非零起点及合法短尾；新封存释放后恢复；旧封存拒绝；历史 `building`、`prepared`、`attempted`、`published` 诊断，无重提；旧回滚拒绝并保留固定会话。 / Genuine historical truncated and complete media, missing and same-size changed source; current partial video/audio and all-rendition audio truncation failures; short silent media, nonzero start and valid short tail; restore new seal after release, reject old seal; diagnose historical journals without resubmission; refuse old rollback and retain pinned sessions. | 旧输入没有自动补验路径。 / No automatic upgrade path for historical inputs. |
| B：结束边界 / Completion boundaries | SDK 最终 HEAD、GET 关闭、延迟 PUT，整体/对象/阶段预算，暂停、取消以及终态观察者抛错；父子累计；Range 末次消费回调；清单/资产 HEAD；指针前超时、确认丢失且超时、迟到取消；跨进程核对恢复请求。 / SDK final HEAD, GET close, delayed PUT, overall/object/stage budgets, pause/cancel and terminal observer errors; parent/child accumulation; final Range callback; manifest/asset HEAD; pre-pointer expiry, lost acknowledgement with expiry and late cancellation; recovery traces across processes. | 本地 handler 的阻塞延迟，无真实 socket 时限承诺；不能撤销已运行回调的副作用。 / Blocking waits in a local handler, no live socket guarantee; callback side effects cannot be undone. |
| C：PHP 兼容 / PHP compatibility | 字符串键阶段预算加对象预算、单独预算、多个阶段、父子与嵌套对象、命名参数、无效限值；Storage 源码检查和 PHP lint。 / String-keyed stage budgets with object limits, standalone limits, multiple stages, parent and nested objects, named arguments, invalid limits, Storage source review and PHP lint. | 仅 PHP 8.5.13 实跑；PHP 8.0 实机未验证。 / Executed on PHP 8.5.13; PHP 8.0 execution unverified. |

本记录未逐号认领 A01–A20、B01–B20、C01–C10；以具名用例、请求轨迹和状态断言为准。
This record does not claim identifier-by-identifier closure of A01–A20, B01–B20 or C01–C10. Use the named cases, request traces and state assertions for verification.

最终请求轨迹中，七次指针 PUT 前均可在同一进程找到目标版本清单 GET，以及 52 个媒体对象和清单的 HEAD。测试替身对四次不可变对象 PUT 返回了 503；七次指针尝试和旧会话读取未产生对象 DELETE。
Before each of the seven pointer PUTs, the trace shows a manifest GET and HEADs for all 52 media objects and the manifest in the same process. The test handler returned 503 for four immutable object PUTs. The pointer attempts and old-session reads issued no object DELETEs.

## 首次可信 HEAD 的跨进程回归
## First trusted HEAD across process recovery

H01–H32 对应本次补充复审；H33 另测信号回调执行期间越过时限。每次调用由独立 PHP 进程运行，通过实际 S3 适配器和文件型 HTTP 替身提交与回读。见[复跑方法与基线记录](F25.md#first-trusted-head-review-follow-up)。
H01–H32 correspond to this follow-up review. H33 separately checks expiry inside the signal callback. Each invocation runs in a separate PHP process, using the S3 adapter and a file-backed HTTP handler. See the [replay instructions and baseline results](F25.md#first-trusted-head-review-follow-up).

| 用例 / Cases | 通过条件 / Verified behavior |
|---|---|
| H01–H05 | PUT 响应无版本号。首次 HEAD 在超时、暂停或取消前返回 `"1"`；恢复 `"01"` 或 `"2"` 只发 HEAD 并报告冲突，恢复 `"1"` 完整核实，提交字节为零。 / PUT response omits the version. First HEAD returns `"1"` before deadline, pause or cancellation is reported. `"01"` and `"2"` conflict after HEAD only; `"1"` passes full readback with no bytes submitted. |
| H06–H10 | PHP `null` 与字符串 `"null"` 双向替换均拒绝；PUT 响应已带 `"1"` 时仍固定完整 HEAD；错误 marker 或长度不建立快照。 / Reject replacement in either direction between PHP `null` and literal `"null"`. Persist the full HEAD even when PUT returned `"1"`; a wrong marker or length establishes no snapshot. |
| H11–H16 | PUT 实际成功但响应为 503，或进程在 `completing` 退出。恢复 HEAD 中断后保留 `verifying`；对象缺失只发 HEAD，换版冲突，原版只读核实。 / PUT commits before a 503 response or worker exit in `completing`. An interrupted recovery HEAD leaves `verifying`; absence issues HEAD only, a replacement conflicts and the original passes read-only verification. |
| H17–H22 | 10,485,777 字节、三片，实际走 Create、UploadPart、ListParts、Complete。Complete 响应版本缺失或已知、首次 HEAD 暂停/取消/超时、响应丢失后恢复和原版重验均覆盖；缺失时不重发任何 Multipart 写请求。 / A 10,485,777-byte object uses three parts, through Create, UploadPart, ListParts and Complete. Covers omitted and known Complete versions, first-HEAD pause/cancel/deadline, a lost response and unchanged-version recovery. Absence issues no further multipart write. |
| H23–H28 | 快照保存失败保留旧文件并报告 `checkpoint_io`；观察者抛错时快照已保存。`verify`、`request` 和对象时限均在可信 HEAD 后保留快照。迟到的 503 不固定身份，也不重试。 / Snapshot save failure retains the prior file with `checkpoint_io`; an observer error leaves the saved snapshot. A trusted HEAD is preserved on `verify`, `request` and object expiry. A late 503 establishes no snapshot and is not retried. |
| H29–H33 | 最终 HEAD 迟到或换版且取消时不发布正常成功；连续两次中断固定同一版本；已验证任务重验暂停只保留历史收据；信号回调耗尽预算时保存快照后报告 `deadline`。 / No normal success for a late final HEAD or replacement together with cancellation. Two interruptions preserve the same version. Paused reverification retains only the historical receipt. Expiry inside the signal callback reports `deadline` after the snapshot save. |

## 第三轮真实服务
## Round three live storage

S01–S35 逐项见[服务端矩阵](F25-rustfs.md#server-capabilities)。M 编号只用于第三轮。记录“正式 Multipart 阻塞”指服务端已接受实际分块，但 `ListParts` 不返回 SHA-256，正式 Complete 无法到达；此前 SDK / worker 回归只作各自边界的证据。
S01–S35 are listed in the [server matrix](F25-rustfs.md#server-capabilities). M IDs belong to round three only. “Production Multipart blocked” means real parts were accepted but SHA-256 was absent from `ListParts`, so production Complete could not be reached. Earlier SDK and worker cases establish only their respective boundaries.

| ID | 条件及实测 / Trigger and observation | 结果、入口与边界 / Status, entry and boundary |
| --- | --- | --- |
| M01 | 首片落盘后进程退出 / Exit after first durable part | `passed_real_storage` 中断与保留 / interruption and retention; `transfer.ndjson`, same UploadId, 5,242,880 repeated bytes; completion blocked |
| M02 | 第二片落盘后退出 / Exit after second durable part | `passed_real_storage` 中断与保留 / interruption and retention; same UploadId, 10,485,760 repeated bytes; completion blocked |
| M03 | 最后一片落盘后退出 / Exit after last durable part | `passed_real_storage` 中断与保留 / interruption and retention; same UploadId, 10,485,777 repeated bytes; completion blocked |
| M04 | 真实首片 200 后、本地回执前退出 / Exit after real first-part 200 and before checkpoint | `passed_real_storage` 中断与保留 / interruption and retention; no durable part beforehand, repeats 5,242,880; completion blocked |
| M05 | 真实 Create 后、本地记录前退出 / Exit after real Create before local record | `passed_real_storage`; `initiating`, no adoption, no second Create; ownerless upload counted in experiment inventory |
| M06 | 正式 Complete 发送前退出 / Exit immediately before production Complete | `blocked` on RustFS; `passed_local_double` in first-round F cases |
| M07 | 服务端真实 Complete，客户端丢失响应 / Real Complete, response lost | `blocked` on production Multipart; `passed_sdk_handler` via snapshots and first-head; real PUT analogue in `transfer.ndjson` |
| M08 | 正式 Complete 后 verifying 保存失败 / Save fails after production Complete | `blocked` on RustFS; `passed_sdk_handler` via snapshots C cases |
| M09 | 可信 HEAD 后 GET 前退出 / Worker exit after trusted HEAD before GET | `passed_local_double` in snapshot tests; true exit not replayed on RustFS, control interruption is M28 |
| M10 | 完整 GET 中退出 / Worker exit during full GET | `passed_local_double` in snapshot tests; `not_tested` on RustFS |
| M11 | GET 短读后新进程恢复 / Short GET then fresh process | `passed_sdk_handler` via readback and snapshots; `not_tested` on RustFS |
| M12 | 最终 HEAD 前退出 / Exit before final HEAD | `passed_local_double` in snapshot tests; `not_tested` on RustFS |
| M13 | 最终 verified 保存前退出 / Exit before persisting verified | `passed_local_double` in snapshot tests; `not_tested` on RustFS |
| M14 | 连续两次中断 / Two consecutive interruptions | `passed_sdk_handler` via first-head H31; `not_tested` on RustFS |
| M15 | 恢复时源摘要变更 / Source digest changes | `passed_real_storage` in an incomplete live job; `ownership.ndjson`, identity rejected locally, no remote requests |
| M16 | 源文件同长度变更 / Same-size source mutation | 同 M15，独立 PHP 进程 `identity_conflict` / same M15 observation, fresh worker reports `identity_conflict` |
| M17 | 恢复时 UploadId 不存在 / UploadId absent at resume | `passed_local_double` for resume; `passed_real_storage` for raw ListParts after Complete/Abort (S35), not the live resume scenario |
| M18 | 远端某片换身份 / A remote part changes identity | `passed_local_double` in first-round B cases; `not_tested` on RustFS |
| M19 | ListParts 无法对账 / ListParts lacks reconciliation proof | `unsupported_capability`; real ListParts 200 but no SHA-256, no verified or Complete |
| M20 | 同 checkpoint 竞争 / Same-checkpoint contention | `passed_real_storage`; `ownership`, independent workers rejected with `busy` before remote requests |
| M21 | 不同任务竞争同一目标 / Different checkpoints contend for same target | `passed_local_double` production transfer; `passed_real_storage` for raw conditional PUT/Complete and production media pointer, which are separate paths |
| M22 | 已有远端目标不可覆盖 / Existing target must not be overwritten | `passed_real_storage` for direct conditional PUT/Complete; production adapter guarded by earlier fixture replay |
| M23 | 错目标、桶或 scope / Wrong target, bucket or scope | `passed_real_storage` wrong-target/scope Abort blocked locally; transfer binding and wrong bucket `passed_local_double` |
| M24 | 暂停后恢复 / Resume after pause | `passed_real_storage` for PUT after trusted HEAD; no repeat submission; Multipart continuation to success blocked |
| M25 | 取消保留现场 / Cancellation retains state | `passed_real_storage` for PUT after trusted HEAD; no repeat submission; Multipart continuation to success blocked |
| M26 | 整体超时后恢复 / Overall deadline and resume | `passed_real_storage` for PUT after trusted HEAD and real wall-clock delay in the client; no repeat submission |
| M27 | 阶段截止后恢复 / Stage deadline and resume | `passed_sdk_handler` via deadline modes, no real Multipart completion; production media `publish_commit` deadline tested before write |
| M28 | 首次可信 HEAD 与控制异常 / First trusted HEAD with control interruption | `passed_real_storage` for PUT: saved `verifying`, skipped GET, fresh process read-only; Multipart remains `blocked` |
| M29 | 首次可信 HEAD 后对象被替换 / Replacement after first trusted HEAD | `passed_real_storage` on PUT; test admin changes owned object, then production resume HEAD only, `conflict` |
| M30 | 首次可信 HEAD 后对象消失 / Object absent after first trusted HEAD | `passed_real_storage` on PUT; test admin removes owned object, production resume HEAD only, `verifying`, zero writes |

| 其余验收项 / Remaining area | 状态及证据 / Status and evidence |
| --- | --- |
| Range 正常、越界、换版 / Normal, out-of-bounds and replaced | `passed_real_storage` via `rustfs-range.php`; invalid argument/budget `passed_unit`; actual malformed 200, headers, short and overrun responses `passed_sdk_handler`; true network disruption `not_tested` |
| 六版本、并发、ABA、回滚 / Six versions, races, ABA and rollback | `passed_real_storage` via `asset-media.py`, `asset-audit.py`, `rustfs-races.php`; one pair of separate media-writer processes, 20 direct PUT and five direct Complete races; same-version media-name contention and cross-host `not_tested` |
| 旧会话、媒体缺陷 / Retained sessions and media integrity | `passed_real_storage` retained V1/V2 readback and six decodes; prior truncated media and old seals `passed_local_double`, original worker and true FFmpeg used, with historical coverage still enforced |
| 长媒体 / Long media | `f24-long.out`: local real FFmpeg, 2,050 s, no audio, pause and reuse of 1,027 files in a fresh process; long asset publication, live verification interruption and remote resource peaks `not_tested` |
| Abort/清理 / Abort and disposal | `passed_real_storage` one/two parts, acknowledged/lost Abort, resume/cleanup lock and identity rejection; invalid MAC, protected verifying/unknown/attempted/published inputs retained under prior tests; other live cleanup permutations `not_tested` |
| 未确认旧发布 / Superseded unknown attempts | `passed_local_double` for superseded old attempted intent with no proof; `passed_real_storage` for V5 confirmed recovery and subsequent supersession, and V6 recovery without repeating pointer PUT |
| 磁盘、内存、吞吐 / Disk, memory and throughput | `passed_real_storage` within sampled [scope](F25-resources.md); exact unlinked allocation, terminal stress, real-network peak, 1 GiB and eight workers `not_tested` |
| 资源上限 / Resource limits | `passed_unit` for Range and direct plan probes one byte below, at and above the 16 MiB threshold, 64 GiB default object limit and 10,000-part limit (`budget-plan.out`); live payloads also straddled the 16 MiB threshold. Multi-GiB transfer and full asset/checkpoint limit matrix `not_tested` |
| 远端 seek、直接流式输出、跨主机、通用媒体恢复和历史远端 GC / Remote seek, direct streaming, cross-host, generic media resume and remote retention GC | `deferred`; scope requires separate protocol/resource qualification and deployment evidence |

## Multipart P1 复测
## Multipart P1 replay

| 场景 / Cases | 补充结果 / Follow-up result |
| --- | --- |
| C01–C20 | [原始协议矩阵](F25-rustfs.md#multipart-p1-follow-up)核对真实裸 SDK XML、HTTP、分块会话存续与最终目标正文。空缺、混用摘要和省略清单分块也有成功响应。 / The [raw SDK matrix](F25-rustfs.md#multipart-p1-follow-up) includes wire XML, HTTP, session survival and the actual body. The service can accept missing or mixed checksums and omitted parts. |
| M01–M04 | 独立 PHP worker 真退出；同 UploadId 恢复，分别重传已有的首片、前两片、全三片和首片，总提交每次 10,485,777 字节，复用 0；正式 Complete、GET 和 `verified` 仍阻塞。 / Actual process exits, original upload ID survives; each resume submits 10,485,777 bytes with zero reuse. Production Complete, GET and `verified` remain blocked. |
| M05 | Create 已成功时退出；`initiating` 恢复零请求，无猜测归属或二次 Create。 / Exit after successful Create; `initiating` makes no requests and does not adopt or recreate an upload. |
| M06–M07 | 正式 Complete 前退出、Complete 响应丢失在真实 RustFS 仍 `blocked`；旧 SDK 保留已提交/丢响应对照，真实 PUT 另做丢响应验证。 / Live production multipart cannot reach these boundaries. SDK fixtures and the separate live lost-PUT case cover their own paths. |
| M08–M13 | 真实 PUT 加客户端故障注入：提交证据保存失败、可信 HEAD 后退出、GET 中退出、短读、末次 HEAD 前退出、写入 `verified` 前退出；独立 PHP 恢复只发 HEAD/GET/HEAD，完整回读，零写。正式 Multipart 对应分支 `blocked`；短读由客户端截断已收到的流模拟。 / Live PUT with deliberate client-side faults at each boundary; fresh PHP resumes perform full read-only verification. Production multipart remains blocked; the short read is injected at the client. |
| M14 | 真实 PUT 连续暂停、短读两次后由第三个 PHP 进程验证，提交仅一次。 / A real PUT survives two consecutive client interruptions and verifies in a third PHP process, with one submission. |
| M15–M16、M20、M23 | 已暂存的真实会话拒绝源摘要改动、等长改动和锁竞争；错误 scope、目标不能 Abort，错误桶有 SDK/单元对照。 / Live session rejects changed source bytes and lock contention. Wrong scope or target cannot abort, with wrong bucket covered by controlled tests. |
| M17–M18 | 独立管理进程只对隔离桶指定会话执行 Abort 或等长换片。正式恢复分别得到 `missing_upload` 或重传后 `part_mismatch`；不重建会话。 / An independent process aborts or replaces a part in the isolated bucket. Production recovery reports `missing_upload` or retransmits and reports `part_mismatch`, without creating a session. |
| M19 | 严格清单拒绝；部署显式禁用时 `unsupported_multipart`，零请求且历史检查点不改；SDK 有字段对照仍可成功。 / Strict reconciliation fails. Explicit disablement makes no requests and preserves the checkpoint; the SDK handler with checksums still succeeds. |
| M21–M22 | 正式 PUT 两独立检查点竞争同一键，独立回读获胜正文；后续任务只发 HEAD，拒绝覆写。裸 SDK 条件 Complete 竞争与正式 Multipart 分开判定。 / Two independent production PUT jobs compete for one key, and an independent GET verifies the winner. Existing target is rejected after HEAD. Raw SDK conditional Complete is a separate result. |
| M24–M30 | 真实 PUT 后暂停、取消、整体与 `verify` 时限、可信 HEAD 后只读续验，实测换版和消失无重写；Multipart 完成仍 `blocked`。 / Live PUT covers pause, cancel, elapsed and verify-stage budgets, read-only recovery, replacement and disappearance; production multipart completion remains blocked. |
