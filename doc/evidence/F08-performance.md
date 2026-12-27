# F08 流式峰值性能
# F08 streaming peak performance

macOS ARM64、PHP 8.5.13、FFmpeg 9.1。合成 8 kHz PCM 信号编码为 FLAC，单声道 173 Hz；双声道第二路 307 Hz、幅度不同。计时范围为 FFprobe 启动前到解码完成，首窗计时同起点；提前停止另起一次解码，在回调到停止返回之间计时。收集使用与生产相同的窗口值对象，完整保留全部窗口，未计 JSON 序列化。
macOS ARM64, PHP 8.5.13 and FFmpeg 9.1. Synthetic 8 kHz PCM signals were encoded to FLAC, with a 173 Hz mono signal and a different-amplitude 307 Hz second channel in stereo. Timing starts before FFprobe and ends when decoding finishes; first-window timing uses the same start. Early-stop timing uses a separate decode, from callback to return. Collection retains the same window objects as production and excludes JSON encoding.

共 48 组，每组一个独立 PHP 进程预热及三个独立进程正式测量。速度、首窗和停止耗时取正式中位数；内存列为三次最大值，RSS 是 OS 采样峰值，不等于精确高水位。首轮 `ps` 有 36 次错过较短的 FFmpeg 子进程，10 秒组用 macOS `libproc` 以约 2 毫秒间隔重新测量；其余用 `ps` 约 25 毫秒起采。专用临时目录采样峰值均为 0 B，排除事先生成的 FLAC 输入。并行验证可能影响墙钟。
Across 48 groups, each warmup and each of three measured trials ran in a new PHP process. Time, first window and stop show measured medians; memory shows maxima across the three trials. Sampled RSS is not an exact high-water mark. The initial `ps` pass missed 36 short-lived FFmpeg instances; 10-second groups were repeated via macOS `libproc` at about 2 ms intervals. The other groups used `ps` starting at about 25 ms between samples. Observed scratch disk was 0 B, excluding pre-generated FLAC inputs. Concurrent verification can affect wall time.

| 秒 / s | 声道 / ch | 窗/秒 / Hz | 模式 / Mode | 帧 / Frames | 窗 / Windows | PCM 字节 / Bytes | 秒 / s | 实时倍数 / × | 首窗 / First ms | 停止 / Stop ms | PHP MiB | PHP RSS MiB | FFmpeg RSS MiB |
| ---: | ---: | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 10 | 1 | 10 | stream | 80,000 | 100 | 640,000 | 0.083 | 120.9 | 71.50 | 0.75 | 6.00 | 32.83 | 14.67 |
| 10 | 1 | 10 | collect | 80,000 | 100 | 640,000 | 0.083 | 121.1 | 71.32 | 0.79 | 6.00 | 32.84 | 14.67 |
| 10 | 1 | 100 | stream | 80,000 | 1,000 | 640,000 | 0.085 | 118.1 | 70.65 | 0.70 | 6.00 | 32.62 | 14.70 |
| 10 | 1 | 100 | collect | 80,000 | 1,000 | 640,000 | 0.084 | 118.5 | 70.11 | 0.71 | 6.00 | 32.89 | 14.64 |
| 10 | 1 | 1000 | stream | 80,000 | 10,000 | 640,000 | 0.109 | 91.5 | 69.67 | 0.90 | 6.00 | 32.67 | 14.67 |
| 10 | 1 | 1000 | collect | 80,000 | 10,000 | 640,000 | 0.113 | 88.4 | 71.60 | 0.82 | 12.00 | 38.28 | 14.64 |
| 10 | 2 | 10 | stream | 80,000 | 100 | 1,280,000 | 0.097 | 103.5 | 74.36 | 0.71 | 6.00 | 33.00 | 14.94 |
| 10 | 2 | 10 | collect | 80,000 | 100 | 1,280,000 | 0.093 | 107.4 | 71.21 | 0.90 | 6.00 | 32.72 | 14.86 |
| 10 | 2 | 100 | stream | 80,000 | 1,000 | 1,280,000 | 0.105 | 95.2 | 79.63 | 0.79 | 6.00 | 32.39 | 14.86 |
| 10 | 2 | 100 | collect | 80,000 | 1,000 | 1,280,000 | 0.094 | 106.4 | 68.28 | 0.72 | 6.00 | 32.61 | 14.88 |
| 10 | 2 | 1000 | stream | 80,000 | 10,000 | 1,280,000 | 0.126 | 79.6 | 72.70 | 0.80 | 6.00 | 32.36 | 14.86 |
| 10 | 2 | 1000 | collect | 80,000 | 10,000 | 1,280,000 | 0.124 | 80.8 | 69.08 | 0.75 | 12.00 | 38.34 | 14.91 |
| 60 | 1 | 10 | stream | 480,000 | 600 | 3,840,000 | 0.134 | 447.7 | 67.64 | 0.79 | 6.00 | 32.11 | 1.55 |
| 60 | 1 | 10 | collect | 480,000 | 600 | 3,840,000 | 0.128 | 468.3 | 63.14 | 0.69 | 6.00 | 32.39 | 14.53 |
| 60 | 1 | 100 | stream | 480,000 | 6,000 | 3,840,000 | 0.145 | 413.9 | 62.91 | 0.65 | 6.00 | 32.12 | 1.61 |
| 60 | 1 | 100 | collect | 480,000 | 6,000 | 3,840,000 | 0.146 | 411.1 | 62.89 | 0.65 | 8.00 | 35.78 | 14.56 |
| 60 | 1 | 1000 | stream | 480,000 | 60,000 | 3,840,000 | 0.273 | 219.4 | 61.98 | 0.63 | 6.00 | 32.22 | 14.75 |
| 60 | 1 | 1000 | collect | 480,000 | 60,000 | 3,840,000 | 0.282 | 213.1 | 62.60 | 0.63 | 42.00 | 68.39 | 14.77 |
| 60 | 2 | 10 | stream | 480,000 | 600 | 7,680,000 | 0.193 | 311.3 | 62.36 | 0.68 | 6.00 | 32.11 | 14.89 |
| 60 | 2 | 10 | collect | 480,000 | 600 | 7,680,000 | 0.194 | 310.0 | 63.09 | 0.59 | 6.00 | 32.45 | 14.88 |
| 60 | 2 | 100 | stream | 480,000 | 6,000 | 7,680,000 | 0.213 | 281.2 | 65.14 | 0.67 | 6.00 | 32.11 | 14.88 |
| 60 | 2 | 100 | collect | 480,000 | 6,000 | 7,680,000 | 0.229 | 262.2 | 66.37 | 0.75 | 8.00 | 36.25 | 14.88 |
| 60 | 2 | 1000 | stream | 480,000 | 60,000 | 7,680,000 | 0.364 | 165.0 | 63.55 | 0.62 | 6.00 | 32.08 | 14.91 |
| 60 | 2 | 1000 | collect | 480,000 | 60,000 | 7,680,000 | 0.370 | 162.2 | 62.15 | 0.69 | 42.00 | 68.50 | 14.94 |
| 600 | 1 | 10 | stream | 4,800,000 | 6,000 | 38,400,000 | 0.723 | 829.6 | 64.30 | 0.63 | 6.00 | 32.34 | 15.11 |
| 600 | 1 | 10 | collect | 4,800,000 | 6,000 | 38,400,000 | 0.723 | 830.4 | 62.69 | 0.64 | 8.00 | 35.97 | 15.12 |
| 600 | 1 | 100 | stream | 4,800,000 | 60,000 | 38,400,000 | 0.886 | 677.4 | 63.68 | 0.69 | 6.00 | 32.09 | 15.09 |
| 600 | 1 | 100 | collect | 4,800,000 | 60,000 | 38,400,000 | 0.890 | 673.9 | 62.48 | 0.65 | 42.00 | 68.64 | 15.11 |
| 600 | 1 | 1000 | stream | 4,800,000 | 600,000 | 38,400,000 | 2.245 | 267.3 | 63.23 | 0.59 | 6.00 | 32.33 | 15.08 |
| 600 | 1 | 1000 | collect | 4,800,000 | 600,000 | 38,400,000 | 2.276 | 263.6 | 63.85 | 0.64 | 376.02 | 393.44 | 15.03 |
| 600 | 2 | 10 | stream | 4,800,000 | 6,000 | 76,800,000 | 1.363 | 440.3 | 62.81 | 0.65 | 6.00 | 32.02 | 15.28 |
| 600 | 2 | 10 | collect | 4,800,000 | 6,000 | 76,800,000 | 1.374 | 436.7 | 63.01 | 0.67 | 8.00 | 35.77 | 15.25 |
| 600 | 2 | 100 | stream | 4,800,000 | 60,000 | 76,800,000 | 1.697 | 353.7 | 65.15 | 0.91 | 6.00 | 32.34 | 15.20 |
| 600 | 2 | 100 | collect | 4,800,000 | 60,000 | 76,800,000 | 1.583 | 379.1 | 68.39 | 0.67 | 42.00 | 68.69 | 15.22 |
| 600 | 2 | 1000 | stream | 4,800,000 | 600,000 | 76,800,000 | 3.190 | 188.1 | 64.32 | 0.66 | 6.00 | 32.12 | 15.23 |
| 600 | 2 | 1000 | collect | 4,800,000 | 600,000 | 76,800,000 | 3.215 | 186.6 | 64.17 | 0.68 | 376.02 | 392.34 | 15.20 |
| 3600 | 1 | 10 | stream | 28,800,000 | 36,000 | 230,400,000 | 4.162 | 864.9 | 69.36 | 0.63 | 6.00 | 32.28 | 15.72 |
| 3600 | 1 | 10 | collect | 28,800,000 | 36,000 | 230,400,000 | 4.068 | 885.0 | 67.46 | 0.66 | 28.00 | 54.12 | 15.70 |
| 3600 | 1 | 100 | stream | 28,800,000 | 360,000 | 230,400,000 | 5.053 | 712.4 | 66.16 | 0.70 | 6.00 | 32.30 | 15.67 |
| 3600 | 1 | 100 | collect | 28,800,000 | 360,000 | 230,400,000 | 5.211 | 690.9 | 69.06 | 0.73 | 224.02 | 249.25 | 15.62 |
| 3600 | 1 | 1000 | stream | 28,800,000 | 3,600,000 | 230,400,000 | 13.313 | 270.4 | 66.51 | 0.69 | 6.00 | 32.33 | 15.66 |
| 3600 | 1 | 1000 | collect | 28,800,000 | 3,600,000 | 230,400,000 | 13.818 | 260.5 | 67.20 | 0.77 | 2178.02 | 2196.94 | 15.64 |
| 3600 | 2 | 10 | stream | 28,800,000 | 36,000 | 460,800,000 | 8.051 | 447.2 | 69.80 | 0.77 | 6.00 | 32.64 | 15.84 |
| 3600 | 2 | 10 | collect | 28,800,000 | 36,000 | 460,800,000 | 7.898 | 455.8 | 69.74 | 0.75 | 28.00 | 54.25 | 15.83 |
| 3600 | 2 | 100 | stream | 28,800,000 | 360,000 | 460,800,000 | 9.274 | 388.2 | 70.11 | 0.64 | 6.00 | 32.20 | 15.72 |
| 3600 | 2 | 100 | collect | 28,800,000 | 360,000 | 460,800,000 | 9.300 | 387.1 | 68.50 | 0.81 | 226.02 | 249.53 | 15.77 |
| 3600 | 2 | 1000 | stream | 28,800,000 | 3,600,000 | 460,800,000 | 19.017 | 189.3 | 68.66 | 0.90 | 6.00 | 32.19 | 15.78 |
| 3600 | 2 | 1000 | collect | 28,800,000 | 3,600,000 | 460,800,000 | 19.339 | 186.2 | 67.20 | 0.78 | 2178.02 | 2196.78 | 15.75 |

一小时双声道从 FFmpeg 实读 460,800,000 B，10 秒样本的 360 倍。流式 PHP 分配峰值在全矩阵为 6 MiB；一小时双声道 1000 窗/秒时 PHP 和 FFmpeg 采样 RSS 分别为 32.19 / 15.78 MiB，停止耗时中位数 0.90 ms。完整保留 360 万窗口则需 PHP 分配 2178.02 MiB、采样 RSS 2196.78 MiB。流式模式内存没有随 PCM 等比例增长；收集模式随窗口数增长。
One-hour stereo reads 460,800,000 bytes from FFmpeg, 360 times the 10-second input. Streaming PHP allocation peaks stay at 6 MiB; one-hour stereo at 1000 windows/s sampled 32.19 / 15.78 MiB PHP/FFmpeg RSS and had a 0.90 ms median stop delay. Retaining all 3.6 million windows instead required 2178.02 MiB allocated and 2196.78 MiB sampled PHP RSS. Streaming memory does not scale with PCM size; collection scales with window count.

追加 2 小时、8 kHz 双声道、29 窗/秒的纯流式试验，同样预热一次、独立测量三次。共 57,600,000 帧、208,800 窗，读取 921,600,000 B PCM。墙钟中位数 16.571 秒（实时的 434.5 倍），首窗及停止中位数 65.45 / 0.68 ms。PHP 分配、PHP RSS、FFmpeg RSS 的最大值分别为 6.00 / 32.22 / 15.88 MiB，临时磁盘 0 B。原始数据为 `two-hour/runs.ndjson`。
An additional two-hour streaming trial used 8 kHz stereo and 29 windows/s, with one warmup and three independent measurements. It processed 57,600,000 frames, 208,800 windows and 921,600,000 PCM bytes. Median elapsed time was 16.571 seconds (434.5× realtime), with 65.45 / 0.68 ms median first-window and stop times. Peak PHP allocation, PHP RSS and FFmpeg RSS were 6.00 / 32.22 / 15.88 MiB; scratch disk was 0 B. Raw results are in `two-hour/runs.ndjson`.

复现：`python3 experiments/f08/measure.py /path/to/new-results`。原始记录为 `performance/runs.ndjson`（48 组）和 `performance-short/runs.ndjson`（10 秒快速 RSS 复测）。可通过 `--sample-rate 48000` 等参数复跑其他采样率。
Reproduce with `python3 experiments/f08/measure.py /path/to/new-results`. Raw data is in `performance/runs.ndjson` (48 groups) and `performance-short/runs.ndjson` (10-second high-frequency RSS replay). Pass `--sample-rate 48000` or another value to replay at a different sample rate.
