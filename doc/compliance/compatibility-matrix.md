# 验收边界
# Acceptance boundaries

| 环境 / Platform | 证据 / Evidence | 结论 / Scope |
| --- | --- | --- |
| macOS Chrome 159.0.8154.110, hls.js 1.7.3 | [B55](../evidence/observations.json) | 31 single + 30 multi, historical |
| Desktop Chrome, B56–B58 | [§26](../specs/SDD-20261220-hls-ctr-hmac-v2-byterange-single-file.md) | 13 single + 12 multi, targeted |
| Android Chrome, iOS Safari | [E013](../evidence/README.md#e013) | Desktop simulation only; devices pending |
| HEVC, 1080p | [E005](../evidence/README.md#e005) | Upscaled; native high-bitrate input pending |
| RustFS 1.0.4 | [E009](../evidence/README.md#e009), [E010](../evidence/README.md#e010), [E019](../evidence/README.md#e019) | Project target passed recovery, Range, cache replay, switch, rollback and cleanup; If-Range deviation remains |
| Production CDN | [HTTP contract](../../player/README.md#http-delivery) | Pending |

真机记录系统、浏览器、设备、编码、首帧、跳转后进度、暂停、回退及自然结束。生产记录冷缓存、热缓存和并发跳转时客户端与回源字节、缓存命中、对象上限、跨域可见标头；切换版本后旧会话须能读完旧对象。
Record OS, browser, device, codec, first frame, post-seek progress, pause, fallback and natural completion on actual devices. In production record client and origin bytes, cache hits, size limits and exposed cross-origin headers on cold, warm and concurrent seeks. Old sessions must finish reading the prior objects after a version switch.
