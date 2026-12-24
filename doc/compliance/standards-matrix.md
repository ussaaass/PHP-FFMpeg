# 从条款到可观察行为
# From clause to observable behavior

首列对应[来源表](../standards/SOURCES.md)，状态只描述该行的检查范围。`Verified` 为给定条件下实测，`Partial` 为部分验证，`Specific` 为实现特性，`Custom` 为项目约束，`Deviation` 为观察到的偏差，`Pending` 为待验。详见[平台](compatibility-matrix.md)和[偏差](known-deviations.md)。
First column keys the [register](../standards/SOURCES.md). Status applies only to the named check. `Verified` means observed under stated conditions, `Partial` incomplete coverage, `Specific` implementation behavior, `Custom` project policy, `Deviation` observed divergence and `Pending` untested. See [platforms](compatibility-matrix.md) and [deviations](known-deviations.md).

| 来源 / ID | 条款与实现 / Clause and implementation | 决策 / Decision | 证据 / Evidence | 状态 / Status |
| --- | --- | --- | --- | --- |
| HLS | §§4.3.2.2, 4.3.2.5, 7 [MAP + BYTERANGE offsets](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) | [ADR-0003](../decisions/README.md#adr-0003) | [E003](../evidence/README.md#e003), [E008](../evidence/README.md#e008) | Verified |
| HLS | §4.1 [peak windows](../../experiments/hls-ctr-v2-acceptance/package-fixtures.php) | [ADR-0005](../decisions/README.md#adr-0005) | [E005](../evidence/README.md#e005) | Partial |
| CODECS, AVC, APPLE | [avc1/hvc1 allowlist](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/InitVideoCodecValidator.php) | [ADR-0005](../decisions/README.md#adr-0005) | [E005](../evidence/README.md#e005) | Custom |
| BMFF, MP4, FF | §§3–4 [init and sync cuts](../../experiments/hls-ctr-v2-acceptance/slice-fmp4-hls.php) | [ADR-0007](../decisions/README.md#adr-0007) | [E004](../evidence/README.md#e004) | Partial |
| FF | [stage after encoding](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/MediaPlaylistPackager.php) | [ADR-0002](../decisions/README.md#adr-0002) | [E016](../evidence/README.md#e016) | Verified |
| AES, CTR, MAC, KDF, WEBCRYPTO | [PHP](../../src/FFMpeg/Format/Hls/Encryption/CtrHmacV2/Encryptor.php) + [Worker](../../player/src/v2-record-worker.js) | [ADR-0001](../decisions/README.md#adr-0001) | [E017](../evidence/README.md#e017) | Custom |
| HLS | [V2 init sequence](../../player/src/v2-fragment-loader.js) | [ADR-0004](../decisions/README.md#adr-0004) | [E017](../evidence/README.md#e017), [E008](../evidence/README.md#e008) | Custom |
| HTTP, STREAM | §§14, 15.3.7 [206, bounds and cancellation](../../player/src/v2-fragment-loader.js) | [ADR-0009](../decisions/README.md#adr-0009) | [E008](../evidence/README.md#e008) | Verified |
| HTTP, RUST | §13.1.5 [If-Range guard](../../player/src/v2-fragment-loader.js) | [ADR-0009](../decisions/README.md#adr-0009) | [E009](../evidence/README.md#e009) | Deviation |
| HTTP, S3, RUST, CACHE | [RustFS publication and recovery](../../player/test/ump-rustfs.mjs), [slice replay](../../player/test/ump-store-cdn.mjs) | [ADR-0002](../decisions/README.md#adr-0002) | [E019](../evidence/README.md#e019) | Verified |
| HTTP, S3, RUST | §15.5.17 [416 and large offsets](../../experiments/hls-ctr-v2-acceptance/verify-rustfs.php) | [ADR-0003](../decisions/README.md#adr-0003) | [E010](../evidence/README.md#e010), [E011](../evidence/README.md#e011) | Verified |
| CACHE, URI, FETCH | [production cache and CORS](../../player/README.md#http-delivery) | [ADR-0009](../decisions/README.md#adr-0009) | [E009](../evidence/README.md#e009) | Pending |
| HJS, MSE | [progressive delivery](../../player/src/index.js) | [ADR-0006](../decisions/README.md#adr-0006) | [E001](../evidence/README.md#e001), [E002](../evidence/README.md#e002) | Specific |
| HJS | [buffer targets](../../player/src/index.js) | [ADR-0008](../decisions/README.md#adr-0008) | [E006](../evidence/README.md#e006), [E007](../evidence/README.md#e007) | Custom |
| CAPS, ANDROID, BCD | [runtime checks](../../player/src/index.js) | [ADR-0010](../decisions/README.md#adr-0010) | [E013](../evidence/README.md#e013) | Partial |
| HTML, DOM | [decode and pause](../../player/src/media-recovery.js) | [ADR-0011](../decisions/README.md#adr-0011) | [E012](../evidence/README.md#e012), [E014](../evidence/README.md#e014) | Verified |
| HJS | [fragment deadlines](../../player/src/error-classification.js) | [ADR-0011](../decisions/README.md#adr-0011) | [E015](../evidence/README.md#e015) | Specific |
| HTML, MSE | [software A/V timing and media timeline](../../player/test/ump-av-sync.mjs) | [ADR-0011](../decisions/README.md#adr-0011) | [E018](../evidence/README.md#e018) | Partial |
