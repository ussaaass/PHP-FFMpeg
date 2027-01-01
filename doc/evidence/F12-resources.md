# F12 性能与资源
# F12 performance and resources

二审后每条正常选中轨额外运行两次 `ebur128`。按需预演另计一次。`count.php` 对七个十秒样本核对实际启动数，单音轨 14、视频加音轨 16、双音轨 22。下列旧表保留历史负载，最新 B4 见文末。
After the second review each normally selected track adds two `ebur128` runs, with one additional preview when needed. `count.php` checked seven ten-second fixtures: 14 starts for one audio track, 16 for video plus audio, 22 for two audio tracks. Earlier tables retain historical loads. Current B4 is at the end.

macOS，PHP 8.5.13，FFmpeg 9.1。每格一次预热、三次正式运行，独立 PHP 进程，32 MiB 限制。取耗时中位数（秒），RSS 和暂存取采样最大值。多组并行且有其他任务负载，不能将跨轮时差解释为单一步骤开销。
macOS, PHP 8.5.13, FFmpeg 9.1. One warmup and three fresh measured PHP workers per cell with a 32 MiB cap. Median elapsed seconds, maximum sampled RSS and staging. Groups ran concurrently with other load; differences across runs do not isolate individual costs.

## 初审前基线
## Before initial review

B0 普通转码，B1 单遍，B2 原生两遍，B3 加编码后测量，B4 完整 API。各组 48 kHz，同编码器及缺省码率、线程，目标 −16/−1.5/11。5.1 表示六声道，MKV 两轨，MP4 视频复制，其余单轨双声道。
B0 transcode, B1 one pass, B2 native two passes, B3 adds encoded measurement, B4 full API. Same 48 kHz, encoder, default bitrate and threads per group, targets −16/−1.5/11. Six channels for 5.1, two tracks for MKV and copied video for MP4; otherwise one stereo track.

|输入 Source|秒 s|输入 B In|B0|B1|B2|B3|B4|倍速 Speed|输出 B Out|
|---|---|---|---|---|---|---|---|---|---|
|b10.51.flac|10.0|3472271|0.1326|1.2215|3.3699|4.5593|4.3449|2.3|3241813|
|b10.flac|10.0|591133|0.0659|0.4403|0.8859|1.1613|1.8219|5.49|596333|
|b10.m4a|10.0|159278|0.123|0.7099|0.944|1.3023|1.8905|5.29|159832|
|b10.mkv|10.0|1173185|0.0808|0.4724|1.2653|1.9285|2.4687|4.05|1178433|
|b10.mp4|10.0|211966|0.1314|0.5315|0.9281|1.3629|1.5591|6.41|212520|
|b10.opus|10.0065|152247|0.0967|0.5281|0.905|1.2855|1.4749|6.78|143994|
|b10.wav|10.0|1920078|0.0667|0.4117|0.778|1.1547|1.9165|5.22|1920078|
|b60.flac|60.0|2275793|0.1886|2.764|2.3256|4.2797|8.9145|6.73|3886406|
|b600.flac|600.0|22702102|1.5475|24.5077|25.5602|45.348|53.3802|11.24|38854867|
|hour.flac|3600.0|136285266|9.6964|140.2635|137.0263|256.7028|307.5079|11.71|233244246|

B4 下表不含输入探测、能力查询和规划；分阶段中位数不相加。libproc 每约 5 ms 采样，可能漏掉短进程；硬链接不重复计费。临时磁盘为逻辑字节，非物理块。
B4 details exclude input probe, capabilities and planning. Separate medians do not add up. libproc sampled about every 5 ms and can miss short children. Count hard links once; staging uses logical bytes, not physical blocks.

采样 PID 数可能高估或低估启动次数。另用 count.php 记录七个十秒样本的 proc_open：单音轨 10 次、视频加音轨 12 次、双音轨 14 次。正常路径为 6 加两倍总流数再加两倍选中轨数。双轨 MKV 比单轨 FLAC 多一组分析和复测，封装不同，不能据此线性外推。
Observed PID counts can overstate or understate launches. Separate count.php instrumentation of proc_open on seven ten-second samples measured 10 launches for audio, 12 with video and 14 for two audio tracks. Normal path: 6 plus twice the stream count plus twice the selected count. Two-track MKV adds analysis and readback over single-track FLAC; container differences preclude linear extrapolation.

B4 使用加入声道统计后的 checkedbench，执行期间有兼容性和测量边界修正，早于最终进度回调改动，未固定单一提交。CLI 预算 900 秒。一小时正式耗时 330.39、307.51、290.84 秒，两轮超出服务默认 300 秒。完整分析、编码和重新解码均需读取全部音频，另有包扫描和全文摘要。
B4 uses checkedbench after channel checks were added, spanning compatibility and measurement-bound fixes before the final progress change. It was not pinned to one commit. CLI budget: 900 s. Hour-long trials took 330.39, 307.51 and 290.84 s; two exceeded the 300 s service default. Analysis, encoding and readback each process complete audio, with additional packet and digest scans.

|输入 Source|分析 Analysis|编码 Encode|探测 Probe|完整性 Integrity|复测 Readback|发布 Publish|PHP MiB|RSS MiB PHP/FFmpeg/FFprobe|暂存 B Stage|采样 PID Observed|
|---|---|---|---|---|---|---|---|---|---|---|
|b10.51.flac|1.24925|1.54662|0.03768|0.08412|1.2231|0.03024|8|33.92/341.48/13.38|3241813|13|
|b10.flac|0.49604|0.5579|0.03791|0.07254|0.44304|0.00569|6|32.75/128.55/12.73|596333|11|
|b10.m4a|0.48351|0.67261|0.03628|0.07454|0.4671|0.00185|6|32.44/124.75/14.36|159832|10|
|b10.mkv|0.87623|0.51042|0.03391|0.14428|0.75098|0.01077|6|33.45/244.16/13.02|1178433|15|
|b10.mp4|0.37503|0.48316|0.03653|0.14367|0.37871|0.0023|6|32.44/124.77/15.94|212520|14|
|b10.opus|0.37998|0.46994|0.03343|0.07099|0.37839|0.00177|6|32.48/120.0/13.2|143994|11|
|b10.wav|0.45292|0.54757|0.06538|0.1263|0.48093|0.01736|6|34.14/121.19/14.09|1920078|13|
|b60.flac|3.72447|0.96201|0.03774|0.10573|3.65504|0.02865|8|33.94/67.94/13.09|3886406|14|
|b600.flac|24.13468|5.59936|0.0355|0.26035|22.7984|0.27348|8|34.91/65.5/13.75|38854867|13|
|hour.flac|133.88074|28.34124|0.03416|1.14212|138.08618|1.68641|8|35.12/71.38/14.14|233244246|11|

## 修复后 B4 复测
## B4 after review fixes

复用上表四个双声道 FLAC。每档预热一次，正式三次，全部通过。分析含输入时间轴，完整性含输出时间轴。合计列先逐轮加两次扫描再取中位数；不要再加到总耗时。峰值取正式轮次最大值。测试从加入时间轴和负零检查后开始，期间加入正起点 MKV 和不可测峰值解析修正，未固定单一提交；四个文件均为零起点、可测 FLAC。
Same four stereo FLAC inputs, one warmup and three measured trials each. All verified. Analysis includes the input clock scan; integrity includes the output scan. Combined scan time is the median of per-run sums, already included in total time. Peaks are maxima across measured trials. Runs began after timeline and signed-zero fixes and spanned the positive MKV origin and gated peak parser changes. No single revision was pinned. All four files are measurable zero-origin FLAC.

|秒 s|输入扫描 In|输出扫描 Out|合计 Both|分析 Analyze|编码 Encode|复测 Readback|完整性 Integrity|总计 Total|PHP MiB|RSS MiB PHP/FFmpeg/FFprobe|暂存 B Stage|
|---|---|---|---|---|---|---|---|---|---|---|---|
|10|0.04237|0.03861|0.08098|0.41675|0.43769|0.35920|0.10705|1.50151|6|32.94/129.47/12.89|596333|
|60|0.07470|0.07721|0.15212|2.22789|0.44559|2.12923|0.16304|5.18403|8|33.75/68.72/13.14|3886406|
|600|0.45725|0.45075|0.90349|22.12625|4.30118|21.74579|0.69273|49.06009|8|35.09/67.12/13.81|38854867|
|3600|2.51663|2.67137|5.22710|130.17343|23.57290|126.89495|3.82580|286.79311|8|35.30/67.77/14.14|233244246|

一小时正式耗时 286.474、286.793、289.698 秒。默认 300 秒余量较小；CLI 采用 900 秒。PHP 内存限制不约束进程 RSS 或子进程。逐轨输入和成品各增加一次 FFprobe。七个短样本实际启动数为单轨 12、视频加音轨 14、双音轨 18。仅适用于这些正常路径，静音判定和提前拒绝会改变次数。
Hour trials took 286.474, 286.793 and 289.698 s. Little margin at the default 300 s; CLI budget 900 s. The PHP allocation cap does not limit process RSS or children. Each selected input and output adds one FFprobe call. Across seven short fixtures, actual launches were 12 for single audio, 14 with video and 18 for two audio tracks. These counts describe those normal paths only; silence checks and early exits change them.

```sh
ROUTES=4 python3 experiments/f12/bench.py "$d/recheck" 3 "$d/hour.flac" "$d/b600.flac" "$d/b60.flac" "$d/b10.flac"
```

## 二审后 B4 独立计量
## B4 with independent metering

同源立体声 FLAC，生产代码 `e14c743a`，每档一次预热、三次正式，16 次均发布。PHP 限额 32 MiB，CLI 总预算 900 秒。耗时为正式轮中位秒数；内存和暂存取正式轮最大值。首遍、回读分别是两次 loudnorm 分析，二遍为含编码与身份核对的 normalize 阶段。输入 I、成品 I 是各自完整 ebur128 解码。时间轴为双向合计；摘要含发布等阶段内的摘要，表列不能相加推导总耗时。
Same stereo FLAC sources and production code `e14c743a`. One warmup and three measured runs per duration, all 16 published. PHP limit 32 MiB, CLI deadline 900 seconds. Medians for elapsed seconds; measured maxima for memory and staging. P1 and Raw time the two loudnorm analyses. P2 includes encoding and identity checks in normalize. Input and output I each time a complete ebur128 decode. Clocks include both scans. Hash overlaps other phases including publication; columns are not additive.

|秒 s|首遍 P1|二遍 P2|回读 Raw|输入 I|成品 I|时间轴 Clocks|摘要 Hash|发布 Publish|总计 Total|倍速 Speed|PHP MiB|RSS PHP/FFmpeg/FFprobe MiB|进程 Starts|暂存 B|
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
|10|0.36401|0.43321|0.35465|0.04611|0.04162|0.0805|0.02412|0.00557|1.5742|6.35244|6.0|32.88/129.97/12.89|14|596333|
|60|2.28759|0.4372|2.14094|0.10521|0.10439|0.15091|0.1214|0.0284|5.5412|10.82797|8.0|34.0/65.8/13.12|14|3890908|
|600|25.3833|6.00391|25.72255|1.17097|1.08219|0.91954|1.18654|0.27292|60.33684|9.94417|8.0|34.86/65.61/13.8|14|38853307|
|3600|126.50266|24.03512|124.90231|4.00906|3.78277|5.46614|6.90561|1.58197|292.04614|12.32682|8.0|35.14/67.7/14.12|14|233192496|

逐次相加后取中位数，独立计量分别用时 0.08806、0.21577、2.23733、7.79183 秒。一小时预热 336.936 秒，正式 312.302、292.046、291.034 秒；中位数较上轮 286.79311 秒增加 5.25303 秒。并发负载不同，不能把差值全算给表计。默认 300 秒不保证足够，一小时可从 900 至 1200 秒试测。触发额外预演时还要单独留出一遍处理时间。PHP 不保存整段 PCM。
Median combined meter time per trial was 0.08806, 0.21577, 2.23733 and 7.79183 seconds. Hour warmup 336.936 seconds, measured 312.302, 292.046 and 291.034 seconds. Median rose by 5.25303 seconds from 286.79311 under different concurrent loads; this difference cannot isolate meter cost. The 300-second default may expire. Start hour trials at 900 to 1200 seconds and allow another processing pass when preview triggers. PHP never stores full decoded PCM.
