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
