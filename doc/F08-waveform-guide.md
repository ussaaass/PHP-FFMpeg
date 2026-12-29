# F08 音频波形峰值使用指南
# F08 Waveform Peaks usage guide

`waveform()` 生成 PNG；`waveformPeaks()` 对原始音轨返回分声道峰值。峰值表示区间振幅，不是响度、RMS 或 True Peak。反相信号在混音后可能抵消，但 F08 保留两个声道的数据。
`waveform()` renders a PNG; `waveformPeaks()` returns per-channel peaks from the source track. Peaks describe amplitude over an interval, not loudness, RMS or true peak. Antiphase signals can cancel in a mix, but F08 keeps both channels.

```php
require 'vendor/autoload.php';

use FFMpeg\FFMpeg;
use FFMpeg\Waveform\PeakOptions;
use FFMpeg\Waveform\PeakWindow;

$audio = FFMpeg::create()->open('audio.wav');
$peaks = $audio->waveformPeaks(PeakOptions::perSecond(29));
$summary = $peaks->consume(static function (PeakWindow $window): void {
    printf("%d: %.6f–%.6f s %s\n", $window->index(), $window->startSeconds(),
        $window->endSeconds(), json_encode([$window->min(), $window->max()], JSON_THROW_ON_ERROR));
});
```

对视频同样调用 `waveformPeaks(PeakOptions::frames(2048, streamIndex: 2))`。编号是 FFprobe 的全局流索引，未指定时选择第一个音轨。选中的流不必是容器默认音轨。
On a video, call `waveformPeaks(PeakOptions::frames(2048, streamIndex: 2))` in the same way. The index is FFprobe's global stream index. Omit it to select the first audio stream, which need not be the container default.

下面的 CLI 在已有文件上分别运行单声道、立体声、视频选轨、非整数时间分辨率、长音频 NDJSON、小文件 JSON 和提前停止。诊断写 stderr，失败返回非零。
The CLI below uses your files for mono, stereo, video track selection, fractional resolution, long-audio NDJSON, small-file JSON and early exit. Errors go to stderr and return a nonzero exit code.

```sh
php examples/f08.php collect mono.wav
php examples/f08.php collect stereo.wav 29
php examples/f08.php stream video.mkv 59 2
php examples/f08.php stream long.flac 100
php examples/f08.php first long.flac 1000
```

`metadata()` 提供 schema、采样率、声道数、已知布局、声道索引及可确认的名称、音轨索引、分辨率、幅度和时间单位。`PeakWindow` 提供 index、startFrame、frameCount、startSeconds、endSeconds 和按声道排序的 min/max。`collect()` 返回 `metadata`、`windows` 和 `summary`，可直接用 `json_encode(..., JSON_THROW_ON_ERROR)`。
`metadata()` provides schema, sample rate, channel count, known layout, channel indices and available names, stream index, resolution, amplitude representation and time unit. `PeakWindow` provides index, startFrame, frameCount, startSeconds, endSeconds and channel-ordered min/max. `collect()` returns `metadata`, `windows` and `summary` for `json_encode(..., JSON_THROW_ON_ERROR)`.

44.1 kHz、每秒 29 窗时，边界用 `floor(k * 44100 / 29)`；第 29 窗的起始帧恰好是 44100。时间零点是实际解码结果的首帧。尾窗保留原帧数，不补零。FFmpeg 会按解码器规则处理编码延迟和填充；不依据文件时长推断帧数，不消除容器偏移或拼接时间戳间隙。有损音频应与同一解码输出比较，不能与编码前的波形逐点相等。
At 44.1 kHz and 29 windows per second, boundaries are `floor(k * 44100 / 29)`; window 29 starts at frame 44100. Time zero is the first decoded frame. The final window keeps its real frame count without padding. FFmpeg follows decoder delay and padding rules; there is no duration-based frame estimation, container offset correction or timestamp gap insertion. Compare lossy material against decoded audio rather than requiring exact agreement with the pre-encode signal.

样本用 FFmpeg 的满幅单位表示：有符号整数负满幅为 -1，正满幅略低于 +1；有限浮点样本可超出此范围。只发出信号的 min/max，无自动响度增益。对未知布局使用 `channels[].index`，所有数组保持解码顺序。标准布局名由 FFprobe 提供，常用原生布局另附已知声道位置；不猜测缺失的名称。
Samples use FFmpeg full-scale units: signed integer negative full scale is -1, positive full scale is just below +1, and finite floating samples can exceed that range. Only signal min/max are emitted; no automatic loudness gain is applied. Use `channels[].index` when layout is unknown; arrays keep decode order. FFprobe supplies standard layout names, and common native layouts include known channel positions. Missing labels are never guessed.

长文件用 `WaveformPeaks::open()` 加 `consume()` 或 `windows()`。流式内存与单块 PCM 和声道数有关；`collect()` 的内存则随窗口数增长。流自然耗尽后的摘要包含 `complete: true` 和实际 `frames`、`windows`、`pcmBytes`。回调返回 `false` 时 `consume()` 返回 `null`；回调异常或解码异常抛给调用方。低层 Generator 碰到 `break` 后若仍保留引用，必须释放该引用；需要确定性清理时用 `consume()`。每次 `windows()` 调用独立解码，不能重绕已启动的 Generator。请保持源文件在探测及各次解码期间不变。
For long files use `WaveformPeaks::open()` with `consume()` or `windows()`. Streaming memory depends on the PCM read chunk and channels; `collect()` memory grows with window count. A fully exhausted stream produces `complete: true` with actual `frames`, `windows` and `pcmBytes`. `consume()` returns `null` when a callback returns `false`; callback and decode failures propagate. When breaking out of a low-level Generator loop, release any retained references; use `consume()` for deterministic cleanup. Each `windows()` call decodes independently, and a started Generator cannot be rewound. Keep the input unchanged during probing and decoding.

如自定义 FFmpeg 可执行文件的包装脚本，脚本需用 `exec` 将自身替换为 FFmpeg，以便退出时回收直接子进程。
If using a custom FFmpeg wrapper script, have it replace itself with FFmpeg via `exec` so cleanup can reap the direct child.

首版仅支持 64 位 POSIX、本地媒体和解码期间参数固定的音轨，最多 64 声道；远端、Windows 流式管道、修改源文件和动态几何参数不在保证范围内。Driver 默认 300 秒，当其时限无效或为零时仍应用 300 秒；可显式传 `timeoutSeconds`。参见[规格](specs/SDD-20261227-f08-waveform-peaks.md)、[实测](evidence/F08.md)和[性能表](evidence/F08-performance.md)。
The first version supports 64-bit POSIX, local media and fixed audio geometry, up to 64 channels. Remote inputs, Windows pipes, source changes and dynamic geometry are outside the contract. The Driver defaults to 300 seconds; zero or invalid limits also use 300 seconds. Override with `timeoutSeconds`. See the [specification](specs/SDD-20261227-f08-waveform-peaks.md), [trial results](evidence/F08.md) and [performance table](evidence/F08-performance.md).
