# F25 临时磁盘与性能
# F25 disk and performance

[F25 RustFS 1.1.0 严格 Multipart 复验](F25-native.md)：下文为历史资源数据。1.1.0 的 1 GiB 使用 32 MiB 分片，PHP、RSS、spool 各为 30、57.72、32 MiB，完整 GET 和独立回读成功。
[F25 RustFS 1.1.0 strict Multipart replay](F25-native.md): Historical data follows. The 1.1.0 one-GiB run used 32 MiB parts and reached 30/57.72/32 MiB PHP/RSS/spool with both full reads verified.

## RustFS 1.1.0 实测
## Measured on RustFS 1.1.0

[口径和重放](F25-native.md)。32 组各预热一批、正式三批。480 个 Multipart 对象共 75 GiB，其中正式 360 个、56.25 GiB。128 批计时合计 1,866.70 秒，不含 PUT。全部逐对象生产读回和独立 GET、跨片读取通过，无重传或复用。API 和分阶段列为正式单任务中位秒数；worker 是单进程，batch 是整批，aggregate 是对象总量除以生产进程窗口中位数。内存及临时文件为正式单进程最大 MiB，server 为该组末批后累计 GiB。并发 8 时 32 MiB 分片按单片同时暂存估算为 256 MiB，不是实测整机峰值。
[Method and replay](F25-native.md). The 32 groups each used one warm-up and three measured batches. The 480 uploads included 360 measured samples. All passed production and independent reads without retransmission or reuse. Times are medians in seconds; worker is per process, batch includes preparation and audit, aggregate uses the production window. Memory and temporary columns are per-worker maxima in MiB; server is cumulative GiB. Eight simultaneous 32 MiB parts budget 256 MiB, not a measured host peak.

| MiB / part / tasks | hash | parts | list | complete | GET | HEAD | API | MiB/s | worker | audit | batch | aggregate MiB/s | PHP | RSS | spool | allocated | server GiB |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 64 / 5 / 1 | 1.1252 | 0.4336 | 0.0026 | 0.0120 | 0.3792 | 0.0016 | 2.6346 | 24.2924 | 2.6728 | 0.7083 | 3.9995 | 22.1476 | 30.0000 | 57.4688 | 5.0000 | 5.0000 | 0.8628 |
| 64 / 5 / 2 | 1.1545 | 0.7247 | 0.0027 | 0.0151 | 0.6265 | 0.0017 | 3.2295 | 19.8172 | 3.2693 | 0.9773 | 4.9374 | 36.5953 | 30.0000 | 57.7500 | 5.0000 | 5.0000 | 1.3637 |
| 64 / 5 / 4 | 1.1414 | 0.8494 | 0.0026 | 0.0165 | 1.0123 | 0.0019 | 3.6925 | 17.3341 | 3.7311 | 1.3566 | 6.0607 | 63.9306 | 30.0000 | 57.8125 | 5.0000 | 5.0000 | 2.3656 |
| 64 / 5 / 8 | 1.2277 | 1.9680 | 0.0053 | 0.0240 | 2.1289 | 0.0034 | 6.0914 | 10.5068 | 6.1326 | 2.4546 | 10.0408 | 78.5045 | 30.0000 | 57.9062 | 5.0000 | 5.0000 | 4.3694 |
| 64 / 8 / 1 | 1.1077 | 0.3771 | 0.0026 | 0.0133 | 0.3639 | 0.0015 | 2.4840 | 25.7646 | 2.5202 | 0.6975 | 3.8274 | 23.4420 | 30.0000 | 57.6250 | 8.0000 | 8.0000 | 4.6197 |
| 64 / 8 / 2 | 1.1108 | 0.6259 | 0.0025 | 0.0145 | 0.5441 | 0.0014 | 2.9380 | 21.7837 | 2.9743 | 0.8567 | 4.5345 | 40.1050 | 30.0000 | 57.5469 | 8.0000 | 8.0000 | 5.1204 |
| 64 / 8 / 4 | 1.1417 | 0.8249 | 0.0032 | 0.0135 | 0.9915 | 0.0022 | 3.6362 | 17.6010 | 3.6748 | 1.3505 | 6.0090 | 64.1503 | 30.0000 | 57.7344 | 8.0000 | 8.0000 | 6.1216 |
| 64 / 8 / 8 | 1.1738 | 1.8611 | 0.0047 | 0.0196 | 2.0872 | 0.0048 | 5.8767 | 10.8905 | 5.9171 | 2.5508 | 9.8597 | 81.0741 | 30.0000 | 57.7812 | 8.0000 | 8.0000 | 8.1242 |
| 64 / 16 / 1 | 1.1103 | 0.3546 | 0.0024 | 0.0204 | 0.3684 | 0.0016 | 2.4973 | 25.6274 | 2.5330 | 0.7093 | 3.8357 | 23.3282 | 30.0000 | 57.6094 | 16.0000 | 16.0000 | 8.3744 |
| 64 / 16 / 2 | 1.1218 | 0.6192 | 0.0026 | 0.0103 | 0.5262 | 0.0018 | 2.9220 | 21.9027 | 2.9588 | 0.8797 | 4.5406 | 40.2913 | 30.0000 | 57.6562 | 16.0000 | 16.0000 | 8.8748 |
| 64 / 16 / 4 | 1.1697 | 0.9351 | 0.0027 | 0.0161 | 0.9416 | 0.0027 | 3.7439 | 17.0964 | 3.7830 | 1.1643 | 5.9821 | 63.2261 | 30.0000 | 57.6875 | 16.0000 | 16.0000 | 9.8756 |
| 64 / 16 / 8 | 1.1668 | 1.9853 | 0.0047 | 0.0199 | 2.0706 | 0.0040 | 5.9800 | 10.7024 | 6.0216 | 2.3102 | 9.8036 | 80.5629 | 30.0000 | 57.7969 | 16.0000 | 16.0000 | 11.8772 |
| 64 / 32 / 1 | 1.1161 | 0.3354 | 0.0025 | 0.0133 | 0.3605 | 0.0017 | 2.4486 | 26.1371 | 2.4844 | 0.6954 | 3.7775 | 23.7009 | 30.0000 | 57.6094 | 32.0000 | 32.0000 | 12.1273 |
| 64 / 32 / 2 | 1.1407 | 0.6188 | 0.0038 | 0.0151 | 0.5665 | 0.0017 | 3.0995 | 20.6482 | 3.1385 | 0.9240 | 4.8141 | 37.9282 | 30.0000 | 57.6875 | 32.0000 | 32.0000 | 12.6276 |
| 64 / 32 / 4 | 1.1810 | 1.2021 | 0.0035 | 0.0207 | 1.1392 | 0.0029 | 4.4607 | 14.3509 | 4.5004 | 1.3709 | 6.9246 | 53.3815 | 30.0000 | 57.7500 | 32.0000 | 32.0000 | 13.6281 |
| 64 / 32 / 8 | 1.2015 | 2.3469 | 0.0055 | 0.0205 | 2.2504 | 0.0042 | 6.5233 | 9.8111 | 6.5704 | 2.6261 | 10.5829 | 74.0747 | 30.0000 | 57.7500 | 32.0000 | 32.0000 | 15.6291 |
| 256 / 5 / 1 | 4.4801 | 1.5843 | 0.0027 | 0.0129 | 1.4089 | 0.0016 | 9.9915 | 25.6218 | 10.0333 | 2.5291 | 13.6572 | 24.9819 | 30.0000 | 57.6094 | 5.0000 | 5.0000 | 16.6307 |
| 256 / 5 / 2 | 4.5858 | 2.7652 | 0.0030 | 0.0137 | 2.3971 | 0.0017 | 12.3417 | 20.7446 | 12.3784 | 3.7294 | 18.3651 | 40.2822 | 30.0000 | 57.8594 | 5.0000 | 5.0000 | 18.6341 |
| 256 / 5 / 4 | 4.6167 | 3.4174 | 0.0029 | 0.0188 | 4.4520 | 0.0028 | 15.2697 | 16.7653 | 15.3136 | 5.5060 | 23.2969 | 65.6828 | 30.0000 | 57.8281 | 5.0000 | 5.0000 | 22.6408 |
| 256 / 5 / 8 | 4.8030 | 8.5043 | 0.0058 | 0.0291 | 9.0156 | 0.0053 | 25.5598 | 10.0157 | 25.6040 | 10.1808 | 39.5619 | 77.9410 | 30.0000 | 57.8906 | 5.0000 | 5.0000 | 30.6542 |
| 256 / 8 / 1 | 4.5772 | 1.6237 | 0.0030 | 0.0129 | 1.4776 | 0.0016 | 10.1901 | 25.1224 | 10.2292 | 2.6452 | 14.0115 | 24.4872 | 30.0000 | 57.8125 | 8.0000 | 8.0000 | 31.6553 |
| 256 / 8 / 2 | 4.5482 | 2.7717 | 0.0032 | 0.0213 | 2.2243 | 0.0019 | 11.9939 | 21.3441 | 12.0349 | 3.3533 | 16.8665 | 41.7951 | 30.0000 | 57.8438 | 8.0000 | 8.0000 | 33.6574 |
| 256 / 8 / 4 | 4.5704 | 3.7605 | 0.0031 | 0.0233 | 4.5181 | 0.0030 | 15.4345 | 16.5888 | 15.4766 | 5.3948 | 23.4040 | 64.1253 | 30.0000 | 57.8438 | 8.0000 | 8.0000 | 37.6616 |
| 256 / 8 / 8 | 4.6646 | 7.8241 | 0.0052 | 0.0308 | 8.5409 | 0.0038 | 23.7731 | 10.7685 | 23.8142 | 9.4956 | 37.4230 | 84.1704 | 30.0000 | 57.8906 | 8.0000 | 8.0000 | 45.6700 |
| 256 / 16 / 1 | 4.4391 | 1.3958 | 0.0027 | 0.0165 | 1.4029 | 0.0014 | 9.6743 | 26.4619 | 9.7133 | 2.5534 | 13.3789 | 25.7876 | 30.0000 | 57.5469 | 16.0000 | 16.0000 | 46.6706 |
| 256 / 16 / 2 | 4.4491 | 2.5107 | 0.0031 | 0.0155 | 2.0757 | 0.0018 | 11.5398 | 22.1842 | 11.5789 | 3.2545 | 16.3710 | 43.3353 | 30.0000 | 57.7188 | 16.0000 | 16.0000 | 48.6717 |
| 256 / 16 / 4 | 4.5478 | 3.3286 | 0.0028 | 0.0174 | 4.1664 | 0.0029 | 14.6811 | 17.4374 | 14.7238 | 5.2255 | 22.4692 | 67.5984 | 30.0000 | 57.7031 | 16.0000 | 16.0000 | 52.6740 |
| 256 / 16 / 8 | 4.6861 | 7.7522 | 0.0052 | 0.0239 | 8.5439 | 0.0043 | 23.6174 | 10.8395 | 23.6591 | 9.7913 | 37.7552 | 83.8422 | 30.0000 | 57.8906 | 16.0000 | 16.0000 | 60.6785 |
| 256 / 32 / 1 | 4.4280 | 1.3554 | 0.0025 | 0.0181 | 1.3955 | 0.0016 | 9.6011 | 26.6637 | 9.6388 | 2.5319 | 13.2407 | 25.9971 | 30.0000 | 57.5781 | 32.0000 | 32.0000 | 61.6788 |
| 256 / 32 / 2 | 4.4951 | 2.4293 | 0.0037 | 0.0183 | 2.0770 | 0.0019 | 11.6460 | 21.9818 | 11.6825 | 3.2883 | 16.4711 | 43.0248 | 30.0000 | 57.7031 | 32.0000 | 32.0000 | 63.6795 |
| 256 / 32 / 4 | 4.5894 | 3.6577 | 0.0027 | 0.0181 | 4.0789 | 0.0027 | 14.8541 | 17.2395 | 14.8948 | 5.0636 | 22.3371 | 66.3389 | 30.0000 | 57.7344 | 32.0000 | 32.0000 | 67.6808 |
| 256 / 32 / 8 | 4.6043 | 7.7143 | 0.0045 | 0.0244 | 8.3061 | 0.0045 | 23.2896 | 10.9922 | 23.3322 | 9.3368 | 37.3390 | 84.6976 | 30.0000 | 57.7344 | 32.0000 | 32.0000 | 75.6833 |

PUT 对照：正式三批中位数，同一实例。
PUT controls (three measured batch medians, same instance):

| MiB | tasks | worker span s | batch s | MiB/s |
|---:|---:|---:|---:|---:|
| 1 | 1 | 0.3455 | 0.3486 | 2.8943 |
| 16 | 1 | 0.9590 | 0.9942 | 16.6833 |
| 16 | 2 | 1.0499 | 1.1093 | 30.4788 |
| 16 | 4 | 1.3890 | 1.4979 | 46.0777 |

## 历史对照
## Historical controls



补充轮保留 PUT 成功样本与 Multipart 严格拒绝对照。每组一次预热、三次采样：PUT 有 1/2/4 个任务组；Multipart 的 64 MiB 覆盖 5/8/16/32 MiB 分片，256 MiB 覆盖 32 MiB 分片。Multipart 这些组只测到上传和对账，成功 Complete、完整 GET、最终 HEAD 和端到端成功吞吐为 `blocked`；成功负载的并发矩阵不适用。原始样本逐个记录生成耗时、源扫描、请求边界和实收/提交字节、检查点大小、PHP 峰值、进程 RSS、暂存逻辑量和已分配块。持锁单独采样 FD；服务端 `/data` 为末次占用，不是峰值。
The follow-up keeps successful PUT samples and strict-refusal multipart controls. Each group has one warmup and three samples: PUT includes groups of 1/2/4 jobs; the multipart controls use 5/8/16/32 MiB parts at 64 MiB and 32 MiB parts at 256 MiB. The multipart groups reach only upload and reconciliation. Complete, full GET, final HEAD and successful end-to-end throughput are `blocked`, so the successful multipart concurrency matrix does not apply. The samples record generation and source-scan timing, request boundaries, readback and submitted bytes, checkpoint size, peak PHP allocation and RSS, and logical and allocated temporary space. File descriptors are sampled separately during a lock hold; server `/data` is a final observation, not a peak.

失败批次的墙钟还包括对已证明归属会话的独立 Abort；单个上传 worker 的计时不含处置。不用失败耗时推算成功吞吐或省流量比例。
Failed batch wall time also includes a separate abort of the owned upload. The upload worker's timing excludes that disposal. Rejection timings do not estimate successful throughput or transfer savings.

补充轮的 36 个批次见 `f25-isolated-ClqtyV/perf.ndjson`，汇总见 `final-perf-summary.json`。16 MiB PUT 在 1/2/4 任务时的批次中位为 1.056/1.206/1.702 秒；最大单 worker RSS 约 57.55 MiB。独立 1 GiB 对照采用 32 MiB 分片，32 片全部发送，36 次请求，`part_mismatch`；零 Complete、零回读，worker RSS 约 57.61 MiB，暂存峰值 32 MiB。已处置该上传。主实例的 `/data` 最终占用 3,643,116 KiB。
The 36 follow-up batches are in `f25-isolated-ClqtyV/perf.ndjson` and `final-perf-summary.json`. Batch medians for the 16 MiB PUT group at 1/2/4 jobs were 1.056/1.206/1.702 seconds; the highest per-worker RSS was about 57.55 MiB. The separate 1 GiB control sent all 32 parts of 32 MiB in 36 requests, then stopped at `part_mismatch`, with zero Complete and zero readback. Worker RSS was about 57.61 MiB and peak spool size 32 MiB. The owned upload was aborted. The main instance ended at 3,643,116 KiB in `/data`.

在[本机隔离 RustFS](F25-rustfs.md)上，`rustfs-transfer.py … perf` 每组预热一次、采样三次。每次使用独立文件、对象、检查点和 PHP 进程；二进制由按偏移确定的 SHAKE-256 字节生成。批次时间包含生成源、启动进程、源扫描、上传、回读及状态写入；worker 时间从生产 API 调用附近计起，包含源扫描、上传与最终核实。原始 `perf.ndjson`、单进程 `*.time` 和 `perf-summary.json` 保存在本轮目录。样本少，不报告尾延迟分位数。
On [isolated local RustFS](F25-rustfs.md), `rustfs-transfer.py … perf` ran one warmup and three samples per group. Each uses independent files, objects, checkpoints and PHP processes; binary files come from deterministic SHAKE-256 bytes keyed by offset. Batch times include generating input, process startup, scanning, transfer, readback and checkpoint updates; worker time starts near entry to the production API and includes scanning, uploading and final verification. Raw `perf.ndjson`, per-process `*.time` and `perf-summary.json` are retained. The sample is too small to report tail percentiles.

每个队列的时间是三次正式测量的最小/中位/最大；spool 列为单进程在请求边界采样到的最大已分配空间。PUT 已验证；Multipart 数据仅表示上传片后被严格对账拒绝，不包含 Complete 和远端回读。
Batch times are min/median/max over the three samples. The spool column is the largest per-process allocation observed at request boundaries. PUT passed verification; Multipart rows end in rejection after part transfer and reconciliation, without Complete or remote readback.

| 路径 / Path | 并发任务 / Tasks | 批次秒 / Batch s | worker 中位秒 / Median s | spool / MiB |
| --- | ---: | ---: | ---: | ---: |
| PUT 1 MiB | 1 | 0.354 / 0.381 / 0.402 | 0.135 | 1 |
| PUT 16 MiB | 1 | 1.036 / 1.040 / 1.171 | 0.782 | 16 |
| PUT 16 MiB | 2 | 1.120 / 1.121 / 1.171 | 0.843 | 16 |
| PUT 16 MiB | 4 | 1.472 / 1.656 / 1.662 | 1.270 | 16 |
| Multipart 64 MiB，5 MiB parts | 1 | 2.216 / 2.349 / 2.448 | 1.998 | 5 |
| Multipart 64 MiB，8 MiB parts | 1 | 2.095 / 2.198 / 2.242 | 1.832 | 8 |
| Multipart 64 MiB，16 MiB parts | 1 | 1.980 / 1.980 / 2.593 | 1.619 | 16 |
| Multipart 64 MiB，32 MiB parts | 1 | 1.939 / 1.939 / 1.944 | 1.584 | 32 |
| Multipart 256 MiB，32 MiB parts | 1 | 6.853 / 6.900 / 7.151 | 6.139 | 32 |

16 MiB PUT 单任务的中位源摘要扫描 0.292 秒、核实 0.131 秒；核实含 GET 和最后 HEAD，约 122 MiB/s。worker 完整路径中位约 20.5 MiB/s，批次约 15.4 MiB/s。4 任务整批 64 MiB 的中位约 38.6 MiB/s，单进程核实增加至 0.354 秒。256 MiB Multipart 片上传加失败路径约 41.7 MiB/s，源扫描中位 2.270 秒；不能比较为经核实的 256 MiB 吞吐。在本实现中 `verifySeconds` 不拆为独立 GET 字节阶段与最终 HEAD 阶段，HTTP 轨迹记录各请求边界。结果适用于该 APFS/容器/回环组合，不代表公网吞吐。
For the single 16 MiB PUT, median source scanning was 0.292 s and verification 0.131 s. Verification includes the GET and final HEAD, about 122 MiB/s. Full worker throughput was about 20.5 MiB/s and batch throughput about 15.4 MiB/s. The four-task 64 MiB batch reached about 38.6 MiB/s, while median worker verification rose to 0.354 s. The 256 MiB Multipart part upload and failure path reached about 41.7 MiB/s with median scanning 2.270 s; it does not represent verified 256 MiB transfer. `verifySeconds` is not split into GET body and final HEAD, but the trace records individual HTTP boundaries. These results apply to the local APFS, container and loopback setup.

按请求开始至响应边界单独计算，16 MiB PUT 正文传输为 92.55 / 99.71 / 102.04 MiB/s（最小 / 中位 / 最大），256 MiB Multipart 的各片累加为 156.94 / 187.09 / 187.76 MiB/s，不含分块准备、对账或 Complete。独立只读 Range 单次样本为 5 MiB 左右约 65.6 MiB/s，完整 16 MiB−1 约 73.6 MiB/s；计时包含回调与独立源切片比较。计算结果见 `trace-audit.out` 和 `range-live.ndjson`。
From individual request start to response, 16 MiB PUT payload throughput was 92.55 / 99.71 / 102.04 MiB/s (min / median / max). For the 256 MiB Multipart attempt, throughput over the sum of part request times was 156.94 / 187.09 / 187.76 MiB/s, excluding part preparation, reconciliation and Complete. Single read-only Range samples reached about 65.6 MiB/s for roughly 5 MiB and 73.6 MiB/s for the full 16 MiB−1, including the callback and independent source-slice comparison. See `trace-audit.out` and `range-live.ndjson`.

实际 RAM：正式性能样本每个 PHP worker 的 `memory_get_peak_usage(true)` 峰值 31,457,280 字节，`/usr/bin/time -l` 最大 RSS 60,522,496 字节。F24/FFmpeg 与资产工作流 Python 的子进程最大 RSS 437,878,784 字节，与 PHP 上传 worker 的 RSS 口径不同。没有将不同任务的最大 RSS 相加假定为同一时刻峰值。
Observed RAM: peak `memory_get_peak_usage(true)` per performance PHP worker was 31,457,280 bytes; maximum `/usr/bin/time -l` RSS was 60,522,496 bytes. The Python media run, which includes F24 and FFmpeg, reported child peak RSS of 437,878,784 bytes, a separate measurement from upload workers. Per-task maxima were not added and reported as a simultaneous peak.

磁盘口径：每个任务用独立 `sys_temp_dir`，在提交与读请求边界按文件系统 `st_blocks × 512` 采样；Range 交付进度再采样。PUT 16 MiB 实测可见单文件占用 16 MiB（输入大小 100%）；64 MiB Multipart 的 5/8/16/32 MiB 档分别为 7.8%/12.5%/25%/50%；256 MiB、32 MiB 分块为 12.5%。范围 16 MiB−1 的逻辑 spool 为 16 MiB−1；小 Range 有独立真实采样。持有首片的独立 PHP 进程通过 `lsof` 核对 tempfile 描述符，并另查 `+L1` 条目；无法将所有已 unlink 的 FD 分配块归属到 F25，故表中为可见分配下界。采样由请求及 Range 进度触发，只有并发门闩以 10 ms 间隔等待就绪，不等价于 100 Hz 磁盘扫描；瞬态峰值和 SDK 临时流可能漏采。
Disk accounting: each task uses a separate `sys_temp_dir`. Sample `st_blocks × 512` at request boundaries and at Range delivery progress. A 16 MiB PUT showed a single 16 MiB allocation (100% of input). For a 64 MiB Multipart attempt the 5/8/16/32 MiB settings reached 7.8%/12.5%/25%/50%, and the 256 MiB attempt with 32 MiB parts reached 12.5%. A 16 MiB−1 Range had a 16 MiB−1 logical spool; smaller real ranges have separate samples. An independent PHP process held at its first part was inspected with `lsof` for temporary FDs and separately with `+L1`. Allocated blocks for all unlinked descriptors could not be attributed to F25, so visible allocation is a lower bound. Sampling is triggered by request and Range events; the 10 ms ownership barrier polls readiness only. Transient peaks and SDK temporary streams may be missed.

正式性能样本退出后专用目录均为空。暂停、取消、超时、冲突和响应丢失均有独立调用轨迹；提前退出的容器及服务端残留单独清点。正常大 PUT 实测检查点数百字节，资产工作流最大的单对象或发布检查点为 1,030 字节。源文件、F24 正式媒体、F24 私有恢复副本、独立 GET 审计副本、实验记录和 RustFS `/data` 均不计入上表 spool。RustFS 最终占用记录在 `server-disk-kib.out`，未做独立服务端峰值追踪。
Dedicated temp directories were empty at exit for all formal performance samples. Pause, cancellation, deadline, conflict and lost responses have separate invocation traces; process exits and server leftovers are inventoried separately. Normal large PUT checkpoints are hundreds of bytes, and the largest measured asset object or publication checkpoint was 1,030 bytes. Original inputs, F24 finalized output, F24 private recovery copies, independent audit downloads, artifact logs and RustFS `/data` are excluded from spool. Final server allocation is in `server-disk-kib.out`; server peak was not sampled.

正式 Multipart 的恢复节省为 0%；`ListParts` 缺少摘要导致不能安全复用。文件替身旧矩阵另测得可复用片和 Range 重试，不能引用为真实服务的恢复节省或网络故障下的峰值。未测 1 GiB、8 并行任务、跨主机、真实网络延迟/丢包、持续磁盘峰值和系统级 ENOSPC。
Production Multipart recovery saved 0% of submitted bytes because the missing `ListParts` checksum prevents safe reuse. Earlier fixtures measured reuse and Range retries; those are separate from live recovery savings or disk peaks during real network faults. The run did not measure 1 GiB, eight tasks, cross-host traffic, real network delay/loss, continuous disk peaks or OS-level ENOSPC.
