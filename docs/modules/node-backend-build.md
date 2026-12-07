# 固定节点修复构建

日期：2026-10-21。VLESS 当前要求 T27 的 `v1.13-nanmonee-vision.1`，在 T15 的 `v1.13-nanmonee-access.1` 基础上修复 Vision 读取路径的分段头缺陷（T27 根因）；后端、内嵌内核和客户端版本分别锁定。下方保留 T15/T14/T13 的历史构建及有限回退记录。

## TUIC v5 身份与认证修复构建（T31）

TUIC 使用独立的 `v1.13-nanmonee-tuic.1`，在 access.1 基线上将缓存 QUIC 会话绑定稳定用户名，并同步替换 TUIC 的身份/密码映射，握手确认 `nanmonee-tuic-identity-v1`。固定 v5，默认 `h3` / `cubic`，客户端使用 native UDP、关闭 0-RTT。源码、补丁、可复建摘要及双客户端结果见 [T31 说明](tuic.md)和[构建清单](../../patches/xboard-node-v1.13/tuic/build-tuic.1.json)。各协议继续使用自己的固定构建，本项不合并 T27 / T29 / T30 的内核补丁。

## AnyTLS 认证修复构建（T30）

AnyTLS 使用独立的 `v1.13-nanmonee-anytls.1`，基于 access.1 保留 T13—T15 修复，在固定 `sing-anytls v0.0.11` 中同步发布用户快照和流关闭错误，握手确认 `nanmonee-anytls-auth-v1`。源码、补丁、构建摘要和实机结果见 [T30 说明](anytls.md)与[构建清单](../../patches/xboard-node-v1.13/anytls/build-anytls.1.json)。它不合并 T27 Vision 或 T29 Hysteria2 补丁，各协议继续使用各自固定组合。

## Hysteria2 身份修复构建（T29）

Hysteria2 使用独立的 `v1.13-nanmonee-hysteria2.1`，基于 access.1 保留 T13—T15 修复，在固定内核中将 QUIC 会话绑定稳定成员身份，握手确认 `nanmonee-hysteria2-identity-v1`。源码、补丁、构建摘要和完整实机结果见 [T29 说明](hysteria2.md)与[构建清单](../../patches/xboard-node-v1.13/hysteria2/build-hysteria2.1.json)。该构建按 Hysteria2 组合验收，VLESS 的 Vision 修复继续使用下方 T27 构建。

## 当前 Vision 修复构建（T27）

同一上游提交 `0a29338e1f102a462363ce3527417029f89bab28`，依次应用 0001—0003 及 [`0004-vision-split-header.patch`](../../patches/xboard-node-v1.13/0004-vision-split-header.patch)。完整参数和摘要见 [`build-vision.1.json`](../../patches/xboard-node-v1.13/build-vision.1.json)。公开补丁已脱敏一处测试注释。清单区分公开补丁摘要与历史构建摘要。

根因：固定依赖 `sing-vmess v0.2.8-0.20250909125414-3aed155119a1` 的 `vless/vision.go` 中，`VisionConn.unPadding` 在帧边界直接取 `buffer[bufferIndex:bufferIndex+5]`。5 字节 Vision 填充头被两次 Read 截开时，该切片表达式在 `len < cap` 的读缓冲上不 panic，而是越过长度的剩余容量读取上一次读取留下的旧字节（Go 对切片的二路切片以 cap 为上界），用真假混合的 5 字节解析出错误的命令/内容/填充长度，向内容流注入头部残字节或吞掉真实内容。上游修复提交 `9b95ab8c9478f8e8ebe5758d325ec8cda8197c5c`（客户端 sing-box v1.14.3 已携带）改为 `paddingHeader`/`paddingHeaderLen` 跨读取累积。

实机证据（node-host，2026-10-19）：sing-box 128 KiB 全 `x` 合成上传在服务端 94192 字节处首次差异，实际收到 3 字节 `00 00 fd`——正是头 `{command=0, content=4096, padding=253}` 被 2+3 截断后泄漏进内容流的尾部三字节，与确定性回归逐字节一致。

| 项目 | 核对值 |
| --- | --- |
| 版本 / 构建时间 | `v1.13-nanmonee-vision.1` / `2026-10-20T01:44:02Z` |
| 产物 | 66818210 字节，Linux amd64-v1，CGO disabled |
| 二进制 SHA-256 | `9cf23e90496ce97ec753226682b68377dabe1c179ada792e851eebb1b150b60f` |
| 对应源码 | 146 份，规范化树 SHA-256 `5ff4bb226f50db42b54ac560fd4af8b79dab91ddeaace6dd7f232c69590a98cc` |
| Go / 固定镜像 | 与 T14 相同的 Go 1.26.8 镜像及摘要 |
| 内嵌内核 | cedar2025/sing-box `v1.14.0-alpha.2.0.20260316103356-2e665cb7e295`，其余依赖不变 |
| 依赖修复方式 | `go.mod` 增加 `replace github.com/sagernet/sing-vmess => ./third_party/sing-vmess`；该目录为固定版本的完整副本，仅 `vless/vision.go` 改动并新增回归测试，`go.sum` 不变 |

0004 补丁新增固定副本与 `vless/vision_split_header_nanmonee_test.go` 确定性回归：填充头在第 1/2/3/4 字节处分段、读缓冲 `len<cap` 且剩余容量保留旧数据时断言内容无插入、丢失或截断，外加全边界扫描与实机场景复现。修复前 8/8 矩阵失败、10676 个两分块边界中恰 12 个头部分段边界失败、实机场景精确复现 `00 00 fd` 三字节注入；修复后全部通过，上游修复版亦通过同一测试。后端 11 个内部包 `-race` 通过，依赖回归在固定容器内 `-race` 通过；构建可复现（同参数两次构建摘要一致）。

node-host 实机回归（vision.1 二进制、同一固定双客户端 Mihomo v1.19.32 / sing-box v1.14.3）：2000×2 条分段头短连接（修复前在第 128 条 sing-box 探针处失败的同一循环）与 11 条大流量矩阵全部逐字节通过；收据/每日/当前周期一致，待发为 0。独立目录 `/opt/nanmonee-t27-20261020` 保留二进制、完整源码、四项补丁、构建/源码摘要与报告；原官方、T13、T14、T15 构建不覆盖，回退即选回保留的 access.1 产物。

另一独立候选未纳入本次修复：旧版 `reshapeBuffer` 对大于 65535 字节的单次写入会生成超出 16 位内容长度的分段（独立副本测试在 69632/131072 输入下失败）。真实路径中双客户端复制循环的写入不触发该溢出，上游新版已另行修复；如需消除该潜伏缺陷，应单独评估升级或补丁，不与本次根因修复混淆。

## 停权构建记录（T15）

同一上游提交 `0a29338e1f102a462363ce3527417029f89bab28`，依次应用 `0001-start-on-first-users.patch`、`0002-reliable-traffic.patch` 和 [`0003-enforce-access.patch`](../../patches/xboard-node-v1.13/0003-enforce-access.patch)。完整参数和摘要见 [`build-access.1.json`](../../patches/xboard-node-v1.13/build-access.1.json)。后端支持按 UUID 关闭 TCP/UDP、拦截撤权后才路由的旧身份、明确节点拒绝时清空授权，并保留累计用量和持久批次。

| 项目 | 核对值 |
| --- | --- |
| 版本 / 构建时间 | `v1.13-nanmonee-access.1` / `2026-10-18T07:00:35Z` |
| 产物 | 66818210 字节，Linux amd64-v1，CGO disabled |
| 二进制 SHA-256 | `5bbfa58b83cb5bb42bcc823451218649f1333ef39fb489f470341e07ad765887` |
| 对应源码 | 112 份，规范化树 SHA-256 `5f7539268e4cbae89eba80dc1133d29c957cf9f7b0af48986af368d55a6cf79a` |
| Go / 固定镜像 | 与下方 T14 相同的 Go 1.26.8 镜像及摘要 |
| 内嵌内核 / 依赖 | 与 T14 相同，未修改 go.mod/go.sum |
| 握手 | `nanmonee-access-v1` + `nanmonee-traffic-v1`，WebSocket 关闭 |

先按下方固定源码流程应用前两项补丁，再应用第三项；每项均先 `rtk git apply --check` 再 `rtk git apply`。继续用固定镜像、相同构建标签和目标环境，最后的构建命令改为：

```sh
rtk go build -mod=readonly -p=2 -trimpath -buildvcs=false -tags 'with_quic with_utls with_wireguard with_acme with_clash_api' -ldflags '-s -w -X main.version=v1.13-nanmonee-access.1 -X main.buildTime=2026-10-18T07:00:35Z' -o xboard-node-v1.13-nanmonee-access.1 ./cmd/xboard-node
```

第三补丁在 T14 完整源码上应用后，与上述 112 份对应文件逐一匹配。旧 T14 的阻塞读取/旧身份、失败重载后的撤权、UUID 错误日志和 HTTP 传输错误脱敏回归均失败，修复后全部 11 个内部包通过 `-race`；仍在 Linux arm64 容器测试，Linux amd64 构建在真实 VPS 运行。独立目录 `/opt/nanmonee-t15-20261018` 保留二进制、完整源码、三项补丁、构建/源码摘要及 MPL-2.0 来源与许可。原官方、T13 和 T14 构建不覆盖。

部署和回退必须匹配面板与后端：新握手双方校验停权协议，旧组合不能宣称具有本次断连能力。没有新增迁移，仍须保留共享 APP_KEY、数据库和整个队列目录；API 密钥轮换后更新本机配置，队列身份不变。具体默认轮询耗时、真实连接验收和通信故障限制见 [T15 模块](node-access.md)。

## 可靠上报构建记录（T14）

基于同一 Xboard-Node 提交 `0a29338e1f102a462363ce3527417029f89bab28`，依次应用 [`0001-start-on-first-users.patch`](../../patches/xboard-node-v1.13/0001-start-on-first-users.patch)和[`0002-reliable-traffic.patch`](../../patches/xboard-node-v1.13/0002-reliable-traffic.patch)。完整清单为 [`build-traffic.1.json`](../../patches/xboard-node-v1.13/build-traffic.1.json)，第二补丁基于 T13 修复源码，不能跳过第一补丁。

| 项目 | 本次核对值 |
| --- | --- |
| 版本 / 构建时间 | `v1.13-nanmonee-traffic.1` / `2026-10-18T05:47:21Z` |
| 产物 | 66,810,018 字节，Linux amd64-v1，CGO disabled |
| 二进制 SHA-256 | `2faa588055d74117a7d26cb0142b33158da8eac17f3c7f8389e5c4387a29a51a` |
| 对应源码 | 107 份文件，规范化树 SHA-256 `8bb51507b80c800b39edf2a741ec657cf5144d4008ac501cd3bca03c3985204a` |
| 源码摘要算法 | 按路径排序的 UTF-8 `SOURCE-SHA256SUMS`，每行 `<文件 SHA-256>  <相对路径>\n`，再对整份清单取 SHA-256 |
| Go / 镜像 | 1.26.8 / `golang:1.26.8@sha256:eb36c1664dd974cde625f736e02c204383deebe03977365caaec5bf49f794348` |
| 内嵌内核 | cedar2025/sing-box `v1.14.0-alpha.2.0.20260316103356-2e665cb7e295`，依赖版本未变 |
| 协议 | 握手和批次均为 `nanmonee-traffic-v1`，每批最多 1000 名成员 |

第二补丁实现持久批次、随机且不可变的 ID、精确确认、重启重发、限量排空及落盘所有权错误处理。正常退出先停内核、最后采样；内核重载保留 Tracker，避免累计数重置漏量。真实字节校准还发现 UDP 快速复制回调方向相反、可替换 Writer 导致计数绕过；修复留在现有内核适配层，不升级依赖。满 8 MiB 队列可继续排空旧批次，新样本保持内存所有权等待容量恢复。

UDP 的非对称 5/3 字节复制回归及真实 8 MiB 满载恢复回归均在修复前失败，修复后全部 11 个内部包通过 `-race`。磁盘/目录同步、确认删除写入失败、同目录双写、损坏文件、1001 用户拆批、错误确认和 Service 同步/异步所有权均有行为回归。单元/竞态在 Linux arm64 容器执行，Linux amd64 最终构建在 VPS 实际运行；源码、补丁、二进制和版本命令分别核对。

从固定原始源码应用两项补丁，再在固定 Go 容器中构建；源码和缓存使用独立目录，不提交二进制到应用仓库：

```sh
rtk git apply --check /path/to/nanmonee/patches/xboard-node-v1.13/0001-start-on-first-users.patch
rtk git apply /path/to/nanmonee/patches/xboard-node-v1.13/0001-start-on-first-users.patch
rtk git apply --check /path/to/nanmonee/patches/xboard-node-v1.13/0002-reliable-traffic.patch
rtk git apply /path/to/nanmonee/patches/xboard-node-v1.13/0002-reliable-traffic.patch
rtk go test -mod=readonly -p=2 -race -count=1 -tags 'with_quic with_utls with_wireguard with_acme with_clash_api' ./internal/...
rtk go build -mod=readonly -p=2 -trimpath -buildvcs=false -tags 'with_quic with_utls with_wireguard with_acme with_clash_api' -ldflags '-s -w -X main.version=v1.13-nanmonee-traffic.1 -X main.buildTime=2026-10-18T05:47:21Z' -o xboard-node-v1.13-nanmonee-traffic.1 ./cmd/xboard-node
```

构建前显式设置 `GOOS=linux GOARCH=amd64 GOAMD64=v1 CGO_ENABLED=0`；以 `rtk docker run` 的 `-e` 参数传入。严格复现还需核对清单中的模块、补丁及规范化源码摘要，不能只核对版本字符串。

VPS 独立目录为 `/opt/nanmonee-t14-20261018`，包含 `bin/`、完整对应 `source/`、两项补丁、`build.json`、源码摘要和 MPL-2.0 来源说明。补丁及新增 Go 源码按 MPL-2.0 提供；分发此构建时同时提供完整对应源码和许可，不标作原官方二进制。

部署须先执行两项 T14 增量迁移，再更新面板和此后端，保留原 APP_KEY、数据库及整个 `kernel.config_dir`。profile ID 不变，旧节点握手没有可靠协议时新面板返回 409。队列身份不包含 API 密钥，正确轮换后可继续重发；改变面板 URL、节点 ID 或队列目录会使用另一身份，必须先保留并处理原队列。

真实双客户端 TCP/UDP 计量、确认丢失后继续封批、SIGKILL 重启、重置后重放、实际写盘失败及旧组合回退见 [T14 流量验收](node-traffic.md)。原二进制与 T13 构建分别保留，原节点和 HAProxy 未替换。回退必须保留新表和队列，先停止业务流量；仅同步修复版配旧面板虽可代理，却不可靠记账，不能继续对外提供受控流量服务。

## 同步修复构建记录（T13）

日期：2026-10-18。本页记录 T13 真实联调发现的节点控制流程缺陷、最小补丁和独立构建。原版两个新回归均失败，修复后 11 个内部包的单元/竞态检查、Linux amd64 构建、真实双客户端及回退复验通过；原版 v1.13 未通过空用户恢复。

### 原版缺陷与补丁

基线为 [cedar2025/Xboard-Node `0a29338e1f102a462363ce3527417029f89bab28`](https://github.com/cedar2025/Xboard-Node/tree/0a29338e1f102a462363ce3527417029f89bab28)，原官方 Linux amd64 产物 SHA-256 为 `55bf71fa9d9f2048d3255ae7c0af929a41897ca7743f6ead34132a6ca4c79043`。实际 HTTPS 已返回两个有效用户，但从空用户启动的原进程始终没有监听代理端口。

根因在 `internal/service/service.go` 的 `applyUserUpdate`：先按旧用户状态调用 `ensureRunning`，旧状态为空时直接退出，从未接纳这次非空快照。修复仅把 `prepareUserState` 移到启动判断之前，启动失败时恢复先前用户、哈希与限速状态。沿用原后端、API、内核及所有依赖版本，不通过改变配置语义触发无关重载。

补丁为 [`0001-start-on-first-users.patch`](../../patches/xboard-node-v1.13/0001-start-on-first-users.patch)，SHA-256 `e121df94e39c1aa6902a0a94b887c5588dbfad4e45af897b76d5b7a5f441ee48`。补丁还新增两个回归测试：配置未变时首次非空轮询能启动内核；首次启动失败时回滚用户及限速状态。原有服务、控制流程和内核测试继续执行。

上游声明 MPL-2.0；补丁及新增 Go 测试按 [MPL-2.0](https://www.mozilla.org/MPL/2.0/) 提供，保留上游来源。分发构建时同时提供该固定上游源码和本补丁，不能把自编译产物标成原官方二进制。

### 构建约定

- 版本标识：`v1.13-nanmonee-sync.1`。
- 在开发机的官方 `golang:1.26.8` 容器构建，不在约 1 GiB 内存的 VPS 编译。镜像固定为 `golang:1.26.8@sha256:eb36c1664dd974cde625f736e02c204383deebe03977365caaec5bf49f794348`。
- 目标 `GOOS=linux GOARCH=amd64 GOAMD64=v1 CGO_ENABLED=0`，模块使用上游 `go.mod`/`go.sum` 并指定 `-mod=readonly`。
- 沿用上游 Linux 构建标签：`with_quic with_utls with_wireguard with_acme with_clash_api`。
- 通过 `-X main.version=v1.13-nanmonee-sync.1` 和明确的 UTC `main.buildTime` 标记构建；同时记录补丁摘要、源码文件摘要、Go 版本、完整产物 SHA-256 与依赖信息。

完整清单见 [`build-sync.1.json`](../../patches/xboard-node-v1.13/build-sync.1.json)。本次构建时间为 `2026-10-17T14:24:21Z`，产物为 66,781,346 字节，SHA-256 为 `6597061b8c896a5775dfbcac04d93f427029ec800c5dd495a53643feb3887b45`；嵌入内核仍为 cedar2025/sing-box `v1.14.0-alpha.2.0.20260316103356-2e665cb7e295`。101 份对应源码的规范化树摘要为 `71276711f84f548f3cc96e31f384d2c6a88acabd1335debca2c0e61432355799`，模块清单和校验文件的摘要也记入清单。

将固定上游源码解压到独立目录后，先检查并应用仓库补丁：

```sh
rtk git apply --check /path/to/nanmonee/patches/xboard-node-v1.13/0001-start-on-first-users.patch
rtk git apply /path/to/nanmonee/patches/xboard-node-v1.13/0001-start-on-first-users.patch
```

随后在该独立源码目录的 Go 1.26.8 构建环境执行，所有 Shell 命令仍通过 `rtk`：

```sh
rtk go test -mod=readonly -race -count=1 -tags 'with_quic with_utls with_wireguard with_acme with_clash_api' ./internal/...
rtk go build -mod=readonly -p=2 -trimpath -buildvcs=false -tags 'with_quic with_utls with_wireguard with_acme with_clash_api' -ldflags '-s -w -X main.version=v1.13-nanmonee-sync.1 -X main.buildTime=<UTC_BUILD_TIME>' -o xboard-node-v1.13-nanmonee-sync.1 ./cmd/xboard-node
```

单元/竞态测试在开发机的 Linux arm64 容器执行，Linux amd64 交叉构建在 VPS 实际运行验收。交叉编译时显式设置上述目标环境变量；`rtk docker run` 可将独立源码目录挂载到 `/src`，在固定镜像中直接执行这些 Go 子命令。构建缓存、源码和产物不加入应用仓库，仅提交补丁与验收记录。

### 部署与回退

修复产物使用独立的 `/opt/nanmonee-t13-20261017` 目录；不覆盖 `/usr/local/bin/xboard-node` 或 T09 官方备份，不修改原节点及 HAProxy。面板 profile ID 保持 `xboard_node_113_singbox`，API 字段未变；可用组合的显示名和部署要求明确标记「v1.13 + 同步修复」。这个标识不表示面板能远程校验任意节点二进制，部署时仍须核对固定产物摘要。

回退时先停止本项目的临时修复进程，再选回保留的官方产物及其配置；面板版本可切回前一发布目录，始终保留共享 APP_KEY 与数据库。原版空用户启动缺陷也会随之恢复，因此回退只恢复原能力边界，不能继续宣称完整同步可用。T14/T15 后续补丁必须以本修复为基线分别记录新源码/补丁和产物摘要，不自动继承未验证的可靠上报或强制断连能力。

内核因端口占用等原因初始化失败时，本补丁恢复先前授权状态；修复启动条件后应重启该节点进程，不保证内核启动失败后的自动重试。正常 API 通信失败与恢复另按 T13 的真实轮询用例验收。

### 验收结果

原版真实空用户启动失败及两个回归测试失败均已复现；补丁可在原始源码上直接应用，格式化后的构建源码与补丁完全一致。修复后 11 个带测试的内部包全部通过 `-race`，包含配置、REST 控制流程、sing-box/Xray 内核映射、成员/限速状态、面板客户端、服务及 Tracker。Linux amd64 静态构建通过，实际依赖和目标参数已核对。

上传包、可执行文件、101 份源码及实际版本命令均核对通过。原版非空状态回退后，Mihomo/sing-box 两种客户端、两名成员仍可连接；再切回修复构建同样通过。修复构建的空用户启动、默认轮询首次放行、撤权/恢复、配置重载和 API 故障恢复均已实测，完整结果见 [T13 同步模块](node-sync.md)。原节点始终使用原二进制及配置，本项目未建立常驻节点服务。
