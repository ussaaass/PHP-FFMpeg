# 跨集音频候选 / Episode audio suggestions

**显式实验 / Experimental, opt-in** · [完整 PHP 示例 / PHP CLI](../examples/episode-audio.php) · [发行限制与回退 / Release limits and rollback](releases/v2.4.0.md)

`prepare` 需要 FFmpeg、FFprobe 和 fpcalc 1.6.2。`suggest` 只需可信且兼容的保存包和匹配器，无需原片。只传必要字段，额外字段可能随包保存。每类每对比较一次，n 集共 n(n−1) 次。两批各五集合计生成 20 窗约 5.84 秒，40 次比较约 0.335 秒，其中 24 次启动匹配器。仅为本机合成样本成本。逐集核对原始证据与剧情，禁止自动跳过。

`prepare` needs FFmpeg, FFprobe and fpcalc 1.6.2. `suggest` needs only compatible trusted saved records and the matcher, without media. Extra fields can persist; supply only necessary data. One comparison per pair per type gives n(n−1) comparisons for n episodes. Two synthetic batches of five took about 5.84 s to prepare 20 windows and 0.335 s for 40 comparisons, including 24 matcher launches on the test host. Review evidence against each episode. Never skip automatically.

仅供人工复核。由调用者确认分组、独立集标识和不可变的媒体版本。每批同组 1–12 集，一个集号只能有一个版本。不得用其他集号重复提交同集。程序不识别剧名或验证发行版归属。

For human review only. The caller binds group, distinct episode IDs and immutable versions. Supply 1–12 episodes from one group, one version per ID. Never label another encode as a distinct episode. The library cannot verify show identity or version provenance.

## 使用 / Usage

沿用 [F27 安装与限制](audio-fingerprint.md)。以下是 manifest.json 格式，路径相对 CLI 当前目录。音轨序号从零开始，头尾窗口为不相交的整数秒半开区间，各 10–300 秒。应用 API 使用规范绝对路径。

Follow [F27 prerequisites](audio-fingerprint.md). Manifest paths below are relative to the CLI working directory; the API requires canonical absolute paths. Track is the zero-based audio ordinal. Supply disjoint half-open windows in integer seconds, each 10–300 s.

```json
[
  {"group":"S1","id":"E1","version":"a","track":1,"intro":[0,60],"credits":[180,240],"path":"one.mov"},
  {"group":"S1","id":"E2","version":"b","track":1,"intro":[0,60],"credits":[180,240],"path":"two.mov"},
  {"group":"S1","id":"E3","version":"c","track":1,"intro":[0,60],"credits":[180,240],"path":"three.mov"}
]
```

```sh
export FPCALC=/opt/bin/fpcalc AUDIO_MATCH=/opt/bin/ffmpeg-audio-match
php examples/episode-audio.php prepare manifest.json > saved.json
php examples/episode-audio.php suggest saved.json > review.json
```

完整 CLI 示例见 [episode-audio.php](../examples/episode-audio.php)。仅使用退出码 0 的结果，保护指纹及标记，媒体变化时废弃对应旧记录。不要把任意缓存与新版本拼接。配置错误、损坏、版本冲突、取消或超时抛异常，不当作未命中。

See the [complete PHP example](../examples/episode-audio.php). Only use successful output. Store fingerprints and marks in trusted storage. Invalidate on version change; never rebind a cached print to a new version. Configuration, corruption, incompatible fingerprints, cancellation and timeout fail explicitly.

```php
use FFMpeg\AudioFingerprint\{Generator, Matcher};
use FFMpeg\Episodes\AudioSegments;

$service = new AudioSegments(new Generator(), new Matcher());
// Optional: map a caller-approved FFprobe chapter on the zero-origin timeline.
$rows[0]['chapter']['intro'] = AudioSegments::chapter(['start_time'=>'9.0','end_time'=>'39.0']);
$rows[0]['manual']['intro'] = [99225,430000];
$stop = static fn(): bool => is_file('cancel.flag');
$saved = $service->prepare($rows, 300, $stop, $cost);
$json = json_encode($saved, JSON_THROW_ON_ERROR);
$review = $service->suggest(json_decode($json, true, 12, JSON_THROW_ON_ERROR), 60, $stop);
```

`manual` 和 `chapter` 按类型可选，输入和输出时间均为音轨起点起算的 11025 Hz 采样半开区间（窗口请求除外）。已有 `Metadata\MediaProbe::read` 的 `chapters` 或 FFprobe `-show_chapters` 输出需由调用者确认，禁止仅凭标题认定。人工优先，其次可信章节，最后音频；仍比较音频以报告冲突。人工与章节不同、音频建议越出优先标记或支持区间冲突时保留原始证据，`suggested=null`。`manual` 始终保留原值，`review=true`。

Optional `manual` and `chapter` entries use half-open 11025 Hz sample ranges relative to the audio origin, as do result ranges. Approve chapters from `Metadata\MediaProbe::read` or FFprobe `-show_chapters` explicitly. Manual takes precedence over chapter, then audio. Audio is still checked for conflicts. Disagreeing marks, a suggestion outside the preferred mark or competing spans suppress `suggested`; original marks remain available. Always review.

`segments` 逐集逐类输出，`evidence` 逐对记录 F27 左右特征区间和右减左秒偏移。只取每对最长合格连续段。至少三集两两一致，各集对应特征重叠至少 15 秒，偏移闭合误差至多 0.5 秒。`supportingEpisodes` 不含目标，`independentCount` 有支持时含目标。交集 `features` 向内缩头 2 秒、缩尾 5512 样本得到 `audioCandidate`，实际公共内容及人工最终边界仍未知。无命中 none，证据不足 insufficient，冲突 conflict。距离不是概率。

`segments` contains per-episode results. `evidence` contains pairwise feature ranges and right-minus-left offsets in seconds. The longest qualifying F27 span per pair must agree across at least three episodes, with 15 s overlap on each timeline and offset closure within 0.5 s. Peer IDs exclude the target; the supported count includes it. `features` is their intersection; `audioCandidate` trims 2 s from its start and 5512 samples from its end. Actual common content and approved edit points remain unknown. Allow none, insufficient and conflict. Distance is not probability.

同集两项最终建议都存在时，要求 `intro.end <= credits.start`，端点相接合法。重叠、包含、相同或倒序时双方均为 `conflict`，追加 `intro_credits_order` 并清空建议，保留标记、音频证据和复核要求。可信标记可以超出分析窗，但须在音轨内。每集每类至少与两集有效比较且均未命中才报 `none`。`insufficient` 不计入有效同伴；只有一个有效未命中同伴时，批次不足报 `too_few_episodes`，否则报 `too_few_comparable_episodes`。没有有效比较时保留不足原因。

When both final suggestions exist, `intro.end <= credits.start` allows touching endpoints. Overlap, containment, equality or reverse order clears both suggestions with `conflict` and `intro_credits_order`, retaining marks, audio evidence and review. Trusted marks may extend outside the window within the track. Each episode and type needs at least two comparable peers and no hits for `none`. Exclude `insufficient` pairs. One valid miss gives `too_few_episodes` for a two-episode batch or `too_few_comparable_episodes` otherwise. With no valid peers the insufficiency reason is retained.

每窗一次提取、两遍完整源摘要，每集共四遍。prepare/suggest 默认 300/60 秒，各最多 600 秒，最多 24 次提取、132 次比较。只分析可信、零起点、连续且符合 F27 限制的文件。不要把窗口放宽到整集。重复配乐、前情、广告及彩蛋可能与片头尾混淆。没有视频分析，不延伸到文件结束，不提供安全跳过或裁剪指令。

Each window costs one extraction and two full source hashes, four passes per episode. Default stage budgets are 300/60 seconds, each capped at 600, up to 24 extractions and 132 comparisons. Use only trusted zero-origin continuous F27 inputs. Keep windows narrow. Recaps, common scores, promotions or post-credit scenes can be confused with titles. No video analysis, automatic extension to EOF, safe-skip or edit instruction is provided.
