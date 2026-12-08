# Hysteria2 节点接入（T29）

> N10 当前行为：除原有节点文件路径外，也可选择面板上传、自签或 Cloudflare DNS-01 证书；自签和 DNS-01 支持自动续期，Agent 0.15.0 接收 PEM 并原子落盘。自签节点订阅使用跳过证书校验，公共 CA 证书仍正常验证。详见[证书管理](certificates.md)。下文保留 T29 的历史范围与验收记录。

## 管理 Salamander

在节点编辑页的「Hysteria2 连接增强」查看混淆状态，选择设置指定密码、生成新密码或关闭混淆。保存其他参数默认保留原密码。变更在 Agent 同步后生效，客户端需刷新订阅。

管理员 MCP 的 `node_get` 为 Hysteria2 返回 `hysteria2_obfs_type`（`none` 或 `salamander`）。`node_create` 和 `node_update` 接受 `hysteria2_obfs_action`。传 `set` 时通过 HTTPS 同时提交 `hysteria2_obfs_password`，传 `rotate` 由面板生成随机密码，传 `disable` 关闭，省略操作保留当前设置。管理查询和操作记录只显示类型或动作。

## 保留迁移节点的连接参数

迁移的 Hysteria2 节点可以保留原公网 UDP 端口范围和 Salamander 混淆密码。面板加密保存混淆密码，仅向该节点的 Agent 和有访问权的订阅下发。Agent 0.14.0 随配置请求声明 `X-Nanmonee-Hysteria2-Obfs: salamander`。开启混淆的节点对缺少该能力的 Agent 返回 409。既有纯 TLS 节点沿用原契约。

面板向 Mihomo、sing-box 和 Quantumult X 渲染已导入的端口范围及混淆参数。Agent 监听单个 UDP 端口，VPS 将整个公网范围重定向到该监听端口。证书和私钥由 VPS 管理，Agent 读取配置指定的文件。[sing-box Hysteria2 配置](https://sing-box.sagernet.org/configuration/outbound/hysteria2/)

普通新建/编辑节点也提供「Hysteria2 端口跳跃范围」：仅当前协议显示并启用，接受一个 `起始端口-结束端口`，两端均须为 1–65535 且起始不大于结束，留空清除范围。公网基础端口仍由 `connect_port` 决定，其他协议不能注入该字段。保存会写入节点操作审计；订阅沿用上述三种输出。表单和面板只保存范围，不配置 NAT，也不改变 Agent 的单 UDP 监听端口，管理员仍须在 VPS 上保证整个范围的转发可用。

更新日期：2026-10-23。节点管理、有效用户同步、双格式订阅和既有配额规则已接入 Hysteria2；T29 在指定 `node.example.com` 隔离站点验收，T34（本地记录） 已完成生产发布与双客户端复验。下文保留 T29 的实现和隔离验收记录。

## 配置与业务边界

- 新兼容组合为 `xboard_node_113_singbox_hysteria2`。管理员填写节点地址、端口、TLS SNI、节点上的证书/私钥绝对路径、排序和访问组；界面按协议显示并启用参数。保存后协议不可更换，需要另一种协议时新建节点。
- Hysteria2 使用正常证书校验，SNI 必须在证书覆盖范围内。面板只保存文件路径，不上传、生成或下发 PEM 私钥内容；节点进程须能读取证书，续期由节点服务器负责。首版不增加带宽、混淆、跳跃端口或自签名跳过校验配置。
- Reality 握手、密钥及 short ID 对 Hysteria2 为 `null`；服务端排除无关字段，VLESS 继续校验和生成原有参数。增量迁移保留已有 VLESS 行，增加两个可空路径列并放宽五个 Reality 字段；存在 Hysteria2 行时拒绝回滚，避免静默丢数据。
- 连接密码沿用成员独立 `connection_uuid`，订阅令牌仍只鉴权下载。个人权益、访问组、额度、有效期、撤销、历史统计及轮换继续使用共同服务，没有第二套授权或记账规则。
- 固定后端适配器把该配置映射为 `node_type=hysteria`、`protocol=hysteria`、`version=2`。Mihomo YAML 与 sing-box JSON 分别渲染 `hysteria2`、密码和正常 TLS 校验，不输出 Reality/Vision 参数或服务器证书路径。

入口为 `NodeProfile`、`SaveNodeRequest`、`NodeController`、`XboardNode113` 适配目录，以及两个现有订阅渲染器；行为回归见 `tests/Feature/Hysteria2NodeTest.php`。

## 固定组合与身份修复

| 部件 | 本项验收版本 |
| --- | --- |
| 节点后端 | `v1.13-nanmonee-hysteria2.1`，基于 `access.1` 的 T13—T15 补丁 |
| 嵌入内核 | `cedar2025/sing-box v1.14.0-alpha.2.0.20260316103356-2e665cb7e295` 的完整本地副本，仅修改 Hysteria2 身份映射并新增回归 |
| Mihomo 客户端 | `v1.19.32`，独立 YAML 渲染器 |
| sing-box 客户端 | `v1.14.3`，独立 JSON 渲染器 |

首次真实额度验收揭示：原内核在已认证 QUIC 会话内保存用户数组下标。`[A,B]` 热更新为 `[B]` 后，A 的旧会话被错误映射为 B，B 的下标越界并导致节点退出。TCP、UDP 的真实本地 QUIC 回归均在修复前失败；VPS 也实际出现身份串位和越界退出。

修复将认证上下文直接绑定不随重排改变的用户名（节点使用成员 UUID），去掉可变下标到用户名的查找。旧会话仍携带原身份，由已有连接跟踪器拒绝撤销身份并关闭连接；其他成员无需重启或重建连接。没有升级依赖、修改 Vision 或合并 T27 的独立补丁。

Hysteria2 握手双方必须确认 `hysteria2_identity_protocol=nanmonee-hysteria2-identity-v1`；旧 `access.1` / `vision.1` 不满足该组合要求并返回 409。VLESS 握手响应与既有配置不变，T27 的 `vision.1` 仍作为独立 VLESS 修复构建维护。

构建摘要、标签、Go 镜像、补丁及许可证见[固定构建清单](../../patches/xboard-node-v1.13/hysteria2/build-hysteria2.1.json)与[补丁](../../patches/xboard-node-v1.13/hysteria2/0001-stable-session-identity.patch)。二进制 SHA-256 为 `90cdda097f5a2d067d9d45f4e90850572084392dd9593540ea108d1b1dfa4055`，66822306 字节；两次同参数构建完全一致。源码树摘要 `96ff04c0aa4e6b15b48260baa5e25e1c14803fdeb10f5b4ec327ac60c1e3188b`，1093 文件，补丁重建逐字节一致，`go.sum` 保持不变。后端原 MPL-2.0 声明与内核 GPL-3.0-or-later LICENSE 均保留在源码中。

复建时先取得原 Xboard-Node 固定提交并应用 `0001`—`0003`，复制上述固定内核模块到 `third_party/sing-box`（目录可写），再应用本项补丁。构建仍使用清单中的固定容器镜像、Linux amd64/v1、CGO=0 和原有五个标签；不要使用 T27 的源码副本作为本项基线。节点产物及完整对应源码保留在 `/opt/nanmonee-t29-20261020/bin` 和 `source`，原节点服务不切换到这个实验组合。

## 验收记录

本地增量迁移与 IDE Helper 生成通过，用户既有三处修改保持原字节。Laravel 全套 **672 项 / 5951 次断言**，Pint **159 文件**、既有 3 项 JS 测试与生产资源构建通过。11 个 Go 内部包 `-race` 通过，新增真实 QUIC TCP/UDP 身份回归连续 10 轮 `-race` 通过。

VPS 使用独立 T29 节点及两名 1/2 GiB 成员。管理员经实际 HTTPS 下载启动附件；两成员四份完整订阅均通过固定二进制解析。最终运行只把本机监听端口改为独立的 17829 / 10829，原始下载件保留且节点地址、TLS、认证字段不变。两客户端 TCP（32768 上传、65536 下载）、UDP（512 回显）及经代理的 HTTPS 通过。每人实际入账上传 **33296**、下载 **66048** 字节（含 16 字节探针头），默认 60 秒轮询下 58.721 秒完成精确核对。

实际 1 GiB 耗尽、到期、UUID 轮换和撤销均验证：A 的既有 TCP/UDP 关闭，新 TCP/UDP 拒绝；B 的既有及新 TCP/UDP 始终保持可用。重置、延期、重新下载轮换后的订阅及重新分配后，A 的 TCP/UDP 均恢复。以下撤权耗时从触发动作开始计量，包含实际传输和默认轮询等待。

| 动作 | A 客户端 | 撤权秒数 | 恢复秒数 |
| --- | --- | --- | --- |
| 真实 1 GiB 耗尽 | mihomo | 82.032 | 55.155 |
| 到期 | sing-box | 63.292 | 55.141 |
| UUID 轮换 | mihomo | 64.3 | 0.028 |
| 撤销 | sing-box | 59.361 | 55.185 |

可靠性验收经临时 HTTPS 转发器：实际请求已被面板接收并入账，故意返回 503 丢失确认；磁盘保留 1 个待发批次后 SIGKILL 临时节点，重启重发同一批次。两次请求的批次内容相同，面板没有再次扣量，待发最终为 0。该次真实 TCP/UDP 的上传 33296、下载 66048 字节与首次入账一致。

清理前共 16 份收据与每日/当前周期计数一致，队列与待发均为 0。按精确 ID 删除 3 个临时账号、1 个节点及相关记录，退出浏览器、停止本项进程并删除全部秘密、证书副本、配置和数据库快照。原服务主 PID 与共享 `.env` 摘要不变，原 30 张表的持久数据一致；另一会话已清理的 17 行 T27 夹具单独排除后比较，没有恢复旧库覆盖其工作。13 份报告/日志未发现所扫描的本次明文秘密，所有 T29 监听已消失，调试站点 `/up` 为 200。

脱敏结果见机器可读验收摘要（本地记录）；完整脱敏报告保留在 root-only `/opt/nanmonee-t29-20261020/reports`，当前调试发布为 `/opt/nanmonee-debug/releases/t29-20261020`。

管理员新建表单双向切换时隐藏并禁用无关字段，已有节点只保留当前协议选项。管理员编辑与成员本人订阅页的默认桌面、390px 布局只读验收通过，订阅链接始终遮蔽；浏览器未提交配置或轮换。已退出临时账号并恢复浏览器视口。

- 管理员桌面截图（本地记录）、390px 截图（本地记录）
- 成员桌面截图（本地记录）、390px 截图（本地记录）

协议格式依据：[sing-box 入站](https://sing-box.sagernet.org/configuration/inbound/hysteria2/)、[出站](https://sing-box.sagernet.org/configuration/outbound/hysteria2/)与 [Mihomo Hysteria2](https://wiki.metacubex.one/config/proxies/hysteria2/)，实际兼容边界以上述固定源码与运行结果为准。

## 限制与接续

本项只验收该固定组合。默认同步约 60 秒，轮询与上报先后顺序会叠加延迟；通信故障仍会延迟撤权，没有新增离线授权租约。证书发行/续期、其他版本和 GUI 客户端未列为本项能力；生产发布及复验结果见 T34（本地记录）。

后续进度与下一项以[任务计划](../roadmap.md)为准。T27 由另一会话独立提交，本项不合并其后端补丁或重新接管调查。
