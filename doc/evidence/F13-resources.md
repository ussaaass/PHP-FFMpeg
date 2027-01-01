# F13 资源与性能
# F13 resources and performance

## 连续时钟复测
## Continuous clock retest

生产版本 `7a1b7ab9`，沿用下述同区间方法，另有串行回归、矩阵和高清任务负载。70 组，核心 120 次正式结果全部符合预期，30 次 B6 都实际经过两次尝试。毫秒，中位数/最慢。B1 十组均选错帧。运行负载不同，不能把各轮差值归因于时钟检查。下方旧表保留历史语境。
Production revision `7a1b7ab9`, same-interval method below with concurrent regression, matrix and HD work. All 120 measured core runs across the 70-group benchmark qualified, including 30 two-attempt B6 trials. Milliseconds, median/slowest. B1 selected incorrect frames in all ten groups. Load varied across runs, so differences cannot be attributed to the clock check. Earlier tables below are historical.

| 秒 / s | 区间 / Position | B0 | B1 错 / wrong | B2 | B3 | B4 | B5 | B6 |
|---:|---|---:|---:|---:|---:|---:|---:|---:|
|10|head|474|38|38|776/1087|920/1065|795/1282|1377/1377|
|10|tail|390|34|39|739/743|781/794|733/737|1378/1383|
|60|head|389|34|39|830/832|874/884|840/850|1486/1491|
|60|tail|399|34|59|838/842|900/902|840/848|1560/1575|
|600|head|404|34|40|1913/1916|1916/1923|1902/1916|2652/2743|
|600|tail|398|40|341|1923/1980|2318/2712|1986/2068|2981/2998|
|600|span|3491|90|388|3104/3127|4743/4887|3081/3210|6680/7359|
|3600|head|428|41|42|9278/9527|8909/9177|8531/9597|9272/10923|
|3600|tail|406|37|1823|8388/9780|10477/11092|8743/16951|18083/24447|
|3600|span|47840|876|4684|24990/33953|36092/43750|23093/29668|32900/34798|

PHP 32 MiB 限制下分配峰值 6291456 字节。PHP、FFmpeg、FFprobe 采样 RSS 峰值分别 34177024、19939328、16449536 字节，最大暂存单文件 370964939 字节。3600 秒长段 B6 第三次正式运行共 26 个进程，扫描 2.605 秒、参考解码 3.301 秒、两次验证共 16.782 秒、发布 4.356 秒、总计 32.900 秒。摘要 11.073 秒与上述阶段重叠。
PHP peaked at 6291456 allocated bytes under a 32 MiB limit. Sampled PHP, FFmpeg and FFprobe RSS peaked at 34177024, 19939328 and 16449536 bytes; largest staged file 370964939 bytes. Hour-span B6 trial three launched 26 processes: scan 2.605 s, reference decode 3.301 s, combined verification 16.782 s, publication 4.356 s and wall 32.900 s. Digest time 11.073 s overlaps these stages.

另对 T32 执行同字段 FFprobe 解码帧扫描，输出重定向到空设备，单次源片/长段成品秒数：600 秒 FLAC 0.431/0.417、PCM 0.188/0.190；3600 秒 FLAC 2.318/2.284、PCM 0.931/0.925。此处不含 PHP 解析。60 秒 `testsrc2`、25 Hz、闭合 GOP 25、H.264 与单声道 FLAC，取末 5 秒，三种策略各一次，均 125 帧。720p 严格复制/重编码/AUTO 复制为 11.609/20.002/17.554 秒，1080p 为 23.444/30.129/25.661 秒。单次带负载观测仅供成本参考。
Separate T32 FFprobe frame scans with the same fields sent to a null device exclude PHP parsing. Single source/span output times in seconds: 600 s FLAC 0.431/0.417, PCM 0.188/0.190; 3600 s FLAC 2.318/2.284, PCM 0.931/0.925. Take the last five seconds of 60 s `testsrc2` at 25 Hz, closed GOP 25, H.264 and mono FLAC. All three policies retained 125 frames. Single loaded strict copy/transcode/AUTO copy runs: 720p 11.609/20.002/17.554 s, 1080p 23.444/30.129/25.661 s. These are illustrative costs only.

## 实验条件与历史数据
## Setup and historical results

使用[矩阵](F13.md)的长片，macOS ARM64、PHP 8.5.13、默认 FFmpeg 9.1，96×48、10 Hz、GOP 10、H.264 B 帧和 48 kHz 单声道 FLAC。3600 秒源 SHA-256 `60609e04cd042e7b9927d3159a2582931855121d880e23e71b66c79d9e4b5671`。按组并行度 3，另有回归负载，非空闲机器单任务延迟。不可外推到高清或高码率片源。
Use long sources from the [matrix](F13.md). macOS ARM64, PHP 8.5.13, default FFmpeg 9.1, 96×48 at 10 Hz, GOP 10, H.264 with B frames and 48 kHz mono FLAC. One-hour input SHA-256 `60609e04cd042e7b9927d3159a2582931855121d880e23e71b66c79d9e4b5671`. Three concurrent groups with regression load. These are loaded measurements for small synthetic inputs; do not extrapolate to HD or high bitrates.

```sh
python3 -B experiments/f13/bench.py ../long ../bench-final
python3 -B experiments/f13/bench.py ../long ../bench-precheck precheck
```

B0 旧 Clip、B1 原生输入寻址复制、B2 原生从头 trim/atrim 各一次；B3 严格复制、B4 强制转码、B5 AUTO 复制、B6 AUTO 回退各一次预热和三次正式。头尾各 5 秒，长区间去掉两端各 1 秒。墙钟包括启动和库内验证，独立条码和 PCM 检查在计时外。B0 仅检查视频，B1 所有组视频均错误，均不评为合格产出。B2–B6 要求帧号、时间及音频字节完全匹配。
B0 legacy Clip, B1 native input seek copy and B2 native decode from start with trim/atrim run once. B3 strict copy, B4 forced transcode, B5 AUTO copy and B6 AUTO fallback each use one warm-up and three measured trials. Head/tail are five seconds each; spans omit one second at either end. Wall times include startup and library verification. Independent barcode and PCM checks run outside timing. B0 checks video only. Every B1 group has incorrect video. Neither qualifies as verified output. B2–B6 require exact labels, timestamps and audio bytes.

## 预检回退
## Preflight fallback

首轮 `2337f8d3`，B6 向内平移 1 ms 触发预检转码，长度不变。下表为毫秒，核心列为中位数/最慢。`runs.ndjson` 记录负载、阶段、进程数、字节和峰值；`summary.ndjson` 为组汇总。
First pass `2337f8d3`: shift B6 by 1 ms to trigger preflight transcoding at equal length. Milliseconds below, core columns show median/slowest. `runs.ndjson` contains load, stages, processes, bytes and peaks; `summary.ndjson` aggregates groups.

| 秒 / s | 区间 / Position | B0 | B1 错 / wrong | B2 | B3 | B4 | B5 | B6 |
|---:|---|---:|---:|---:|---:|---:|---:|---:|
|10|head|385|36|34|689/690|765/818|698/742|769/770|
|10|tail|382|32|42|696/700|769/772|700/701|768/771|
|60|head|385|32|37|792/799|868/874|801/815|871/876|
|60|tail|389|33|63|795/802|888/897|798/798|898/924|
|600|head|389|33|38|1846/1867|1885/1890|1885/1888|1908/1928|
|600|tail|395|32|324|1886/1903|2188/2192|1920/1950|2224/2239|
|600|span|3031|75|426|3114/3299|4896/5016|3070/3248|4787/5234|
|3600|head|399|34|40|8527/9433|8353/8854|9442/9495|8037/8424|
|3600|tail|418|34|2968|8031/8909|9653/9700|8181/8689|9776/10269|
|3600|span|18915|453|1905|17271/17967|29007/29418|16915/17698|25258/27935|

120 次核心正式测量中，PHP 分配峰值 6291456 字节。每 5 ms 用 libproc 采样的 PHP、FFmpeg、FFprobe 最大常驻字节分别为 34127872、20250624、16384000，暂存单文件峰值 370964939 字节。采样可能漏过短峰，PHP `memory_limit=32M` 只约束 PHP 分配器。实验侧 Python 读取原始媒体的内存另计。
Across 120 measured core runs PHP allocation peaked at 6291456 bytes. With 5 ms libproc sampling, PHP, FFmpeg and FFprobe peaked at 34127872, 20250624 and 16384000 resident bytes respectively. Largest staged file observed: 370964939 bytes. Sampling can miss transient peaks. PHP `memory_limit=32M` applies to allocator usage. Python verification buffers are separate.

例如 3600 秒尾段 B3 第三次正式运行共 16 个子进程，扫描 2.698 s、包检查 0.665 s、源解码 2.797 s、复制 0.479 s、候选验证 0.314 s、发布 0.149 s，最终 48486 字节。全片扫描与解码使短区间成本随源长度增长。复制的主要价值是保留压缩载荷，短片并无稳定速度优势。
For example, one-hour tail B3 trial three launched 16 processes: scan 2.698 s, packet inspection 0.665 s, reference decode 2.797 s, copy 0.479 s, verification 0.314 s and publication 0.149 s for 48486 output bytes. Full scans and decoding make short cuts scale with source length. Copy preserves compressed payloads with no consistent short-cut speed advantage.

## 同区间回退
## Same-interval fallback

追加轮 `ac114c3b` 各列区间完全相同。仅 B6 通过 `shorten.py` 将复制尾部少选一个完整 GOP，包含 Python 包装器启动开销。30 次正式 B6 均命中 `endpoint` 并从原片重新编码成功。下表仍为毫秒，中位数/最慢。核心正式结果中 PHP 分配峰值 6291456 字节，PHP、FFmpeg、FFprobe 常驻采样峰值分别为 34177024、19972096、16285696 字节，暂存单文件最大 370964939 字节。
Second pass `ac114c3b` used identical intervals across columns. Only B6 uses `shorten.py` to omit one complete trailing GOP during copy, including Python wrapper startup overhead. All 30 measured B6 trials hit `endpoint` and successfully re-encoded from the original. Milliseconds, median/slowest. Core measured peaks were 6291456 bytes allocated by PHP, 34177024, 19972096 and 16285696 resident bytes sampled for PHP, FFmpeg and FFprobe respectively, and 370964939 bytes for one staged file.

| 秒 / s | 区间 / Position | B0 | B1 错 / wrong | B2 | B3 | B4 | B5 | B6 |
|---:|---|---:|---:|---:|---:|---:|---:|---:|
|10|head|393|34|42|941/997|964/1020|910/928|1357/1361|
|10|tail|395|39|38|726/727|775/775|728/740|1377/1386|
|60|head|392|33|40|828/829|871/875|827/829|1460/1464|
|60|tail|394|32|63|826/831|890/894|832/835|1513/1539|
|600|head|388|32|38|1866/1874|1901/1906|1921/1927|2583/2587|
|600|tail|398|32|331|1901/1917|2218/2389|1961/2210|3039/3165|
|600|span|3909|109|343|3186/3264|4926/5009|3213/3308|7298/7477|
|3600|head|401|41|38|8404/9188|8163/8817|7823/8053|8885/10294|
|3600|tail|393|38|1799|8143/8932|10383/12938|8140/9129|10984/11367|
|3600|span|18212|533|1977|14994/16311|25059/25249|14908/15843|31396/32272|
