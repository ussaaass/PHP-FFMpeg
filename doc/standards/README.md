# 标准与来源
# Standards and sources

[来源表](SOURCES.md)给出查证入口，[授权策略](LICENSES.md)决定能保存什么，[矩阵](../compliance/standards-matrix.md)记录实际采用的部分。
The [register](SOURCES.md) identifies the references, the [rights policy](LICENSES.md) governs retention, and the [matrix](../compliance/standards-matrix.md) identifies the parts used.

读法：RFC 9110 解释验证器失配时服务器应如何处理 Range；要求每次都有强验证器是本项目的策略；RustFS 返回 206 是一次带版本的观察。三者可以同时成立。
Reading example: RFC 9110 defines server handling of Range on validator mismatch. Requiring a strong validator every time is our policy. A RustFS 206 is a versioned observation. All three statements can be true at once.

新增行格式：标识、带链接的发布物、版本或动态基线、条款及用途。替代版本另起一行，保留旧标识。复核时查勘误、替代关系和授权；可达性检查不代表完成复核。
Row template: ID, linked publication, revision or living baseline, clause and use. Give a successor its own row and retain the old ID. Check errata, succession and rights at review; reachability alone is not review.
