# F25 对象存储使用指南
# F25 object storage guide

[F25 RustFS 1.1.0 严格 Multipart 复验](evidence/F25-native.md)：RustFS 1.1.0 只在本文所链接的固定部署组合通过严格 Multipart。1.0.4 必须显式关闭；未知端点先独立验收。
[F25 RustFS 1.1.0 strict Multipart replay](evidence/F25-native.md): Only the linked pinned RustFS 1.1.0 deployment passed strict Multipart here. Disable it on 1.0.4 and independently qualify unknown endpoints.


核心包可独立安装，FFmpeg、FFprobe 和 F24 工作流不需要 AWS SDK。使用 S3 适配器的应用可在自己的 Composer 环境运行 `composer require aws/aws-sdk-php`，或在独立目录安装后把其 `vendor/autoload.php` 传给示例。使用满足 SDK PHP 要求、且 API 模型含条件 PUT、条件 Complete 与分块 `ChecksumSHA256` 的版本。本次 SDK 3.415.6 自身要求 PHP `>=8.2`；核心包最低 PHP 8.0，安装时仍按应用选定依赖的 Composer 平台要求核对。
Install the core package independently; FFmpeg, FFprobe and F24 do not need the AWS SDK. For the S3 adapter, run `composer require aws/aws-sdk-php` in the application or in a separate directory and pass that directory's `vendor/autoload.php` to the example. The SDK model must include conditional PUT, conditional Complete and per-part `ChecksumSHA256`. The tested SDK 3.415.6 itself requires PHP `>=8.2`; core starts at PHP 8.0. Verify the Composer platform requirements for the application's selected dependencies.

[可运行示例](../examples/f25.php)只接受显式配置的环回测试桶。由隔离服务的管理入口创建空的 `f25-…` 测试桶，并把端点、桶、作用域、临时凭据分别传入 `F25_TEST_ENDPOINT`、`F25_TEST_BUCKET`、`F25_TEST_SCOPE`、`F25_TEST_ACCESS`、`F25_TEST_SECRET`；独立 SDK 路径用 `F25_SDK_AUTOLOAD`。`F25_CHECKPOINT_KEY` 由应用私有保管，至少 32 字节，跨进程必须相同。目录应为 POSIX 私有目录（`0700`），检查点和封存不能当作普通日志。应用客户端配置 `retries: 0`，重试由 F25 管理。
The [runnable example](../examples/f25.php) accepts only an explicitly configured loopback test bucket. Create an empty `f25-…` bucket through the isolated service's administrative entry point. Set `F25_TEST_ENDPOINT`, `F25_TEST_BUCKET`, `F25_TEST_SCOPE`, `F25_TEST_ACCESS` and `F25_TEST_SECRET` to its endpoint, bucket, scope and temporary credentials. Set `F25_SDK_AUTOLOAD` for a separate SDK install. Keep `F25_CHECKPOINT_KEY` private, at least 32 bytes, and stable across processes. Use a private POSIX directory (`0700`) and keep checkpoints and sealed manifests out of ordinary logs. Configure `retries: 0` in the SDK; F25 owns the retries.

启用 `F25_QUALIFIED_CONDITIONS=1` 前验证必要的条件创建。示例只在 `F25_QUALIFIED_MULTIPART=1` 时启用正式 Multipart：先验收 `ListParts` 返回每片 SHA-256、条件 Complete、分块响应 checksum 和 Abort。启用 `F25_QUALIFIED_RANGES=1` 前验收准确的 206、`Content-Range`、`If-Match` 及版本语义。启用 `F25_QUALIFIED_CAS=1` 前验收并发条件创建和更新。这些开关由调用方声明，不自动探测。
Before setting `F25_QUALIFIED_CONDITIONS=1`, verify conditional creation. The example enables production multipart when `F25_QUALIFIED_MULTIPART=1`: qualify per-part SHA-256 from `ListParts`, conditional Complete, checksums in part responses and Abort first. Before enabling `F25_QUALIFIED_RANGES=1`, verify exact 206, `Content-Range`, `If-Match` and version handling. Before enabling `F25_QUALIFIED_CAS=1`, test concurrent conditional creation and updates. These switches are caller attestations; they do not probe the endpoint.

`S3ObjectStorage` 的尾部命名参数 `strictMultipart` 默认 `true`，保留原有严格模式。实测 RustFS 1.0.4 不提供逐片 SHA-256，请传 `strictMultipart: false`。新 Multipart 计划在发送任何请求或保存上传意图前抛出 `unsupported_multipart`（`configuration`）；原 `ready` / `uploading` 检查点保留，已有提交仍可只读复核，已有安全归属的会话仍可清理。默认 16 MiB 阈值不变；不会自动改用 PUT。见 [RustFS 资格报告](evidence/F25-rustfs.md)。
The trailing named argument `strictMultipart` on `S3ObjectStorage` defaults to `true` and retains strict behavior. Pass `strictMultipart: false` for the tested RustFS 1.0.4 deployment, which omits per-part SHA-256. A new multipart plan raises `unsupported_multipart` (`configuration`) before any request or persisted intent. Existing `ready` and `uploading` checkpoints are retained; existing commits can still be checked read-only and owned sessions can still be cleaned up. The default 16 MiB threshold remains in effect with no automatic switch to PUT. See the [RustFS qualification report](evidence/F25-rustfs.md).

创建 `$task` 私有目录并准备已写完的 `$file`。示例将 `$job` 同时作为任务名与远端键。大于等于 16 MiB 的文件用 Multipart，小文件走 PUT。以下命令分别在独立 PHP 进程执行，恢复时保持源文件、任务名、存储、阈值和密钥一致。
Create a private `$task` directory and a finished `$file`. The demo uses `$job` as both the job ID and the object key. Files of at least 16 MiB use Multipart; smaller files use PUT. Each command runs in a separate PHP process. Keep the source, job, storage, threshold and key consistent on resume.

```sh
php examples/f25.php upload "$task" "$job" "$file"
php examples/f25.php status "$task" "$job" -
php examples/f25.php resume "$task" "$job" "$file"
php examples/f25.php range "$task" "$job" "$job"
```

创建 `$task/pause` 或 `$task/cancel` 可分别请求暂停或取消；移除该控制文件后显式恢复。例程设置整体 180 秒、核实阶段 90 秒及发布提交阶段 30 秒；阻塞请求受独立传输时限限制。进度和 ETA 在 stderr 中，ETA 不适用时为 `null`。PUT / Complete 后首次可信 HEAD 先固定身份，随后才报告控制结果。`verified` 只代表对象经过完整读回 SHA-256 核实；Range 示例固定具体 `VersionId` 并比较协议身份，片段不具备独立内容认证。
Create `$task/pause` or `$task/cancel` for a cooperative pause or cancellation. Remove the control file before explicitly resuming. The demo sets a 180-second overall budget, 90 seconds for verification and 30 seconds for pointer commit; a separate transport timeout bounds blocking requests. Progress and ETA go to stderr and unavailable ETA is `null`. The first trusted HEAD after PUT or Complete pins identity before surfacing a control result. `verified` covers full readback of one object with SHA-256. The Range command pins a concrete `VersionId` and checks protocol identity; a range is not independently authenticated content.

为 V1、V2 各使用一个新的私有目录，目录以绝对路径传入；示例使用 F24 工作流正式生成本地发布，从认证检查点建立资产，再封存并恢复清单。`sessions` 在 V2 发布之前打开 V1；V2 成为正式版本后读取原 V1 会话的 master，再以新提交身份条件回滚。实际应用可遍历 `VersionSession::files()`，用 `read()` 流式读取核实或 `range()` 读取固定会话片段。
Use a fresh private directory for each version and pass absolute paths. The example generates a finalized local publication with F24, derives the asset from its authenticated checkpoint, and seals and restores the manifest. `sessions` opens V1 before publishing V2, reads the retained V1 master after V2 becomes current, then conditionally rolls back with a fresh commit identity. Applications can enumerate `VersionSession::files()` and use `read()` for verified streaming or `range()` for slices scoped to that session.

```sh
php examples/f25.php encode "$v1" media "$source1"
php examples/f25.php publish "$v1" publish-v1 V1
php examples/f25.php encode "$v2" media "$source2"
F25_EXPECT_OLD_VERSION=V1 php examples/f25.php sessions "$v2" publish-v2 V2
```

F24 编码中断后使用同目录、`media` 任务名和源文件运行 `encode-resume`。若发布响应未知，用原目录、任务名和版本重新运行 `publish`，并检查正式状态；不要分配新的发布任务来覆盖。`published` 指在条件下成功更新稳定 `current` 的已验证资产。`publication_unknown` 表示不能证明先前尝试的结果，`superseded` 表示已有核实历史但不再是当前版本。F23 RunReport 只记执行报告，不是媒体验证或远端提交证明。
Resume interrupted F24 encoding with `encode-resume` and the same directory, `media` job and source. If the publish response is unknown, run `publish` with the original directory, job and version, then inspect the outcome. Do not allocate another task to overwrite it. `published` identifies a verified asset whose `current` was conditionally installed. `publication_unknown` means an earlier attempt cannot be proven; `superseded` preserves confirmed history for a version that is no longer current. F23 RunReport is an execution report and does not prove media validity or remote commitment.

```sh
php examples/f25.php preview-cleanup "$task" "$job" "$job"
php examples/f25.php abort "$task" "$job" "$job"
php examples/f25.php release-local "$task" "$job" "$job"
```

`abort` 是显式放弃：只处理检查点绑定的未完成 Multipart。`abort_unknown` 需要保留现场，不能据此删除其他会话。只有在确认放弃本地任务记录且预览允许时才执行 `release-local`；它不删除正式媒体、源文件、远端对象和历史版本。详见[完整规格](specs/SDD-20261230-f25-object-storage-resume.md)和[隔离验收](evidence/F25-rustfs.md)。
`abort` is explicit abandonment of an incomplete multipart session bound to the checkpoint. Retain the record on `abort_unknown`; do not infer ownership of other sessions. Run `release-local` only after deciding to discard the local task record and confirming the preview allows it. It leaves finalized media, source files, remote objects and historical versions intact. See the [full contract](specs/SDD-20261230-f25-object-storage-resume.md) and [isolated qualification](evidence/F25-rustfs.md).
