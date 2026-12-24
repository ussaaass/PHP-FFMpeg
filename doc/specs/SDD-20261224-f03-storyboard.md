# F03 雪碧图与进度条预览
# F03 storyboards and seek previews

状态：Implementing。2026-12-24，基线 `c5fa7ac9`。仅新增可选接口，不修改 V2、UMP、媒体索引或恢复绑定。
Status: Implementing. 2026-12-24, baseline `c5fa7ac9`. Additive opt-in APIs leave V2, UMP, media indexes and recovery bindings unchanged.

`FFMpeg\Preview\Storyboard::generate` 接收可信不可变本地文件和不存在的输出目录。按首个非封面视频轨从零开始，每隔整数秒取一帧，等比留边至 160×90。默认 JPEG，显式 WebP 必须通过 F01 试跑。失败清理新目录，不覆盖旧产物。
`FFMpeg\Preview\Storyboard::generate` accepts a trusted immutable local file and a new directory. Sample the first non-cover video from zero at whole-second intervals, fitting into 160×90 cells with padding. Default to JPEG; explicit WebP requires an F01 trial. Clean up failed output and never overwrite existing assets.

`index.json` 与 `index.vtt` 共用毫秒半开区间、相对文件名及像素坐标。应用仅在成功返回后发布，索引和图片均为明文，必须独立鉴权。`attachStoryboard` 绑定应用进度条和画布，按会话缓存有限页，授权撤销时销毁。加载失败隐藏预览，不影响播放。
`index.json` and `index.vtt` share half-open millisecond intervals, relative names and pixel rectangles. Publish only on success. Protect both plaintext indexes and sheets separately. `attachStoryboard` binds an application seek bar and canvas with bounded per-session caching. Dispose on revocation. Hide failed previews without interrupting playback.

验收：23 秒每 5 秒一格，2×2 两页、五段、尾段 3 秒；验证短片、整除、跨页、缓存淘汰、鼠标、触摸和拒绝访问。回退时解绑并停发预览。
Acceptance: 23 seconds at five-second intervals gives two 2×2 sheets, five cues and a three-second tail. Check short and exact durations, page transitions, eviction, mouse, touch and denial. Roll back by detaching and withdrawing previews.
