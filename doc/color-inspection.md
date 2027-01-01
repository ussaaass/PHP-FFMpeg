# 本地 MP4 色彩信令检查 / Local MP4 color signaling inspection

安装项目依赖后运行[完整示例](../examples/color-inspection.php)。仅用于可信、只读、无并发写入的规范绝对路径。示例以只接受 SDR 的宿主为例，将其他情况交人工处理，输出决策和完整 JSON。返回码 0 表示完成请求的模式，1 表示停止，2 表示参数错误。库不调用后续转码、不产生媒体、不改变默认行为。

After installing project dependencies, run the [complete example](../examples/color-inspection.php) with a canonical absolute path to a trusted, immutable local file. The example routes anything except verified SDR to an operator and prints the decision and entire JSON report. Exit 0 means the requested mode completed, 1 means inspection stopped, 2 means invalid usage. No media is written and no encoding policy is changed.

```sh
php examples/color-inspection.php /absolute/path/input.mp4 quick
php examples/color-inspection.php /absolute/path/input.mp4 full
```

```php
use FFMpeg\Inspection\ColorInspector;

$service = new ColorInspector(ffprobe: 'ffprobe', ffmpeg: 'ffmpeg', timeout: 60);
$declarations = $service->inspect($path);
$report = $service->inspect($path, ColorInspector::FULL, static fn(): bool => false);
$confirmed = $report['status'] === 'verified';
```

`quick` 默认只读取 FFprobe 的容器和首个视频流声明；`declaredTransfer` 仅为单字段解释。`full` 另读 MP4 nclx、首帧 trace_headers VUI、全部包参数集与 SEI、所有解码视频帧及可选 AAC 时钟。只有 `verified` 才给 `signal` 和 `hdr10Signaling`，其余均为 null。`checks` 中 passed 为该步已完成，stopped 为首个停止点，not_run 为未到达，not_requested 为该模式不检查。未完成身份复查时仅保留诊断事实。`reason` 和 `stoppedAt` 可直接分支，未知原因保守转人工。

Default `quick` reads FFprobe format and first video stream declarations only. `declaredTransfer` interprets a single field. `full` also reads MP4 nclx, initial VUI via trace_headers, every packet's parameter sets and SEI, decoded video frames and optional AAC timing. Only `verified` supplies non-null `signal` and `hdr10Signaling`. In `checks`, passed means completed, stopped marks the first failure, not_run means unreached, not_requested means outside this mode. Without final identity confirmation, treat observations as diagnostic only. Branch on `reason` and `stoppedAt`; route unknown reasons to review.

## 支持范围 / Scope

|确认 / Signal|编码与声明 / Required declarations|静态数据 / Static metadata|
|---|---|---|
|SDR|avc1 H.264 yuv420p 8 bit, BT.709 (1/1/1)|无 / none|
|PQ|hvc1 HEVC Main 10 yuv420p10le, BT.2020 / ST 2084 / BT.2020 non-constant (9/16/9)|P3-D65 + MDCV + CLL，限本子集 / restricted HDR10 signaling only|
|HLG|同一 HEVC 组合，ARIB STD-B67 / same HEVC with ARIB STD-B67 (9/18/9)|无 / none|

非分片 MP4，单视频轨 0，单描述、单 mdat，有限范围、左置 4:2:0、逐行、方形像素、起点零、无重排，25 或 24000/1001 恒帧率；160×90、320×180、1280×720 或 1920×1080。可选轨 1 为 48 kHz 单声道 AAC LC，预卷 1024。无章节。严格白名单可能拒绝其他合法文件。PQ 要求首帧或配置已有静态声明，母版峰值 400/1000/4000，黑位至多 1，0 < MaxFALL ≤ MaxCLL ≤ 母版峰值。此结论不等于 HDR10 认证、像素正确、映射或显示质量验证。

Non-fragmented MP4, video track 0, one sample description and one mdat, limited range, left 4:2:0, progressive square pixels, zero origin, no reordering, constant 25 or 24000/1001 fps; 160×90, 320×180, 1280×720 or 1920×1080. Optional track 1: mono 48 kHz AAC LC with 1024 priming. No chapters. The strict allowlist may reject other valid files. PQ requires static declarations by frame zero, mastering peak 400/1000/4000, minimum at most 1 and 0 < MaxFALL ≤ MaxCLL ≤ mastering peak. This checks signaling only. HDR10 certification, pixel accuracy, tone mapping and display quality are outside scope.

`facts.stream` 为 FFprobe 原字段，缺项 null 并列入 `missing`，未知值保留；`bitDepth` 从已知 `pix_fmt` 推导。`nclx`/`vui` 顺序为原色、传递、矩阵、范围（nclx 原始字节、VUI 位）。`metadata.static` 为码流 SEI，坐标单位 1/50000，亮度单位 1/10000 cd/m²，CLL/FALL 为 cd/m²；`events` 的 -1 表示配置。`side`、`packetSide`、`frameSide` 为流、首个包附加类型集合、帧类型计数。未到达的阶段可无相应键。

`facts.stream` preserves FFprobe values, with absent keys null and listed in `missing`; unknown values remain distinct. `bitDepth` derives from a recognized `pix_fmt`. `nclx`/`vui` contain primaries, transfer, matrix and range (raw byte vs flag). `metadata.static` comes from SEI; coordinates use 1/50000, luminances 1/10000 cd/m², CLL/FALL cd/m². Event index -1 denotes configuration. `side`, `packetSide`, `frameSide` show stream types, first nonempty packet types and frame counts. Unreached stages may omit fields.

## 停止处理 / Stop handling

|status|常见 reason / Examples|建议 / Action|
|---|---|---|
|incomplete|video.missing, stream.missing, nclx, vui.missing, static.missing|索取完整声明 / request missing information|
|inconsistent|conflict, stream.conflict, depth.conflict, parameter.change, static.change, frame.color, frame.static|隔离冲突并人工核查 / isolate and review|
|unsupported|codec.unsupported, pixel.unsupported, profile, color, tracks, geometry, reorder, clock, audio.duration|保留事实，另选流程 / keep facts and use another workflow|
|unsupported|hdr10plus, t35, dolby.config, dolby.layer, dolby.rpu, icc.unsupported, side.unsupported, frame.side, sei.unknown|保留原件，不剥除 / preserve source and side data|
|unavailable|tool.ffprobe, tool.ffmpeg, tool.trace_headers|检查工具路径与构建 / check tools and build|
|failed|local, identity, record, duplicate, record.missing, truncated, process, diagnostic, callback|检查文件、解码器或工具输出 / inspect file, decoder or diagnostics|
|limit, timeout, cancelled|budget, pressure, timeout, cancelled|停止并检查资源与授权 / stop and review budget or cancellation|

64 位 POSIX PHP 8+，可信 PATH 或绝对工具路径。quick 需 FFprobe MOV 解复用；full 另需 AVC/HEVC 解码器、FFmpeg trace_headers 和 null 输出，有音频时需 AAC 解码。无需 zscale、tonemap、GPU 或模型。完整模式顺序扫描和解码，明显比声明读取昂贵。上限 256 MiB、90000 帧、每个进程普通输出 1 MiB 或流式输出 128 MiB、compact 行 8192 字节。`cost` 为墙钟纳秒、进程数和读取字节。共享超时 (0,2400] 秒；无参闭包返回 true 请求取消，不能抢占阻塞的回调或系统调用。无效模式或超时参数抛 InvalidArgumentException。单链接文件和工具使用路径、设备、inode、大小及摘要复查；不防并发替换后还原。

64-bit POSIX PHP 8+, trusted PATH or absolute tools. Quick needs FFprobe MOV demuxing. Full additionally needs AVC/HEVC decoding, FFmpeg trace_headers and the null muxer, plus AAC decoding when present. No zscale, tonemap, GPU or model required. Full scans and decodes the video, at materially higher cost. Limits: 256 MiB, 90000 frames, 1 MiB normal or 128 MiB streaming output per process, 8192 bytes per compact line. `cost` reports elapsed nanoseconds, process count and bytes read. Shared timeout (0,2400] seconds; a no-argument closure returning true requests cancellation. Blocking callbacks and system calls cannot be preempted. Invalid mode or timeout throws InvalidArgumentException. Single-link files and tools are rechecked by path, device, inode, size and digest; concurrent replacement and restoration are outside the trust model.
