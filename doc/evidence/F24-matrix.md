# F24 准入差距
# F24 Admission gaps

基线 a89e760c，只读复核需求 7d2be7cc、规格、源码、测试和历史证据。下表保留开始时的判断，最终结果另记。其中文件故障模拟不等于真实断电。
Baseline a89e760c, checked against 7d2be7cc, the specification, code, tests and historical evidence. Initial assessment retained separately from final results. Storage injection is not power loss.

|项目 / Item|初始证据 / Initial evidence|缺口 / Gap|
|---|---|---|
|清理 / Disposal|pending|No API / 无接口|
|未引用代、临时写、异常暂存 / Unreferenced copies, partial writes and stages|partially_verified|normal finally only / 仅正常异常|
|磁盘 / Disk|implemented|bounds, no simultaneous samples / 无同时峰值|
|截止 / Time limits|automated_tested|overall and rendition, not phase / 缺阶段|
|双档复用 / Pair reuse|real_media_verified|two independent PHP long runs, not three tracks / 两次长测非三档|
|输入及计划 / Source and plan|partially_verified|identity not exhaustive / 变更未穷举|
|发布窗口 / Publication|automated_tested|real PHP exits and storage simulation / 真退出及模拟写失败|
|普通执行 / Shared execution|implemented|no paired timing / 缺配对计时|
|业务片源 / Business footage|unsupported|only generated fixtures available / 仅合成样本|
|报告 / Report|automated_tested|redaction and lifecycle / 脱敏与生命周期|
|收益及 F28 / Savings and F28|pending|no real position losses / 无实测中断位置|

## 保留策略
## Retention

同机私有 POSIX 根，固定可信写者。预览和变更只取原有任务排他锁，不请求目标锁：只处理私有副本，不操作目标；运行仍按目标、任务顺序。未决 publishing 须先由原计划核实。所有删除前先核实 HMAC、任务、路径、大小和摘要；首个删除前写入签名 disposal，保留原状态作为历史，禁止再恢复或复用 jobId。调用者须分别检查 failed、retained 和 status()['disposal']。空目录、锁、状态和未确认文件不删除。认证冲突抛异常。仅限无非协作并发修改的私有文件系统，不保证断电持久性。
Private POSIX root with cooperating writers only. Preview and mutation acquire only the existing exclusive job lock, never the target lock: private copies only. Execution keeps target then job order. Reconcile publishing with the original plan first. Check HMAC, job, paths, lengths and hashes before deletion. Sign disposal before first unlink, retain historical status and retire the ID permanently. Inspect failed, retained and status()['disposal']. Keep empty directories, locks, state and unproven entries. Authentication conflicts throw. No hostile concurrent mutation or power loss guarantee.

返回数组 `mode` 为 `release` 或 `abandon`；`files` 为本次已核对且尚在的相对路径到逻辑字节数映射，`bytes` 为其和；`deleted`、`failed` 仅表示本次 unlink 结果，`retained` 列出未确认归属的条目。锁、状态和档位空目录按契约保留，不列为失败。预览不会写标记。重复操作只处理剩余已签名媒体；不会承诺已缺失文件过去是否被库删除。只读列表仍会读完整清单并计算存在文件的摘要。
Result `mode` is `release` or `abandon`; `files` maps verified remaining relative paths to logical bytes and `bytes` is the sum. `deleted` and `failed` describe unlinks in this call, and `retained` lists unproven entries. Locks, state and empty rendition directories are retained by contract; they are not failures. Preview does not write a marker. Repeated disposal addresses remaining signed copies without claiming who removed a missing file. Preview reads the full inventory and hashes existing files.

|对象 / Object|处置 / Treatment|
|---|---|
|A 运行暂存 / Work|Runner finally; after death isolate for manual ownership and child checks / 崩溃后隔离、查子进程及归属|
|B 已验证副本 / Validated copy|Checkpoint, resume until explicit release or abandonment / 显式操作前可恢复|
|C 未入账代 / Unrecorded generation|Transfer interruption: retain for operator / 保留人工核对|
|D write-*|Atomic writer removes normally; never promote a partial / 不提升残写|
|E 意图暂存 / Intent stage|Only reconciliation under both locks / 仅双锁核实|
|F 已改名 / Renamed|Public, verify before completion; never remove / 公开目录永不清理|
|G 旧代 / Historical|Only signed references eligible / 仅处理签名引用|
|H 未知 / Unknown|No recursive scan or deletion / 不递归、不删除|
|I 协调锁 / Locks|Permanent, kernel lock lifetime, no PID inference / 常驻，内核释放|

`stageTimeout` 单位秒，默认 null。准入起算，进入 running 状态中的每个新阶段时重计，和整体及单档取最早者。`stage_timeout` 为累计阶段耗时超限，非停滞检测。同步复制、哈希及系统调用只能在 guard 响应；提交意图后只核实。探测计入准入或所在阶段。上限分别为 16 档、每档 4096 片和 16 GiB、列表 512 KiB、状态 16 MiB、输入 8192 秒、128 次；不保证能同时取满，另为暂存和副本留空间。
`stageTimeout` in seconds defaults to null. Starts at admission and resets per running stage; earliest of overall, rendition and phase applies. `stage_timeout` measures elapsed phase time, not inactivity. Synchronous copies, hashes and syscalls respond only at guards; reconcile after intent. Probing counts against admission or enclosing phase. Limits: 16 renditions, 4096 segments and 16 GiB each, 512 KiB playlist, 16 MiB state, 8192 seconds input and 128 attempts. Not guaranteed simultaneously; reserve extra staging and copy space.

## 调用
## Invocation

使用 [CLI](../../experiments/f24/example.php)；独立工作目录含 input.mp4 和权限 0700 的 private，F24_KEY 由密钥服务注入至少 32 字节，F24_JOB 稳定且唯一。勿公开状态或调试事件。每行是单独 PHP 进程，按需选用；撤销 private/pause 或 private/cancel 文件后再恢复。不把 failed 报告当作可重试判据。
Use the [CLI](../../experiments/f24/example.php) with input.mp4 and a private directory (0700) under a separate work directory. Inject at least 32 bytes via F24_KEY from a secret service and a unique stable F24_JOB. Keep state and debug events private. Each command runs a separate process; choose as appropriate and clear private/pause or private/cancel flags before resuming. A failed report alone does not authorize retry.

```sh
php experiments/f24/example.php default "$work"
php experiments/f24/example.php start "$other"
php experiments/f24/example.php status "$other"
php experiments/f24/example.php resume "$other"
php experiments/f24/example.php preview "$other"
php experiments/f24/example.php release "$other"
```

```php
$checkpoint = new \FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint($private, $jobId, $key);
$control = new \FFMpeg\Format\Hls\Workflow\WorkflowControl(
    observer: static function (array $event) {
        echo json_encode($event, JSON_THROW_ON_ERROR), PHP_EOL;
    },
    signal: static fn () => is_file($cancelFlag) ? 'cancel' : (is_file($pauseFlag) ? 'pause' : null),
    timeout: 7200, renditionTimeout: 3600, stageTimeout: 3000
);
$report = new \FFMpeg\Format\Hls\RunReport();
try {
    $result = $runner->executeResumable($plan, $checkpoint, $resume, $report, $control);
} catch (Throwable $error) {
    $status = $checkpoint->status()['status'] ?? $control->outcome();
}
// Explicit application decision only / 仅显式业务决定
if ($releaseCompleted) $summary = $checkpoint->cleanup();
if ($giveUpIncomplete) $summary = $checkpoint->abandon();
```

## 第三轮覆盖与限制
## Round-three coverage and limits

|组 / Group|已核实 / Verified|尚缺独立实证 / Evidence still missing|
|---|---|---|
|A 存储 / Storage|短写、复制拒绝、退出、原子改名拒绝、超大状态、等长损坏 / short write, copy refusal and exit, state exit, rename refusal, oversized state, equal-size corruption|真实 ENOSPC、跨设备与部分系统权限组合 / actual ENOSPC, cross-device and permission combinations|
|B 任务身份 / Identity|输入缺失、等长和异长变更、音轨移除、计划、码率、尺寸、顺序、目标、模拟工具版本变化拒绝；等字节源移位允许 / missing, equal- and unequal-size mutation, removed audio, plan/rate/size/order/target changes and injected tool version reject; byte-identical source relocation allowed|不同 FFmpeg 构建的同版本号不保证可区分 / same-version binaries need pinned deployment|
|C 状态 / State|错误签名、截断、六个合法签名但非法字段 / bad signature, truncation, six invalid signed fields|所有内层字段的变体 / all nested variants|
|D 编码 / Encode|低中高档真实进程中断和恢复 / actual low, mid and high encoder interruptions and resumes|逐类启动失败、成功但空输出、音轨和 GOP 不一致 / launch and false-success variants, missing audio and bad GOP|
|E 控制 / Control|历史提前取消、探测、信号和观察者；发布准备时限；真实规范化暂停、低档边界暂停、中档编码、校验、恢复和提交前取消、高档三组取消 / prior admission, probe, signal and observer; preparation deadline; real normalize and low pauses; mid encode, validation, restore and precommit cancellation, plus three high stops|所有暂停及取消触发点的独立实测 / separate test for each trigger point|
|F 异常退出 / Exit|父进程、复制、短写、发布前后、清理中断 / parent, copy, short write, commit windows and unlink interruption|断电、原子改名后每个微窗口 / power loss and each atomic-write micro-window|
|G 并发 / Concurrency|历史跨进程任务及目标竞争；任务锁冲突、发布持锁和未决状态阻挡清理 / prior PHP job and target contention; job lock and unresolved publication reject disposal|每种读写清理组合的跨进程矩阵 / cross-process matrix of every read/write cleanup pair|
|H 发布 / Publication|历史已占用、篡改、缺片、保存失败及完成拒绝；新三档发布 / prior occupancy, mutation, missing segment, failed final save, completed refusal; new ladder|全部调用方故障落点 / every application fault location|

崩溃后的 `running` 仅表示最后持久记录，不代表仍持锁；运营者确认无需恢复后可显式 `abandon()`。强杀 PHP 不保证 FFmpeg 同时终止。实验中的孤儿只写入独立旧暂存，新 PHP 可用新暂存接管，老暂存保留。不要根据进程名称或状态里的 PID 清理，使用应用掌握的进程句柄或服务进程组；不能证明归属就保留。
After a crash, `running` is the last durable snapshot, not a lock indicator; explicit `abandon()` is available once an operator gives up. SIGKILL of PHP does not guarantee FFmpeg terminates. The observed orphan wrote only to its old stage while fresh PHP used separate staging; the old stage remains. Do not clean up based on a process name or stored PID. Use application-owned process handles or a service process group. Keep entries whose ownership cannot be proven.

发布准备独立计时阶段 `publish_prepare`，包含输入身份复查和签名意图准备；`publishing` 意图保存后仍按原提交恢复协议。时限不能中断单次同步系统调用。清理是独立 API，不使用执行阶段时限。
`publish_prepare` has its own deadline covering input identity recheck and intent preparation. Once `publishing` intent is saved use the existing reconciliation protocol. A deadline cannot interrupt an individual synchronous system call. Cleanup is a separate API without execution stage deadlines.

迁移时只为新任务改用 `executeResumable()`，每次调用新建 `WorkflowControl` 和 `RunReport`，保留旧任务的根、密钥、输入字节和目标。现有普通运行暂存不能转作检查点。回退时继续用 `execute()` 启动新任务与新目标，先对既有 publishing 执行核实，按任务决定保留或显式放弃；不把已发布目录当作覆盖目标。不支持版本化、加密、硬件中途恢复和远端对象恢复。已运行验证的平台为本机 macOS POSIX 与两种 FFmpeg 构建；Linux 部署、网络文件系统、业务媒体和浏览器播放未在本轮作独立验证。F25 移交远端传输恢复，F28 仍只评估中途工作量，不改 F20 或 F23 公共契约。
Migrate new jobs only to `executeResumable()`, with fresh `WorkflowControl` and `RunReport` per invocation, retaining the existing job root, key, source bytes and target. Ordinary stages cannot become checkpoints. Revert by using `execute()` for new jobs and targets, reconcile prior publishing and decide per job whether to keep or abandon private copies. Never treat published media as an overwrite target. No versioned, encrypted, mid-encode hardware or remote-object recovery. This round ran on local macOS POSIX with two FFmpeg builds; it did not independently qualify Linux deployments, network filesystems, business footage or browser playback. F25 covers remote transfer recovery. F28 assesses lost mid-encode work only. F20 and F23 contracts are unchanged.

## 独立审查后的补测
## Additional checks after independent review

| 场景 / Scenario | 已核实 / Verified |
|---|---|
| 编码退出 0 但不完整 / Successful encoder with incomplete media | 单、全档和低中高各档截断；仅音频或仅视频截断；缺音轨、音频起点错位、音频及视频增尾、音视频间隙；都在首个受损档验收失败 / Single, all and individual rendition truncation; audio-only and video-only truncation; missing or offset audio; extended tails and gaps; each stopped on the first affected rendition |
| 清单、初始化与尾片 / Playlists, init and tails | 只有主清单、空档位清单、缺 init、缺片、删完整尾片、删一帧尾片、伪造总时长、损伤末片数据、越界引用、伪移分段边界；均无可信档位或发布。另注入退出 0 无产物和退出 79 / Only master, empty rendition playlist, missing init, missing segment, dropped full tail or single-frame tail, forged total duration, corrupted final payload, out-of-scope reference and false segment boundary; no accepted rendition or publication. Also injected exit 0 without output and exit 79 |
| 受控探测 / Supervised probe | 阻塞档位解码，取消及阶段超时均回收探测进程；唯一终态、无 ETA，恢复成功。验证持锁时释放和放弃拒绝。单独注入 61 秒延迟，实际 FFprobe 仍在 61.15 秒后完成校验并发布 / Blocked rendition decode is reaped on cancel and stage timeout; one terminal event and no ETA; resume succeeds. Disposal and abandonment refused during the validation lock. A separately injected 61 s delay let real FFprobe verify and publish after a 61.15 s validation stage |
| 旧认证记录与发布竞争 / Old authenticated states and publication races | 旧截断暂停、改名前、改名后、已完成均不能新增可信结果；三份合法旧记录恢复，保留已签署发布的 run、attempt 和 inode。未决发布的探测超时回收进程，原签名状态和暂存不变，重试完成原提交。清理竞争五次拒绝，核实后释放 51 个副本，三档独立解码通过 / Old truncated pause, pre/post-rename and completed states yield no new trusted result. Three valid histories resume, retaining run, attempt and inode for the signed publications. Pending publication probe timeout reaped the process and kept signed state and stage unchanged; retry finished the original commit. Five disposal race refusals; after reconciliation, 51 copies released and three renditions independently decoded |

真实文件损伤通过编码完成后修改实验私有文件模拟；阻塞 FFprobe、退出码及发布断点是注入。业务实拍、生产并发负载、真实磁盘耗尽、断电、Linux、网络文件系统、浏览器播放、任意 edit list、恢复到远端和 PHP 8.0 实机均未在本轮验证。历史记录和详细复跑入口见[验收证据](F24.md)。
Malformed files were injected into private fixture output after real FFmpeg encoding. Blocking FFprobe, exit codes and publish breakpoints were injected. Business footage, production parallel load, actual disk exhaustion, power loss, Linux, network filesystems, browser playback, arbitrary edit lists, remote recovery and an actual PHP 8.0 runtime were not validated this round. See [acceptance evidence](F24.md) for history and reproduction entry points.

最终运行时代码也复跑了 `storage.php`：复制、短写、半写退出及改名故障各保留上一个签名状态；第一清理者在签名处置保存后删除一项并中断，第二清理者持锁竞争被拒绝，随后两项 unlink 失败被报告，解除故障后仅清除两项并可重试，未知文件原样保留。
`storage.php` also ran against the final runtime code. Copy faults, short writes, partial-write exits and rename faults kept the prior signed state. With signed disposal saved, the first disposer removed one file and stopped; a competing disposer was denied while the lock was held. Two subsequent unlink failures were reported, both were released after removing the fault, retry was safe and unknown files remained unchanged.
