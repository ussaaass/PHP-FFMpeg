# F02：分级媒体分析
# F02: Tiered media inspection

状态：Approved。2026-12-24，维护者评审，基线 `ffc8963e`。对受信任且不可变的本地输入使用 `FFMpeg\Inspection\MediaInspector::inspect`。保留原 `VodTranscoder::probe` 返回结构。省略新接口即可回滚。
Status: Approved. 2026-12-24, maintainer review, baseline `ffc8963e`. Use `FFMpeg\Inspection\MediaInspector::inspect` on trusted immutable local input. Preserve the original `VodTranscoder::probe` result. Omit the new interface to roll back.

默认 `QUICK` 仅取元数据；`SAMPLE` 统计开头至多 256 个包；`PACKETS` 流式扫描全部包；`DECODE` 在全包扫描后用 FFmpeg 严格解码全部音视频至空输出。每个进程单独限时。错误、截断诊断或空扫描抛异常；成功不保证源文件未丢失尾部，也不验证字幕解码。
Default `QUICK` requests metadata only. `SAMPLE` counts up to the first 256 packets. `PACKETS` streams all packets. `DECODE` adds strict FFmpeg decoding of all audio and video into a null sink after packet scanning. Each process has its own timeout. Errors, truncation diagnostics or empty scans throw. Success cannot prove no tail was lost or validate subtitle decoding.

保留绝对流索引、语言、默认轨、色彩和原始时间字段。根据像素宽高比与直角旋转计算显示尺寸。未知值为 `null`。仅报告包时长是否有变化；时间基舍入、重排和末包均可能影响观测，不能据此证明恒定帧率。输入标签可能含隐私信息。
Preserve absolute indices, languages, default flags, color and raw timing fields. Derive display dimensions from sample aspect ratio and right-angle rotation. Unknown values are `null`. Report observed packet duration variation only. Timebase rounding, reordering and final packets can affect it; this cannot prove CFR. Source tags may be private.

运行 `vendor/bin/phpunit --filter MediaInspectorTest`，核对分级行为、旋转、非方形像素、缺值、多语言、变帧率、色彩标记与损坏输入。
Run `vendor/bin/phpunit --filter MediaInspectorTest` for mode behavior, rotation, anamorphic pixels, missing data, languages, variable rates, color tags and damaged input.
