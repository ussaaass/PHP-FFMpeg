# 视频续转一致性实验
# Video recovery consistency experiment

2026-12-24，基线 `fa0f45d4`。[原始失败](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51580770802/attempts/1)发生在 PHP 8.5 稳定依赖作业的 [Seek 用例](https://github.com/ussaaass/PHP-FFMpeg/blob/fa0f45d467c199ab649159693e43c74b1d32c608/tests/FFMpeg/Functional/VodRecoveryTest.php#L60)。两次恢复各自通过对象校验，跨运行比较时，低档 6、7、8 号分片长度从 19206、20301、7862 变成 19201、20325、7857 字节。原始回执不足以还原当时的像素、包或容器差异。根因未定。
2026-12-24, baseline `fa0f45d4`. The [original failure](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51580770802/attempts/1) occurred in the PHP 8.5 stable job in the [seek test](https://github.com/ussaaass/PHP-FFMpeg/blob/fa0f45d467c199ab649159693e43c74b1d32c608/tests/FFMpeg/Functional/VodRecoveryTest.php#L60). Each recovery passed its own object checks. Across runs, low fragments 6, 7 and 8 changed from 19206, 20301 and 7862 to 19201, 20325 and 7857 bytes. Receipts alone cannot reconstruct the original pixel, packet or container differences. The cause remains unknown.

## 方法
## Method

在源码检出目录安装 Composer 依赖，使用 PHP、FFmpeg、FFprobe 和 Node。每轮使用新的临时子目录，保留该轮输入和输出。诊断工具随测试目录从发行归档排除。
Install Composer dependencies in a source checkout and use PHP, FFmpeg, FFprobe and Node. Use a fresh temporary subdirectory for each run and retain its inputs and outputs. The diagnostics are excluded from release archives with the test directory.

```sh
root=$(mktemp -d)
php tests/diagnostics/recovery.php "$root/run" 8 2
node tests/diagnostics/recovery-inspect.mjs "$root/run"
node tests/diagnostics/recovery-encoder.mjs "$root/run" 8
node tests/diagnostics/recovery-encoder.mjs "$root/run" 160 --isolated
node tests/diagnostics/recovery-stress.mjs "$root/run" 16
node tests/diagnostics/recovery-pipeline.mjs "$root/run" 48
```

PHP 参数为输出目录、各恢复组重复次数、线程数。用同一 8.36 秒、25 FPS 源转为 30000/1001 FPS 的两档 H.264。共享解码、逐轨解码和隔离最高档各自跑一次 A 连续编码，保留高档前六段、低档前四段。每次从相同前缀启动 B 从头重放、C 从头解码后重启、D 先定位再重启。要求 A=B、C=D、同组重复一致。A 与 C 的新片允许不同，详见[规格 O7～O10](../specs/SDD-20261222-vod-sdk-review.md)。
PHP arguments are output directory, repeats per recovery group and thread count. Convert one 8.36-second 25 FPS input into two H.264 renditions at 30000/1001 FPS. Run A continuously once per shared, independent and isolated-highest mode. Keep six high and four low fragments. Restart each trial from the same prefix: B full replay, C restart after decoding from the beginning, D restart after seeking. Require A=B, C=D and identical repeats within groups. New fragments may differ between A and C under [specification O7 through O10](../specs/SDD-20261222-vod-sdk-review.md).

每组首轮与回执异常轮保存拼接的双档 MP4 和对象摘要。即使出现回执差异也要执行检查脚本，查看 `inspection.json` 中首个差异的零基索引及数量。`payload` 按解码包顺序，`decoded` 按显示顺序，`moof` 和 `mdat` 按片序。检查源帧、帧率网格和缩放像素时单独重放滤镜，无法捕捉此前瞬时异常。帧率换算和编码器重复实验相互独立。
The first run per group and receipt mismatches retain both concatenated MP4s and object digests. Run inspection even after a receipt difference and check `inspection.json` for zero-based first differences and counts. `payload` follows decode packet order, `decoded` presentation order, and `moof` and `mdat` fragment order. Source frames, frame-rate conversion and scaled pixels use independent filter replays that cannot capture a past transient. Frame-rate conversion and encoder repeatability are separate experiments.

## 实测
## Measurements

macOS ARM64、PHP 8.5.13、FFmpeg 9.1：双线程各恢复组重复 8 次，单、四、八线程各 3 次，另双线程复核 2 次，共 186 次 SDK 调用。三种模式均满足 A=B、C=D 及组内一致。首轮样本每轨 251 帧，显示时间覆盖 0 至 250×1001，时间基 1/30000，DTS 连续。A 与 C 从低档显示帧 120、高档 180 开始解码像素不同，分别对应 4、6 号分片，时间轴相同。用 A 替换一份临时 D 低档样本，检查按预期在帧 120 和片 4 报错。
macOS ARM64, PHP 8.5.13, FFmpeg 9.1: eight repeats per recovery group at two threads, three each at one, four and eight threads, and two additional repeats at two threads, totaling 186 SDK calls. All three modes matched A=B, C=D and within-group repeats. First samples had 251 frames per track, presentation times from 0 to 250×1001 at time base 1/30000 and continuous DTS. A and C differed in decoded pixels from presentation frame 120 on low and 180 on high, corresponding to fragments 4 and 6, with matching timelines. Substituting A for a temporary low D sample correctly failed inspection at frame 120 and fragment 4.

固定 131 帧低档 YUV，13 种配置各重复 8 次：H.264 目标码率下 1、2、4、8 线程，另测 CRF、H.265 和七种替代输入帧率。同配置输出稳定，线程数变化可改变输出。该实验只改变固定帧的输入时钟，不验证各帧率的 Seek。原转码与恢复专项通过 39 项、388 个断言。
With 131 fixed low YUV frames, 13 configurations ran eight times each: target-bitrate H.264 with one, two, four or eight threads, plus CRF, H.265 and seven alternate input rates. Results were stable within configurations; changing thread count could change output. This varies the clock on fixed frames and does not test seek at each rate. Existing transcoder and recovery suites passed 39 tests with 388 assertions.

## Linux 复现
## Linux reproduction

Ubuntu 24.04 ARM64、PHP 8.3.6、系统 Symfony Process、FFmpeg 6.1.1：双线程每组重复五次，48 次 SDK 调用通过。以下 x86-64 结果使用 Ubuntu 24.04、PHP 8.5、稳定依赖和 FFmpeg 6.1.1。不同环境的编码字节不做横向相等要求。
Ubuntu 24.04 ARM64, PHP 8.3.6, system Symfony Process and FFmpeg 6.1.1 passed 48 SDK calls with five repeats per recovery group at two threads. The x86-64 results below use Ubuntu 24.04, PHP 8.5, stable dependencies and FFmpeg 6.1.1. Byte equality across environments is not required.

[首轮](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51620803409)隔离最高档的 B 组第 13 次因重放前缀不匹配中止。[第二轮](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51622904865)保留失败并继续，147 次调用有 6 次异常。失败计数 10 包含重复基准比较。隔离最高档 B 组两次前缀校验失败；独立解码 B 组两次仅低档片 7 不同，首个不同显示帧 210。两者均未使用 Seek。
The [first run](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51620803409) stopped on the thirteenth isolated-highest B replay due to a prefix mismatch. The [second run](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51622904865) retained failures and continued, with six anomalous calls out of 147. The failure counter of ten includes duplicate baseline comparisons. Two isolated-highest B calls failed prefix checks. Two independent B calls differed only in low fragment 7, starting at presentation frame 210. Neither path used seek.

另外两次为逐轨 D 组第 9、16 次，低档片 6～8 长度为 19201、20318、7857。C 组三片与原 CI 基准的 SHA-256 全部一致，D 组片 6、8 与原 CI 异常摘要一致，片 7 比原异常少 7 字节。首个不同包与显示帧索引均为 205，30 个包和 35 个解码帧不同，时间轴相同。仅容器字段差异无法解释这一结果。
The other two calls were independent D trials 9 and 16, with low fragments 6 through 8 measuring 19201, 20318 and 7857 bytes. All three C digests matched the original CI baseline. D fragments 6 and 8 matched the original anomalous digests; fragment 7 was seven bytes shorter than the original anomaly. The first differing packet and presentation frame were both at index 205, with 30 packets and 35 decoded frames differing and matching timelines. Container fields alone cannot explain this result.

固定 YUV 的 50 FPS 双线程 H.264 在独立进程中出现不同裸码流。单进程八路并行实验中，两种输入长度和三种线程配置各 128 次输出在组内一致。独立进程与并行编码上下文应分别测量。上述结果不能单独归因于某个线程选项，禁止放宽已确认前缀校验。
Fixed YUV at 50 FPS produced different raw H.264 streams in separate two-thread processes. In the eight-way single-process test, both input lengths and all three thread settings matched within their respective 128 trials. Measure fresh processes and concurrent encoder contexts separately. These results alone do not isolate a thread option. Keep strict checkpoint prefix checks.

[第三轮](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51623831212/attempts/1)通过，源摘要以 `96d1950c` 开头。[重跑](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51623831212/attempts/2)与前两轮使用相同的 `ae43e1a7` 输入，出现三次 B 前缀拒绝、一次 B 后缀差异、一次 D 后缀差异。每轮固定 YUV 的 30000/1001 独立进程对照均稳定（四种配置各 160 次）。跨轮必须先核对源摘要。`recovery-pipeline.mjs` 在独立并发进程中记录同一轮缩放后逐帧时间戳、平面校验值及裸流摘要，覆盖完整视频和定位后缀。平面校验值仅用于诊断。
The [third run](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51623831212/attempts/1) passed with input digest prefix `96d1950c`. The [rerun](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51623831212/attempts/2) used the same `ae43e1a7` input as the first two runs, with three B prefix rejections, one B suffix difference and one D suffix difference. Each run had stable fixed-YUV results at 30000/1001 in fresh processes (160 trials per setting, four settings). Check source digests before comparing runs. `recovery-pipeline.mjs` records scaled frame timestamps, plane checksums and raw stream digests during the same concurrent process trials for full and seeked inputs. Plane checksums are diagnostic only.

## 并发编码对照
## Concurrent encoding controls

[专项](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51625639058)使用 `ae43e1a7` 输入。B 组三次前缀拒绝；C 和 D 各有一次低档从帧 205 开始不同。常规 CI 分别出现 [PHP 8.0 的 Seek 比较失败](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51622904771)和 [PHP 8.5 的多布局重放前缀拒绝](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51625639009)。关闭 Seek 无法消除全部风险。
The [diagnostic run](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51625639058) used input `ae43e1a7`. B rejected three prefixes. C and D each differed once from low frame 205. Regular CI encountered a [PHP 8.0 seek comparison failure](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51622904771) and a [PHP 8.5 multi-layout prefix rejection](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51625639009). Disabling seek cannot eliminate all risk.

绕过 SDK 和 MP4，成对运行 FFmpeg 6.1.1、libx264 core 164 r3108。全片和定位后缀分别执行 96 次，每组编码前的时间戳与逐帧平面校验值一致。默认双线程两组各有 1 次裸流偏离多数；只改滤镜为单线程各有 2 次。单编码线程和双线程加 `sync-lookahead=0` 各组均未观察到差异。后者全片摘要与默认多数结果不同，不能在旧检查点中途静默换参。
Paired FFmpeg 6.1.1 processes using libx264 core 164 r3108 bypassed the SDK and MP4. Full and seeked inputs each ran 96 times per configuration with matching pre-encoder timestamps and per-frame plane checksums within groups. Default two-thread encoding diverged from the majority once per group; changing only filter threads to one diverged twice per group. No differences were observed with one encoder thread or two with `sync-lookahead=0`. The latter changed the full-stream digest relative to the default majority, so settings cannot silently change during checkpoint recovery.

裸流对照定位到编码环节，未证明具体内部竞争原因。裸流后缀两个变体从局部帧 90 开始不同，SDK 的异常从局部帧 85 开始，不能将两者视为同一份输出。下一步应对新任务显式固定编码配置，验证完整 SDK 的多次恢复、长片、质量和吞吐后再决定是否采用。已有前缀不匹配继续拒绝，不覆盖已交付对象。
Raw streams isolate variance at encoding without identifying a specific internal race. Raw suffix variants diverged at local frame 90 while the SDK anomaly started at local frame 85; the outputs are distinct. Evaluate explicitly pinned settings for new jobs through repeated SDK recovery, long inputs, quality and throughput before adoption. Keep rejecting mismatched prefixes and never overwrite delivered objects.

## 修复验证
## Fix validation

`433b218e`：新建带恢复日志的软件 H.264 多线程任务使用 `sync-lookahead=0`。本地 macOS ARM64、FFmpeg 9.1 使用原失败输入 `ae43e1a7`，双线程三种模式共 30 次 SDK 调用通过。另用 `fa0f45d4` 生成逐轨双线程检查点，保留 10 个对象，升级后 B 与 A、D 与 C 回执分别相同。专项 40 项、393 个断言通过。`node player/test/vod-long.mjs --seek --compare` 的 32.36 秒四轨重复恢复通过，该预算每轨只分配一个线程。
`433b218e` uses `sync-lookahead=0` for new journaled multithreaded software H.264 encodes. On macOS ARM64 with FFmpeg 9.1, input `ae43e1a7` passed 30 SDK calls across three modes at two threads. A separate independent two-thread checkpoint from `fa0f45d4` retained ten objects; after upgrade B receipts matched A and D matched C. Focused suites passed 40 tests and 393 assertions. `node player/test/vod-long.mjs --seek --compare` passed repeated recovery on four tracks over 32.36 seconds, with just one thread allocated per track.

本机独立 FFmpeg 实验：20 秒 `testsrc2`，1280×720、30000/1001、libx264 fast、2 Mbps、闭合 GOP 30、场景切换阈值 0、2 个 B 帧。三种配置轮换顺序各跑三次，表中为墙钟和 CPU 时间（用户加系统）中位数，SSIM 与源比较。关闭异步前瞻在此样本耗时增加约 35%，不能外推到其他平台和内容。
Local standalone FFmpeg benchmark: 20 seconds of `testsrc2`, 1280×720, 30000/1001, libx264 fast, 2 Mbps, closed GOP 30, scene threshold 0 and two B frames. Three runs per configuration in rotating order. Median elapsed and CPU (user plus system) times; SSIM against the source. Disabling asynchronous lookahead increased elapsed time by about 35% on this sample. Other platforms and content may differ.

| Threads / lookahead | Elapsed (s) | CPU (s) | MP4 bytes | SSIM |
|---|---:|---:|---:|---:|
| 2 / default | 2.939 | 6.942 | 5058630 | 0.990554 |
| 2 / sync-lookahead=0 | 3.974 | 6.805 | 5058630 | 0.990554 |
| 1 / default | 6.253 | 6.503 | 5061670 | 0.990532 |

本地临时双档实验：120.36 秒 `testsrc2`，320×180、25 FPS、源 GOP 25，逐轨转为 30000/1001，输出同短片。每轨 2、4、8 线程各自测试，在累计提交 75、155 个对象后中断，首次用 Seek 恢复，第二次分别用从头解码和 Seek 恢复。三种线程数各自的两次最终结果均为 242 个相同回执。此项未纳入 CI。
Local ad hoc two-rendition test: 120.36 seconds of `testsrc2`, 320×180, 25 FPS, source GOP 25, independent decoding at 30000/1001 with the short test's output settings. With 2, 4 and 8 threads per rendition, interrupt after 75 and 155 cumulative commits. Seek after the first interruption, then compare full decoding and seek from the second checkpoint. Both final outputs had 242 identical receipts within each thread setting. This test is outside CI.

[Ubuntu 24.04 x86-64 修复专项](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51628054585)使用 FFmpeg 6.1.1。双线程和单线程输入的 SHA-256 均为 `ae43e1a7b77b0aaee4b66bda761847ef94091a25f1e8126283c97cc4603b3905`，与之前复现故障的样本相同。各组三种模式、每种模式一次 A 和各 32 次 B/C/D，共 291 次调用，回执、帧、包和容器检查均通过。两组 SDK 步骤分别耗时 162、195 秒，包含解码和滤镜，单轮结果不能推算核心扩展效率。此环境未观察到必须强制单线程的情况。
The [Ubuntu 24.04 x86-64 fix trial](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51628054585) used FFmpeg 6.1.1. Both runs matched the earlier failing source digest above. At two threads and one thread respectively, all three modes passed one A and 32 each of B/C/D per mode (291 calls per setting), including receipt, frame, packet and container checks. SDK steps took 162 and 195 seconds including decoding and filtering. A single trial does not establish core scaling. No forced single-thread fallback was needed in this environment.

随后在 [Ubuntu x86-64 专项](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51630247959)复验两分钟双档场景，2、4、8 线程均通过。源码检出后运行 `php tests/diagnostics/recovery-long.php "$root/long.mp4"`，指定尚不存在的文件。常规 CI 不运行该长片实验。
The subsequent [Ubuntu x86-64 trial](https://github.com/ussaaass/PHP-FFMpeg/actions/runs/51630247959) passed the two-minute two-rendition case with 2, 4 and 8 threads. In a checkout, run `php tests/diagnostics/recovery-long.php "$root/long.mp4"` with a new file path. Regular CI excludes the long trial.
