# E018：桌面软件音画同步测量
# E018: Desktop software A/V synchronization measurement

2026-12-24，`bd2dc79bfe6da924be334d6aed4a5bc4de8ce6fe`。macOS ARM64、Chrome 159.0.8154.113、hls.js 1.7.3、FFmpeg 9.1。同步运行未单独记录 Node 版本，Q6 回放为 26.15.0。
2026-12-24, `bd2dc79bfe6da924be334d6aed4a5bc4de8ce6fe`. macOS ARM64, Chrome 159.0.8154.113, hls.js 1.7.3 and FFmpeg 9.1. The sync run did not record Node separately; Q6 recorded 26.15.0.

问题：确认视频时间标记、音频脉冲、媒体时钟、切轨、拖动和 ABR 是否保持一致；区分媒体时钟同步与扬声器到屏幕的物理延迟。
Question: Check whether video markers, audio pulses, media clocks, switching, seeking and ABR remain aligned, while distinguishing media-clock synchronization from physical speaker-to-screen latency.

素材由 `player/test/ump-av-sync.mjs` 生成：42.36 秒、25 FPS、H.264 两档、HEVC 一档、48 kHz AAC 双音轨；每两秒在同一媒体时刻写入白帧和音频脉冲，第二音轨额外写入 120 ms 延迟脉冲。另运行 122.36 秒长样本。
The fixture from `player/test/ump-av-sync.mjs` is 42.36 seconds at 25 FPS with two H.264 levels, one HEVC level and two 48 kHz AAC tracks. A white-frame marker and audio pulse share each two-second media time; the second track adds a pulse 120 ms later. A 122.36-second long sample was also run.

执行：`npm run test:ump-sync`、`npm run test:ump-playback`、`npm run test:vod-transcode -- --switching --bframes --mixed-aac --transcode --chrome-only`。同时执行 `npm run test:vod-timeline`，直接比较 fMP4 包的 DTS、PTS、时长、同步标志和音频有效样本。
Steps: run `npm run test:ump-sync`, `npm run test:ump-playback` and `npm run test:vod-transcode -- --switching --bframes --mixed-aac --transcode --chrome-only`. Also run `npm run test:vod-timeline` to compare fMP4 DTS, PTS, durations, sync flags and valid audio samples directly.

结果：42.36 秒同步播放的媒体时钟偏差范围为 `-15 ms` 至 `+24 ms`；122.36 秒长样本的图形时钟范围为 `-17 ms` 至 `-7 ms`，视频、音频和媒体结束点均为 `122.36 s`。ABR、音轨切换、20/8/40 秒拖动、H.264、HEVC 和保护播放均通过；混合 44.1/48 kHz 转码播放的三个结束点均为 `7.56 s`，音频偏移为 `-1024/48000` 和 `-1024/44100`。
Result: the 42.36-second media-clock synchronization range was `-15 ms` to `+24 ms`; the 122.36-second long sample had a graph-clock range of `-17 ms` to `-7 ms`, and video, audio and media end points all reached `122.36 s`. ABR, audio switching, seeks to 20/8/40 seconds, H.264, HEVC and protected playback passed. Mixed 44.1/48 kHz transcoded playback reached `7.56 s` at all three end points with offsets of `-1024/48000` and `-1024/44100`.

直接时间轴验证通过：6 条轨道、26 个分片、2199 个包；H.264/HEVC 的 25 FPS 和 30000/1001 FPS、两种 `trun` 偏移格式均通过，AAC 48 kHz 和 44.1 kHz 的有效样本与尾部填充按索引核对。网络故障、授权绑定、保护失败和 CDN 生命周期场景也通过。
Direct timeline validation passed for six tracks, 26 fragments and 2199 packets. H.264/HEVC at 25 FPS and 30000/1001 FPS with both `trun` offset forms passed; 48 kHz and 44.1 kHz AAC valid samples and tail padding matched the index. Network faults, authorization binding, protection failures and CDN lifecycle scenarios also passed.

限制：`graph` 为音频图时间相对预计显示时间的差值。`getOutputTimestamp()` 推算的输出偏差与 `AudioContext.outputLatency` 是不同指标。两者均不能证明真实显示器与扬声器或蓝牙设备的物理同步。
Limits: `graph` compares audio graph time to expected video display time. The offset derived from `getOutputTimestamp()` differs from `AudioContext.outputLatency`. Neither establishes physical sync between the display and a speaker or Bluetooth device.

结论：桌面软件媒体时钟、容器时间轴和实验播放器同步通过；D 类外部物理同步与移动设备验收仍保持未完成，不能据此批准正式生产版。
Conclusion: desktop software media-clock, container-timeline and experimental-player synchronization passed. D-class external physical synchronization and mobile-device acceptance remain incomplete, so this evidence cannot approve a production release.

触发复验：升级 FFmpeg、hls.js、浏览器、音频时间修正逻辑、编码参数或播放器 Worker 时重跑本记录；进入生产前补充真实显示器、扬声器和移动设备测量，并记录首尾偏差、切轨、拖动、暂停、回退和自然结束。
Rerun trigger: repeat this record after upgrading FFmpeg, hls.js, the browser, audio timing correction, encoding parameters or the player Worker. Before production, add measurements with a physical display, speaker and mobile devices, recording start/end offset, switching, seeking, pause, rollback and natural completion.
