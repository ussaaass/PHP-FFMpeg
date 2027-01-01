# 明文 HLS 多音轨与共享音频

这是 v2.1.1 上的应用示例，新增代码无需注册到库中。`pack.php` 生成独立静态目录，`index.html` 和 `host.mjs` 是直接使用 hls.js 及私有包助手的宿主。没有改变 Composer API、私有包入口、V2 的 `setLevel` 或实验 UMP。仅用于可信的明文 VOD，不是鉴权服务。

## 从仓库根目录运行

需要 PHP 8、Composer、带 libx264 和 AAC 的 FFmpeg/FFprobe、Node/npm、Python 3。浏览器需要 MSE、AVC/AAC、帧回调、AbortSignal.timeout/any 及 WebVTT。测试另需本机 Google Chrome。使用项目已有依赖时可跳过安装。

```sh
composer install
npm --prefix player ci --ignore-scripts --no-audit --no-fund
npm --prefix player run build
node player/test/f10.mjs /tmp/f10-evidence
python3 -m http.server 8000 --bind 127.0.0.1 --directory /tmp/f10-evidence/both
```

测试命令要求**全新目录**，生成带帧号和尾音的合成片，调用下述 CLI，再在 Chrome 打开页面；无需历史资料。访问 `http://127.0.0.1:8000/?lang=ja`，点 Play，使用原生控件暂停、继续、定位，使用页面选项更换音轨、画质和字幕。省略 lang 使用默认项，`?lang=fr` 观察缺失偏好回退。用 Ctrl+C 停止手工服务。

已有媒体可直接执行以下命令，无需跑浏览器测试：

```sh
ffprobe -v error -show_streams input.mp4
php examples/f10/pack.php input.mp4 examples/f10/authorized.json /tmp/f10-site
python3 -m http.server 8000 --bind 127.0.0.1 --directory /tmp/f10-site
```

先根据实际输入编辑可信 JSON：`videoStream`、`stream` 都是绝对流索引；`fps` 为整数帧率，`seconds` 为目标片长，`variants` 为按高度和码率给出的 AVC 档。`authorizedAudio` 每种语言一项、最多一个默认项，各轨从零开始且时长对齐；示例输出 48 kHz、1 或 2 声道。仅对满足原库严格复制条件的流指定 `"copy":true`，不兼容会拒绝。可省略 `subtitle`，否则使用相对配置文件的可信 SRT 路径。字幕示例内容仅配套自制样片。输出为新目录，标准输出为对象收据；遇非零退出整目录废弃，勿在可访问位置边写边发布。64 MiB 是 sink 的临时落盘限额，非网络预算。

## 宿主契约

* 服务端先做授权过滤，再调用 CLI。目录只适合一组相同权限；不要把源、配置、收据、其他授权组或测试根目录暴露出去。线上必须独立保护每个清单、对象、目录及字幕 URL，隔离缓存。可预测文件名、隐藏菜单、语言参数都不提供访问控制。多用户服务可对已有 `MediaIndex` 复用同一份对象，在每次响应中按允许的 ID 调 `render` 和 `aacTiming`，按同序返回目录，并在对象端重复鉴权。
* 每档只有视频；每种获准语言只声明一次，两个变体共用 `audio` 组。`$ids` 同时驱动清单和时序。加载前核对轨数，解析主清单后、启动分片加载前核对名称、语言、默认项和列表 URL 顺序。不要单独排序 AAC 配置。偏好按语言标签忽略大小写精确匹配，依次退到允许的默认、首条；空集拒绝。实际取流会受定位及缓存影响，存储共享不保证 HTTP 请求去重。
* `vodAacConfig` 负责 priming、裁尾与末片时间坐标，沿用其 hls.js **1.7.3** 守卫；不兼容会报告错误，不能退回无校正播放。部署时使用同一次构建的目录，单独更新 PHP 不会替换已部署前端。示例只使用公开播放器接口。
* 初始 ABR 从最低索引起步，手动用 `nextLevel`，切回 Auto 传 -1。Selected 是用户选择，Mode 是 `autoLevelEnabled`，Last request 是最近视频媒体片 `FRAG_LOADING` 的档位，Presented 取帧回调尺寸唯一对应的档位。定位重新判定；同尺寸多码率或不能匹配显示 Unknown。手动未呈现目标时显示 Switching，允许保留旧档，4 秒仅是性能参考。没有强制跳转、主动清缓冲或改速。`nextLevel` 可能由 hls.js 自身调整后续缓冲。
* 页面显示最近一次错误，由 hls.js 原有策略重试。宿主不额外发请求、不覆盖 loader 重试策略。单次打开累计第 4 次网络错误（不计 aborted）、任何 fatal、原生媒体错误或有播放意图时连续 30 秒无媒体进展即停止并释放实例；目录与字幕请求各限 10 秒。暂停取消进展计时，旧回调不主动播放。Retry 由用户从头创建实例，自然结束仅看媒体 `ended`。本例单源，换片通过离开当前页面进入另一独立目录；嵌入单页应用须先执行 `close()` 并隔离新旧目录和目录请求。后台节流可延迟计时。此路径没有实验性的额外预取或接管重发；保留宿主已有流量、鉴权及服务端预算约束，不能以错误次数代替字节限额。

## 证据与边界

`player/test/f10.mjs` 的 `quality`、`controls`、`missing`、`restricted`、`temporary`、`fatal` 各生成一份 JSON。requests 为 Unix 毫秒、文件、状态和响应体字节；events 为页面毫秒、媒体秒、事件、播放状态、画质状态、错误；frames 为回调毫秒、PTS、画布帧号、宽度、媒体秒；samples 为页面毫秒、媒体秒、估计 Hz、活动字幕、暂停标志和 RMS；blocks 为有效 AudioWorklet 块起点、上穿数、能量和媒体秒。失败时保留原件，重跑另用空路径。404/503 仅由测试回环服务生成。音画抽查比较 1、8、15 秒幅度标记首次超过 0.2 时的媒体时钟与对应画布帧 PTS，容差 100 ms；帧周期 40 ms，PCM 分析窗约 21 ms，轮询约 10 ms。信号为合成标记，浏览器回调不能证明物理输出。

不覆盖公网、移动设备、多声道或 AC-3/E-AC-3、倍速保调、浏览器原生字幕边界、复杂复合故障、极短缓冲与高并发优化、特殊长片调度、DASH/CMAF、受保护 V2 或 UMP 扩展。
