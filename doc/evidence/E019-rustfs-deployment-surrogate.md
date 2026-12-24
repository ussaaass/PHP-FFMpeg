# E019：RustFS 部署仿真与发布生命周期
# E019: RustFS deployment surrogate and publication lifecycle

日期：2026-12-24。代码基线：`4e6fe5173debe2b342020f27241f06c54e8772f4`。环境：macOS Docker、RustFS 镜像 `rustfs/rustfs@sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2`、Node 26.15.0、Chrome 159.0.8154.113。
Date: 2026-12-24. Code baseline: `4e6fe5173debe2b342020f27241f06c54e8772f4`. Environment: macOS Docker, RustFS image `rustfs/rustfs@sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2`, Node 26.15.0 and Chrome 159.0.8154.113.

执行：在已有 RustFS Docker 环境中临时启动隔离容器和 bucket，运行 `node test/ump-rustfs.mjs --resume`。测试使用独立随机凭据，结束时删除 bucket 和容器。
Steps: start an isolated temporary container and bucket in the local RustFS Docker environment and run `node test/ump-rustfs.mjs --resume`. The test uses independent random credentials and deletes the bucket and container at completion.

结果：完整上传、跨分片 Range 和取消通过；模拟 SIGKILL 后恢复上传并复用首个 5,242,880 字节分片；`spool.bin` 两个分片共 5,275,648 字节，完成和读回通过；恢复流程保留 8 个已提交对象，删除 1 个孤儿对象，完成 20 次 Range 读取、48 个 UMP 单元校验和 24 个媒体对象处理；临时 bucket 删除通过。
Result: multipart completion, cross-part Range and cancellation passed. The simulated SIGKILL recovery reused the first 5,242,880-byte part. `spool.bin` completed with two parts totaling 5,275,648 bytes and readback passed. The recovery flow retained eight committed objects, removed one orphan, completed 20 Range reads, authenticated 48 UMP units and processed 24 media objects. Temporary bucket deletion passed.

复验：从包含新增 `--publication` 用例的工作副本进入 `player/`，使用本地 `rustfs-container` 的镜像、`node:22-alpine`、`nginx:stable-alpine`、Chrome 和已装依赖。可选依赖用 `npm install --no-save --package-lock=false @aws-sdk/client-s3@3.1197.0 @aws-sdk/s3-request-presigner@3.1197.0` 安装。分别运行 `node test/ump-rustfs.mjs` 加 `--resume`、`--faults`、`--publication`、`--hd-play --cdn`，另跑 `npm run test:ump-cdn-lifecycle`。
Replay from `player/` in a checkout containing the added `--publication` case. Use the local `rustfs-container` image, `node:22-alpine`, `nginx:stable-alpine`, Chrome and installed dependencies. Install optional dependencies with `npm install --no-save --package-lock=false @aws-sdk/client-s3@3.1197.0 @aws-sdk/s3-request-presigner@3.1197.0`. Run `node test/ump-rustfs.mjs` separately with `--resume`, `--faults`, `--publication` and `--hd-play --cdn`, then `npm run test:ump-cdn-lifecycle`.

发布：单写者逐对象读回并比对媒体与描述后更新 `current`。B 缺 `meta.bin` 时指针保持 A。切至 B 后用旧签名地址并发读取 A 的 6 个对象，全部返回 206 且字节一致。回退 A、重发 B、删除 A 后逐项确认 404，B 仍完整。取消、回执、描述及丢失响应四项故障均未发布，无残留对象或未完成上传。独立代理用例确认 A 可回退、退役后拒绝、B 缓存仍可用，回源恢复时八次请求只补取一次。
Publication: a single writer checked media and descriptor bytes before updating `current`. Missing B `meta.bin` left A current. After switching to B, six concurrent reads using A’s earlier signed URLs returned 206 and matching bytes. Rollback to A and republishing B succeeded. Every deleted A object returned 404 and B remained intact. Cancellation, receipt, descriptor and lost-response faults left no release, objects or pending uploads. A separate proxy test confirmed rollback to A, denial after retirement and continued B cache hits, with one refill for eight requests during origin recovery.

缓存：RustFS 经 Nginx 在 Chrome 播放 1080p、2160p，均验证 36 个单元，结束和缓冲终点均为 32.36 秒。下表为 1 MiB 切片重放的媒体字节；256 KiB、1 MiB 和 4 MiB 三种切片热重放均无新增回源。拖动轨迹含重复请求，按顺序重放。
Cache: Chrome playback via Nginx and RustFS verified 36 units per resolution at 1080p and 2160p, with playback and buffer ends at 32.36 s. The table reports media bytes for 1 MiB slices. Warm replays added zero origin bytes at 256 KiB, 1 MiB and 4 MiB. Seek traces include duplicates and replay sequentially.

| 分辨率 / Height | 轨迹 / Trace | 请求 / Ranges | 客户端 / Client | 冷回源 / Cold origin | 热回源 / Warm origin |
| --- | --- | ---: | ---: | ---: | ---: |
| 1080p | sequential | 22 | 21928669 | 22298876 | 0 |
| 1080p | seek | 118 | 86518806 | 24088406 | 0 |
| 2160p | sequential | 22 | 68866059 | 69493146 | 0 |
| 2160p | seek | 132 | 289888042 | 73042922 | 0 |

结论：负责人批准 UMP 并指定 RustFS 为本项目部署验收目标，上述范围通过。UMP 仍使用实验入口，独立安全评审另计。未验证多写者争用、跨区域传播、生产 TLS 与签名服务或其他 CDN；保留 [If-Range 偏差](README.md#e009)。
Conclusion: the owner approved UMP and selected RustFS as the project deployment target. The checks above passed. UMP retains experimental entry points; independent security review remains separate. Multiple writers, regional propagation, production TLS and signing services and other CDNs were not tested. The [If-Range deviation](README.md#e009) remains.
