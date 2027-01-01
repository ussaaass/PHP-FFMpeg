# F13 音频时钟复测
# F13 audio clock retest

首轮审查点 `09e13a39`，生产修复 `7a1b7ab9`，待独立最终复审。参见[判定证明](../specs/SDD-20261228-f13-clipping.md)、[原实验](F13.md)、[复测资源](F13-resources.md) 和[新索引](F13-clock.ndjson)。仅限指南规定的 MKV、H.264、FLAC 或 PCM；重编码为 FFV1 与 PCM。MP4、AAC、HEVC 均未扩展。
Reviewed revision `09e13a39`, production fix `7a1b7ab9`, pending final independent review. See [clock proof](../specs/SDD-20261228-f13-clipping.md), [original tests](F13.md), [resources](F13-resources.md) and [new index](F13-clock.ndjson). Only qualified MKV, H.264, FLAC or PCM; transcoding uses FFV1 and PCM. No MP4, AAC or HEVC expansion.

## 旧版重放
## Original replay

在独立审查目录的副本上重放。原版把每帧绝对残差分别与 1 ms 比较，参考解码和转码又共用同一个采样索引。`gap1.mkv` 的 48 kHz、960 采样包依次为 1960、1980、2001、2021、2041 ms。96000 个采样后已多出 1 ms。`jitter.mkv` 的残差从 +1 到 −1 ms，跨度 2 ms。原版 AUTO 对两片三个区间均发布。修复后这六个请求在三种策略下共 18 次全部 `scan/audio_clock`，首次冲突在 2001 ms，零尝试，无回退、发布或源片和旁路改写。连续对照的三个请求均按预期转码，非对齐严格复制拒绝。
Replayed copies of independent review fixtures. The earlier per-frame absolute check allowed 1 ms; both reference decoding and transcoding used the same sample indices. At 48 kHz, 960-sample packets in `gap1.mkv` start at 1960, 1980, 2001, 2021 and 2041 ms. A 1 ms gap follows 96000 samples. Residuals in `jitter.mkv` go from +1 to −1 ms, spanning 2 ms. Original AUTO published all three windows on both inputs. All 18 retests across three policies stopped at `scan/audio_clock`, first conflict 2001 ms, without attempts, retries, publication or source/sentinel changes. Continuous controls transcoded all three windows; strict unaligned copies declined.

| 文件 / File | 区间 / ms | 期望脉冲 / Expected ms | 旧版 / Observed ms |
|---|---|---|---|
| gap1, jitter | [2501,2701) | 0.354167 | missing, first sample 120048 instead of 120000 |
| gap1, jitter | [2300,2501) | none | 200.354167, index 9617 |
| jitter | [3249,3449) | 0.354167 | 1.354167 |
| jitter-out | [1000,5000), frames 25–124 | 16 markers | 16 markers, drift 0 / −1 / 0 ms |

## 独立测量
## Independent measurement

`pulses.py` 对两侧分别用 FFprobe 读取解码帧与流采样率，写入逐帧 CSV。合成单声道正峰值至少 15104，按 PCM 字节位置检测。对索引 j 查找包含它的帧 i，计算 `P_i + 1000*(j-N_i)/R` 毫秒。连续组先以独立向上取整和逐字节比较确定对应标记；历史间断组直接按源帧内时刻与半开区间求交。视频起点加请求起点为 S，漂移为 `outputTime - (sourceTime - S)`。用有理数计算，最后转成采样、毫秒和微秒。记录首个、中位序号、末个、全部标记最大绝对值和末减首。单个标记复用同一位置。缺失或多余时单列计数；无标记时 `no_markers`，两种情况漂移均为 null。
`pulses.py` reads decoded frames and stream rates independently on both sides with FFprobe and exports frame CSV. Synthetic mono peaks are positive samples of at least 15104. Locate the decoded frame i containing PCM index j and compute `P_i + 1000*(j-N_i)/R` ms. Match continuous fixtures by independent ceiling bounds and exact PCM bytes. For historical discontinuities intersect actual source marker times with the half-open window. With S equal to video origin plus requested start, drift is `outputTime - (sourceTime - S)`. Compute fractions before conversion to samples, ms and microseconds. Record first, middle by ordinal, last, maximum magnitude across all markers and last minus first. A single marker occupies all three positions. Count missing or extra markers separately; use `no_markers` for absence. Both situations have null drift.

两构建的 116 条主矩阵真值逐项一致。每套 102 条成品音轨中 99 条可测，C16、C26、C39 无标记，分别验证 1920、96、144000 采样及完整字节和时钟。C29 的 20 个标记首中尾均 +0.001 ms，最大绝对值 0.999 ms。C33 为 +0.458050 / 0 / 0 ms，末减首 −0.458050 ms。C46、C47、C48 成功产物实测均为零。量化造成的帧内时刻差与采样字节一致性分别记录。
Both builds agree on all 116 main oracles. Per build 99 of 102 output tracks have measurable markers. C16, C26 and C39 have none; verify 1920, 96 and 144000 samples respectively, full bytes and clocks. C29 has 20 markers, +0.001 ms at all three points but a maximum magnitude of 0.999 ms. C33 gives +0.458050 / 0 / 0 ms, last minus first −0.458050 ms. Successful C46, C47 and C48 outputs measure zero. Frame-local quantization differences are distinct from PCM byte equality.

## 时钟专项
## Clock suite

T01 至 T32 共 49 次。表中 scan 与 verify 均为 `audio_clock`，无正式输出。另测 48 kHz、1024 采样的固定 16 采样相位，残差 0 至 +2/3 ms 可行，实测漂移 −1 / 0 / 0 ms，PCM 一致；同时出现 −2/3 和 +2/3 ms 时拒绝，尽管每点绝对值均小于 1 ms。
T01 through T32 cover 49 calls. Both scan and verify below mean `audio_clock` without publication. Additional 48 kHz, 1024-sample packets with a fixed 16-sample phase admit residuals from 0 to +2/3 ms and measured drift −1 / 0 / 0 ms with identical PCM. A track reaching both −2/3 and +2/3 ms fails even though every absolute residual is below 1 ms.

| ID | 条件 / Condition | 结果 / Result | ID | 条件 / Condition | 结果 / Result |
|---|---|---|---|---|---|
| T01 | 48000 / 960 | publish | T17 | compensated jumps | scan |
| T02 | 48000 / 480 | publish | T18 | before start | scan |
| T03 | 44100 / 441 | publish | T19 | before end | scan |
| T04 | 44100 / 882 | publish | T20 | at nominal start | scan |
| T05 | 48000 / 1024 | publish, span 0.666667 ms | T21 | at nominal end | scan |
| T06 | 44100 / 1024 | publish, span 0.993197 ms | T22 | gap1 2501 | scan |
| T07 | FLAC 48000 | publish | T23 | gap1 2300 | scan |
| T08 | FLAC 44100 | publish | T24 | jitter 3249 | scan |
| T09 | 48000 +1 ms | scan | T25 | id 2501, 2300, 3249 | publish ×3 |
| T10 | 48000 −1 ms | scan | T26 | second track only | scan, track 2 |
| T11 | 44100 +1 ms | scan | T27 | common +100 ms | publish |
| T12 | 44100 −1 ms | scan | T28 | audio early 250 ms | publish |
| T13 | +2 ms | scan | T29 | audio late 250 ms | publish |
| T14 | −2 ms | scan | T30 | candidate +1 ms | verify, 0 / 1 / 1 ms |
| T15 | +1 to −1 ms | scan | T31 | candidate +1 then 0 | verify, 0 / 1 / 0 ms |
| T16 | −1 to +1 ms | scan | T32 | PCM + FLAC, 600 + 3600 s | publish ×16 |

T32 每种组合均复制头部、中点起、尾部各 5 秒和两端各去掉 1 秒的长区间。短段各 50 个标记，长段分别为 5980 和 35980 个。所有标记的绝对漂移最大值均为 0，1 小时长区间各保留 172704000 个采样。C47 另覆盖不对齐的近头、中、尾重编码。
T32 copies five seconds at the head, midpoint and tail plus a span omitting one second at each end per combination. Each short clip has 50 markers; spans have 5980 and 35980. All maximum absolute drifts are zero. Each hour-long source yields 172704000 selected samples in its span. C47 separately covers unaligned head, middle and tail transcodes.

## 反向校验
## Calibration

R01～R09 的 PCM 与参考完全相同，使用真实 PTS 改动，测量与预置三点的误差均为零。R10、R11 使用独立审查错误成品，计数误差为零。R12 静音。以下单位为毫秒。
R01–R09 preserve reference PCM with real PTS changes; all three measurement errors are zero. R10 and R11 use erroneous independent review outputs with zero count error. R12 is silent. Values below are milliseconds.

| ID | 注入 / Injection | 实测 / Measured | ID | 注入 / Injection | 实测 / Measured |
|---|---|---|---|---|---|
| R01 | continuous | 0 / 0 / 0 | R07 | internal +1 s | 0 / 1000 / 1000 |
| R02 | whole +1 | 1 / 1 / 1 | R08 | middle only | 0 / 1 / 0 |
| R03 | whole −1 | −1 / −1 / −1 | R09 | PTS only after 6 s | 0 / 0 / 3 |
| R04 | internal +1 | 0 / 1 / 1 | R10 | lost | missing 1, null |
| R05 | internal −1 | 0 / −1 / −1 | R11 | leaked | extra 1, null |
| R06 | internal +10 | 0 / 10 / 10 | R12 | silent | no_markers, null |

## 回归
## Regression

默认及 full 各 116 条主矩阵（种子 130048）、57 条故障、8 条流组合、180 条边界（种子 130049，最大 500 微秒）通过。204 个成品重新计算 SHA-256。新索引 454 行，保留原索引。T 组 30 次发布、17 次扫描拒绝、2 次候选验证拒绝。相同目标四进程仅一个成功，不同目标四个均成功。V31 撤销父目录写权限时每套由测试恢复权限并移除一个空目录。
Both default and full passed 116 main rows (seed 130048), 57 faults, eight stream combinations and 180 boundary checks (seed 130049, maximum 500 microseconds) each. Recomputed SHA-256 for 204 outputs. The 454-row index accompanies the original. T cases published 30 times, rejected 17 inputs and two candidates. Four writers had one winner at one target and four successes at distinct targets. Each V31 harness restored revoked parent permissions and removed one empty directory.

两套 F13 各 13 项 155 条断言，Linux PHP 8.0.30 与 FFmpeg 4.3.7 为 13 项 157 条断言。关联 656 项 2986 条断言，跳过远程 FFProbe。默认和 full 串行全量各 1043 项，分别 5163、5150 条断言。逐名与原因核对原有七项 LTS ProcessBuilder 及一项远程 FFProbe 跳过。Q6 通过 19 项。
Both F13 runs passed 13 tests and 155 assertions each. Linux PHP 8.0.30 with FFmpeg 4.3.7 passed 13 tests and 157 assertions. Related tests: 656 tests, 2986 assertions, remote FFProbe skipped. Sequential default and full runs: 1043 tests each, 5163 and 5150 assertions respectively. Names and reasons matched the historical seven LTS ProcessBuilder skips and one remote FFProbe skip. All 19 Q6 checks passed.

## 复现
## Replay

从仓库根执行，`D` 指向新的实验目录。先按原实验生成两套矩阵、流组合、故障、随机边界及长片，将所有结果放在 D 下。`original` 是只读审查证据的副本，`before` 是审查版本重放的可选副本。`reverse` 仅为预试目录，正式反向结果为 `calibration`。不要在已有结果上重跑。测量脚本只适用于这些单声道合成标记。
Run from the repository root with `D` pointing to a fresh experiment directory. Generate both main, streams, fault and boundary suites and long fixtures there as in the original tests. `original` is a copy of the read-only review evidence; `before` optionally holds pre-fix replays. The directory `reverse` was exploratory; `calibration` is definitive. Never overwrite previous runs. Measurement scripts target these synthetic mono markers only.

```sh
python3 -B experiments/f13/clocks.py "$D/original" "$D/long" "$D/short" short
python3 -B experiments/f13/clocks.py "$D/original" "$D/long" "$D/duration" long
python3 -B experiments/f13/clocks.py "$D/original" "$D/long" "$D/phase" phase
python3 -B experiments/f13/clocks.py "$D/original" "$D/long" "$D/calibration" reverse
python3 -B experiments/f13/review.py "$D" "$D/review" clock
```
