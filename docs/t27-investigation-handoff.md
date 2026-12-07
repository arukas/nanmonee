# T27 定位记录：Vision 分段头导致的内容差异

更新日期：2026-10-23。T27 已完成：根因确定、最小修复构建 `v1.13-nanmonee-vision.1` 在 node-host 实机回归通过，临时环境与数据已清理。T34（本地记录） 已在生产主机 panel-host.example.com 使用该构建完成双客户端及 40 条分段头内容流回归；临时节点已清理。构建参数与摘要见 [构建说明](modules/node-backend-build.md) 与 `patches/xboard-node-v1.13/build-vision.1.json`；本文保留 T27 的定位过程与证据入口。

## 最终结论

根因：固定依赖 `sing-vmess v0.2.8-0.20250909125414-3aed155119a1` 的 `vless/vision.go` 中，`VisionConn.unPadding` 在帧边界直接切片 `buffer[bufferIndex:bufferIndex+5]` 读取 5 字节 Vision 填充头。该头跨两次 Read 时，Go 对切片的二路切片以 cap 为上界，复用读缓冲 `len < cap` 时不 panic，而是越过长度的剩余容量读到上一次读取残留的旧字节；用真假混合的 5 字节解析出错误的命令/内容/填充长度，把头部残字节注入内容流或吞掉真实内容。

修复：与上游提交 `9b95ab8c9478f8e8ebe5758d325ec8cda8197c5c`（客户端 sing-box v1.14.3 已携带）等价的最小修复——`VisionConn` 增加 `paddingHeader [5]byte` / `paddingHeaderLen` 字段，跨读取累积凑满 5 字节再解析。通过 `go.mod` 的 `replace github.com/sagernet/sing-vmess => ./third_party/sing-vmess` 引入固定版本完整副本，仅 `vless/vision.go` 改动并新增回归测试，`go.sum` 不变。补丁为 `patches/xboard-node-v1.13/0004-vision-split-header.patch`（SHA-256 `1e382be71965823402308d8c27d54a82ebdf66876dbae73bf31219f4f5019e72`）。

偶发性解释：只有 5 字节头恰好跨两次 Read 才触发。全边界扫描 10676 个两分块位置中恰好 12 个头部分段边界失败；这解释了此前 127 条短连接探针通过、第 128 条才捕获差异，也印证了「多次大流量通过不能证明问题已解决」。

## 实机证据（node-host，2026-10-19）

T24 的原始异常发生于 2026-10-19 23:51:54 UTC，当时未保留差异样本，不能断言与本次完全相同根因；T27 捕获的是同一类合成上传内容异常，证据如下。

服务端事件（流 `f68ba0f317834c1e99676d0cc8519949`，sing-box 上传 131072 字节全 `x`、期望下载 32 字节）：

| 字段 | 值 |
| --- | --- |
| stage / status | `upload` / `mismatch` |
| offset | `94192` |
| received_bytes | `101579` |
| actual_chunk_sha256 | `46c7eb16f4f4e28eaef452770b251e6feddb2aeed50856f82c29f8fe85edc7c5` |
| expected_chunk_sha256 | `c97199d5896ecdc8004b0114bb7f89eb6f8621bb68e0586a4cdfc686da420710` |
| partial_sha256 | `c7893f96c3319f0f6054c7e2b3c95cee123fdc81520179c4bf62bc5b0e90f83a` |

逐字节对应：服务端在 94192 处多出 3 字节 `00 00 fd`——正是 Vision 头 `{command=0, content=4096, padding=253}`（字节序列 `00 10 00 00 fd`）被 2+3 截断后泄漏进内容流的尾部三字节。本地证据 `storage/app/private/t27-reports/header-probes/f68ba0f317834c1e99676d0cc8519949-upload-difference.json`。私密差异样本只来自合成负载，不含真实用户数据。

## 确定性回归（修复前失败、修复后通过）

回归测试 `vless/vision_split_header_nanmonee_test.go`（白盒 package vless，已随 0004 补丁进入 `third_party/sing-vmess`），用模拟复用读缓冲的分段喂入构造 `len < cap` 且剩余容量保留旧字节的场景：

- 头在第 1/2/3/4 字节处分段 × 残留旧字节 `0x78`/`0x00`：修复前 8/8 矩阵失败；修复后与上游修复版 `v0.2.9-0.20260929152519-9b95ab8c9478` 均全部通过。
- 实机场景复现：按 node-host 捕获的 2+3 截断精确得到 `got 0000fd7878…, want 7878…`。
- 全边界扫描：10676 个两分块边界中恰好 12 个头部分段边界失败（3075–3078、7429–7432、8434–8437）。
- `-race` 通过；`go vet` 两条 unsafe.Pointer 提示为上游既有（新旧版同有）。

## 修复构建与实机回归（vision.1）

`v1.13-nanmonee-vision.1`：66818210 字节，Linux amd64-v1，CGO disabled，SHA-256 `9cf23e90496ce97ec753226682b68377dabe1c179ada792e851eebb1b150b60f`；固定镜像 golang:1.26.8，同参数两次构建摘要一致（可复现）。对应源码 146 份，规范化树 SHA-256 `5ff4bb226f50db42b54ac560fd4af8b79dab91ddeaace6dd7f232c69590a98cc`；后端 11 个内部包 `-race` 通过。完整参数见 `patches/xboard-node-v1.13/build-vision.1.json`。

node-host 回归（vision.1 二进制、同一固定双客户端 Mihomo v1.19.32 / sing-box v1.14.3）：

- 修复前在第 128 条 sing-box 探针失败的同一短连接循环：2000×2 = 4000 条分段头探针全部逐字节通过（server:ok 4000 + client:ok 4000）。
- 11 条大流量矩阵（双客户端 1 GiB 上/下行、64 MiB 碎片计数、并发 1 GiB、direct 对照及原始小流）全部通过。
- 两成员收据/每日/当前周期计量一致，待发为 0。

报告：本地 `storage/app/private/t27-reports/vision.1/`（`vision-check.json`、`header-probes-events.jsonl`、`matrix-events.jsonl`，0600）；远端 `/opt/nanmonee-t27-20261020/reports/`（root-only，含二进制、146 份源码、四项补丁、构建/源码摘要与驱动脚本）。

## 未纳入本次修复的独立候选

旧版 `reshapeBuffer` 对大于 65535 字节的单次写入会生成超出 16 位内容长度的分段（独立副本测试在 69632/131072 输入下失败）。真实路径中双客户端复制循环的写入不触发该溢出，上游新版已另行修复；如需消除该潜伏缺陷，应单独评估升级或补丁，不与本次根因修复混淆。

## 固定版本

- 节点后端 `v1.13-nanmonee-vision.1`（上游提交 `0a29338e1f102a462363ce3527417029f89bab28` + 0001–0004 补丁），嵌入 cedar2025/sing-box `v1.14.0-alpha.2.0.20260316103356-2e665cb7e295`。
- 修复前后端使用 github.com/sagernet/sing-vmess `v0.2.8-0.20250909125414-3aed155119a1`、sing v0.8.2；vision.1 以本地 replace 副本修复前者。
- 客户端 Mihomo v1.19.32、sing-box v1.14.3（后者使用 sing-vmess `v0.2.9-0.20260929152519-9b95ab8c9478`，已含上游修复）。

## 环境与清理状态

- node-host 隔离目录 `/opt/nanmonee-t27-20261020/`（0700）保留二进制、源码、补丁与报告；回退即选回保留的 access.1 产物，原官方/T13/T14/T15 构建不覆盖。
- 临时管理员、两名成员、节点、访问组、模板、订阅配置按精确 ID 清理，零残留；原 5 个服务主 PID 不变，测试端口全关，state.json/api.json/配置/私钥日志等秘密已删除。
- T27 验收时原固定后端及双客户端二进制保持原样，生产未部署本修复；后续生产主机回归由 T34 完成。
- 本地 `storage/app/private/t27-fixtures.php` 是忽略提交的夹具脚本，复用前需重新创建隔离夹具。
- 本任务提交仅含 0004 补丁、构建清单、`tests/Support/stream-integrity.py` 与文档；未混入其他会话或用户的既有改动。
