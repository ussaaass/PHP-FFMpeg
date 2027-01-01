# 共用关键帧建议 / Shared keyframe recommendations

当各档视频有相同的零起点、总帧数、恒定帧率和逐帧对应关系时，宿主可一次计算，给各档共用。宿主负责提供切点和真实时间轴。无切点时只按长度规划。若有裁剪、变速、不同起点、丢帧或变帧率，须先重新建立帧号对应关系。

Compute once for renditions with identical zero origin, frame count, constant rate and frame correspondence. The caller supplies the timeline and preferred scene frames. Without scene frames the planner uses length alone. Trimming, speed changes, offsets, dropped frames or variable rates require a new mapping first.

```php
use FFMpeg\Scene\KeyframePlanner;

$plan = (new KeyframePlanner())->plan(300, 30000, 1001, [215, 70, 70, 1]);
// keyframes: [0, 70, 215]; discarded: [1]; end: 300
echo json_encode($plan, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
```

在已安装项目依赖的仓库运行 `php examples/keyframe-plan.php`，查看三档共用同一组建议的[完整示例](../examples/keyframe-plan.php)。无媒体、网络、外部工具或额外依赖。该服务不检测场景、生成命令、执行编码或打包，不改变固定 GOP。建议不能证明实际 IDR、分片对齐、随机访问或播放收益。

Run `php examples/keyframe-plan.php` with the project's existing autoloader to see the [complete three-rendition example](../examples/keyframe-plan.php). No media, network, external programs or new dependencies are needed. The service does not detect scenes, generate commands, encode, package or change the default fixed GOP. Recommendations do not establish actual IDRs, segment alignment, random access or playback benefits.

## 输入及时间 / Inputs and time

`plan($totalFrames, $fpsNumerator, $fpsDenominator, $sceneFrames = [], $cancelled = null): array`。前三项必须是整数，帧率只接受下列精确分数。帧号从 0 开始，总帧数 N 是排他结束边界，1 ≤ N ≤ 108000。切点数组取值，不用键；只接受整数 0 < i < N。最多 4096 项（去重前）。

The first three arguments must be integers. Only the exact rates below are supported. Frames are zero-based; total frame count N is the exclusive end, 1 ≤ N ≤ 108000. Supply at most 4096 values before deduplication. Array keys are ignored. Each scene frame must be an integer strictly between 0 and N.

|帧率 p/q · CFR|最短 min · ceil(2p/q)|目标 target · round half up(4p/q)|最长 max · floor(6p/q)|
|---|---:|---:|---:|
|25/1|50|100|150|
|24000/1001|48|96|143|
|30000/1001|60|120|179|

`frameRate` 是 p/q，`timeBase` 是每 tick 的秒数 1/p，帧 i 的时间为 i×q ticks。例：30000/1001 的第 70 帧为 70070/30000 秒。`segments` 按 [start,end) 连续覆盖，`frames` 是长度，`startTicks`、`endTicks`、`durationTicks` 为整数。不得累加四舍五入的秒数。短于 min 的整片仅一段，不补帧。

`frameRate` is p/q. `timeBase` is 1/p seconds per tick. Frame i has i×q ticks, so frame 70 at 30000/1001 starts at 70070/30000 seconds. `segments` cover contiguous [start,end) intervals. `frames` is the length; `startTicks`, `endTicks` and `durationTicks` are integers. Avoid summing rounded seconds. A whole clip shorter than min gets one segment without padding.

## 选择与报告 / Selection and report

动态规划使全片总代价最小。每段代价为长度与目标的绝对帧差加 20，段末命中候选再减 65。尾段参与整体计算。同分从末段向前依次选较短段。候选并非强制，未入选仅说明全局解未使用，不能推断唯一原因。

Dynamic programming minimizes total cost, including the tail. Each segment costs the absolute frame deviation from target plus 20, less 65 if its end matches a candidate. Ties favor shorter segments comparing from the end backwards. Preferences are optional. A discarded frame was unused by the selected global solution; no unique rejection cause is inferred.

|字段 / Field|语义 / Meaning|
|---|---|
|provided / candidates|原值顺序含重复 / original values with duplicates; 去重升序 / unique sorted values|
|adopted / discarded|入选与未入选的规范化切点 / used and unused unique candidates|
|added|全局规划补充的普通内部边界 / additional interior boundaries selected by the optimizer|
|boundaries|frame、ticks、reason：start 起点 / origin, scene 入选 / preferred, regular 补点 / added, end 排他结束 / exclusive end, short 极短片结束 / short clip end|
|keyframes|全部段首，含 0，不含 N / all suggested segment starts including zero and excluding N|
|summary|segmentCount 段数 / count, durationTicks 总时长 / total ticks, short 极短片 / short exception|

非法输入抛 `InvalidArgumentException`（totalFrames、fps、sceneFrame、infeasible）。`LengthException` 的 candidates 表示切点超限，segments 表示最优路径超过 1800 段，不返回截断或次优表。无参回调在校验后、每 512 个末端帧位置及报告返回前检查；返回 true 时抛 `RuntimeException('cancelled')`，回调异常原样传播。失败不返回部分结果。

Invalid arguments raise `InvalidArgumentException` (totalFrames, fps, sceneFrame, infeasible). `LengthException` indicates too many input values (candidates) or an optimal path exceeding 1800 segments (segments). There is no truncation or second-best fallback. The optional no-argument callback is polled after validation, every 512 endpoint positions and before returning. Returning true raises `RuntimeException('cancelled')`; callback exceptions propagate. Failures yield no partial plan.
