# 音频指纹候选 / Audio fingerprint candidates

**显式实验 / Experimental, opt-in** · [完整 PHP 示例 / PHP CLI](../examples/audio-fingerprint.php) · [跨集候选 / Episode suggestions](episode-audio.md) · [部署、许可及回退 / Deployment, licensing and rollback](releases/v2.4.0.md)

仅显式调用，适用于可信本地短音轨。返回人工复核线索。不同画面使用同一配乐时可以命中 `whole`，同一画面的不同配音可以返回 `none`。禁止据此断言影片相同、自动删改资源、拒绝上传或进行授权与完整性判断。

Opt in for trusted local short tracks. A hit is evidence for human review. Different videos with one soundtrack can match as `whole`; alternate dubs of identical footage can return `none`. Never use this for movie identity, deletion, merging, replacement, upload rejection, authorization or integrity checks.

## 安装 / Setup

普通转码无需安装这些新增工具。生成端从可信来源取得 [FFmpeg 和 FFprobe](https://ffmpeg.org/download.html) 及下列 fpcalc，核对对应架构和校验和，将可执行文件放入受控 PATH。复比端从本包根目录按下方命令构建匹配器，锁定 rusty-chromaprint 0.3.0；已有完整 Cargo 缓存时可加 `--offline`。应用使用自己的 Composer 自动加载器。下列 CLI 命令从已安装依赖的源码根目录执行，示例 movie.mkv 必须符合短轨限制。

Ordinary transcoding needs no new tools. For generation, obtain [FFmpeg and FFprobe](https://ffmpeg.org/download.html) and fpcalc below from trusted sources, verify architecture and checksums, and put executables on a controlled PATH. For comparison, build the helper from the package root as shown below with rusty-chromaprint locked to 0.3.0. Add `--offline` with a populated Cargo cache. Applications use their own Composer autoloader. Run CLI examples from a checkout with dependencies installed. The example movie.mkv must meet short-track limits.

64 位 PHP 8.0+，原 Composer 依赖不变。生成时需要 FFmpeg、FFprobe 和 [fpcalc 1.6.2](https://github.com/acoustid/chromaprint/releases/tag/v1.6.2)，无需 FFmpeg chromaprint muxer。复比时只需下方独立匹配程序；应用服务器不需要 Rust 编译器。构建机使用 Cargo 锁文件。仅实测 macOS arm64、PHP 8.5.13、FFmpeg/FFprobe 9.1、Rust 1.90.0。按目标平台构建与审核许可，未验证其他组合。

Use 64-bit PHP 8.0+ with the existing Composer dependencies. Generation needs FFmpeg, FFprobe and fpcalc 1.6.2, without the optional FFmpeg Chromaprint muxer. Comparison needs only the local helper below. Build it for the target platform with Cargo; deploy just the executable to the application host. Tested together on macOS arm64, PHP 8.5.13, FFmpeg/FFprobe 9.1 and Rust 1.90.0. Other builds are unverified.

```sh
cargo build --release --locked --manifest-path tools/audio-match/Cargo.toml --target-dir /path/to/build
export AUDIO_MATCH=/path/to/build/release/ffmpeg-audio-match
export FPCALC=/path/to/fpcalc
php examples/audio-fingerprint.php generate movie.mkv 1 > track.json
php examples/audio-fingerprint.php generate excerpt.wav 0 > excerpt.json
php examples/audio-fingerprint.php generate movie.mkv 1 121 20 > window.json
php examples/audio-fingerprint.php search track.json excerpt.json window.json
```

`FPCALC`、`AUDIO_MATCH` 仅供示例读取。应用可直接传绝对路径，默认按 PATH 查找。部署前请核对 [Chromaprint LGPL 2.1 说明](https://github.com/acoustid/chromaprint/blob/v1.6.2/LICENSE.md)、所用 FFT 与 FFmpeg 构建及 [rusty-chromaprint](https://docs.rs/rusty-chromaprint/0.3.0/rusty_chromaprint/fn.match_fingerprints.html) 0.3.0（crate 声明 MIT）和传递依赖。工具由部署方提供，不自动下载或联网查询。

The example reads `FPCALC` and `AUDIO_MATCH`. Constructors accept trusted absolute paths or default to PATH. Review distribution terms for Chromaprint (overall LGPL 2.1; FFTW3 builds may be GPL), FFmpeg, the Rust crate (declared MIT) and its dependencies. Executables are operator supplied. No model, online lookup or media upload is used.

## PHP

```php
<?php
declare(strict_types=1);
require 'vendor/autoload.php';
use FFMpeg\AudioFingerprint\{Fingerprint, Generator, Matcher};

try {
    $generator = new Generator('/opt/bin/fpcalc', '/opt/bin/ffmpeg', '/opt/bin/ffprobe');
    $cancelled = static fn(): bool => is_file('cancel.flag');
    $query = $generator->generate(realpath('movie.mkv'), 1, 0, null, 30, $cancelled);
    $candidate = $generator->generate(realpath('excerpt.wav'), 0);
    foreach (['query'=>$query, 'candidate'=>$candidate] as $id=>$value) {
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        if (file_put_contents($id.'.json', $json, LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('Storage error');
        }
    }
    $a = Fingerprint::fromJson(file_get_contents('query.json'));
    $b = Fingerprint::fromJson(file_get_contents('candidate.json'));
    $matcher = new Matcher('/opt/bin/ffmpeg-audio-match');
    print_r($matcher->compare($a, $b, 10, $cancelled));
    print_r($matcher->search($a, ['excerpt'=>$b], 1, 30, $cancelled));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
```

## 长媒体指定窗口 / Explicit windows on long media

实测为 1800 秒、79,693,384 字节、双轨 11025 Hz MOV PCM。8 GiB 和 4 小时仅为拒绝上限。长度 L 秒的管道至多 L+4 秒，退出后核对解码至多 L+8 秒，诊断上限 1 MiB。一次 30 秒中窗实际解码 32.229 秒，总耗时约 837 ms，其中两遍完整源摘要约 653 ms。为每个并发任务预留磁盘带宽并单独限制子进程。

Tested on a 1,800 s, 79,693,384-byte dual-track 11025 Hz MOV PCM fixture. 8 GiB and four hours are rejection limits only. A window of L seconds allows up to L+4 seconds in the pipe, checks decoded duration against L+8 after exit and caps diagnostics at 1 MiB. One 30 s middle window decoded 32.229 s and took about 837 ms, including 653 ms for two full source hashes. Budget disk bandwidth per concurrent job and limit child resources separately.

`Generator::window` 单独启用。必须明确指定音轨序号、起点和长度（整数秒）。下面的 CLI 示例使用上一节配置的两个工具；`search` 从已存 JSON 恢复，无需原片。

Use `Generator::window` explicitly with a zero-based audio ordinal, integer start and length in seconds. With the tools configured above, `search` restores both JSON files without the media.

```sh
php examples/audio-fingerprint.php window movie.mov 0 0 180 > head.json
php examples/audio-fingerprint.php window movie.mov 0 7020 180 > tail.json
php examples/audio-fingerprint.php search head.json tail.json
```

```php
<?php
declare(strict_types=1);
require 'vendor/autoload.php';
use FFMpeg\AudioFingerprint\{Fingerprint, Generator, Matcher};
try {
    $path = realpath('movie.mov');
    if (!$path) throw new RuntimeException('Missing movie');
    $generator = new Generator(getenv('FPCALC') ?: 'fpcalc');
    $stop = static fn(): bool => is_file('cancel.flag');
    foreach (['head'=>0, 'tail'=>7020] as $id=>$start) {
        $fp = $generator->window($path, 0, $start, 180, 60, $stop, $cost);
        $json = json_encode($fp, JSON_THROW_ON_ERROR);
        if (file_put_contents($id.'.json', $json, LOCK_EX) !== strlen($json)) throw new RuntimeException('Storage');
        print_r($cost);
    }
    $a = Fingerprint::fromJson(file_get_contents('head.json'));
    $b = Fingerprint::fromJson(file_get_contents('tail.json'));
    print_r((new Matcher(getenv('AUDIO_MATCH') ?: 'ffmpeg-audio-match'))->compare($a, $b));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
```

仅可信、不可变、可定位的本地文件，至多 8 GiB，容器和音轨均至多 4 小时，窗口 10–300 秒。要求容器和音轨从零开始，连续时间戳、音轨时间基 1/sourceRate、有 duration_ts，8–96 kHz、1–8 声道。实测 FFmpeg/FFprobe 9.1 MOV PCM；不保证其他封装、压缩延迟、编辑列表或时间戳异常可用。无法核实帧时间、解码统计或完整覆盖即抛异常。每次两遍源文件 SHA-256，期间检查文件元数据。默认总超时 60 秒，最高 120 秒；建议独立 PHP CLI `-d memory_limit=96M`，另设子进程限制。

Only trusted, immutable, seekable local files up to 8 GiB. Container and track are limited to four hours, windows to 10–300 seconds. Both origins must be zero. Require continuous timestamps, time base 1/sourceRate, duration_ts, 8–96 kHz and 1–8 channels. Tested on FFmpeg/FFprobe 9.1 MOV PCM only. Other formats, codec delay, edits and broken timestamps are unverified. Missing frame timing, decoder statistics or coverage throws. Each call hashes the source twice with metadata checks between reads. Default timeout 60 seconds, maximum 120. Use a dedicated PHP worker with `-d memory_limit=96M` and separate child limits.

`timeline.version=1` 扩展原 JSON；旧 JSON 继续使用原限制。容器起点和 `originUs` 均为零，`containerUs` 是容器时长（微秒），`durationTicks/sourceRate` 为音轨秒数。`requested`、`pipe`、实际 `[start,end)`、`unanalysed` 和匹配 `ranges` 均使用相对音轨起点的 11025 Hz 半开采样区间。`pipe` 包含预读，只有实际窗口的 `samples` 个采样送入 fpcalc，覆盖秒数为 `samples/11025`。`pcmSha256` 仅供核对选段。第七参数按引用返回耗时（纳秒）、原采样率下解码数、管道范围和字节数。双方都是显式窗口时，匹配偏移仍是右侧音轨绝对位置减左侧；任何窗口均不能给出 whole。

`timeline.version=1` extends the same fingerprint profile. Legacy JSON retains its original bounds. Container start and `originUs` are zero. `containerUs` is duration in microseconds; `durationTicks/sourceRate` is track duration in seconds. `requested`, `pipe`, actual `[start,end)`, `unanalysed` and feature `ranges` are half-open sample intervals relative to the track at 11025 Hz. `pipe` includes preroll; only `samples` selected samples go to fpcalc, covering `samples/11025` seconds. `pcmSha256` checks the selected PCM. Optional seventh argument by reference reports nanoseconds, native decoded samples, pipe range and bytes. Offset uses absolute right minus left track positions, including for two windows. Windows never qualify as whole.

## 短音轨 generate 与通用格式 / Short-track generate and shared format

只处理可信、不可变、规范绝对路径、至多 64 MiB、10–300 秒的连续音轨。实验覆盖 WAV、MP3、M4A 和 MKV。`track` 是从零计的音轨序号，`stream` 是实际容器流号。要求轨道时长可读，起点在 0–100 ms（缺省按 0）。不支持非连续 PTS 或需映射到复杂视频编辑时间轴的输入。`generate` 第三、四参数为整数秒起点及长度，默认从 0 读至结束。任何显式长度或非零起点均标记 `window=true`，窗口外未分析，不能报告整段相似。无稀疏采样。

Use canonical absolute paths to trusted immutable files up to 64 MiB, with continuous 10–300 s audio and a known duration. Tested WAV, MP3, M4A and MKV. `track` is a zero-based audio ordinal; `stream` is the actual container index. The source start must be 0–100 ms (missing defaults to zero). Discontinuous timestamps and complex video edits are unsupported. Start and optional length are integer seconds relative to the first decoded audio sample. Default: decode from zero to EOF. An explicit length or positive start sets `window=true`; outside audio remains unanalyzed and cannot support a whole-track hit.

JSON 上限 32768 字节，仅从可信存储加载。`profile` 固定版本、算法 2 及单声道 11025 Hz S16LE；`tools` 为 fpcalc 和 FFmpeg 可执行文件 SHA-256 顺序拼接，复比要求相同。`originUs` 记录源起点微秒；`declared` 是声明长度换算的采样数，实际分析区间为 `[start,end)`，时长 `(end-start)/11025` 秒。全轨允许 1103 个采样的封装时长差。`items` 是原始 uint32 数组；`-length 0` 解除默认两分钟限制。按 PCM 字节计数并验证项数，缺项拒绝。无可用证据时不会返回伪造的完整序列。

Use trusted JSON up to 32768 bytes. `profile` pins raw algorithm 2, mono 11025 Hz signed 16-bit PCM. `tools` concatenates fpcalc and FFmpeg executable SHA-256 digests; compare only like environments. `originUs` is the source start in microseconds. `declared` is duration in samples. Actual decoded interval `[start,end)` lasts `(end-start)/11025` seconds; full-track container tolerance is 1103 samples. `items` stores unsigned 32-bit values. We explicitly use `-length 0`, count PCM bytes and require `floor((end-start-28666)/1365)` items. Tool-reported duration alone cannot confirm coverage.

## 结果 / Results

只复比来自可信存储且 `profile` 和 `tools` 相同的记录。更换机器时可一起搬迁同批 JSON；不同构建生成的记录应分组，必要时用相同工具重新生成。摘要不绑定所有动态库、FFprobe 或匹配器。保护指纹和检索 ID，示例 ID 可能含路径。`insufficient` 不能说明音轨不同。

Compare trusted records with identical `profile` and `tools`. Move compatible JSON together across hosts. Group different builds separately or regenerate with common tools. Digests do not cover all shared libraries, FFprobe or the matcher. Protect fingerprints and search IDs, which can include paths in the CLI. `insufficient` cannot establish that tracks differ.

生成成功不保证比较证据充足。10 秒窗口可生成 59 项。双方先检查低信息（`low_diversity`），随后任一方不足 65 项时返回 `insufficient`，原因 `insufficient_items`，计数为零。检索跳过该对并继续。达到 65 项可进入正常匹配，仍可能返回 `none`。

Successful generation does not guarantee enough evidence for comparison. A 10-second window can yield 59 items. After checking both sides for `low_diversity`, fewer than 65 items on either side returns `insufficient` with reason `insufficient_items` and count zero. Search skips that pair and continues. Having 65 items permits normal matching but can still result in `none`.

`scope=audio`、`review=true`。指纹变化不足（不同项少于 16 或低于 10%）返回 `insufficient`。选取距离 ≤7、至少 65 项的最长单个连续段，同长度取较低距离。`coverage` 为双方指纹项占比，双侧 ≥80% 且都非窗口为 `whole`，其他合格段为 `local`，无合格段为 `none`。`ranges` 是双方特征格的采样点半开区间，`offset` 是右减左的秒数。每格 1365 个采样，算法有 28666 个采样缓冲；区间不含缓冲尾部，不能直接当精确剪辑边界。`distance` 越小越相似，不是概率。

Low diversity (<16 distinct items or <10%) returns `insufficient`. Pick the longest continuous segment of at least 65 items with distance ≤7, breaking ties by lower distance. `coverage` uses both item counts. Both ≥80% and neither window gives `whole`; other qualified segments give `local`; no qualified segment gives `none`. `ranges` are half-open feature ranges in decoded samples, excluding the algorithm buffer tail. `offset` is right minus left in seconds. The 1365-sample grid and 28666-sample delay preclude exact edit boundaries. Smaller distance indicates stronger similarity, never a probability.

最多 50 个候选，按整段优先、项数降序、距离升序、ID 字典序返回前 K 个命中。生成、比较、检索默认总预算分别为 30、10、30 秒，上限 120 秒。取消回调返回 true 终止。依赖、预算、输入、解码、版本或进程异常应作为失败处理，不能转换成无匹配。宿主另设进程和内存限制，避免记录原始 PCM 或异常参数。

Search up to 50 entries. Return up to K hits ordered by whole first, more items, lower distance, then lexical ID. Generation, comparison and search default to 30, 10 and 30 seconds respectively, each capped at 120. Return true from the callback to cancel. Dependency, decoding, budget, cancellation, compatibility and process errors throw; never turn them into negative matches. Apply host-level memory and process limits; avoid logging raw PCM or exception arguments.
