# 偏差与自定义约束
# Deviations and custom constraints

**服务器偏差。** [RFC 9110 §13.1.5](https://www.rfc-editor.org/rfc/rfc9110.html#section-13.1.5) 要求失配时忽略 Range。[E009](../evidence/README.md#e009) 的 206 与此不符。按 [ADR-0009](../decisions/README.md#adr-0009) 拒绝版本变化；新版本通过匹配和失配对照后另记结论。
**Server deviation.** [RFC 9110 §13.1.5](https://www.rfc-editor.org/rfc/rfc9110.html#section-13.1.5) requires ignoring Range on mismatch. The 206 in [E009](../evidence/README.md#e009) differs. Reject changed versions per [ADR-0009](../decisions/README.md#adr-0009); record a new result once a successor passes both controls.

**项目扩展。** V2 对象不能直接作为明文 fMP4 追加。播放器先还原标准媒体字节。保留序号、强 ETag 必需、只接收 avc1/hvc1 和内存预算都不是通用 HLS 要求。项目向量只检验互操作，不能替代算法认证或协议安全评估。
**Project extensions.** V2 objects cannot be appended as clear fMP4. The player first restores standard media bytes. A reserved sequence, mandatory strong ETags, avc1/hvc1-only input and memory budgets are not universal HLS requirements. Project vectors check interoperation, not algorithm certification or protocol security.

**实现限制。** [E001](../evidence/README.md#e001) 支持保守默认值，不足以判定 MSE 违规。原始负例待升级时重建；已通过的整片测试不能关闭这一项。
**Implementation limit.** [E001](../evidence/README.md#e001) motivates a conservative default but does not establish an MSE violation. Rebuild the negative control on upgrade; whole-segment passes cannot close this item.
