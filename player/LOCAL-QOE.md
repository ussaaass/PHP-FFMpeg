# V2 本地事件实验 / Experimental V2 local facts

## 本地安装包 / Installed private package

仅限已获授权的 V2 宿主。使用锁定的 hls.js 1.7.3 和本地压缩包；离线安装需要已缓存依赖。指南位于 `node_modules/@php-ffmpeg/hls-ctr-player/LOCAL-QOE.md`，类型见 `dist/index.d.ts`。请让打包器同步发布匹配的 `dist/v2-record-worker.js`，使用同源 HTTPS 并允许模块 Worker。

For authorized V2 hosts only. Use the local archive and locked hls.js 1.7.3; offline installation requires cached dependencies. Read this guide under `node_modules/@php-ffmpeg/hls-ctr-player/` and types in `dist/index.d.ts`. Publish the matching `dist/v2-record-worker.js` with your bundle on the same HTTPS origin and allow module Workers.

```sh
npm install --offline --ignore-scripts --no-audit --no-fund ./php-ffmpeg-hls-ctr-player-0.1.0.tgz
```

宿主提供 video、授权信息、选项和本地状态元素。处理播放拒绝并在离开时调用返回的清理函数。仅需快照时改用 `qoe: true`。
Supply the video, authorized playback info, options and a local status element. Handle playback rejection and call the returned cleanup function on exit. Use `qoe: true` for snapshots alone.

```js
import { HlsCtrPlayer } from '@php-ffmpeg/hls-ctr-player';

export async function openVideo(video, playbackInfo, options, statusElement) {
  const player = new HlsCtrPlayer(video, {
    ...options, qoe: { onEvent(fact) { statusElement.textContent = fact.kind; } }
  });
  try {
    await player.load(playbackInfo);
    await player.play();
    return { snapshot: () => player.getQoE(), close: () => player.destroy() };
  } catch (error) {
    player.destroy();
    throw error;
  }
}
```

## 源码示例 / Source checkout only

以下 `examples/`、`src/` 和构建命令仅用于源码树，私有包已构建且不含示例目录。
The following `examples/`, `src/` and build commands refer to the source checkout. The prebuilt private package excludes the examples.

仅适用于已有授权的私有 HlsCtrPlayer。按原流程在 player/ 独立构建 `npm run build`，将 examples/ 和 dist/ 按相对位置放在已有安全宿主。使用已有 video、授权信息和配置，在允许播放的上下文调用。播放器不上传、不持久化、不生成用户标识。不要把原有 onEvent、onError、异常或授权参数混入遥测。

For an already authorized private V2 player, build separately with `npm run build` in player/. Serve examples/ next to dist/ on the existing secure host. Supply the existing video, playback info and options where playback is permitted. No telemetry upload, persistence or user identifiers. Never mix legacy onEvent/onError, exceptions or credentials into these facts.

```js
import { startLocalPlayback } from './examples/local-qoe.js';
const session = await startLocalPlayback(video, playbackInfo, playbackOptions, event => {
  statusElement.textContent = `${event.generation}:${event.seq} ${event.kind}`;
});
pauseButton.onclick = () => session.pauseFromButton();
resumeButton.onclick = () => session.resume();
inspectButton.onclick = () => { statusElement.textContent = JSON.stringify(session.snapshot()); };
closeButton.onclick = () => session.close();
```

|HlsCtrPlayer option|行为 / behavior|
|---|---|
|omitted / `qoe: false`|关闭，无观察器，getQoE() 为 null / off, no observer, null snapshot|
|`qoe: true`|仅快照 / snapshot only|
|`qoe: { onEvent(fact) {} }`|快照和异步过滤回调 / snapshot and asynchronous filtered callback|

`getQoE()` 在第一次 load 前返回 null。每次 load 重置；旧代已排队事件保留原编号。模块内实例序号只在内存有效。终态后快照可读，交付计数仍可变化。完整声明见 src/index.d.ts。示例省略最后参数即仅快照。宿主应自行处理 play 拒绝和离开时的 close。

`getQoE()` returns null before load. Each load resets the snapshot; queued older facts retain their generation. Instance numbers are local to this module in memory. Terminal snapshots remain readable; delivery counters can settle later. See src/index.d.ts. Omit the last example argument for snapshot only. Handle play rejection and close on exit in the host.

## 允许字段和语义 / Allowlist and interpretation

每条事件仅含 / Every fact contains only `type='qoe', version=1, instance, generation, seq, ms, kind` plus the fields below. `ms` and `*Ms` are monotonic milliseconds since load, including background time as measured by the browser; `pts`, `target`, `ahead` are media seconds. No wall-clock timestamp. 时间基于本代单调时钟，不是日期；媒体位置及缓冲长度单位为秒。无证据为 null。Unknown values are null.

|kind|附加字段 / extra fields|含义 / meaning|
|---|---|---|
|load; ready|hidden, rvfc; none|加载开始；请求后看到元数据 / start; metadata after video request|
|intent, resolved, rejected|intent|包装器 play() 调用和结果；拒绝不等于终态 / wrapper call and result, rejection is nonterminal|
|play, playing, waiting, stalled|none|浏览器通知；重复 waiting 保留，前台同一次等待只计一次；stalled 单列 / DOM notices, foreground waiting episodes deduplicated, stalled counted separately|
|progress, advance|pts, ahead; advance also seek|前台 timeupdate 位置与所在区间剩余长度；同源连续位置增大才算推进 / foreground sample and remaining buffered seconds, advance needs successive increasing positions on the same source|
|frame|pts, submittedMs, seek|首个有效 rVFC 观测，ms 为回调到达，提交时间需在注册和到达之间 / first valid observed submission, callback arrival in ms, submission must fall between registration and arrival|
|pauseRequest, pause|source|pause('user') 为宿主声明的用户操作，默认 host；原生来源未知，seek/recovery 仅表上下文 / user is host-declared, default host, native unknown, seek/recovery indicate context only|
|hide, show, freeze, resume|none|可见性、页面挂起或返回 / visibility and page lifecycle|
|seek, seeking; superseded; seeked|seek + target; seek; seek + pts|请求、实际定位、未推进即被替换、完成；后续推进另记 / request, DOM seeking, replacement before advance, settlement; later advance separate|
|select, plan|level, auto|setLevel 选择和 HLS 计划；自动选择档位为空 / selection and HLS plan, auto selection has null index|
|request, buffered, activeFragment|level|主轨发起 fetch、同一分片缓冲和 HLS 活动分片 / main fetch initiated, matching buffered and active fragment notices|
|audioRequest, audioSwitched|track|音频分片索引、请求且当前轨匹配的 HLS 通知 / audio fragment index and matching current HLS switch notice|
|warning; recovery; recovered|none; none; pts|非致命错误、既有恢复尝试、恢复推进 / nonfatal error, existing recovery attempt, resumed progress|
|error, ended, destroy, replaced, overflow|none|首个终态锁定：加载或致命错误、自然结束、销毁、新加载、预算耗尽 / first terminal wins: load or fatal error, natural end, destruction, replacement, budget stop|

快照只含上述编号、最后事件时间 lastMs、状态和计数、首次观测、最近一次定位及档位、交付计数等声明字段。seq 是本代已接受事实数。只在加载授权成功后绑定媒体；后续代不采无分片身份的计划和音轨切换通知，元数据前部分事件会跳过。DOM 没有来源代号，按绑定时间、当前状态、分片引用和帧代号保守筛选。页面离开并不证明退出意图。screenDisplayMs、presented、audioSelected 始终未知。未明确标注初始档位或原生控件意图。没有推断卡顿时长、网络原因、目标画面命中、用户观看质量或切换期限。

Snapshots contain only declared identifiers, lastMs, state, counts, first observations, latest seek and levels, and delivery counters. seq counts accepted facts. Media listeners attach after authorization. Later loads omit untagged plan/audio notices and some pre-metadata events. DOM has no generation tag; binding time, current state, fragment identity and frame epochs filter stale signals. Page hide does not establish exit intent. screenDisplayMs, presented and audioSelected remain unknown. Initial preference and native controls do not prove user intent. No stall duration, network causality, exact seek hit, viewing quality or switch deadline is inferred.

仅实际 DOM seeking 进入定位状态。恢复中或元数据前缺失定位事件时，普通推进与等待可继续；没有匹配的 seeked，settledMs 和 advanceMs 保持 null。Only DOM seeking starts the seeking state. Missing seek events during recovery or before metadata do not block ordinary progress or waiting. Without a matching seeked, settledMs and advanceMs remain null.

## 限额 / Limits

每代最多 100000 条、滚动 1000 ms 最多 512 条，末位预留终态。overflow 的 budget 为 generation 或 rate，仅停止观察。实例队列 256，满丢新；每批 16，未完成 Promise 最多 16，饱和跳过。delivery 中 pending 为排队、inFlight 为等待结算、lost 为未交付、errors 为回调失败。partial 标出截断、观察异常、丢弃或回调失败，不保证完整观测。终态移除监听及帧回调，销毁取消计时器并以微任务交付剩余队列。无长期事件历史。宿主阻塞或保留数据不受播放器控制。

100000 facts per generation, 512 per rolling 1000 ms, reserving the last slot for termination. Overflow stops observation only (generation or rate). Per-instance FIFO 256, drop newest, batches of 16; skip when 16 promises remain unresolved. delivery reports pending, inFlight, lost and errors per generation. partial flags truncation, observation exceptions, drops or callback failures; false does not guarantee full coverage. Terminal cleanup removes listeners and frame callbacks; destruction cancels the timer and drains queued facts via microtasks. No event archive. Blocking or retaining data in host code remains outside these limits.

历史限制 / Historical limits: Chrome callback arrival lagged canvas by 651.8 ms. Without rVFC, first frame remains unknown. WebKit 26.6 canvas/playing/progress were 218/211/569 ms; action and Worker assertions failed. Task elapsed time is not CPU usage. No zero-cost, long-term or cross-platform claim. 回调到达不能代表屏幕显示；无可靠帧回调保持未知。WebKit 动作及 Worker 断言曾失败；任务耗时不是 CPU，未证明零开销、长期稳定性或跨端精度。

普通测试 / Local tests: `node --test test/local-qoe.mjs` from player/. After build: `tsc --strict --noEmit --target ES2022 --module NodeNext test/local-qoe.ts`.
