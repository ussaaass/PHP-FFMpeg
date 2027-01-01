# F12 本地两遍响度标准化
# F12 local two-pass loudness normalization

需要 PHP 8.0 以上、64 位 POSIX、可信 FFmpeg 和 FFprobe、稳定的自包含本地文件以及支持硬链接的目标目录。源文件只能有一个链接，目标必须不存在。不要把不可信播放列表交给本接口。
Requires PHP 8.0+, 64-bit POSIX, trusted FFmpeg and FFprobe, stable self-contained local files and hard links in the destination directory. Input must have one link; output must be new. Do not pass untrusted playlists.

## 调用与结果
## Calls and results

音频和视频都读取原文件。已排队的滤镜不参与，普通 save 和 HLS 增益保持原行为。测量不写文件；标准化重新分析，不接受外部测量。默认处理全部音轨，数组键是 FFprobe 全局流索引，例如视频占 0 时第一条音轨可能是 1。
Audio and video read the original file. Queued filters do not apply; regular save and HLS gain retain existing behavior. Measurement writes nothing. Normalization analyzes again and accepts no imported readings. All audio tracks are selected by default. Array keys are global FFprobe stream indices: the first audio may be 1 when video is 0.

```php
use FFMpeg\FFMpeg;
use FFMpeg\Loudness\{LoudnessException, LoudnessNormalizer, LoudnessPolicy};

$audio = FFMpeg::create()->open('step.wav');
$analysis = $audio->measureLoudness();
$input = $analysis->inputMeasurement()->integratedLufs();
$policy = LoudnessPolicy::create(integrated: -23, truePeak: -1, range: 7);
try {
    $result = $audio->normalizeLoudness('broadcast.flac', $policy);
    if ($result->verified()) {
        $actual = $result->outputMeasurement()->integratedLufs();
        $peak = $result->outputMeasurement()->truePeakDbtp();
        $delta = $result->tracks()[0]['integratedDeviation'];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (LoudnessException $e) {
    echo json_encode([$e->stage(), $e->reason(), $e->tracks()], JSON_THROW_ON_ERROR);
}
```

下例假设视频含两条音轨。仅传 `[2 => $second]` 会复制音轨 1。直接服务还支持 `measure($source, $policy, $progress)`。媒体方法沿用驱动二进制及超时，直接服务默认 300 秒，长片按实测调整。
This video example assumes two audio tracks. Passing only `[2 => $second]` copies track 1. The service also provides `measure($source, $policy, $progress)`. Media methods inherit driver binaries and timeout. The service defaults to 300 seconds; size the deadline for long content using local measurements.

```php
$first = LoudnessPolicy::create(encoder: 'aac', kbps: 192);
$second = LoudnessPolicy::create(integrated: -23, encoder: 'aac', kbps: 128);
$service = new LoudnessNormalizer(timeout: 1200);
$result = $service->normalize('two.mp4', 'new.mp4', [1 => $first, 2 => $second],
    static function (array $event) { echo json_encode($event), "\n"; });
```

`measured` 只表示完成测量。综合响度不可测时用 null，另看 `silent` 和 `unmeasurable`。非零不可测整组拒绝；否则任何选中轨数字静音则 `skipped_silence`，不生成目标。仅 `published` 返回 `verified=true`。失败看 `LoudnessException` 的阶段和原因；无效策略抛 `InvalidArgumentException`。
`measured` means analysis finished. An unavailable integrated reading is null; inspect `silent` and `unmeasurable`. A gated nonzero track rejects the set; otherwise any selected digital silence yields `skipped_silence` without output. Only `published` returns `verified=true`. Check the stage and reason on `LoudnessException`; invalid policies throw `InvalidArgumentException`.

`tracks()` 按全局索引返回；JSON schema 1 使用含 `streamIndex` 的列表，独立于 F23。`input` 为第一遍，`filter` 为第二遍，`encoded` 为最终解码测量。未执行的字段缺省。`stageDurations` 单位秒。进度回调提供 stage、streamIndex、totalTracks、stagePercent 和 percent。逐轨阶段按已完成轨数计，其他阶段仅通知开始；发布前整体最多 98%，返回结果确认完成。回调应快速返回，超时在返回后检查。
`tracks()` is keyed by global index. JSON schema 1 uses a list with `streamIndex`, independent of F23. `input` is pass one, `filter` pass two, `encoded` the decoded result. Unexecuted fields are absent. `stageDurations` uses seconds. Progress emits stage, streamIndex, totalTracks, stagePercent and percent. Track stages count completed tracks; other stages signal entry only. Overall progress stops at 98% before publication; use the return value for completion. Keep callbacks brief; deadlines are checked on return.

## 复测和时间轴要求
## Readback and timing requirements

`verified=true` 要求媒体检查、逐轨成品复测和无覆盖发布均成功。需要 `ebur128`、`ametadata` 和 `volume`；缺失或测量失败即拒绝。`inputReference`、`encodedReference` 的 `integrated` 是公开 `integratedLufs()` 的依据。原 `input`、`filter`、`encoded` 保留 loudnorm 原值；Dynamic 可能重复统计尾段。`measurementDisagreement` 为成品 loudnorm I 减权威 I，冲突时以权威 I 为准。TP 仍用成品 `encoded.input_tp`，不加容差。
`verified=true` requires media checks, per-track encoded readback and no-clobber publication. Missing `ebur128`, `ametadata` or `volume`, or a failed reading, blocks delivery. Public `integratedLufs()` uses `integrated` in `inputReference` or `encodedReference`. Raw `input`, `filter` and `encoded` retain loudnorm statistics. Dynamic may count the tail twice. `measurementDisagreement` is encoded loudnorm I minus authoritative I. The latter decides I on conflict. TP still uses `encoded.input_tp` without slack.

`integratedDeviation = encodedReference.integrated − policy.integrated`。每 100 ms 输出三位小数；0.01 LU 直方图及打印舍入预留 0.011 LU。绝对偏差超过容差报 `integrated`，加预留后才超过报 `integrated_boundary`，零容差不能确认。`verificationStatus` 为 `not_run`（未验）、`failed`（测量失败）、`rejected`（未达标）或 `passed`（该轨通过）；只有顶层状态确认发布。每条可测轨额外完整解码输入与成品各一次；特定动态回退最多另做一次原片预演。详见[实验](evidence/F12.md)。
`integratedDeviation = encodedReference.integrated − policy.integrated`. Metadata has three decimals every 100 ms. Reserve 0.011 LU for 0.01 LU histogram bins and print rounding. Absolute error above tolerance gives `integrated`; exceeding it only with the guard gives `integrated_boundary`. Zero tolerance cannot be confirmed. Track `verificationStatus` is `not_run`, `failed`, `rejected` or `passed`; only the top-level result confirms delivery. Each measurable track adds one full input and one output decode, plus at most one source preview for certain dynamic fallbacks. See [trials](evidence/F12.md).

标准化在 `analyze` 及 `integrity` 逐帧检查选中音轨。空档、重叠、回退返回 `discontinuous_audio`；时间基超过 2 ms、时间戳不可用或冲突返回 `unsupported_timeline`。不补静音，不移动空档。即使 LINEAR_ONLY 也拒绝间断。未选轨继续逐包检查。单独 measure 只分析实际解码样本，不为时间轴出具资格。正起点 Matroska 保留时间戳，封装无法表示时可能拒绝。
Normalization checks each selected decoded frame in `analyze` and `integrity`. Gaps, overlaps and regressions raise `discontinuous_audio`; time bases coarser than 2 ms, missing usable timestamps or conflicting clocks raise `unsupported_timeline`. No padding or gap relocation. Even LINEAR_ONLY rejects discontinuities. Copied streams retain packet checks. Standalone measurement analyzes decoded samples without qualifying timing. Positive Matroska origins are retained; incompatible containers may fail.

可用时 `inputTimeline`、`outputTimeline` 记录帧数、采样数、起点、时间基秒数、累计误差跨度及扫描秒数，耗时已包含在对应阶段内。每个选中轨新增两次解码；服务默认仍为 300 秒。一小时素材建议先按 900 至 1200 秒测试，再按声道数、轨数和机器负载留出余量，见[实测](evidence/F12-resources.md)。
When available, `inputTimeline` and `outputTimeline` report frames, sample count, start, tick seconds, cumulative error spread and scan seconds already included in their phases. Two extra decodes per selected track. The service default remains 300 s. Start one-hour trials at 900 to 1200 s, then allow for channel count, tracks and load. See [measurements](evidence/F12-resources.md).

数字静音只接受每个解码采样均为 +0 或 −0，包括混合符号。没有振幅容差。最小非零浮点数仍属于非零；门控后不可测则拒绝。检测出 NaN 或 Inf 时拒绝 `invalid_samples`。部分静音声道、峰值和过零率检查只能发现部分内容错误，无法证明波形或声道语义等价。
Digital silence requires every decoded sample to be +0 or −0, including mixed signs. No amplitude tolerance applies. Even the smallest nonzero float remains nonzero and rejects when gated out. Detected NaN or Inf rejects with `invalid_samples`. Silent-channel, peak and crossing checks catch some content errors but cannot prove waveform or channel equivalence.

## 策略与支持范围
## Policy and support

数值最多两位小数。I 必须低于 TP。默认值适合本组工程实验，具体交付请按接收方要求配置。LRA 控制处理，不要求成品等于目标。增益限制针对目标 I 减原始 I，无法限制动态模式每个时刻的增益。
Use at most two decimal places. I must be below TP. Defaults suit these engineering trials; use the recipient's delivery specification. LRA guides processing without requiring equality. Gain limits target I minus source I and cannot cap instantaneous dynamic gain.

|参数 Parameter|默认 Default|范围 Range|
|---|---|---|
|integrated LUFS|-16|-70…-5|
|truePeak dBTP|-1.5|-9…0|
|range LU|11|1…50|
|tolerance LU|0.5|0…2|
|maxGain dB|24|0…60|
|mode|auto|auto, linear_only, dynamic|
|dualMono|false|仅单声道可开启 / enable for mono only|
|kbps|null|有损编码整数 16…640 / lossy integer 16…640|
|sampleRate Hz|null|8000, 12000, 16000, 22050, 24000, 32000, 44100, 48000, 88200, 96000, 192000|

下表首项是容器默认编码器。每次检查本机滤镜、编码器和封装器；参数组合仍可能被实际编码器拒绝。所选轨必须重编码，未选流复制。PCM 位深由编码器决定，其他格式由编码器协商。无任意参数、布局转换或自动重试。Opus 要求 48000 Hz，其他输入需显式指定。下表实测项均完成分析、编码及复测，具体样本见[矩阵](evidence/F12-matrix.md)。
First encoder per container is the default. Local filters, encoders and muxers are checked each run; encoders can still reject parameter combinations. Selected tracks are encoded and other streams copied. PCM depth follows the encoder; other formats negotiate internally. No arbitrary arguments, layout conversion or automatic retry. Opus requires 48000 Hz; request it explicitly for other rates. Tested entries completed analysis, encoding and readback; see the [matrix](evidence/F12-matrix.md).

|容器 Container|编码器 Encoder|实测 Tested|
|---|---|---|
|WAV|pcm_s16le, pcm_s24le|16/24 bit|
|FLAC|flac|8…192 kHz 指定样本 / selected rates|
|M4A|aac|64/128/192/256 kbps, 5.1 384 kbps|
|MP3|libmp3lame|128/192/320 kbps|
|Opus|libopus|64/96/128/192 kbps, 5.1 384 kbps|
|Ogg|libvorbis, libopus|Vorbis 仅 full / full only|
|MP4|aac|H.264, HEVC|
|MKV|flac, aac, libopus, libvorbis, libmp3lame, pcm_s16le, pcm_s24le|H.264 + FLAC/AAC/Opus|
|WebM|libopus, libvorbis|VP9 + Opus|

未列入实测的组合未获资格。拒绝未知布局、封面、附件、数据流和超过 16 流的输入。单流跨容器允许唯一 default 位变化。保留可表示的用户标签，忽略封装器生成的品牌、版本、编码器、时长及 vendor_id。详细边界见[规格](specs/SDD-20261228-f12-loudness.md)。
Untested combinations remain unqualified. Unknown layouts, covers, attachments, data and more than 16 streams are rejected. A sole stream may change its default flag across containers. Preserve representable user tags except muxer brands, version, encoder, duration and vendor_id. See the [specification](specs/SDD-20261228-f12-loudness.md).

## 可运行示例
## Runnable examples

从仓库根使用 [CLI](../examples/f12.php)，macOS 先生成合成素材。使用新的目录。末尾四项以及 quiet、gain 预期退出 1；silence 不输出文件。peak-failure 的超峰取决于编码器版本。
Run the [CLI](../examples/f12.php) from the repository root with new directories and synthetic fixtures generated on macOS. The last four commands plus quiet and gain expect exit 1; silence writes no media. The peak-failure overshoot depends on encoder version.

```sh
d=$(mktemp -d)
python3 experiments/f12/fixtures.py "$d/in"
php examples/f12.php measure "$d/in/step.wav"
php examples/f12.php all "$d/in/pair.mkv"
php examples/f12.php wav "$d/in/step.wav" "$d/out.wav"
php examples/f12.php flac "$d/in/step.wav" "$d/out.flac"
php examples/f12.php aac "$d/in/step.wav" "$d/out.m4a"
php examples/f12.php video "$d/in/av.mp4" "$d/out.mp4"
php examples/f12.php integrated "$d/in/step.wav" "$d/i.flac"
php examples/f12.php peak "$d/in/step.wav" "$d/tp.flac"
php examples/f12.php range "$d/in/step.wav" "$d/r.flac"
php examples/f12.php linear "$d/in/step.wav" "$d/l.flac"
php examples/f12.php dynamic "$d/in/step.wav" "$d/d.flac"
php examples/f12.php auto "$d/in/hit.wav" "$d/a.flac"
php examples/f12.php silence "$d/in/s100.flac" "$d/s.flac"
php examples/f12.php quiet "$d/in/tiny.wav" "$d/q.flac"
php examples/f12.php gain "$d/in/step.wav" "$d/g.flac"
php examples/f12.php rate "$d/in/step.wav" "$d/rate.flac"
php examples/f12.php dual "$d/in/step.wav" "$d/dual.flac"
php examples/f12.php select "$d/in/pair.mkv" "$d/one.mkv" 1
php examples/f12.php multi "$d/in/pair.mkv" "$d/both.mkv"
php examples/f12.php report "$d/in/step.wav" "$d/report.flac"
php examples/f12.php miss "$d/in/step.wav" "$d/miss.flac"
php examples/f12.php peak-failure "$d/in/hit.wav" "$d/peak.m4a"
php examples/f12.php conflict "$d/in/step.wav" "$d/out.flac"
php examples/f12.php timeout "$d/in/step.wav" "$d/time.flac"
```

标准化会改变采样，动态处理会改变动态范围，有损重编码可能损伤音质并产生新峰值。响度一致不保证听感相同或绝无削波。静音和短片可能不可测。无法恢复已有削波，也不提供降噪、对白增强、通用压缩器或母带制作。
Normalization changes samples, dynamic processing can alter range, and lossy re-encoding may degrade quality or create new peaks. Matching loudness guarantees neither identical perception nor freedom from clipping. Silence and short content can be unmeasurable. This cannot repair clipping or provide denoising, dialogue enhancement, general compression or mastering.
