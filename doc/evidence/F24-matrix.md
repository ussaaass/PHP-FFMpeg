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

使用 [CLI](../../experiments/f24/recovery.php)；独立工作目录含 input.mp4 和权限 0700 的 private，F24_KEY 由密钥服务注入至少 32 字节，F24_JOB 稳定且唯一。勿公开状态或调试事件。每行是单独 PHP 进程，按需选用；撤销 pause 或 cancel 文件后再恢复。不把 failed 报告当作可重试判据。
Use the [CLI](../../experiments/f24/recovery.php) with input.mp4 and a private directory (0700) under a separate work directory. Inject at least 32 bytes via F24_KEY from a secret service and a unique stable F24_JOB. Keep state and debug events private. Each command runs a separate process; choose as appropriate and clear pause or cancel flags before resuming. A failed report alone does not authorize retry.

```sh
php experiments/f24/recovery.php "$work" default
F24_EVENTS=yes F24_PAUSE_AT=validated:low php experiments/f24/recovery.php "$other" start
php experiments/f24/recovery.php "$other" status
php experiments/f24/recovery.php "$other" resume
php experiments/f24/recovery.php "$other" previewCleanup
php experiments/f24/recovery.php "$other" cleanup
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
