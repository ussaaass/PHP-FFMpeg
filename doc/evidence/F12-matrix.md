# F12 能力和故障矩阵
# F12 capability and fault matrix

## 二审说明
## Reading the second review

当前结果见文末 M、X 和新版 A 表。首轮 A、V 原始表按当时判据保留；其中 `expected_verified` 不可用于当前验收。V12 交换第二遍参数后实际模式与修正不符，本轮提前在 `normalize/mode` 拦截。V01 至 V40 逐项复核命中、阶段、原因及文件状态。另移除 `ebur128`、`ametadata` 和 `volume`，分别得到对应 `capabilities/missing_*`。
See the appended M, X and revised A tables for current results. The original A and V tables retain the former criteria; historical `expected_verified` cannot qualify current delivery. V12 swapped second-pass parameters now trigger `normalize/mode` before delivery because the actual mode conflicts with the correction. All V01 through V40 check trigger, stage, reason and files. Removing `ebur128`, `ametadata` and `volume` individually returned the corresponding `capabilities/missing_*`.

## 原始 A、V
## Historical A and V

每行是指定样本，详见[实验](F12.md)。除 A07 外两套构建结论相同。A07 默认构建缺少编码器，数值来自 full。A69、A70 复用默认构建同步记录，full 另做参考测量。成功即已发布；跳过及拒绝均无输出。
Rows apply to individual fixtures; see [trials](F12.md). Builds agree except A07, which lacks an encoder on default and shows full readings. A69 and A70 reuse default sync records with a separate full reference scan. Success means published; skips and rejections have no output.

目标列依次为 I、TP、LRA；编码列为实际 I、TP、LRA；偏差为实际 I 减目标 I，余量为上限减实际 TP。参考列为 ebur128 的 I、TP、LRA，差值为生产减参考。单位为 LUFS、dBTP、LU。空项表示未执行或不可测。
Target and encoded columns give I, TP and LRA. Deviation is encoded I minus target; margin is ceiling minus encoded TP. Reference lists ebur128 I, TP and LRA; differences are production minus reference. Units are LUFS, dBTP and LU. Blanks are unavailable or unmeasurable.

|编号 ID|输入 Input|流 Track|编码 Codec|目标 Target|输入 I/TP Input|实际模式 Mode|编码后 Encoded|偏差/余量 Error/headroom|参考 Ref|差值 Delta|结论 Verdict|
|---|---|---|---|---|---|---|---|---|---|---|---|
|A01|step.wav|0|pcm_s16le|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A02|stereo.wav|0|pcm_s16le|-16/-1.5/11|-26.75/-26.02|dynamic|-15.95/-15.24/0|0.05/13.74|-15.9/-15.2/0.0|-0.05/-0.04/0.0|expected_verified published|
|A03|step.wav|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A04|step.wav|0|aac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.68/6|-0.03/9.18|-16.6/-10.7/6.0|0.57/0.02/0.0|expected_verified published|
|A05|step.wav|0|mp3|-16/-1.5/11|-23.25/-18.06|linear|-16.44/-11.15/6.1|-0.44/9.65|-17.0/-11.1/6.0|0.56/-0.05/0.1|expected_verified published|
|A06|step.wav|0|opus|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.77/6|-0.03/9.27|-16.6/-10.8/6.0|0.57/0.03/0.0|expected_verified published|
|A07|step.wav|0|vorbis|-16/-1.5/11|-23.25/-18.06|linear|-15.93/-10.58/6|0.07/9.08|-16.5/-10.6/6.0|0.57/0.02/0.0|unsupported / expected_verified published|
|A08|voice.wav|0|flac|-16/-1.5/11|-16.45/-2.06|linear|-16/-1.61/0.5|0/0.11|-16.0/-1.6/0.9|0.0/-0.01/-0.4|expected_verified published|
|A09|music.wav|0|flac|-16/-1.5/11|-28.33/-18.18|linear|-15.99/-5.85/0.1|0.01/4.35|-15.9/-5.8/0.1|-0.09/-0.05/0.0|expected_verified published|
|A10|mix.wav|0|flac|-16/-1.5/11|-19.36/-3.99|dynamic|-16.44/-1.5/14.1|-0.44/0|-16.0/-1.5/14.2|-0.44/0.0/-0.1|expected_verified published|
|A11|s10000.flac|0||-16/-1.5/11|/||||||expected_skipped skipped_silence|
|A12|tiny.wav|0||-16/-1.5/11|/-118.06||||||expected_rejected unmeasurable|
|A13|noise.wav|0||-16/-1.5/11|/-94.48||||||expected_rejected unmeasurable|
|A14|front.wav|0|flac|-16/-1.5/11|-21.8/-18.06|linear|-16/-12.26/1.8|0/10.76|-16.0/-12.3/4.8|0.0/0.04/-3.0|expected_verified published|
|A15|back.wav|0|flac|-16/-1.5/11|-21.82/-18.06|linear|-16.02/-12.24/1.8|-0.02/10.74|-16.0/-12.2/4.8|-0.02/-0.04/-3.0|expected_verified published|
|A16|middle.wav|0|flac|-16/-1.5/11|-22.22/-18.05|linear|-16.02/-11.83/3.2|-0.02/10.33|-15.9/-11.8/9.7|-0.12/-0.03/-6.5|expected_verified published|
|A17|d399.wav|0||-16/-1.5/11|/-18.06||||||expected_rejected unmeasurable|
|A18|d400.wav|0||-16/-1.5/11|-21.75/-18.06||||||expected_rejected short|
|A19|d1000.wav|0||-16/-1.5/11|-21.75/-18.06||||||expected_rejected short|
|A20|d3000.wav|0|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-16.05/-12.32/0|-0.05/10.82|-16.0/-12.3/20.0|-0.05/-0.02/-20.0|expected_verified published|
|A21|A03.flac|0|flac|-16/-1.5/11|-16.03/-10.81|linear|-16.03/-10.78/6|-0.03/9.28|-16.5/-10.8/6.0|0.47/0.02/0.0|expected_verified published|
|A22|low.wav|0|flac|-16/-1.5/11|-41.75/-38.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A23|hot.wav|0|flac|-16/-1.5/11|-6.25/-2.5|dynamic|-16.05/-12.3/0|-0.05/10.8|-16.0/-12.3/0.0|-0.05/0.0/0.0|expected_verified published|
|A24|gain.wav|0||-16/-1.5/11|-61.75/-58.06||||||expected_rejected gain|
|A25|step.wav|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A26|hit.wav|0|flac|-16/-1.5/11|-24.89/-0.77|dynamic|-16.01/-1.51/0|-0.01/0.01|-16.0/-1.5/0.0|-0.01/-0.01/0.0|expected_verified published|
|A27|range.wav|0|flac|-16/-1.5/2|-21.85/-17.56|dynamic|-15.51/-11.67/21.9|0.49/10.17|-15.6/-11.7/21.9|0.09/0.03/0.0|expected_verified published|
|A28|step.wav|0|flac|-16/-1.5/11|-23.25/-18.06|dynamic|-15.76/-9.42/3.3|0.24/7.92|-16.0/-9.4/3.2|0.24/-0.02/0.1|expected_verified published|
|A29|hit.wav|0|flac|-16/-1.5/11|-24.89/-0.77|dynamic|||||expected_rejected mode|
|A30|hit.wav|0|flac|-16/-1.5/11|-24.89/-0.77|dynamic|-16.01/-1.51/0|-0.01/0.01|-16.0/-1.5/0.0|-0.01/-0.01/0.0|expected_verified published|
|A31|near.wav|0|flac|-16/-1.5/11|-3.85/-0.09|dynamic|-16.05/-12.29/0|-0.05/10.79|-16.0/-12.3/0.0|-0.05/0.01/0.0|expected_verified published|
|A32|hit.wav|0|pcm_s16le|-16/-1.5/11|-24.89/-0.77|dynamic|-16.01/-1.51/0|-0.01/0.01|-16.0/-1.5/0.0|-0.01/-0.01/0.0|expected_verified published|
|A33|isp.wav|0||-16/-1.5/11|1.85/2.18||||||expected_rejected measured_range|
|A34|hit.wav|0|aac|-16/-1.5/11|-24.89/-0.77|dynamic|-16.01/-1.47/0|-0.01/-0.03|-16.0/-1.5/0.0|-0.01/0.03/0.0|expected_rejected true_peak|
|A35|hit.wav|0|opus|-16/-1.5/11|-24.89/-0.77|dynamic|-16/-1.58/0|0/0.08|-16.0/-1.6/0.0|0.0/0.02/0.0|expected_verified published|
|A36|hit.wav|0|mp3|-16/-1.5/11|-24.89/-0.77|dynamic|-16.43/-1.93/0|-0.43/0.43|-16.4/-1.9/0.0|-0.03/-0.03/0.0|expected_verified published|
|A37|r44100.wav|0|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A38|r48000.wav|0|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A39|r96000.wav|0|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A40|step.wav|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A41|steady.wav|0|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A42|step.wav|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A43|step.wav|0|flac|-16/-1.5/11|-20.23/-18.06|linear|-16.03/-13.83/6|-0.03/12.33|-16.6/-13.8/6.0|0.57/-0.03/0.0|expected_verified published|
|A44|dual.wav|0|flac|-16/-1.5/11|-20.23/-18.06|linear|-16.03/-13.83/6|-0.03/12.33|-16.6/-13.8/6.0|0.57/-0.03/0.0|expected_verified published|
|A45|5.1.wav|0|flac|-16/-1.5/11|-21.35/-26.02|dynamic|-15.95/-20.6/0|0.05/19.1|-16.0/-20.6/0.0|0.05/0.0/0.0|expected_verified published|
|A46|5.1(side).wav|0|flac|-16/-1.5/11|-21.35/-26.02|dynamic|-15.95/-20.6/0|0.05/19.1|-16.0/-20.6/0.0|0.05/0.0/0.0|expected_verified published|
|A47|lfe.wav|0||-16/-1.5/11|/-20||||||expected_rejected unmeasurable|
|A48|left.wav|0|flac|-16/-1.5/11|-23.55/-20|dynamic|-15.95/-12.37/0|0.05/10.87|-16.0/-12.4/0.0|0.05/0.03/0.0|expected_verified published|
|A49|stereo.wav|0|flac|-16/-1.5/11|-26.75/-26.02|dynamic|-15.95/-15.24/0|0.05/13.74|-15.9/-15.2/0.0|-0.05/-0.04/0.0|expected_verified published|
|A50|pair.mkv|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A50|pair.mkv|1|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A51|three.mkv|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A51|three.mkv|1|flac|-23/-1.5/11|-26.75/-26.02|dynamic|-22.95/-22.24/0|0.05/20.74|-22.9/-22.2/0.0|-0.05/-0.04/0.0|expected_verified published|
|A51|three.mkv|2|flac|-24/-1.5/11|-21.35/-26.02|dynamic|-23.95/-28.6/0|0.05/27.1|-24.0/-28.6/0.0|0.05/0.0/0.0|expected_verified published|
|A52|pair.mkv|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A53|pair.mkv|1|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A54|silence.mkv|0||-16/-1.5/11|/||||||expected_skipped skipped_silence|
|A54|silence.mkv|1||-16/-1.5/11|-23.25/-18.06||||||expected_skipped skipped_silence|
|A55|gated.mkv|0||-16/-1.5/11|-23.25/-18.06||||||expected_rejected unmeasurable|
|A55|gated.mkv|1||-16/-1.5/11|/-117.52||||||expected_rejected unmeasurable|
|A56|pair.mkv|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A56|pair.mkv|1|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A57|three.mkv|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A57|three.mkv|1|flac|-16/-1.5/11|-26.75/-26.02|dynamic|-15.95/-15.24/0|0.05/13.74|-15.9/-15.2/0.0|-0.05/-0.04/0.0|expected_verified published|
|A57|three.mkv|2|flac|-16/-1.5/11|-21.35/-26.02|dynamic|-15.95/-20.6/0|0.05/19.1|-16.0/-20.6/0.0|0.05/0.0/0.0|expected_verified published|
|A58|av.mp4|1|aac|-16/-1.5/11|-23.25/-17.98|linear|-16.03/-10.76/6|-0.03/9.26|-16.6/-10.8/6.0|0.57/0.04/0.0|expected_verified published|
|A59|av.mkv|1|flac|-16/-1.5/11|-23.25/-17.98|linear|-16.03/-10.73/6|-0.03/9.23|-16.6/-10.7/6.0|0.57/-0.03/0.0|expected_verified published|
|A60|av.mp4|1|aac|-16/-1.5/11|-23.25/-17.98|linear|-16.03/-10.76/6|-0.03/9.26|-16.6/-10.8/6.0|0.57/0.04/0.0|expected_verified published|
|A61|hevc.mp4|1|aac|-16/-1.5/11|-23.25/-17.98|linear|-16.03/-10.76/6|-0.03/9.26|-16.6/-10.8/6.0|0.57/0.04/0.0|expected_verified published|
|A62|av.webm|1|opus|-16/-1.5/11|-23.25/-18.02|linear|-16.03/-10.74/6|-0.03/9.24|-16.6/-10.7/6.0|0.57/-0.04/0.0|expected_verified published|
|A63|subs.mkv|1|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A64|pair.mkv|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A64|pair.mkv|1|flac|-16/-1.5/11|-21.75/-18.06|dynamic|-15.95/-12.23/0|0.05/10.73|-16.0/-12.2/0.0|0.05/-0.03/0.0|expected_verified published|
|A65|chapter.mkv|1|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A66|offset.mkv|1|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A67|av.mp4|1|aac|-16/-1.5/11|-23.25/-17.98|linear|-16.03/-10.76/6|-0.03/9.26|-16.6/-10.8/6.0|0.57/0.04/0.0|expected_verified published|
|A68|vfr.mp4|1|aac|-16/-1.5/11|-23.25/-17.98|linear|-16.03/-10.76/6|-0.03/9.26|-16.6/-10.8/6.0|0.57/0.04/0.0|expected_verified published|
|A69|sync600.mp4|1|aac|-16/-1.5/11|-25.38/-11.04|linear|-15.98/-1.59/4.4|0.02/0.09|-16.0/-1.6/4.4|0.02/0.01/0.0|expected_verified published|
|A70|sync3600.mp4|1|aac|-16/-1.5/11|-25.41/-11.04|linear|-16.01/-1.61/4.4|-0.01/0.11|-16.0/-1.6/4.4|-0.01/-0.01/0.0|expected_verified published|
|A71|A03.flac|0|flac|-16/-1.5/11|-16.03/-10.81|linear|-16.03/-10.78/6|-0.03/9.28|-16.5/-10.8/6.0|0.47/0.02/0.0|expected_verified published|
|A72|step.wav|0|flac|-16/-1.5/11|-23.25/-18.06|linear|-16.03/-10.81/6|-0.03/9.31|-16.6/-10.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A73|step.wav|0|flac|-23/-1/7|-23.25/-18.06|linear|-23.03/-17.81/6|-0.03/16.81|-23.6/-17.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A74|step.wav|0|flac|-14/-2/11|-23.25/-18.06|linear|-14.03/-8.81/6|-0.03/6.81|-14.6/-8.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A75|step.wav|0|flac|-24/-2/7|-23.25/-18.06|linear|-24.03/-18.81/6|-0.03/16.81|-24.6/-18.8/6.0|0.57/-0.01/0.0|expected_verified published|
|A76|broken.wav||||||||||expected_rejected process|
|A77|truncated.mp4||||||||||expected_rejected process|
|A78|mute.mp4||||||||||expected_rejected no_audio|
|A79|step.wav||||||||||expected_rejected invalid|
|A80|step.wav|0||-16/-1.5/11|||||||expected_rejected missing_loudnorm|

## 受控注入
## Controlled injections

V09 验证无关 JSON 不改变有效读数，允许发布。V39 记录失败者，另一个进程成功。V13、V14 仅改变一次性输入副本。V38 目标属于抢先创建者。其余均拒绝且未发布。
V09 accepts valid readings amidst unrelated JSON. V39 lists the loser; one worker succeeds. V13 and V14 mutate disposable copies only. V38 preserves the competing file. Remaining cases reject without publication.

|编号 ID|故障 Fault|命中 Trigger|预期 Expected|实际 Actual|原因 Reason|
|---|---|---|---|---|---|
|V01|分析退出/exit|first|analyze|analyze|process|
|V02|无统计/missing JSON|first|analyze|analyze|invalid_result|
|V03|截断/truncated|first|analyze|analyze|invalid_result|
|V04|缺/missing input_i|first|analyze|analyze|invalid_result|
|V05|缺/missing input_tp|first|analyze|analyze|invalid_result|
|V06|缺/missing input_thresh|first|analyze|analyze|invalid_result|
|V07|缺/missing offset|first|analyze|analyze|invalid_result|
|V08|非法/NaN|first|analyze|analyze|invalid_result|
|V09|无关/unrelated JSON|first|published|published||
|V10|多组/ambiguous JSON|first|analyze|analyze|invalid_result|
|V11|省略测量/omit measurements|encode|normalize|normalize|mode|
|V12|错轨参数/other measurements|encode|verifyLoudness|verifyLoudness|integrated|
|V13|替换源/replace source|first|analyze|analyze|identity|
|V14|原地修改/mutate source|first|analyze|analyze|identity|
|V15|前置增益/pre-gain|encode|normalize|normalize|input_mismatch|
|V16|强制动态/force dynamic|encode|normalize|normalize|mode|
|V17|空文件/empty|encode|normalize|normalize|file|
|V18|损坏/broken|encode|verifyOutput|verifyOutput|layout_or_rate|
|V19|短片/excerpt|encode|integrity|integrity|timeline|
|V20|错误频率/wrong tone|encode|verifyLoudness|verifyLoudness|channel_content|
|V21|丢轨/missing track|encode|integrity|integrity|stream_count|
|V22|布局/layout|encode|integrity|integrity|stream_properties|
|V23|混音/downmix|encode|integrity|integrity|stream_properties|
|V24|错误速率/192 kHz|encode|integrity|integrity|encoding|
|V25|换序/reorder|encode|normalize|normalize|input_mismatch|
|V26|语言/language|encode|integrity|integrity|metadata|
|V27|偏移/offset|encode|integrity|integrity|timeline|
|V28|响度/wrong I|encode|verifyLoudness|verifyLoudness|integrated|
|V29|峰值/peak|encode|verifyLoudness|verifyLoudness|true_peak|
|V30|编码超峰/AAC overshoot|encode|verifyLoudness|verifyLoudness|true_peak|
|V31|错误字段/output_i trap|encode|verifyLoudness|verifyLoudness|integrated|
|V32|缓存/stale|final|verifyLoudness|verifyLoudness|wrong_input|
|V33|错误媒体/other input|final|verifyLoudness|verifyLoudness|wrong_input|
|V34|复测退出/exit|final|verifyLoudness|verifyLoudness|process|
|V35|替换/replace|final|verifyLoudness|verifyLoudness|identity|
|V36|原地修改/mutate|final|verifyLoudness|verifyLoudness|digest|
|V37|等长替换/equal size|final|verifyLoudness|verifyLoudness|identity|
|V38|抢建目标/competing target|final|publish|publish|conflict|
|V39|竞争/race|race|publish|publish|conflict|
|V40|超时/timeout|final|verifyLoudness|verifyLoudness|timeout|

## 初审后复测
## Retests after initial review

保留上方初版记录。复测默认 61 发布、16 拒绝、2 跳过、1 缺 libvorbis；full 62 发布、16 拒绝、2 跳过。A01 至 A80 的结论和逐轨数值一致。40 项注入均命中预期。V36 本轮在 identity 阶段检出，历史为 digest，取决于秒级时间戳。T、Z 的预期与实测一致。所有输入摘要不变，未残留私有暂存目录。
Original rows above are retained. Default replay: 61 published, 16 rejected, two skipped, one missing libvorbis. Full: 62 published, 16 rejected, two skipped. A01 through A80 retained their classifications and per-track readings. All 40 injections matched expectations. V36 hit identity this time versus digest previously, depending on second-resolution timestamps. T and Z matched expectations with unchanged source digests and no private staging left.

T 表中 A 表示 analyze 拒绝、I 表示 integrity 拒绝，原因均为 `discontinuous_audio`；P 表示已发布。拒绝时无正式成品，偏移留空。偏移为首、中、尾三个标记的处理后减处理前，单位 ms，漂移为尾减首。旧输出只作对照。完整帧时钟另存于逐项摘要，T24 见[同步表](F12.md)。
In T rows A means analyze rejection and I integrity rejection, both `discontinuous_audio`; P means published. Rejections have no published output; shifts are unavailable. Shifts are output minus input at three markers in ms. Drift is last minus first. Old outputs are comparisons only. Per-case summaries record frame clock measurements. See the [sync table](F12.md) for T24.

|编号 ID|输入 Input|预期 Expected|实测 Actual|偏移 Shift ms|漂移 Drift ms|
|---|---|---|---|---|---|
|T01|Mono 48 kHz|P|P|0/0/0|0|
|T02|Stereo|P|P|0/0/0|0|
|T03|5.1|P|P|0/0/0|0|
|T04|MKV +250 ms|P|P|0/0/0|0|
|T05|约 0.1 s 处空档 / early 100 ms gap|A|A|||
|T06|中点 / middle +1 s|A|A|||
|T07|末段 / late +1 s|A|A|||
|T08|两处 / two 1 s gaps|A|A|||
|T09|25/330/1500 ms|A|A|||
|T10|重叠 / overlap 10 ms|A|A|||
|T11|单块回退 / one block shifted back 40 ms|A|A|||
|T12|32 kHz, 1 ms tick|P|P|0/0/0|0|
|T13|44.1 kHz, 1 ms tick|P|P|0/0/0|0|
|T14|48 kHz, 1 ms tick|P|P|0/0/0|0|
|T15|AAC −1024 samples|P|P|0/0/0|0|
|T16|Opus −312 samples|P|P|0/0/0|0|
|T17|MP3 +1105 samples|P|P|0/0/0|0|
|T18|av.mkv LINEAR_ONLY|A|A|旧中点 / old middle 0||
|T19|av.mkv DYNAMIC|A|A|旧中点 / old middle −1000.333||
|T20|auto.mkv AUTO|A|A|旧中点 / old middle −1000.333||
|T21|仅第二轨间断 / gap on track 2|A|A|||
|T21-copy|只选第一轨 / select first only|P|P|0/0/0|0|
|T22|成品新增空档 / injected gap|I|I|暂存 / staged 0/1000/1000|1000|
|T23|等长输出中段延后再恢复 / compensated shift, equal endpoints and samples|I|I|暂存 / staged −0.333/40/−0.333|0|
|T23-review|T19 同样本数及近似端点 / equal count and similar endpoints|A|A|旧中点 / old middle −1000.333||
|T24|600 s / 3600 s|P|P|0/0.04167/0 ; 0/0/0|0 ; 0|
|补充 / extra|gap.mkv / endgap.mkv|A|A|||

Z 表中 S 表示 `skipped_silence`，U 表示 `plan/unmeasurable`，X 表示 `analyze/invalid_samples`。全部未发布，Z13 为独立分块测试，无文件目标。浮点均为小端。
Z codes: S `skipped_silence`, U `plan/unmeasurable`, X `analyze/invalid_samples`. None published. Z13 exercises chunks without a file target. All floating words are little-endian.

|编号 ID|样本 Samples|预期 Expected|实测 Actual|
|---|---|---|---|
|Z01|PCM16 0|S|S|
|Z02|F32 +0|S|S|
|Z03|F32 −0|S|S|
|Z04|F64 +0|S|S|
|Z05|negative.wav F64 −0|S|S|
|Z06|F64 ±0 mixed|S|S|
|Z07|L +0 / R −0|S|S|
|Z08|5.1 ±0|S|S|
|Z09|单采样 / one sample 2⁻¹⁰⁷⁴ (F64), 2⁻¹⁴⁹ (F32)|U|U|
|Z10|±1e−20|U|U|
|Z11|底噪 / noise ±1e−6|U|U|
|Z12|NaN / +Inf / −Inf|X|X|
|Z13|12 块宽 / widths × 4 words|48 + 48 truncated|48 + 48 truncated|
|Z14|600 s F64 −0, PHP 32 MiB|S|S, peak 8 MiB|

## M01–M40 综合响度
## M01–M40 Integrated loudness

单位 LUFS、LU、dBTP。首遍、二进/出和回读为原始 loudnorm。权威列为成品 I，仅测量行列出源 I。数学列为独立 48 kHz 单声道读数，Dual Mono 加 3.0103 LU。空项未执行。目标默认 −16/−1.5/11，容差 0.5，M40 流 1 的 I 为 −23。预期与实际相同，published 才 verified。
Units: LUFS, LU and dBTP. Raw loudnorm pass one, pass two input/output and readback precede authoritative encoded I (source for measure only). Math covers 48 kHz mono, adding 3.0103 LU for Dual Mono. Blanks are unavailable. Targets −16/−1.5/11, tolerance 0.5 except M40 stream 1 targets −23 I. Expected equals actual. Only published is verified.

|ID|样本 Source|流 Stream|首遍 P1|二进 P2 in|二出 P2 out|模式 Mode|回读 Raw|权威 I|数学 Math|偏差 Error|TP|结论 Result|
|---|---|---|---|---|---|---|---|---|---|---|---|---|
|M01|审查 WAV/review WAV|0|-22.3|-20.85|-14.55|linear|-17.4|-15.998|-15.993099|0.002|-9.1|published|
|M02|旧成品/old FLAC|0|-16||||-16|-14.577|-14.570099||-7.68|measured|
|M03|反序 WAV/reversed WAV|0|-20.14|-20.85|-16.74|linear|-15.24|-15.998|-15.992415|0.002|-9.1|published|
|M04|反序 FLAC/reversed FLAC|0|-13.84||||-13.84|-14.578|-14.570414||-7.68|measured|
|M05|A03|0|-23.25|-23.79|-16.59|linear|-15.45|-15.999|-15.997393|0.001|-10.25|published|
|M06|反序 A03/reversed A03|0|-24.47|-23.79|-15.32|linear|-16.67|-15.998|-15.99729|0.002|-10.25|published|
|M07|稳态/steady|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.953|-15.951399|0.047|-12.24|published|
|M08|强弱/falling step|0|-22.88|-22.08|-15.19|linear|-16.78|-15.994|-15.991399|0.006|-10.38|published|
|M09|弱强/rising step|0|-21.54|-22.08|-16.56|linear|-15.44|-15.994|-15.991599|0.006|-10.38|published|
|M10|强尾/loud tail|0|-21.12|-21.69|-16.59|linear|-15.34|-15.999|-15.992141|0.001|-10.77|published|
|M11|弱尾/quiet tail|0|-23.52|-22.52|-15.02|linear|-16.97|-15.996|-15.992066|0.004|-9.94|published|
|M12|静尾/silent tail|0|-24.07|-24.07|-16.01|dynamic|-16.03|-16.004|-15.996992|-0.004|-11.92|published|
|M13|静头/silent lead|0|-24.2|-24.2|-25.67|dynamic|-16.2|-16.002|-15.993653|-0.002|-11.98|published|
|M14|中静/middle silence|0|-24.18|-23.99|-15.89|linear|-16.09|-15.999|-15.992874|0.001|-11.96|published|
|M15|渐强/rise|0|-20.79|-21.23|-16.44|linear|-15.54|-16|-15.994977|0|-9.66|published|
|M16|渐弱/fall|0|-21.81|-21.23|-15.41|linear|-16.57|-16|-15.994732|0|-9.66|published|
|M17|3 s|0|-21.75|-21.75|-16.05|dynamic|-16.05|-16.02|-16.01775|-0.02|-12.32|published|
|M18|3.1 s|0|-21.75|-21.75|-16.05|dynamic|-16.05|-16.02|-16.017748|-0.02|-12.32|published|
|M19|4 s|0|-21.75|-21.75|-16.05|dynamic|-16.05|-16.02|-16.01779|-0.02|-12.32|published|
|M20|6 s|0|-21.75|-21.75|-16.01|dynamic|-16.02|-15.966|-15.963052|0.034|-12.24|published|
|M21|10 s|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.962|-15.958748|0.038|-12.23|published|
|M22|30 s|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.957|-15.954222|0.043|-12.22|published|
|M23|60 s|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.959|-15.955557|0.041|-12.22|published|
|M24|600 s|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.96|-15.956748|0.04|-12.22|published|
|M25|频阶/frequency step|0|-20.82|-21.3|-16.5|linear|-15.52|-15.996|-15.993361|0.004|-11.18|published|
|M26|多频/mixed tones|0|-23.55|-23.55|-16.05|dynamic|-16.05|-15.998|-15.991196|0.002|-9.58|published|
|M27|噪声/noise|0|-36.22|-36.88|-16.67|linear|-15.33|-16.001|-15.995579|-0.001|-1.74|published|
|M28|合成语音/speech|0|-16.45|-16.4|-15.95|linear|-16.05|-16.001|-15.995571|-0.001|-1.66|published|
|M29|原创音乐/original music|0|-28.33|-28.27|-15.94|linear|-16.05|-16|-15.994606|0|-5.9|published|
|M30|混合/mix|0|-19.36|-19.36|-16.01|dynamic|-16.44|-15.982|-15.977268|0.018|-1.5|published|
|M31|Mono|0|-23.25|-23.79|-16.59|linear|-15.45|-15.999|-15.997393|0.001|-10.25|published|
|M32|Dual Mono|0|-20.23|-20.79|-16.59|linear|-15.45|-15.998|-15.997093|0.002|-13.26|published|
|M33|Stereo|0|-26.75|-26.75|-15.95|dynamic|-15.95|-15.947||0.053|-15.24|published|
|M34|5.1|0|-21.35|-21.35|-15.95|dynamic|-15.95|-15.955||0.045|-20.6|published|
|M35|44.1 kHz|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.962||0.038|-12.23|published|
|M36|48 kHz|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.962|-15.958748|0.038|-12.23|published|
|M37|44.1 → 48 kHz|0|-21.75|-21.75|-15.95|dynamic|-15.95|-15.962|-15.958702|0.038|-12.23|published|
|M38|AAC|0|-22.3|-20.85|-14.55|linear|-17.4|-15.998|-15.992614|0.002|-8.33|published|
|M39|Opus|0|-22.3|-20.85|-14.55|linear|-17.4|-16.005|-15.999653|-0.005|-8.92|published|
|M39-mp3|MP3|0|-22.3|-20.85|-14.55|linear|-17.81|-16.447|-16.438709|-0.447|-9.44|published|
|M40|多轨/multi|0|-23.25|-23.79|-16.59|linear|-15.45|-15.999|-15.997393|0.001|-10.25|published|
|M40|多轨/multi|1|-21.75|-21.75|-22.95|dynamic|-22.95|-22.962||0.038|-19.23|published|

## X01–X16 反向验证
## X01–X16 Negative controls

每项实际命中，未发布，源、已有目标及其他文件完整，子进程退出，暂存清理。X02、X03 的成品 I 合格，竞争创建目标阻止发布。
All triggered, with no publication, intact sources, existing targets and unrelated files, reaped children and clean staging. X02 and X03 passed I; a competing owner prevented delivery.

|ID|场景 Scenario|预期和实际 Expected and actual|偏差 Error|
|---|---|---|---|
|X01|错误自洽/false pass|verifyLoudness/integrated|1.423|
|X02|参考达标/reference passes|publish/conflict|0.002|
|X03|遍间差异/pass disagreement|publish/conflict|0.002|
|X04|过响/high|verifyLoudness/integrated|1.423|
|X05|过低/low|verifyLoudness/integrated|-1.998|
|X06|退出/exit|verifyLoudness/process||
|X07|截断/truncation|verifyLoudness/reference_length||
|X08-NaN|非有限/nonfinite|verifyLoudness/reference_data||
|X08-Inf|非有限/nonfinite|verifyLoudness/reference_data||
|X09|缓存/cache|verifyLoudness/reference_data||
|X10|错轨/stream|verifyLoudness/reference_input||
|X11|路径/path|verifyLoudness/reference_input||
|X12|替换/replace|verifyLoudness/identity||
|X13|超时/timeout|verifyLoudness/timeout||
|X14|多轨/multi|verifyLoudness/integrated|-1.962|
|X15|超峰/peak|verifyLoudness/true_peak|0.311|
|X16|舍入/rounding|verifyLoudness/integrated_boundary|0.495|

## 二审 A01–A80
## Second review A01–A80

两套独立执行，含 A69、A70。每轨为权威 I / 偏差 / TP 余量；旧超差列为上轮两套一位摘要，按相同流号关联。原异常逐项纠偏后均达标。
Both builds ran independently including A69 and A70. Each track shows authoritative I / deviation / TP margin. Prior exceptions show each build’s former one-decimal summary matched by stream. All former exceptions qualified after correction.

|ID|流 Stream|默认 Default|full|旧超差 Prior default/full|结论 Default/full|
|---|---|---|---|---|---|
|A01|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A02|0|-15.947/0.053/13.74|-15.947/0.053/13.74||published|
|A03|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A04|0|-16.003/-0.003/8.64|-16.003/-0.003/8.64|-16.6/-16.6|published|
|A05|0|-16.448/-0.448/9.09|-16.448/-0.448/9.09|-17.0/-17.0|published|
|A06|0|-16.002/-0.002/8.7|-16.002/-0.002/8.7|-16.6/-16.6|published|
|A07|0||-15.935/0.065/8.42||missing_encoder/published|
|A08|0|-16.001/-0.001/0.16|-16.001/-0.001/0.16||published|
|A09|0|-16/0/4.4|-16/0/4.4||published|
|A10|0|-15.982/0.018/0|-15.982/0.018/0||published|
|A11|0||||skipped_silence|
|A12|0||||unmeasurable|
|A13|0||||unmeasurable|
|A14|0|-16.006/-0.006/10.74|-16.006/-0.006/10.74||published|
|A15|0|-16.005/-0.005/10.74|-16.005/-0.005/10.74||published|
|A16|0|-15.999/0.001/10.43|-15.999/0.001/10.43||published|
|A17|0||||unmeasurable|
|A18|0||||short|
|A19|0||||short|
|A20|0|-16.02/-0.02/10.82|-16.02/-0.02/10.82||published|
|A21|0|-16.001/-0.001/8.76|-16.001/-0.001/8.76||published|
|A22|0|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A23|0|-16.004/-0.004/10.8|-16.004/-0.004/10.8||published|
|A24|0||||gain|
|A25|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A26|0|-15.989/0.011/0.01|-15.989/0.011/0.01||published|
|A27|0|-15.635/0.365/10.17|-15.635/0.365/10.17||published|
|A28|0|-15.98/0.02/7.92|-15.98/0.02/7.92||published|
|A29|0||||mode|
|A30|0|-15.989/0.011/0.01|-15.989/0.011/0.01||published|
|A31|0|-15.998/0.002/10.79|-15.998/0.002/10.79||published|
|A32|0|-15.989/0.011/0.01|-15.989/0.011/0.01||published|
|A33|0||||measured_range|
|A34|0|-15.99/0.01/-0.03|-15.99/0.01/-0.03||true_peak|
|A35|0|-15.977/0.023/0.08|-15.977/0.023/0.08||published|
|A36|0|-16.435/-0.435/0.43|-16.435/-0.435/0.43||published|
|A37|0|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A38|0|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A39|0|-15.982/0.018/10.73|-15.982/0.018/10.73||published|
|A40|0|-15.998/0.002/8.75|-15.998/0.002/8.75|-16.6/-16.6|published|
|A41|0|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A42|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A43|0|-15.998/0.002/11.76|-15.998/0.002/11.76|-16.6/-16.6|published|
|A44|0|-15.999/0.001/11.76|-15.999/0.001/11.76|-16.6/-16.6|published|
|A45|0|-15.955/0.045/19.1|-15.955/0.045/19.1||published|
|A46|0|-15.955/0.045/19.1|-15.955/0.045/19.1||published|
|A47|0||||unmeasurable|
|A48|0|-15.96/0.04/10.87|-15.96/0.04/10.87||published|
|A49|0|-15.947/0.053/13.74|-15.947/0.053/13.74||published|
|A50|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A50|1|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A51|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A51|1|-22.947/0.053/20.74|-22.947/0.053/20.74||published|
|A51|2|-23.955/0.045/27.1|-23.955/0.045/27.1||published|
|A52|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A53|1|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A54|0||||skipped_silence|
|A54|1||||skipped_silence|
|A55|0||||unmeasurable|
|A55|1||||unmeasurable|
|A56|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A56|1|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A57|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A57|1|-15.947/0.053/13.74|-15.947/0.053/13.74||published|
|A57|2|-15.955/0.045/19.1|-15.955/0.045/19.1||published|
|A58|1|-16.001/-0.001/8.68|-16.001/-0.001/8.68|-16.6/-16.6|published|
|A59|1|-16/0/8.67|-16/0/8.67|-16.6/-16.6|published|
|A60|1|-16.001/-0.001/8.68|-16.001/-0.001/8.68|-16.6/-16.6|published|
|A61|1|-16.001/-0.001/8.68|-16.001/-0.001/8.68|-16.6/-16.6|published|
|A62|1|-16.001/-0.001/8.67|-16.001/-0.001/8.67|-16.6/-16.6|published|
|A63|1|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A64|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A64|1|-15.962/0.038/10.73|-15.962/0.038/10.73||published|
|A65|1|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A66|1|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A67|1|-16.001/-0.001/8.68|-16.001/-0.001/8.68|-16.6/-16.6|published|
|A68|1|-16.001/-0.001/8.68|-16.001/-0.001/8.68|-16.6/-16.6|published|
|A69|1|-15.995/0.005/0.15|-15.995/0.005/0.15||published|
|A70|1|-16/0/0.08|-16/0/0.08||published|
|A71|0|-16.001/-0.001/8.76|-16.001/-0.001/8.76||published|
|A72|0|-15.999/0.001/8.75|-15.999/0.001/8.75|-16.6/-16.6|published|
|A73|0|-22.999/0.001/16.25|-22.999/0.001/16.25|-23.6/-23.6|published|
|A74|0|-13.999/0.001/6.25|-13.999/0.001/6.25|-14.6/-14.6|published|
|A75|0|-23.999/0.001/16.25|-23.999/0.001/16.25|-24.6/-24.6|published|
|A76|||||process|
|A77|||||process|
|A78|||||no_audio|
|A79|||||invalid|
|A80|0||||missing_loudnorm|
