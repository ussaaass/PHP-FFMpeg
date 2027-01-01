# F22 synthetic color fixtures / F22 合成色彩夹具

Source: this fork, F22 `35bb8b6a019e4a6c8a19ac7ee5d9b39b1d6869a3`, first inventory SHA-256 `6fcc3163749e8e4a91e98e4a644928dd70d5bd582c7df051978c6136df67280d`. Fork additions are governed by LICENSE-ADDITIONS. These generated inputs contain no commercial movie excerpts. Dynamic metadata controls are structural injections, not licensed format samples.

来源为本项目上述 F22 提交的首轮合成数据，适用 LICENSE-ADDITIONS。无商业影片片段。动态元数据为结构注入，仅测试拒绝路径。

|Original folder / 原目录|MP4 stems / 文件名|
|---|---|
|sources|chalk, dusk, ember|
|pilot|bare|
|bounds4|extra, ten|
|core/negatives|conflict, dv8_1, icc, middle, missing|

Run `php vendor/bin/phpunit --filter testHistoricalSignalsAndStops` from the repository. The checkout provides all 11 files. An optional COLOR_VECTORS directory must match the same SHA256SUMS. Missing or altered inputs fail. Git archives exclude tests/.

在仓库根执行以上命令。默认使用仓内 11 个文件，显式 COLOR_VECTORS 也必须符合相同摘要；缺失或变动即失败。Git 导出排除 tests/。
