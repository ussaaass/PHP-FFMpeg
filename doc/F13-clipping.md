# F13 精确裁剪指南
# F13 accurate clipping guide

使用 PHP 8.0+、64 位 POSIX、可信本地普通文件、可创建硬链接的目标目录、可信 FFmpeg 与 FFprobe。安装项目依赖后执行[示例](../examples/accurate-clipping.php)，素材见[实验步骤](evidence/F13.md)。
Requires PHP 8.0+, 64-bit POSIX, trusted local regular files, a destination directory supporting hard links and trusted FFmpeg and FFprobe. Install project dependencies and run the [examples](../examples/accurate-clipping.php) with the [generated fixtures](evidence/F13.md).

旧 `Clip` 已含区间，禁止嵌套精剪。用 `$clip->getVideo()->clipAccurately(...)` 明确从原片选择。
Legacy `Clip` already holds a range and rejects nested accurate cuts. Use `$clip->getVideo()->clipAccurately(...)` to select explicitly from the original.

```php
use FFMpeg\Clipping\{AccurateClipper, Interval, ClipException};
use FFMpeg\FFMpeg;

$range = Interval::microseconds(1073000, 3073000);
$video = FFMpeg::create()->open('base.mkv');
$result = $video->clipAccurately($range, 'clip.mkv', AccurateClipper::AUTO);
try {
    $service = new AccurateClipper('ffmpeg', 'ffprobe', 60);
    $copy = $service->clip('base.mkv', 'aligned.mkv', Interval::duration(1, 3, 1),
        AccurateClipper::COPY_ONLY, static fn(string $stage): bool => true);
    echo json_encode($copy, JSON_THROW_ON_ERROR);
} catch (ClipException $failure) {
    $reason = $failure->report()['reason'];
}
```

`Interval::ticks(S,E,hz)` 的整数频率为 1 至 10⁹，`duration(S,length,hz)` 先检查加法。`milliseconds` 与 `microseconds` 的第二参数为排他终点，省略或传 `null` 到视频 EOF。非法标量、非正长度和算术越界抛出 `InvalidArgumentException` 或 `OverflowException`。执行期失败抛出 `ClipException`，阶段回调返回 `false` 取消；同步回调须自行及时返回。
`Interval::ticks(S,E,hz)` accepts integer frequencies from 1 through 10⁹. `duration(S,length,hz)` checks addition. The second argument of `milliseconds` and `microseconds` is exclusive; omit it or pass `null` for video EOF. Invalid scalars, nonpositive lengths or overflow raise `InvalidArgumentException` or `OverflowException`. Execution failures throw `ClipException`. Return `false` from a stage callback to cancel. Synchronous callbacks must return promptly.

以首个显示 PTS 为零，选择 S ≤ PTS < E 的完整帧。EOF 为末帧时间加末帧时长。每音轨以首个解码帧 PTS 为采样原点 A，选取 `[ceil((S-A)R),ceil((E-A)R))` 与有效范围的交集，R 为每秒采样数，时间单位秒。音频可提前结束或延后开始，空交集拒绝。共同减 S 后视频及音频起点量化误差各至多 0.5 ms，采样和帧计数必须完全一致。
Zero is the first displayed PTS. Keep whole frames with S ≤ PTS < E. EOF adds the final frame duration to its PTS. Intersect `[ceil((S-A)R),ceil((E-A)R))` with available samples per track, where A is the first decoded audio PTS in seconds and R its rate. Audio may end early or begin late. Reject empty intersections. After subtracting S, video and first audio timestamps each tolerate 0.5 ms quantization. Counts must match exactly.

整条音轨的 PTS 必须严格递增且与一个连续时钟相容。`minResidual` 和 `maxResidual` 除以采样率得到毫秒，`clockSpanMs` 必须严格小于 1。48 kHz 每包 960 采样必须精确相隔 20 ms；44.1 kHz 每包 1024 采样允许正常舍入。即使间断在选段外，也会在 `scan` 或 `verify` 以 `audio_clock` 终止，`clockFailure` 指出首个冲突；不会修补、回退或发布。量化前的真实相位不可恢复。见[时钟实测](evidence/F13-clock.md)。
PTS must increase strictly and admit a continuous clock over the entire track. Divide `minResidual` and `maxResidual` by sample rate for milliseconds; `clockSpanMs` must be strictly below 1. At 48 kHz, 960 samples require exactly 20 ms; 1024 samples at 44.1 kHz allow normal rounding. Even discontinuities outside the cut fail at `scan` or `verify` with `audio_clock` and the first conflict in `clockFailure`. No repair, retry or publication follows. The original sub-tick phase cannot be recovered. See [clock measurements](evidence/F13-clock.md).

| 项目 / Item | 限制 / Limits |
|---|---|
| 输入 / Input | `.mkv`, 1/1000, nonnegative PTS ≤ 2147483647, video first, progressive H.264 yuv420p, even dimensions |
| 音轨 / Audio | 0–2 FLAC or PCM S16LE, mono/stereo, 44100/48000 Hz, no priming or pre-roll |
| 保留 / Preserve | order, language, title, default/forced, dimensions, SAR, primaries, transfer, matrix, range (unspecified treated as TV) |
| 拒绝 / Reject | chapters, attachments, cover, additional video, subtitles, rotation, stream side data, unsupported dispositions, queued filters, remote URLs |
| 复制 / COPY_ONLY | matching whole packets, contiguous decode order, AVC IDR start, aligned end or EOF, identical decoded pixels, PCM and ordered payload/PTS/duration digests |
| 转码 / REENCODE | original decode, trim by frame and sample, passthrough timestamps, FFV1 + PCM S16LE in `.mkv` |

若裁剪后首个音频片段不足 1 ms，仅该轨重编码时额外要求 `asetnsamples`，按 1024 采样重新分包且禁用补零，避免两个包量化到同一毫秒。
If the initial trimmed audio fragment is shorter than 1 ms, transcoding that track also requires `asetnsamples`. Regroup into 1024-sample packets without padding to avoid two timestamps rounding to the same millisecond.

`AUTO` 预检不满足复制条件时直接重编码。复制成品仅在 `endpoint`、`payload`、`content` 时可再从原片编码一次。时钟、进程、诊断、身份、目标冲突、超时与回调失败终止。复制验证仍须完整解码并导出原始字节。9.1 使用 `fps_mode`，旧版使用 `vsync 0`。不保留全局标签，不提供 MP4、AAC、Opus、硬件、拼接或 HLS 支持。
`AUTO` goes straight to transcoding when copy preflight declines. Only `endpoint`, `payload` and `content` allow one new encode from the original after a copy attempt. Clock, process, diagnostics, identity, target conflicts, timeouts and callback failures stop processing. Copy verification still decodes fully and exports raw bytes. Version 9.1 uses `fps_mode`, older releases use `vsync 0`. Global tags are dropped. MP4, AAC, Opus, hardware, concatenation and HLS are outside this API.

报告中 `expected` 为源选段，`attempts[].actual` 为候选全轨，`from/until` 是零基半开索引。`seconds` 分阶段累计，`digestSeconds` 与其重叠。`published` 与 `verified` 只在最终回调、身份及 SHA-256 复核和不覆盖发布后置真。报告可能带媒体标题，按业务敏感数据处理。不要使用不可信目录或允许其他程序改写源片；撤销父目录写权限可能遗留空目录。此验证不提供任意媒体的身份认证。
`expected` describes the source selection; `attempts[].actual` covers each entire candidate. `from/until` are zero-based half-open indices. `seconds` accumulates by stage and includes `digestSeconds`. `published` and `verified` become true only after final callback, identity and SHA-256 checks and no-clobber publication. Reports may contain media titles; handle as sensitive data. Use trusted directories and immutable inputs. Revoked parent write permission can leave an empty directory. Verification does not authenticate arbitrary media.
