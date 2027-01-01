# 影片复杂度与测量复算（实验） / Title complexity and measurement replay (experimental)

安装现有依赖后运行[完整示例](../examples/complexity.php)。只给媒体时仅扫描；额外提供可信历史报告和独立清单中的 SHA-256 才试算。输出 JSON。退出码 0 表示扫描完成或试算可供讨论，1 表示停止或无候选，2 表示参数错误。两条分支都需要人工判断。

Run the [example](../examples/complexity.php) with the existing project dependencies. Supply the video alone for scanning. Add an archived report and its independently trusted SHA-256 for replay. Output is JSON. Exit 0 means scan completed or a comparison is available, 1 means stopped or no candidate, 2 means bad usage. Both paths require human review.

```sh
php examples/complexity.php /absolute/title.mp4
php examples/complexity.php /absolute/title.mp4 /absolute/report.json "$TRUSTED_SHA256"
```

```php
use FFMpeg\Ladder\{ComplexityAnalyzer, MeasuredLadder};

$service = new ComplexityAnalyzer(maxSeconds: 10, timeout: 60, ffprobe: 'ffprobe', ffmpeg: 'ffmpeg');
$analysis = $service->analyze($absolutePath, static fn(): bool => false);
$windows = $analysis['sampling']['windows'] ?? [];
if ($analysis['complete'] && isset($reportBytes, $trustedSha256)) {
    $trial = (new MeasuredLadder())->evaluate($analysis, $reportBytes, $trustedSha256);
    $availableForReview = $trial['evidenceComplete'] && $trial['candidateBps'] !== null;
}
```

## 扫描范围 / Scan contract

|项目 / Item|限定 / Required|
|---|---|
|平台 / Platform|64-bit POSIX, trusted FFprobe + FFmpeg 6.1.1 or 9.1, MOV demuxer, AVC decoder, scale (area), gray, rawvideo pipe, fps_mode passthrough|
|输入 / Input|可信、无并发写入的规范绝对路径 / trusted immutable canonical local .mp4 with ftyp, ≤64 MiB|
|视频轨 0 / Video 0|H.264, 1280×720, progressive, SAR 1:1, yuv420p 8-bit, BT.709 limited, no stream side data, origin 0, 25/1 CFR|
|音轨 1 / Audio 1|AAC LC mono 48000 Hz, origin 0, 1/48000, contiguous packets, priming 0 or 1024, final padding <1024; no other tracks|
|时长 / Duration|整秒 / whole seconds, 1..10 default, explicit maxSeconds 1..600, ≤15000 frames, declared frame count and duration required|
|资源 / Budget|timeout (0,600] s, up to 1800 s if maxSeconds >60; 2 MiB stream metadata, 10 MiB per streamed pipe, 1024 bytes per clock line|

逐帧核 PTS、时长和有效包大小，逐包检查 AAC 时钟。音轨限制沿用研究可比性，不参与特征；未核打包或发布时钟。按帧流式处理，不落地灰度文件。每次进程前和完成时复核媒体和工具路径、设备、inode、大小和摘要。共享截止时间，取消闭包返回 true 时停止；阻塞回调和系统调用无法强制抢占。仅适合可信输入与工具，不防恶意替换再还原。`cost` 给出墙钟纳秒、子进程数及读出字节。无 GPU、VMAF、SSIM 滤镜、H.264 编码器或打包依赖。

Frame PTS, durations, packet sizes and audio packet continuity are checked. Audio constraints preserve study comparability; audio does not enter scoring. Packaging and delivery clocks are outside scope. Gray frames stream in memory. Source and tools are rechecked by canonical path, device, inode, size and digest before each process and at completion. The shared deadline and optional cancellation closure (true stops) cannot preempt blocking callbacks or system calls. Trusted local use only; concurrent replace-and-restore is outside scope. `cost` reports wall nanoseconds, process count and output bytes. No GPU, VMAF, SSIM filter, AVC encoder or packager required.

## 公式与覆盖 / Features and coverage

32×18 面积缩放灰度，按显示顺序处理。每秒 25 帧分别累加 `spatial = Σ|Y(x,y)-Y(x-1,y)|`（每行跳过首列），`temporal = Σ|Y(t)-Y(t-1)|`（仅全片首帧跳过，跨秒延续），`dark = Σmax(0,48-Y)`；`score` 为三者直接相加的整数灰度级总差，无归一化。FFmpeg 版本可能改变灰度字节和排名。评分不衡量画质。

Area-scale to 32×18 gray in presentation order. Sum horizontal absolute differences excluding column zero, inter-frame absolute differences excluding only the first frame of the title, and positive deficits below 48. Accumulate each over 25 frames. The score is their unnormalized integer sum in gray levels. FFmpeg builds may change gray bytes and rankings. Scores do not measure quality.

`seconds` 和 `windows` 使用零基半开区间，帧 i 在 i/25 秒。N 秒取 0、floor(N/2)、N−1，合并重复原因，再补未选最高分秒，同分取最早。N>60 时按 min(N−1,floor(iN/28)) 取 29 个锚点再补一秒。`fraction` 为建议覆盖秒数/总秒数的整数对，`uncoveredFrames` 为未选帧区间。`complete` 在顶层表示全片扫描完成，在 sampling 下表示窗口覆盖全部帧。扫描质量测量数始终为零；失败时 `analyzedFrames` 是已处理帧数，未确认窗口。

Intervals are zero-based and half-open. Frame i starts at i/25 seconds. For N seconds merge duplicate anchors 0, floor(N/2), N−1 and add the earliest highest-scoring remaining second. Above 60 seconds take 29 anchors min(N−1,floor(iN/28)) plus one. `fraction` is [selected seconds,total seconds]; `uncoveredFrames` lists gaps. Top-level `complete` concerns scanning; sampling completeness concerns window coverage. Neither performs quality measurement. `analyzedFrames` counts processed frames even on failure; failed scans have no confirmed windows.

## 已测量试算 / Measured comparison

仅接受可信、未改写、≤1 MiB 的历史十秒 schema 2 默认完整报告（协议摘要见 MeasuredLadder::POLICY）。摘要须从独立可信清单取得，不要现场对待验证的报告求摘要作为凭据。报告须同片、同窗口、同一测量批次，含三个固定档位的九点 trial.grid 和固定及对照全片 products；不接受自行拼接、仅评分、缺基线或仅采样的报告。摘要校验不能鉴别清单造假。不同版本分数可不同，窗口必须一致。

Only trusted unmodified ten-second schema 2 default reports up to 1 MiB are supported (policy digest in MeasuredLadder::POLICY). Obtain the digest from an independent trusted inventory, never from the submitted bytes themselves. Require the same media, windows and measurement run, a nine-point trial.grid and full fixed and comparison products. No mixed reports, scores alone, missing baseline or sample-only evidence. A digest cannot authenticate a forged inventory. Scan scores may vary by build; window positions must match.

|高度 / Height|基线 kbps / Fixed|同档每秒下限 / Same|720p 显示每秒下限 / Display|
|---|---:|---:|---:|
|240|350|0.93|0.70|
|360|700|0.94|0.78|
|720|2500|0.95|0.95|

历史 SSIM All 同档比较缩放参考；显示口径为双三次升至 720p 与原片比较。逐帧六位小数，每 25 帧整数求和除以 25000000；按秒最近秩 P5。两口径均须每秒达标，相对同档 100% 基线的平均、P5、对应秒损失上限为 0.005、0.01、0.02，等于上限可过。每档实测 60/80/100%，枚举 27 组合，视频包字节须随高度严格递增，总量最小优先，同分按码率元组升序。`measuredPoints` 为已有观测，`candidateBps` 为计算组合，未测值不估算。`secondLoss` 顺序对应 sampleSeconds 或全片 0..9。仅两个历史全片方案有全片复核，不代表全网格通过。

Historical SSIM All uses scaled same-size references and bicubic upscaling to 720p against the source. Each second sums 25 six-decimal frame values in millionths divided by 25000000. P5 uses nearest-rank seconds. Both views must meet every floor; inclusive loss limits versus the corresponding 100% point are 0.005 mean, 0.01 P5 and 0.02 per aligned second. Enumerate 27 tuples from measured 60/80/100% rates. Require strictly increasing video packet bytes by height, minimize total bytes, then ascending rate tuple. `measuredPoints` are observations; `candidateBps` is a computed combination. No interpolation. `secondLoss` follows sampleSeconds or 0..9. Whole-title checks cover the two archived products only.

|原因 / Reason|处理 / Action|
|---|---|
|local, container, streams, format.*, duration, timeline, audio.*, clock|核查文件与范围 / inspect source and clocks|
|tool.*, diagnostic, process, line, truncated, scan.count, probe|核查工具与完整性 / inspect tools and completeness|
|budget, pressure, timeout, cancelled, callback, identity|停止，复核资源和输入 / stop and inspect resources and identity|
|analysis, evidence.*, invalid, source, features, windows, grid, coverage, point, metric, conflict|证据不足，重新核对原件 / insufficient evidence, check originals|
|baseline, no_solution, whole_title|基线失败、无合法组合或全片不合格，不推荐 / invalid baseline, infeasible tuple or blocked whole-title result; no candidate|

历史六部十秒留出片：四秒抽样命中困难秒 4/9，误放 1/6。embers 顶档采样均值 0.99999967，但 [8,9) 秒仅 0.84396024，固定也仅 0.84890084。flight 存储 2947432→2303137 字节，离线请求却从 6005799 增至 6218196 字节。无生产授权，不保证画质、流量或成本改善。

Across six historical ten-second holdouts the four-second sample hit 4/9 hard seconds and falsely accepted 1/6 titles. Embers scored 0.99999967 on sampled 720p but 0.84396024 at [8,9), versus 0.84890084 fixed. Flight storage fell from 2947432 to 2303137 bytes while offline requests rose from 6005799 to 6218196 bytes. No production authorization or guarantee of quality, traffic or cost improvement.
