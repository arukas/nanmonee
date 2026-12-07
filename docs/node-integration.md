# T09 首版节点与客户端联调方案

更新日期：2026-10-23。T09 方案与联调环境准备已完成，T10—T18 已实现节点配置、凭证、鉴权、有效用户同步、可靠流量上报、既有连接停权恢复、通信状态、历史查询与双格式订阅导出。用户指定的 `node.example.com` VPS 已通过固定修复构建与双客户端真实连接、计量、故障重发、重置后重放及 TCP/UDP 撤权恢复验收；T18 的真实下载文件亦通过原样加载、连接及令牌/UUID 分别轮换；[T19 本人页面](modules/member-subscriptions.md)已接通双格式获取与独立轮换，并通过真实页面、链接连接及本人审计验收。T34（本地记录） 已完成四协议应用生产发布与八组双客户端实机验收，发布产物和原始报告的独立复核通过。实际证据与操作方式见 测试环境（本地记录）、[同步模块](modules/node-sync.md)、[流量模块](modules/node-traffic.md)、[停权模块](modules/node-access.md)和[订阅模块](modules/subscriptions.md)。

## 首版固定组合

2026-10-21 的范围已收敛为 [VLESS（Reality + `xtls-rprx-vision`）、Hysteria2、AnyTLS、TUIC](feature-selection.md#节点协议白名单)。下表保留 VLESS 基线；[T29 Hysteria2](modules/hysteria2.md) 已完成固定组合、双格式订阅及实机验收。[T30 AnyTLS](modules/anytls.md) 使用单独的认证修复构建；[T31 TUIC v5](modules/tuic.md) 使用独立身份/认证修复构建。

| 项目 | 首版决定与验收边界 |
| --- | --- |
| 目标系统 | `node.example.com`，Debian 13.6、Linux amd64；SSH 密钥登录和系统核对通过 |
| 节点后端 | 基于 Xboard-Node `v1.13`、提交 `0a29338e1f102a462363ce3527417029f89bab28`，T13—T15 基线为 `v1.13-nanmonee-access.1`，VLESS 当前修复构建为 T27 的 `vision.1`，详见 [固定构建](modules/node-backend-build.md)；Hysteria2 要求 T29 的 `hysteria2.1`，AnyTLS 要求 T30 的 `anytls.1`，TUIC 要求 T31 的 `tuic.1`。旧组合仅作有限回退；T15 按身份关闭 TCP/UDP，通信故障会延迟撤权 |
| 节点代理内核 | 选用 `kernel.type: singbox`；[实际依赖][node-mod] 及二进制模块信息均指向 cedar2025/sing-box `v1.14.0-alpha.2.0.20260316103356-2e665cb7e295`。按此分支构建锁定，不标成上游稳定版 `1.13.2`；本次未修改或切换既有节点的内核配置 |
| 首个协议 | VLESS + Reality + `xtls-rprx-vision`，TCP 传输、XUDP；独立测试入口采用 `node.example.com:31443`，避免占用现有 HAProxy 的 443 和节点的 30443。T13 临时监听及配置重载实测通过，验收后已停止 |
| Reality 参数 | 握手目标 `www.apple.com:443`，SNI `www.apple.com`，客户端指纹 `chrome`，不启用多路复用；T13 两种客户端的实际 TCP/HTTPS/UDP 已通过。此前 Microsoft 候选仅通过普通 TLS 检查，本次证书记录超过固定内核 8 KiB 读取上限，故调整默认目标；独立公私钥与非空 short ID 不复用原节点秘密，更换目标后须重新实测 |
| Mihomo 客户端 | 固定 [v1.19.32][mihomo-release] 官方 Linux amd64-v1 构建，生成 Mihomo YAML；已在该 VPS 执行版本命令。构建标识与资产摘要见环境说明；GUI 封装另记应用与内核版本后再验收 |
| sing-box 客户端 | 固定 [v1.14.3][sing-release] 官方 Linux amd64 构建，生成 sing-box JSON；已在该 VPS 执行版本命令。与节点端嵌入的预发布分支分别记录，不要求两者版本号相同 |
| 同步方式 | 单节点模式、HTTPS REST；拉取配置/用户与上报初始均为 60 秒，握手返回关闭 WebSocket。正常通信下以一个轮询周期为同步目标，故障和重试时记录实际延迟 |
| 运行方式 | 后续调试统一使用该 VPS 上的独立 HTTPS 站点 `https://node.example.com`；当前调试发布为 `releases/t31-20261021`。固定节点工具与原服务分别保留，尚无本项目常驻节点服务 |

选型理由：复用现有后端与内核的集成，首版接一个实际节点协议，同时实现用户要求的两种客户端格式；先走轮询即可覆盖小范围共享。官方 [sing-box VLESS 文档][sing-vless] 与 [Mihomo VLESS 文档][mihomo-vless] 均列有 Vision，Mihomo 文档也给出 Reality 参数；这些资料支持选型，不替代目标构建与两种客户端的连接验收。

版本差异按 [节点版本兼容边界](feature-selection.md#节点版本兼容边界) 隔离；业务层只处理成员身份、有效权益、访问组和标准字节数据。节点后端版本、嵌入内核版本、客户端版本分别记录，不因其中一项版本号接近而自动判定兼容。

两种订阅复用同一套有效节点筛选、成员连接凭证和订阅令牌撤销规则，由独立格式渲染器输出；客户端 sing-box 的配置版本适配与服务端内核适配分开。任何格式都不能输出节点私钥或节点 API 密钥。每种客户端先支持一个明确验收版本，分别保留配置样例、校验及实际导入连接证据；一方通过不能代替另一方。

## 双客户端能力与字段边界

| 能力 | Mihomo v1.19.32 YAML | sing-box v1.14.3 JSON | 当前验证与后续任务 |
| --- | --- | --- | --- |
| 地址、连接身份 | `server`、`port`、`uuid` | `server`、`server_port`、`uuid` | T10/T11 保存独立业务数据，T18 分别渲染 |
| Reality 与 Vision | `tls`、`servername`、`client-fingerprint`、`reality-opts`、`flow` | `tls.enabled`、`tls.server_name`、`tls.utls`、`tls.reality`、`flow`；TLS 字段按 [固定版本源码][sing-client-tls] | T13 临时配置及真实连接通过；T18 两种渲染器实际输出已校验并原样加载连接 |
| TCP 传输与 UDP 载荷 | TCP 传输，`udp: true`、`packet-encoding: xudp` | 不配置额外 transport，`packet_encoding: xudp`；不设置仅允许 TCP 载荷的 `network` 限制 | T13 两名成员分别通过 TCP/HTTPS 和 UDP/XUDP；持续连接强制断开见 [T15](modules/node-access.md) |
| Hysteria2 | `type: hysteria2`、`password`、`sni`、正常证书校验 | `type: hysteria2`、`password`、`tls.enabled/server_name` | T29：共享成员 UUID，双客户端 TCP/HTTPS/UDP、精确计量与撤权恢复通过 |
| AnyTLS | `type: anytls`、`password`、`sni`、正常证书校验、`udp: true` | `type: anytls`、`password`、`tls.enabled/server_name` | T30：共享成员 UUID，UDP 经 UoT 承载于 TLS/TCP；固定组合结果见 [模块](modules/anytls.md) |
| TUIC v5 | `type: tuic`、`uuid/password`、`sni`、`alpn: [h3]`、正常证书校验 | `type: tuic`、`uuid/password`、`tls.enabled/server_name/alpn` | T31：两端固定 cubic / native UDP、关闭 0-RTT；结果见 [模块](modules/tuic.md) |
| 配置导入 | 锁定二进制执行 `-t -f` | 锁定二进制执行 `check -c` | T18 两名成员的实际订阅文件均通过校验、原样加载及 TCP/HTTPS/UDP |
| 权限、撤销与轮换 | 共用有效节点和成员凭证筛选 | 共用同一业务规则 | T13/T15 节点停权已验收；T18 旧令牌 401 但旧文件仍可连接、UUID 轮换后旧文件拒绝及新文件恢复、权益撤销/恢复均通过 |

本次联调基准是 Debian 13 amd64 CLI。其他系统或 GUI 的内核若与该固定组合不同，先补充真实差异与验收，不自动登记为已支持。

## 实现决策与任务边界

按此前推荐方案推进，首版锁定以下开发默认值：

- 维护 Xboard-Node 的必要小补丁，复用现有内核。T13 已修复空用户启动，T14 已补齐持久批次、固定 ID、明确确认和 UDP 计量；补丁、失败回归与摘要见 [构建记录](modules/node-backend-build.md)。T15 在同一边界补齐按用户关闭连接，见 [模块](modules/node-access.md)。每次分别登记源码、依赖和产物摘要，原版构建不能用于宣称这些能力已通过。
- 流量按面板首次成功接收事务所属的实际重置周期与业务日期入账，重试保留原归属；此前未接收的迟到批次进入接收时的周期。不按采样时间估算拆分流量，与手动/自动重置及额度调整通过事务顺序确定归属。
- 既有连接停权必须按用户处理并验证另一成员不受影响；未知版本或协议语义明确报错，补丁与升级失败时保留原构建、配置及历史后回退。
- T09 交付选型、能力与真实环境准备；T10—T18 的业务、连接、计量、停权及订阅验收分别记录于模块说明。两个客户端渲染器独立于后端 API 映射，共用 `NodeAccess` 的权益与访问组查询；未启动新的常驻节点服务。

## 必须实现的接口路径

固定基线的 [控制流程][node-control] 与 [HTTP 客户端][node-client] 表明：即使关闭 WebSocket，启动也必须先成功握手；单节点模式再走 v1 的配置/用户接口，而运行上报使用 v2。只实现旧 UniProxy 三个接口不足以接通该版本。

| 方法与路径 | 本项目接入要求 |
| --- | --- |
| `POST /api/v2/server/handshake` | 验证节点身份；返回 `websocket.enabled = false` 及 `settings` 中的拉取/上报间隔；后端补丁在此明确协商本项目上报协议及能力 |
| `GET /api/v1/server/UniProxy/config` | 返回所选协议的配置对象，按固定版本映射 Reality 字段；初次返回完整配置，后续支持 ETag/304 |
| `GET /api/v1/server/UniProxy/user` | 返回有效用户快照；没有有效成员时明确返回 `{"users":[]}`，以触发撤权；不能用 `null` 或错误的 304 保留旧授权 |
| `POST /api/v2/server/report` | 验证身份、协议版本、报文边界和上报语义；本项目的可靠批次协议通过下述补丁接入，不直接把原版无标识增量包用于可靠扣量 |

每个节点拥有独立 API 密钥，鉴权绑定节点 ID，拒绝跨节点访问；它与成员连接 UUID、订阅令牌分开轮换。基线 GET 使用查询参数 token，接入时必须覆盖代理访问日志和应用日志的脱敏；节点私钥及完整令牌不进入页面通用序列化、审计或错误内容。

T12 已实现独立节点鉴权与日志保护，T13 已交付配置/用户快照和双客户端真实同步。握手同时要求 T14 的 `nanmonee-traffic-v1` 与 T15 的 `nanmonee-access-v1`，报告按事务提交后明确确认；用户快照另幂等记录不含凭证的首次下发来源，拒绝该节点从未收到的成员。见 [鉴权](modules/node-api-auth.md)、[同步](modules/node-sync.md)及[流量模块](modules/node-traffic.md)。Hysteria2 另要求双方确认 `nanmonee-hysteria2-identity-v1`，防止旧数组下标身份实现接入，见 [T29](modules/hysteria2.md)。AnyTLS 另要求双方确认 `nanmonee-anytls-auth-v1`，将并发认证修复限定到 [T30 固定组合](modules/anytls.md)。TUIC 另协商 `nanmonee-tuic-identity-v1`，固定为稳定身份与同步认证映射，见 [T31](modules/tuic.md)。状态、机器模式等未接入的处理器仍返回 404；[T16](modules/node-communication.md) 利用现有成功请求与 304 记录通信，不要求节点新增心跳报文。

## 源码能力与缺口

| 能力 | 核对结果与验收要求 |
| --- | --- |
| 配置与用户轮询 | T13 发现并修复原版空用户启动缺陷；固定修复构建通过空启动、首次非空、空快照替换、ETag、配置重载、撤权恢复和 API 故障恢复 |
| 流量口径 | 原 [Tracker][node-tracker] 从内核累计数计算增量；T14 保留此口径并修复 UDP 复制绕过/方向错误，TCP/UDP 双客户端逐字节校准通过。上传加下载，倍率 1 |
| 重试去重 | 原 [报告报文][node-client] 没有批次 ID，失败合并会重计；T14 使用先落盘、不可变 ID、明确确认和面板唯一收据，确认丢失、重启、跨节点与重置交错均已验证 |
| 撤销新授权 | T13 已实测额度用尽、到期、停用、撤销、组变化及 UUID 轮换后的新连接拒绝/恢复，两种客户端通过，另一成员保持可用 |
| 终止既有连接 | 原版 [CloseByUUID][node-connections] 为空实现；T15 补丁记录 UUID 与 TCP/UDP 包装器，成功应用快照即关闭撤销身份，保留计数；原版能力标志不能代表已验收，实测见 [T15](modules/node-access.md) |
| 版本升级 | 不支持任意替换独立 sing-box 二进制的假设；该后端以 Go 依赖集成内核，升级须重新核对依赖、构建、配置、同步、上报与连接行为 |

## 可靠上报的补丁要求

以下要求已由 T14 在 T13 基线上实现并验收，继续复用原内核依赖；具体容量、故障和未落盘窗口见 [流量模块](modules/node-traffic.md)。补丁作为独立兼容组合记录，不能宣称是未修改 Xboard-Node 的能力：

1. 握手明确约定上报协议版本；每个待发批次包含随机唯一批次 ID、成员 ID、上传/下载整数字节及采样窗口。身份以服务端鉴权结果为准。
2. 节点先持久保存批次，再发送；收到对应批次 ID 的成功确认前保留原 ID 和原流量内容，新流量进入后继批次。失败与重启后重发原批次，不把已发批次合并成新的不可追踪增量。磁盘满或无法持久化时明确报错，不能继续假称可靠上报。
3. 面板在同一数据库事务中按节点和批次 ID 登记唯一批次、校验内容一致性、增加用量和每日汇总，提交后才返回对应批次 ID 的确认。重发同一批次不再次扣量；同 ID 不同流量必须拒绝；去重记录跨流量重置保留。
4. 首版按面板首次成功接收事务所属的实际重置周期入账，每日汇总也按首次接收时的业务日期；与额度修改及重置串行确定事务先后。同一批次的重试保留原归属，不在重置后重新扣量。此前未接收的迟到批次计入接收时的周期，不按实际发生时间精确切分。
5. 区分已落盘批次与尚未采样/落盘的流量；记录异常退出时可能损失的窗口，不宣称断电零丢量。T14 须测试确认丢失、重复/乱序、重启重发、跨节点并发、重置交错、负数和整数溢出。

后端维护范围与记账口径已作为本次实现决策锁定。T14 不能只在 PHP 增加适配器就把后端缺口标为解决；既有连接测试若未通过，同样应补齐后端能力后才能验收 T15。

## 后续真实联调与准入条件

在已准备的 Debian 13 测试节点上，后续使用两名不同额度/访问组的临时成员，保留原账号与数据；记录后端、节点内核及两种客户端的实际版本和构建摘要。节点通过 HTTPS 鉴权并拉取私钥配置，以及两种客户端到节点的连接均需验证。

1. 从空状态完成握手、配置/用户拉取；分别把 Mihomo YAML 和 sing-box JSON 导入对应客户端并真实连接，不属于节点访问组的成员不能连接；两种格式均验证订阅令牌撤销和连接凭证轮换。
2. 两名成员分别产生真实流量，核对上/下行方向、字节、1 倍消耗和各自独立用量；重复上报不重复扣量。
3. 注入确认丢失、超时与节点重启，核对待发批次恢复；在额度调整、手动/自动重置前后重复和迟到上报，核对当前计数、历史及去重记录。
4. 超额、到期、停用、撤销、UUID 轮换分别测试新连接和持续 TCP/UDP；恢复授权后再次连接，记录实际延迟及对另一成员的影响。
5. 对最终构建及两种客户端分别保留配置与报文契约样例，覆盖未知/不支持组合；核验升级失败后按原构建、配置回退，保留用量和历史。

T09 已确定可执行的选型、版本与产物、接口、记账口径、补丁范围及真实联调环境，解除后续任务对 T09 方案的依赖。上述代理连接、配置导入、可靠扣量、持续连接停权和回退场景由 T13—T18 逐项实测后才能宣称对应功能可用。按用户后续要求，T10 已准备同一 VPS 上的独立 HTTPS 调试站点；共享环境、数据保留与回退见 环境说明（本地记录），生产常驻与完整运行交付仍按 T23/T24 接续。

## 参考源码与文档

已核对 Xboard-Node 固定提交与 VPS 上的官方构建；T13 已构建、部署并验收独立同步修复产物。仓库仅保存补丁、构建清单与说明，完整对应源码、许可及二进制保留在远端独立工具目录；分发时同时提供对应源码及 MPL-2.0 声明。原官方产物与服务保留供回退。

[node-mod]: https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/go.mod
[node-control]: https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/controlplane/panel.go
[node-client]: https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/panel/client.go
[node-tracker]: https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/tracker/tracker.go
[node-service]: https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/service/service.go
[node-connections]: https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/kernel/singbox/conntracker.go
[sing-vless]: https://sing-box.sagernet.org/configuration/inbound/vless/
[mihomo-vless]: https://wiki.metacubex.one/config/proxies/vless/
[mihomo-release]: https://github.com/MetaCubeX/mihomo/releases/tag/v1.19.32
[sing-release]: https://github.com/SagerNet/sing-box/releases/tag/v1.14.3
[sing-client-tls]: https://github.com/SagerNet/sing-box/blob/v1.14.3/option/tls.go
