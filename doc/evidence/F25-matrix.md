# F25 第一轮故障矩阵
# F25 round-one fault matrix

`执行` 表示有限范围的本地受控替身注入；SDK 行使用已安装的官方 PHP SDK 和 HTTP 替身。没有任何新生产源码的真实 S3/RustFS 复验。本轮不会发布媒体、不会更新指针、不会中止或删除任何远端资源。
`Executed` refers to bounded local fault injection; SDK rows use the installed official PHP SDK with an HTTP substitute. No production-path test against real S3 or RustFS ran. This round does not publish media, move a pointer, abort or delete remote resources.

| 编号 / IDs | 范围 / Coverage | 执行边界 / Execution boundary |
| --- | --- | --- |
| A01–A06 | 小对象、正常分段、恰好一/两片、17 字节尾片、零字节 / Small Put, multipart, exact one/two parts, 17-byte tail and empty object | 执行：跨进程 PHP worker，独立从替身文件计算 SHA-256 / Executed: PHP worker and independent digest of the fixture object |
| A07–A10 | 软链接源、对象及分块预算、可选 SDK 缺失 / Symlink source, object and part budgets, missing optional SDK | 执行：超限计划无需巨型文件；另用 SDK 3.415.6 注入 HTTP / Executed: over-budget plan without huge files; SDK 3.415.6 exercised separately |
| B01–B08 | 首/次/末片失败、重试耗尽、服务已写后退出 / First, second and last part failure, retry exhaustion, exit after remote write | 执行：进程退出、模拟 transport error；真实网络超时与丢包待测 / Executed: process exits and simulated transport errors; real socket timeout and packet loss pending |
| B09–B10 | 分片长度/内容证据 / Part length and content evidence | 执行：同长度错误摘要、少 1 字节以及缺片均会重传；另核对官方 SDK 长度解析 / Executed: wrong same-length digest, one-byte-short part and missing part all cause retransmission; SDK length parsing checked separately |
| C01–C06 | 跨 PHP 进程、状态保存前退出、持锁进程 SIGKILL / Cross-process resume, exit before part checkpoint, killing lock owner | 执行：新进程复用证据匹配片，无需重传确认首片；没有对 PHP 退出时仍在运行的真实远端请求作承诺 / Executed: new processes reuse proof-matched parts; remote requests surviving process exit were not modeled |
| C07–C10 | 会话消失、分页、重复、超额 / Missing session, pagination, duplicates and extras | 执行：缺失会话、乱序两片页、1001 条合成页、循环与重复标记、超出三片计划的第四片；未复验远端真实 Abort 生命周期 / Executed: missing session, shuffled two-part pages, 1001 synthetic part entries, looping and duplicate markers, and a fourth part outside a three-part plan; no live Abort lifecycle test |
| D01–D10 | 源与计划、Bucket、Key、Endpoint、清单 / Source, plan, bucket, key, endpoint and manifest | 执行：同大小/保留 mtime 修改、发送时突变、源路径移位后同字节恢复、恢复身份错配、分块或阈值变化、可信清单不符；自定义完整性策略无入口 / Executed: same-size and same-mtime changes, mutation during upload, identical bytes after moving the source, identity mismatch, part/threshold change and trusted manifest mismatch; no custom integrity strategy |
| E01–E10 | 状态截断、MAC、schema、分块形状和原子替换 / State truncation, MAC, schema, part shape and atomic replacement | 部分：截断、错 MAC、签名有效的 schema 和坏编号、模拟最终 rename 失败；偏移无独立字段，其他非法组合的专门注入待做 / Partial: truncation, bad MAC, signed invalid schema/number, injected final rename failure; offsets are derived; separate tests for remaining invalid combinations pending |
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
