# 来源登记表
# Source register

归档基线 2026-12-21。`living` 表示可变入口，`catalog` 仅供定位，均不表示已审阅全文。`context` 只作背景。编号条款按所列版本解释。[使用权限](LICENSES.md)
Archive baseline 2026-12-21. `living` denotes mutable references and `catalog` a locator only; neither implies full-text review. `context` is background. Read clause numbers against the indicated edition. [Rights](LICENSES.md)

| ID | 来源 / Source | 版本或性质 / Revision or class | 范围 / Scope |
| --- | --- | --- | --- |
| HLS | [RFC 8216](https://www.rfc-editor.org/rfc/rfc8216.html) | 2017 Informational | §§3.3, 4.3.2.2, 4.3.2.5, 4.3.4.2, 7; §4.1 peak rates |
| NEXT | [HLS second edition](https://www.ietf.org/archive/id/draft-pantos-hls-rfc8216bis-22.txt) | draft -22 expired 2026-11-02 | context; check [successors](https://datatracker.ietf.org/doc/draft-pantos-hls-rfc8216bis/) |
| HTTP | [RFC 9110](https://www.rfc-editor.org/rfc/rfc9110.html) | 2022 Internet Standard | §§8.8.3, 13.1.5, 14, 15.3.7, 15.5.17; supersedes RFC 7233 |
| CACHE | [RFC 9111](https://www.rfc-editor.org/rfc/rfc9111.html) | 2022 Internet Standard | §§3.3–3.4 incomplete responses and combining ranges |
| URI | [RFC 3986](https://www.rfc-editor.org/rfc/rfc3986.html) | 2005 | §5 reference resolution |
| CODECS | [RFC 6381](https://www.rfc-editor.org/rfc/rfc6381.html) | 2011 | §3 codecs parameter; not HEVC device support |
| BMFF | [ISO/IEC 14496-12](https://www.iso.org/search.html?q=14496-12) | catalog | ISO base media file format |
| AVC | [ISO/IEC 14496-15](https://www.iso.org/search.html?q=14496-15) | catalog | NAL unit structured video sample entries |
| CMAF | [ISO/IEC 23000-19](https://www.iso.org/search.html?q=23000-19) | catalog | context; no CMAF claim |
| APPLE | [Apple HLS authoring](https://developer.apple.com/documentation/http-live-streaming/hls-authoring-specification-for-apple-devices) | living vendor guidance | device authoring, sample entries |
| AES | [FIPS 197](https://csrc.nist.gov/pubs/fips/197/final) | 2023 update | AES primitive |
| CTR | [SP 800-38A](https://csrc.nist.gov/pubs/sp/800/38/a/final) | 2001 | §6.5, appendix F.5 |
| MAC | [RFC 2104](https://www.rfc-editor.org/rfc/rfc2104.html) | 1997 | §2 HMAC |
| KAT | [RFC 4231](https://www.rfc-editor.org/rfc/rfc4231.html) | 2005 | §4 HMAC test cases, context |
| KDF | [RFC 5869](https://www.rfc-editor.org/rfc/rfc5869.html) | 2010 | §2 HKDF, appendix A examples |
| AEAD | [RFC 5116](https://www.rfc-editor.org/rfc/rfc5116.html) | 2008 | context only; V2 is not a registered AEAD |
| MSE | [Media Source Extensions](https://www.w3.org/TR/media-source/) | 2016 Recommendation | SourceBuffer, append and end of stream |
| MP4 | [ISO BMFF byte stream](https://www.w3.org/TR/mse-byte-stream-format-isobmff/) | living TR | §§3–4 init and media |
| WEBCRYPTO | [Web Cryptography](https://www.w3.org/TR/WebCryptoAPI/) | 2017 Recommendation | SubtleCrypto |
| CAPS | [Media Capabilities](https://www.w3.org/TR/media-capabilities/) | living TR | decodingInfo predictions |
| HTML | [HTML](https://html.spec.whatwg.org/multipage/media.html) | living | media events and playback |
| DOM | [DOM](https://dom.spec.whatwg.org/) | living | dispatch, AbortSignal |
| FETCH | [Fetch](https://fetch.spec.whatwg.org/) | living | CORS and response headers |
| STREAM | [Streams](https://streams.spec.whatwg.org/) | living | reader cancellation |
| ANDROID | [Android media formats](https://developer.android.com/media/platform/supported-formats) | living vendor guidance | platform, not per-device browser support |
| BCD | [MDN compatibility data](https://github.com/mdn/browser-compat-data) | living dataset | API availability, not playback |
| HJS | [hls.js](https://github.com/video-dev/hls.js/tree/v1.7.3/src) | 1.7.3 implementation | loader, ABR, recovery and demux |
| FF | [FFmpeg formats](https://ffmpeg.org/ffmpeg-formats.html) | living implementation | MOV fragmentation and HLS muxers |
| S3 | [S3 GetObject](https://docs.aws.amazon.com/AmazonS3/latest/API/API_GetObject.html) | living vendor API | Range; no RustFS parity inferred |
| RUST | [RustFS](https://github.com/rustfs/rustfs) | 1.0.4 tested implementation | isolated storage only |
