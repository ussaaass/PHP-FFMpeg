# 点播与媒体处理功能可行性清单
# VOD and media processing feasibility register

2026-12-22，基线 `v2.0.0-rc.1`（`8113023`）。这是逐项初评，供选择下一项实验；编号长期保留，不表示排期、公开 API 或版本承诺。
2026-12-22, baseline `v2.0.0-rc.1` (`8113023`). This initial assessment guides experiment selection. IDs are stable and imply no schedule, public API or release commitment.

**建议先做 F01、F02、F03。** 先知道运行环境能做什么，再判断输入需要什么。F03 可独立交付可见的预览效果。F04、F05、F10 分别验证质量、成本与多语言需求。
**Start with F01, F02 and F03.** Establish runtime capabilities before deciding what the input needs. F03 can independently demonstrate visible previews. F04, F05 and F10 address quality, cost and multilingual delivery respectively.

## 如何使用
## How to use this register

- **先做 / 条件 / 研究 / 暂缓**：可立即做原型 / 先满足列出的依赖 / 需要数据决定是否值得做 / 先解决架构或业务前提。成本小、中、大分别指单模块、跨模块、跨系统或需专用数据设备；不代表工期。
- **Start / Conditional / Research / Defer**: prototype now / satisfy stated dependencies / collect evidence of value / resolve architectural or business prerequisites. S, M and L indicate one module, several modules, or multiple systems or specialist data and hardware, not duration.
- 末列为下一次验证与决策条件，尚未通过。除下方本机试验外，判断来自源码和设计分析。先保留[现有验收边界](compliance/compatibility-matrix.md)，新功能不改变 RC 的稳定版门槛。
- The last column gives pending tests and decision criteria. Apart from the local trials below, conclusions are based on source and design analysis. Preserve [existing acceptance boundaries](compliance/compatibility-matrix.md); new work does not change stable release criteria for the RC.
- 每项完成实验后，按编号补充日期、工具与样本、对照结果、失败例、结论和复议条件。稳定结果进入[证据档案](evidence/README.md)，有公开接口或跨模块变更时先按[规范流程](README.md)另写 SDD。
- After each experiment record date, tools, samples, control results, negative cases, decision and reconsideration criteria by ID. Add stable findings to the [evidence archive](evidence/README.md). Follow the [specification process](README.md) before changing public APIs or multiple modules.

## 基线与职责
## Baseline and responsibilities

- [FFProbe](../src/FFMpeg/FFProbe.php) 已提供 `format()`、`streams()`；[工作流](../src/FFMpeg/Format/Hls/Workflow/WorkflowRunner.php) 已有输入探测、规范化、命令构造与播放列表检查。计划对象能存多项不代表执行器已支持多输入。
- [FFProbe](../src/FFMpeg/FFProbe.php) exposes `format()` and `streams()`; the [workflow](../src/FFMpeg/Format/Hls/Workflow/WorkflowRunner.php) probes inputs, normalizes media, builds commands and checks playlists. A plan holding multiple entries does not establish multi-input execution support.
- 复用[执行结果](../src/FFMpeg/Format/Hls/Workflow/WorkflowResult.php)的版本与产物信息、[播放器事件](../player/src/index.d.ts)及[现有决策](decisions/README.md)。队列、持久化、授权和遥测上报归应用；存储和模型服务通过可选适配器接入。
- Reuse version and artifact data in [workflow results](../src/FFMpeg/Format/Hls/Workflow/WorkflowResult.php), [player events](../player/src/index.d.ts) and [existing decisions](decisions/README.md). Applications own queues, persistence, authorization and telemetry transport. Storage and model services use optional adapters.
- 保持 V2 协议、Worker 核心、双布局默认行为和已发布对象不变。新轨道先验证明文；受保护交付需单独确认现有协议能否表达。只使用隔离样本，不提交媒体、凭据、签名地址或原始日志。
- Preserve the V2 protocol, Worker core, layout defaults and published objects. Test new tracks in clear media first; assess protected delivery separately for representability. Use isolated fixtures and never commit media, credentials, signed URLs or raw logs.

## 第一组：输入、生产与预览
## Group 1: inputs, production and previews

| ID | 能力 / Feature | 结论·成本 / Decision·Cost | 依据与障碍 / Basis and constraint | 最小验证与决策 / Minimum test and decision |
| --- | --- | --- | --- | --- |
| F01 | 工具能力探测<br>Runtime capabilities | 先做·小<br>Start·S | 区分已列出、试跑成功、失败、未测；按二进制版本与设备区分缓存。<br>Separate listed, usable, failed and untested states. Scope caches by binary version and device. | 用下方 JPEG、WebP、硬编正反例；模拟超时与更换二进制，禁止误报可用。<br>Use the JPEG, WebP and hardware cases below. Simulate timeout and binary replacement; prevent false positives. |
| F02 | 结构化媒体分析<br>Media Inspector | 先做·中<br>Start·M | 复用 FFProbe；快速、抽样、全包扫描、完整解码分级。缺字段不能推断为零，平均帧率不能证明恒定帧率。<br>Reuse FFProbe with quick, sampled, packet-scan and full-decode modes. Missing is not zero; average FPS cannot prove CFR. | 对旋转、非方形像素、VFR、无音轨、多语言、HDR、截断样本比对流索引、显示尺寸、时长与未知项；快速模式不得全片解码。<br>Check stream IDs, display size, duration and unknowns on rotated, anamorphic, VFR, silent-track-free, multilingual, HDR and truncated inputs. Quick mode must avoid full decode. |
| F03 | 雪碧图与进度条预览<br>Storyboard and seek previews | 先做·中<br>Start·M | 复用[抽帧](../src/FFMpeg/Filters/Video/ExtractMultipleFramesFilter.php)或 `fps,scale,tile`；JPEG 优先，WebP 依赖 F01。预览也需要访问控制。<br>Reuse [frame extraction](../src/FFMpeg/Filters/Video/ExtractMultipleFramesFilter.php) or `fps,scale,tile`. Prefer JPEG, gate WebP on F01 and protect previews. | 23 秒素材每 5 秒一格、2×2 排列；验证 5 个 VTT/JSON 区间、2 张图、最后 3 秒、跨图定位及播放器缓存上限。<br>Sample 23 s every 5 s in 2×2 grids. Verify five VTT/JSON cues, two sheets, the final 3 s, sheet transitions and bounded player caching. |
| F04 | 源片与成品质检<br>Source and output QC | 先做·中<br>Start·M | 黑屏、冻结、静音、削波、黑边、隔行、解码错误与时间轴异常分开报告。静止镜头或时间戳差异不能直接判为故障。<br>Report black, frozen, silent, clipped, letterboxed, interlaced, decode and timing findings separately. Still scenes or timestamp offsets alone cannot prove defects. | 注入已知异常并加入正常片尾和静帧对照；统计区间误差与误报，首版仅确定性损坏可阻断。<br>Inject known faults with normal credits and stills as controls. Measure interval error and false positives; initially block only confirmed corruption. |
| F05 | 智能转码计划<br>Transcoding planner | 条件·中<br>Conditional·M | 依赖 F01/F02。逐流判断复用、转封装、部分或完整转码；需检查 GOP、目标解码能力和分片边界。<br>Requires F01/F02. Choose reuse, remux, partial or full transcode per stream after GOP, decoder and boundary checks. | 720p 输入禁止默认升档；测试音频不兼容、长 GOP 和未知参数。先只输出原因与计划，复用产物通过切换和拖动验证后才自动执行。<br>Prevent default upscaling of 720p. Test incompatible audio, long GOPs and unknowns. Explain plans first; automate reuse only after switching and seeking pass. |
| F06 | 智能封面<br>Cover selection | 条件·中<br>Conditional·M | 复用 F03/F04，按黑屏、模糊、曝光与相似度筛选；清晰度不等于代表性。<br>Reuse F03/F04 to filter black, blurred, poorly exposed or similar frames. Sharpness alone does not imply relevance. | 与固定时间截图盲比候选采用率；全黑与极短输入允许无候选，不强制人脸模型。<br>Blindly compare selection rates against fixed timestamps. Allow no candidates for black or short clips; require no face model. |
| F07 | 动态预览<br>Motion previews | 条件·小<br>Conditional·S | 复用 F06 时间点和现有剪辑，限制时长、体积和剧透范围。<br>Reuse F06 timestamps and clipping with duration, size and spoiler bounds. | 生成静音短片，检查尾部越界、首帧与移动端禁止自动播放时的静态回退。<br>Generate muted clips. Check end bounds, first frame and fallback when mobile autoplay is blocked. |
| F08 | 音频波形峰值<br>Waveform peaks | 先做·小<br>Start·S | [Waveform](../src/FFMpeg/Media/Waveform.php) 已支持图像；增量是分声道、分辨率可选的峰值数据。<br>[Waveform](../src/FFMpeg/Media/Waveform.php) already renders images. Add per-channel peaks at selectable resolutions. | 用单声道脉冲、反相双声道与尾窗比对时间和峰值；长片内存不随原始 PCM 长度增长。<br>Check impulse timing, opposite-phase stereo and the last window. Keep memory independent of raw PCM length. |
| F09 | 元数据清理<br>Metadata sanitization | 先做·小<br>Start·S | 容器与流标签采用保留清单；误删方向、色彩或语言会改变播放。<br>Allowlist container and stream tags. Dropping orientation, color or language can change playback. | 生成含模拟位置和设备标签的样本，重新探测所有流和章节；保留必要显示属性，不承诺清除画面内信息。<br>Reprobe streams and chapters with synthetic location and device tags. Preserve display attributes; exclude visible image content from guarantees. |

## 第二组：多语言与编辑
## Group 2: multilingual delivery and editing

| ID | 能力 / Feature | 结论·成本 / Decision·Cost | 依据与障碍 / Basis and constraint | 最小验证与决策 / Minimum test and decision |
| --- | --- | --- | --- | --- |
| F10 | 多音轨与共享音频<br>Alternate and shared audio | 条件·大<br>Conditional·L | F02 后扩展单输入工作流、音频组与播放器选择；独立音轨可能漂移。<br>After F02 extend single-input execution, audio groups and player selection. Separate tracks may drift. | 两路视频、两种语言 AAC；核对默认轨、共享对象、首尾同步、切换及跳转。多声道与 AC-3/E-AC-3 另测设备。<br>Test two variants and two AAC languages for defaults, object reuse, drift, switches and seeks. Qualify multichannel and AC-3/E-AC-3 separately. |
| F11 | 多字幕与字幕转换<br>Subtitle tracks and conversion | 条件·中<br>Conditional·M | 先外置 WebVTT/SRT，再内嵌提取；ASS 样式和图形字幕无法无损映射到纯文本。<br>Start with external WebVTT/SRT, then embedded extraction. ASS styling and bitmap subtitles cannot map losslessly to plain text. | 验证跨段、偏移、中文、强制及听障标记、切轨和关闭；不支持的样式显式报告。<br>Check spanning cues, offsets, Chinese, forced and SDH flags, switching and disabling. Report unsupported styling. |
| F12 | 两遍响度标准化<br>Two-pass loudness normalization | 条件·中<br>Conditional·M | `AudioGain` 仅调增益。F01 探测 `loudnorm`；处理静音、真峰值与重采样。<br>`AudioGain` adjusts gain only. Probe `loudnorm` via F01; account for silence, true peaks and resampling. | 对对白、音乐和静音实测两遍，重新测量编码后响度与峰值；按目标容差验收，静音不放大。<br>Run two passes on speech, music and silence. Remeasure encoded loudness and peaks against policy tolerances; leave silence alone. |
| F13 | 精确裁剪与流复制<br>Accurate clipping and stream copy | 条件·中<br>Conditional·M | 扩展[剪辑](../src/FFMpeg/Media/Clip.php)。非关键帧起点可能依赖前帧，不能保证任意位置无损切割。<br>Extend [clipping](../src/FFMpeg/Media/Clip.php). Inter-frame dependencies prevent guaranteed arbitrary lossless cuts. | 用带帧号、B 帧和音频脉冲的样本对照复制与重编码首尾帧；不满足精度时明确回退。<br>Compare copied and re-encoded endpoints using numbered B-frame clips with audio impulses. Explicitly fall back when accuracy fails. |
| F14 | 章节与精彩片段<br>Chapters and highlights | 研究·中<br>Research·M | 先读取现有章节；镜头变化只能给候选点，无法证明剧情重要性。<br>Read existing chapters first. Scene changes suggest boundaries, not importance. | 验证章节往返和跳转，再对人工标注片段测命中率；表现不佳时仅输出候选。<br>Verify chapter round trips and seeks, then compare with human labels. Offer suggestions only if accuracy is weak. |
| F15 | 片头片尾识别<br>Intro and credits detection | 研究·大<br>Research·L | 依赖 F26/F27 和同剧多集样本；前情回顾容易误判。<br>Needs F26/F27 and multiple episodes. Recaps can cause false matches. | 按剧集留出测试集，测边界误差和误跳正片率；未经复核不自动跳过。<br>Hold out episodes and measure boundary errors and skipped story content. Require review before auto-skip. |
| F16 | 智能裁剪与横竖屏转换<br>Automatic reframing | 研究·大<br>Research·L | 现有 `Crop` 可做静态基线；动态追踪需要主体定位与防抖。<br>Use `Crop` as a static baseline. Dynamic crops require subject localization and smoothing. | 单人、多人、字幕场景对比居中裁剪，评估主体丢失、字幕截断和抖动；低置信度回退留边。<br>Compare with centered crops on single and multiple subjects and captions. Measure loss, clipping and jitter; pad on low confidence. |

## 第三组：编码质量与成本
## Group 3: encoding quality and cost

| ID | 能力 / Feature | 结论·成本 / Decision·Cost | 依据与障碍 / Basis and constraint | 最小验证与决策 / Minimum test and decision |
| --- | --- | --- | --- | --- |
| F17 | VMAF、SSIM、PSNR<br>Reference quality metrics | 条件·中<br>Conditional·M | F01/F02 确认滤镜、模型、帧配对、色域及缩放。模型版本不同的分数不可直接比较。<br>Use F01/F02 for filters, models, frame pairing, color and scaling. Scores across model versions may not be comparable. | 同源、降质、错帧三组；报告模型及分段低分位，错位必须拒绝，缺模型显式跳过。<br>Test identical, degraded and shifted pairs. Record model and low segment percentiles, reject misalignment and flag unavailable models. |
| F18 | 按片优化码率阶梯<br>Per-title ABR ladders | 研究·大<br>Research·L | F05/F17 对代表片段试编码；抽样会漏掉复杂场景，低播放量难摊销。<br>Trial representative clips via F05/F17. Sampling can miss difficult scenes; low traffic limits amortization. | 动画、运动、暗场等按片留出验证；对比固定阶梯的质量、存储、流量和试编码成本。仅在质量达标且总成本下降时启用。<br>Hold out titles across animation, motion and dark scenes. Compare quality, storage, traffic and trial costs to fixed ladders. Require quality floors and net savings. |
| F19 | 场景感知切片<br>Scene-aware segmentation | 研究·大<br>Research·L | `scdet` 提供候选点，所有档位必须共用时间表并满足随机访问与段长约束。<br>`scdet` suggests cuts. All variants must share a schedule with random access and bounded durations. | 密集切镜与长镜头对照固定 GOP；检查逐段时间、跨档切换、码率峰值与质量，无收益保留固定策略。<br>Compare rapid cuts and long takes to fixed GOPs. Check timing, switches, peaks and quality; retain fixed GOPs without gains. |
| F20 | 硬件加速与降级<br>Hardware acceleration and fallback | 条件·大<br>Conditional·L | F01 按设备、编码器、位深试跑；VideoToolbox、NVENC、QSV、VAAPI、AMF 各需实际设备。<br>Probe device, codec and depth via F01. VideoToolbox, NVENC, QSV, VAAPI and AMF each need hardware. | 从本机 H.264 开始，模拟设备不可用，按策略拒绝或软件重试；对照 F17 质量、吞吐及关键帧。<br>Start with local H.264, simulate device loss, then reject or retry in software per policy. Compare F17 quality, throughput and keyframes. |
| F21 | 编码器基准测试<br>Encoder benchmarks | 条件·中<br>Conditional·M | 依赖 F01/F17，不同编码器的同名预设未必等价。<br>Requires F01/F17. Identically named presets can differ by encoder. | 固定样本、质量目标、并发与预热，重复记录速度、大小、资源峰值和离散度；不可按单次 FPS 自动选型。<br>Fix samples, quality, concurrency and warm-up. Repeat speed, size and peak resource measurements with dispersion; avoid selection by a single FPS result. |
| F22 | HDR、色彩与 SDR 映射<br>HDR, color and SDR mapping | 研究·大<br>Research·L | F02 识别传递函数、原色、矩阵、范围及动态元数据；`tonemap` 存在不保证转换链完整。<br>F02 identifies transfer, primaries, matrix, range and dynamic metadata. `tonemap` alone is insufficient. | HDR10、HLG、SDR 色卡对照参考显示器；核验像素和标签。未知动态元数据禁止静默丢弃，Dolby Vision 单独评估。<br>Check HDR10, HLG and SDR charts on reference displays, including pixels and tags. Never silently drop unknown dynamic metadata. Assess Dolby Vision separately. |

## 第四组：任务、存储与内容识别
## Group 4: jobs, storage and matching

| ID | 能力 / Feature | 结论·成本 / Decision·Cost | 依据与障碍 / Basis and constraint | 最小验证与决策 / Minimum test and decision |
| --- | --- | --- | --- | --- |
| F23 | 可复现生产报告<br>Reproducible job reports | 先做·小<br>Start·S | 扩展 `WorkflowResult`，记录输入指纹、参数、工具版本和产物；复现配置不保证逐字节相同。<br>Extend `WorkflowResult` with source fingerprints, settings, versions and artifacts. Replaying settings need not reproduce identical bytes. | 同源重复执行后只改一个参数，报告须定位差异；用模拟敏感值测试脱敏。<br>Repeat a job then vary one parameter. Identify the difference and verify redaction with dummy secrets. |
| F24 | 阶段恢复、进度与取消<br>Stage recovery, progress and cancellation | 条件·大<br>Conditional·L | F23 后分离可复用产物与临时目录；`execute()` 失败时清理暂存，不能直接当作检查点。<br>After F23 separate reusable artifacts from staging, which `execute()` cleans on failure. | 第二档失败、取消、超时、重复运行和输入变化分别注入；仅复用已验证档位，暂停后从阶段边界恢复，进度与 ETA 标注阶段，不发布半成品。<br>Inject variant failure, cancellation, timeout, duplicates and source changes. Reuse verified variants only; resume at stage boundaries, scope progress and ETA by stage and never publish partial output. |
| F25 | 对象存储与续传<br>Object storage and resume | 条件·大<br>Conditional·L | 先做可选 S3 上传与校验，再研究远端随机读和流式输出。远端无本地目录重命名语义；参考 [E009](evidence/README.md#e009)。<br>Start with optional S3 upload and verification, then assess remote seeks and streaming. Remote publication lacks local directory rename semantics; see [E009](evidence/README.md#e009). | 隔离环境注入分块失败、对象换版和 Range 异常；量化临时盘峰值，校验完整后才切换版本，旧会话仍可读。<br>Inject multipart failures, version changes and range faults in isolation. Measure disk peaks, switch only after validation and preserve old sessions. |
| F26 | 视频感知指纹<br>Video similarity | 研究·大<br>Research·L | F03 采样帧做相似检索；文件级一致性与内容相似需分开。<br>Match F03 samples by similarity. Distinguish file identity from similar content. | 对转码、裁切、水印和相似片头测查准率与召回率，仅提供候选，不自动删除。<br>Measure precision and recall on re-encodes, crops, watermarks and similar intros. Suggest matches without automatic deletion. |
| F27 | 音频指纹<br>Audio matching | 研究·中<br>Research·M | 评估 Chromaprint 等可选工具的许可和可用性；配音与共用配乐会干扰判断。<br>Check licensing and availability of optional tools such as Chromaprint. Dubs and shared music confound matches. | 对重采样、偏移、配音和同曲异片测误报；不得以单一音轨认定整片相同。<br>Test false matches on resampling, offsets, dubbing and reused music. Never infer title identity from one track alone. |
| F28 | 编码进程中途恢复<br>Mid-encode resume | 暂缓·大<br>Defer·L | 先测 F24 剩余损失；编码参考帧、音频延迟和码率控制状态难以重建。<br>Measure residual losses after F24. Reference frames, audio delay and rate-control state are hard to restore. | 仅当损失显著时试验独立分段编码，对照连续编码逐帧检查接缝、同步和质量，否则仅做阶段恢复。<br>Only for significant losses, compare independent chunks against continuous encoding for seams, sync and quality frame by frame. Otherwise retain stage recovery. |

## 第五组：播放、协议与模型适配
## Group 5: playback, protocols and model adapters

| ID | 能力 / Feature | 结论·成本 / Decision·Cost | 依据与障碍 / Basis and constraint | 最小验证与决策 / Minimum test and decision |
| --- | --- | --- | --- | --- |
| F29 | 播放体验遥测<br>Playback QoE | 条件·中<br>Conditional·M | 复用 `onEvent`，定义首帧、卡顿、跳转、切档、丢帧、重试、处理耗时与下载放大；默认不上报。<br>Reuse `onEvent` for startup, stalls, seeks, switches, drops, retries, processing time and download amplification. No default uploads. | 回放暂停、后台、弱网与恢复事件，排除主动暂停和重复计时。不可观测的网络阶段返回未知，事件不含 URL 或密钥。<br>Replay pause, background, throttling and recovery. Exclude intentional pauses and double counting. Mark unobservable phases unknown and omit URLs and keys. |
| F30 | DASH 与 CMAF 共用媒体<br>Shared DASH/CMAF media | 研究·大<br>Research·L | 先研究标准明文 fMP4 的时间轴、品牌与随机访问；自定义 V2 不能直接宣称通用播放器兼容。<br>Study standard clear fMP4 timing, brands and random access first. Custom V2 cannot imply generic player compatibility. | 两档共用同一媒体对象生成 MPD 和 HLS，以两个独立播放器测跳转与切换；互操作和规范符合性分别记录。<br>Generate MPD and HLS over identical objects for two variants. Test seeks and switches in independent players and record interoperability separately from conformance. |
| F31 | 直播与低延迟 HLS<br>Live and low-latency HLS | 暂缓·大<br>Defer·L | 持续更新清单、部分段、阻塞刷新和边缘缓存与当前不可变点播发布不同，需单独需求。<br>Rolling playlists, parts, blocking reload and edge caching require a separate use case beyond immutable VOD. | 明确延迟预算、并发和回看窗口后独立试验断流重连与端到端延迟，不改点播默认路径。<br>Define latency, concurrency and DVR window first. Test reconnects and end-to-end latency separately without changing VOD defaults. |
| F32 | 语音识别与自动字幕<br>Speech recognition and captions | 条件·大<br>Conditional·L | F11 负责导入，模型由可选本地或外部适配器提供，需确认内容授权与隐私。<br>Use F11 for import. Optional local or external adapters require content rights and privacy checks. | 授权多语样本测字词错误率、时间误差和每小时成本；默认不外发，保留人工校订。<br>Measure character or word error rate, timing and hourly cost on approved multilingual samples. Default to local data handling and allow review. |
| F33 | 超分辨率适配<br>Super-resolution adapter | 暂缓·大<br>Defer·L | 外部模型有算力、授权和生成错误细节的风险，默认不升分辨率。<br>External models add compute, licensing and invented-detail risks. Avoid default upscaling. | 与传统缩放盲比文字、纹理和帧间闪烁；只有视觉收益和单位成本均达标才单独启用。<br>Blindly compare text, texture and flicker against conventional scaling. Opt in only if both visual and cost targets pass. |

## 本机试验与复验
## Local trials and reproduction

2026-12-22，macOS、FFmpeg 9.1，合成输入，仅验证本机命令可执行性。以下命令不写媒体文件；切换 FFmpeg 构建、设备、驱动或容器时重新测量。不能外推到 CI、生产性能或 PHP 功能完成度。
2026-12-22, macOS, FFmpeg 9.1, synthetic inputs. These commands test local execution only and write no media files. Repeat after changing builds, devices, drivers or containers. They do not establish CI availability, production performance or PHP implementation status.

```sh
ffmpeg -version
ffmpeg -hide_banner -filters
ffmpeg -hide_banner -encoders
src='testsrc2=s=320x180:r=10:d=1'
ffmpeg -v error -f lavfi -i "$src" -vf 'fps=2,scale=160:90,tile=2x1' -frames:v 1 -c:v mjpeg -f image2pipe - | file -
ffmpeg -v error -f lavfi -i "$src" -vf 'fps=2,scale=160:90,tile=2x1' -frames:v 1 -c:v libwebp -f image2pipe - | file -
ffmpeg -hide_banner -nostats -f lavfi -i 'color=black:s=320x180:r=10:d=2' -vf 'blackdetect=d=1' -f null -
ffmpeg -hide_banner -nostats -f lavfi -i 'sine=frequency=440:duration=5' -af 'loudnorm=print_format=json' -f null -
ffmpeg -hide_banner -nostats -f lavfi -i "$src" -filter_complex 'split[a][b];[a][b]libvmaf=n_threads=1' -f null -
ffmpeg -v error -f lavfi -i "$src" -c:v h264_videotoolbox -allow_sw 0 -f null -
```

- F01/F03：JPEG 输出 320×90，`libwebp` 报 `Unknown encoder`，管道末端为空。检查 FFmpeg 自身退出码和输出，不能只看 `file` 的退出码。
- F01/F03: JPEG yielded 320×90. `libwebp` reported `Unknown encoder` with empty output. Inspect FFmpeg's own exit status and output, not just the status of `file`.
- F04/F12：黑场报告 0 至 1.9 秒，说明区间判断需考虑帧时长；单遍响度输入 −21.75、输出 −24.03 LUFS，未验证两遍目标。
- F04/F12: Black was reported from 0 to 1.9 s, so interval checks must consider frame duration. Single-pass loudness was −21.75 in and −24.03 LUFS out; two-pass targets remain untested.
- F17/F20：同源分流 VMAF 99.742836，不应硬编码满分；禁用软件回退的 H.264 VideoToolbox 试编码退出码 0，未测持续负载或其他硬件。
- F17/F20: Identical split inputs scored 99.742836 VMAF; do not require a perfect score. H.264 VideoToolbox with software fallback disabled exited 0. Sustained load and other devices remain untested.
