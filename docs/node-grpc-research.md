# 自研 gRPC 节点后端替代 Xboard-Node：可行性调研

调研日期：2026-10-26（Asia/Singapore）。本次为官方文档、固定版本源码及现有项目实现的核对；没有开发节点程序、编译新内核、连接服务器或执行代理联调。

接续说明（2026-10-28）：本报告提交为 `历史提交`，自研节点后端专用分支 历史功能分支 已从 `master` 的该提交创建。[Go node 开发方案与 agent 提示词](go-node-development-plan.md) 登记 T35—T40；T35 已实现并完成同机隔离验收，见 [Go node 模块](modules/go-node.md)，尚未接入生产。工作区保护及接续边界见[精简交接摘要](agent-handoff.md#当前分支与接续)。下文版本结论仍为调研当日的核对结果。

## 结论

**可以自研节点后端，替代 Xboard-Node。要保留本项目已验收的全部能力，需要自行实现节点控制、可靠计量上报，并补齐 sing-box 的用户热更新适配。只给官方独立二进制写一个 gRPC 客户端，目前不能完整替代。**

| 替代方式 | 判断 | 原因 |
| --- | --- | --- |
| 自研 agent，调用官方独立 sing-box 的现有 gRPC | 可以实现观察和部分控制，不能按现有标准完整替换 | 没有四协议用户热更新 RPC；单连接断开不等于撤销成员授权；流量观察接口不提供持久上报和事务确认 |
| 自研 Go 节点服务，内嵌固定版 sing-box，自建 gRPC 与运行时适配 | **可行，建议作为技术验证方向** | 复用协议实现，自己掌握用户更新、授权门禁、连接跟踪和可靠上报；需要维护必要的内核/依赖适配 |
| 自研 gRPC 包装程序，修改 JSON 后重启官方 sing-box | 可以做基础配置管理，不满足当前替代要求 | 用户变化会牵连其他成员的连接，重建实例也影响内存计数；不能沿用现有“撤权不误伤其他成员”的验收结论 |

这里区分两件事：**gRPC 是控制接口；Xboard-Node 承担的是完整的节点运行与管理职责。** 自建接口可以成为新节点程序的入口，接口背后的授权、计量和故障处理仍需实现。项目当前要求见[同步](modules/node-sync.md)、[可靠上报](modules/node-traffic.md)及[停权](modules/node-access.md)。

上一轮提出“自研 agent + 官方独立进程”作为待验证路线；本次源码核对后，将它限定为部分能力方案，不建议直接据此开始完整替换。

## 核对的版本

| 对象 | 版本 / 固定提交 | 本次用途 |
| --- | --- | --- |
| 官方稳定版 | `v1.14.4` / `c005f35300ce76427dc285481ec5695f5b179cd2` | 主要研究基线 |
| 官方预发布版 | `v1.15.0-alpha.13` / `824dbcfb4dd0a95921840b1737b950cde590241e` | 检查 1.15 是否已补齐相关能力 |
| 项目现有节点程序 | Xboard-Node `v1.13` 的固定修复构建 | 对照现有功能与验收边界 |
| 项目现有内嵌内核 | `cedar2025/sing-box v1.14.0-alpha.2.0.20260316103356-2e665cb7e295`，另带各协议修复 | 不能当作官方稳定版 1.13 或 1.14 |

截至调研时，官方稳定版入口指向 1.14.4；1.15.0-alpha.13 标记为预发布。依据：[官方稳定发布](https://github.com/SagerNet/sing-box/releases/tag/v1.14.4)、[官方预发布](https://github.com/SagerNet/sing-box/releases/tag/v1.15.0-alpha.13)。项目现有组合见[构建记录](modules/node-backend-build.md)。

节点程序、内嵌内核和成员客户端分别锁定版本。更换节点后端不自动升级成员客户端，也不自动证明原 Mihomo YAML / sing-box JSON 已兼容新服务端组合。

## 官方 gRPC 实际能做什么

官方从 sing-box 1.14.0 提供 `type: api` 服务，用于观察和控制运行实例，支持 gRPC / gRPC-Web。它有 Bearer secret 和 TLS 配置；secret 为空会关闭鉴权。依据：[官方 API 文档](https://sing-box.sagernet.org/configuration/service/api/)。

| 项目需要的能力 | 官方接口 / 实现 | 对替代方案的含义 |
| --- | --- | --- |
| 版本、运行状态、日志 | `GetVersion`、`SubscribeServiceStatus`、`SubscribeStatus`、`SubscribeLog` | 可直接复用观察能力 |
| 查看连接及其成员归属 | `SubscribeConnections`；连接信息包含 `user`、网络类型和累计上下行 | 设置稳定且非空的用户名称后，可以维护成员到连接的索引 |
| 关闭一个已有连接 | `CloseConnection(id)` | 可以关闭被跟踪的连接；TCP/UDP 的真实效果仍须分别验收 |
| 关闭全部连接 | `CloseAllConnections` | 具备全局断连入口，不能用于替代成员级隔离撤权 |
| 添加、移除、替换四协议用户 | **没有对应 RPC** | 无法仅通过官方 gRPC 完成正常的成员授权同步 |
| 提交完整节点配置 | **没有对应的写配置 RPC** | `type: api` 不能直接接收面板生成的新配置 |
| 成员级累计流量查询 | 另一套 `experimental.v2ray_api` 提供统计 | 可以作为计数来源候选；不是官方 `StartedService` 的成员账本 |
| 流量持久批次、重发去重、入账确认 | **没有项目所需的完整机制** | 由自研节点程序和现有面板共同完成 |

连接控制的协议定义见[StartedService proto](https://github.com/SagerNet/sing-box/blob/v1.14.4/daemon/started_service.proto)，关闭操作的执行路径见[StartedService 实现](https://github.com/SagerNet/sing-box/blob/v1.14.4/daemon/started_service.go)。

### 有 ReloadService 定义，不代表独立 API 已开放它

源码确实包含 `ManagedService.ReloadService`，但 `type: api` 创建的是 attached service；其 `NewServer` 只注册 `StartedService`、健康检查和反射，没有注册 `ManagedService`。因此不能因为看到一个 proto 定义，就认定官方独立服务支持这个 RPC。依据：[API 启动](https://github.com/SagerNet/sing-box/blob/v1.14.4/service/api/server.go)、[服务注册](https://github.com/SagerNet/sing-box/blob/v1.14.4/daemon/server.go)、[attached service](https://github.com/SagerNet/sing-box/blob/v1.14.4/daemon/attached_service.go)。

官方 CLI 接到 SIGHUP 后会检查配置、关闭旧实例，再创建新实例。这是实例重建，不能当作保持其他成员连接的用户热更新。依据：[CLI 重载实现](https://github.com/SagerNet/sing-box/blob/v1.14.4/cmd/sing-box/cmd_run.go)。

### 连接事件不能直接作为可靠账本

`SubscribeConnections` 提供当前连接与近期已关闭连接的初始快照，之后发送变化。内存中的已关闭连接历史最多保留 **1000 条**；淘汰后只保留全局累计字节，无法再从这个历史恢复被淘汰连接的成员明细。该接口也没有消费者持久游标、批次确认或重放协议。

因此，若采集程序断线期间出现大量短连接，不能承诺仅靠重连后的连接历史补齐全部成员用量；内核退出后也不能从这份内存历史恢复。这里是根据数据保留方式得出的可靠性判断，本次没有执行丢事件压力测试。依据：[连接历史管理](https://github.com/SagerNet/sing-box/blob/v1.14.4/common/trafficcontrol/manager.go)、[订阅及重连快照](https://github.com/SagerNet/sing-box/blob/v1.14.4/daemon/started_service.go)。

另一套 V2Ray 统计 API 支持按配置中的用户名累计上下行，统计器同时覆盖 TCP 和 UDP。计数保存在内存；`reset=true` 会先清零计数再返回，如果响应丢失，采集方可能拿不到已清零的数据。候选实现应使用不清零的累计快照、实例标识和本地持久检查点，并验证内核重启时的边界。该接口需要包含 `with_v2ray_api` 的构建，服务本身只注册统计接口，没有 Xray 式用户管理接口。依据：[统计实现](https://github.com/SagerNet/sing-box/blob/v1.14.4/experimental/v2rayapi/stats.go)、[统计服务注册](https://github.com/SagerNet/sing-box/blob/v1.14.4/experimental/v2rayapi/server.go)、[构建条件](https://github.com/SagerNet/sing-box/blob/v1.14.4/include/v2rayapi.go)。

### 关闭旧连接不等于撤销成员

根据 `user` 找到连接 ID 再逐个关闭，只处理已经观察到的连接。若认证名单仍包含该成员，其客户端可以重新连接；已有 QUIC / AnyTLS 会话也可能继续发起新的逻辑流。

要满足项目现有要求，必须把“拒绝撤销身份的新流”和“关闭该身份已有流”放在同一套运行时授权规则下，并处理认证与注册连接交错的竞态。这个顺序由自研节点负责，不能只在外部定时扫连接列表。项目已有相关处理和失败回归见[停权说明](modules/node-access.md)及[停权补丁](../patches/xboard-node-v1.13/0003-enforce-access.patch)。

## 四协议的用户热更新缺口

本次核对了官方 1.14.4 的四个 inbound：都没有对外提供 `Inbound.UpdateUsers` 方法或对应 gRPC。构造时调用底层服务的 `UpdateUsers`，与运行期间向外开放安全的热更新入口是两件事。

| 协议 | 官方当前实现与自研时的重点 |
| --- | --- |
| VLESS / Reality / Vision | inbound 保存用户数组，认证上下文使用整数索引。增加热更新入口时，需要同步处理认证映射和成员身份，保持未撤销连接与计数 |
| Hysteria2 | QUIC 认证身份及 inbound 名称查找使用整数索引。热更新不能让旧会话的索引指向另一成员；必须验证旧会话创建新流的授权 |
| TUIC v5 | 同样使用整数身份与用户名数组。需要稳定身份、认证映射同步，以及已有 QUIC 会话的撤权测试 |
| AnyTLS | 1.14.4 使用 `github.com/anytls/sing-anytls`；1.15 alpha 改用 `github.com/sagernet/sing-anytls`。需要按目标依赖重新核对认证更新、复用会话及并发安全 |

证据：[VLESS inbound](https://github.com/SagerNet/sing-box/blob/v1.14.4/protocol/vless/inbound.go)、[Hysteria2 inbound](https://github.com/SagerNet/sing-box/blob/v1.14.4/protocol/hysteria2/inbound.go)、[TUIC inbound](https://github.com/SagerNet/sing-box/blob/v1.14.4/protocol/tuic/inbound.go)、[AnyTLS stable](https://github.com/SagerNet/sing-box/blob/v1.14.4/protocol/anytls/inbound.go)、[AnyTLS alpha](https://github.com/SagerNet/sing-box/blob/v1.15.0-alpha.13/protocol/anytls/inbound.go)。

**整数索引在静态配置路径中不自动构成缺陷。** 风险来自自行加入热更新后，旧会话与新用户数组的生命周期不一致。不能据此声称官方静态配置已经存在项目曾遇到的串位问题，也不能直接把旧分支补丁套到新版本上。应移植必要能力和回归测试，再按新依赖验证。

官方暴露的 `adapter.InboundManager.Create` 也不是更新接口：重复 tag 会被拒绝，没有四协议通用用户替换入口。依据：[Inbound 接口](https://github.com/SagerNet/sing-box/blob/v1.14.4/adapter/inbound.go)、[InboundManager 实现](https://github.com/SagerNet/sing-box/blob/v1.14.4/adapter/inbound/manager.go)。

## 1.15 是否解决了这些问题

本次下载两版官方源码，对照了 12 个相关文件。其中以下文件在 1.14.4 与 1.15.0-alpha.13 中逐字节相同：

- 两份 daemon proto、gRPC server 注册及 attached service。
- `service/api/server.go`。
- 连接历史管理器与连接计数包装器。
- V2Ray 统计实现。
- VLESS、Hysteria2、TUIC 的 inbound。

12 个文件中只有 AnyTLS inbound 不同，主要是更换底层 AnyTLS 库；没有因此新增用户管理 RPC。**升级到本次核对的 1.15 alpha 不会消除上述接口缺口。** 这个比较只覆盖列出的文件，不表示两版全部实现相同，也不评价 1.15 的其他新功能。

## 建议的最小替代架构

建议自研一个 Go 节点程序，例如 `nanmonee-node`：以官方固定稳定版为基础，内嵌 sing-box，维护实现四协议动态管理所需的有限适配。gRPC 作为节点程序的控制入口；面板轮询和流量上报继续使用已有 HTTPS 契约。

```mermaid
flowchart LR
    P[Laravel 面板] <-->|HTTPS 快照与批次确认| A[节点同步与上报 worker]
    G[本机 gRPC 调用方] --> S[自研控制服务]
    A --> R[运行时授权与计量]
    S --> R
    R --> K[固定版 sing-box 与必要适配]
    C[成员客户端] -->|代理连接| K
```

同一程序中的 worker 与 gRPC handler 调用相同的运行时操作，不为内部调用再拆出额外进程。gRPC 默认只监听本机并配置鉴权；首版不把 Laravel 改成 gRPC 服务，也不新增公网节点管理端口。

最少需要保留四部分能力：

1. **内核适配。** 将四协议的用户更新、安全身份映射与版本差异集中在节点端；协议加密和转发继续复用 sing-box。需要增加管理入口时，使用可追踪补丁或本地适配源码，不使用反射或 unsafe 修改私有字段。
2. **授权与连接跟踪。** 稳定成员 ID 与凭证代次分别保存；撤权先关闭新流入口，再清理旧连接。更新失败也不能恢复已撤销身份；其他成员继续可用。
3. **计量与持久队列。** 使用可靠的成员级计数来源。采样结果与检查点安全落盘，批次 ID 和内容重试不变；收到面板对应批次确认后才清理。上报去重继续复用 `TrafficAccounting`，不能用一次 gRPC 成功代替业务入账确认。
4. **同步与运行维护。** 复用面板快照、鉴权和来源约束；明确区分接口拒绝与普通通信故障。保留固定构建、服务日志、队列目录及升级回退方式。

官方提供 `Router.AppendTracker` 和 TCP/UDP 的 `ConnectionTracker` 扩展点，支持自研计数与连接包装这一方向；这些 Go 接口仍须随内核版本适配。依据：[Router 接口](https://github.com/SagerNet/sing-box/blob/v1.14.4/adapter/router.go)、[官方跟踪器实现](https://github.com/SagerNet/sing-box/blob/v1.14.4/common/trafficcontrol/tracker.go)。

若只用官方原样二进制且不增加内核管理能力，就应接受用户更新时重建实例的限制；这不满足当前验收目标，因此不是本报告的推荐替代方案。

### 自研 gRPC 的最小操作面

以下是方案建议，**不是官方已有 RPC，也不是本次已实现的接口**：

| 操作 | 必要语义 |
| --- | --- |
| `GetStatus` | 返回节点/内核版本、能力、运行实例标识和已应用快照摘要，拒绝未知兼容组合 |
| `ApplySnapshot` | 接收本节点配置与完整有效用户快照；校验、幂等应用，明确返回实际应用结果；移除身份时同时执行成员级撤权 |
| `GetUsageSnapshot` | 按稳定成员身份读取不清零的累计计数，附实例标识；用于观察与核对，不能替代持久批次确认 |

授权撤销属于 `ApplySnapshot` 的语义，不再建立第二份独立封禁状态。流量上报由程序内部持久队列完成，不依赖外部 gRPC 调用方持续在线。

如果未来让面板通过远程 gRPC 直接控制节点，需要另行确定连接方向、认证与断线重同步。本次不把“换节点后端”与“重写面板通信协议”合并。

### 现有代码能复用和需要调整的地方

| 入口 | 处理方式 |
| --- | --- |
| `app/Services/NodeAccess.php` | 继续决定成员权益与节点可见范围，业务规则不迁到 gRPC handler |
| `app/Services/TrafficAccounting.php` | 继续完成事务入账、节点/批次去重和重置边界处理 |
| `app/NodeBackends/XboardNode113/`、`routes/api.php` | 可先复用现有 HTTPS 报文语义；新后端应明确登记适配和能力，不能冒充已有验收组合 |
| `app/Enums/NodeProfile.php` 及相关表单/校验 | 新增明确的自研后端版本组合，保留原组合供隔离验证与回退 |
| `app/Subscriptions/` | 共用原业务筛选；只有实际客户端格式差异才修改渲染器，两种格式仍分别验收 |
| `patches/xboard-node-v1.13/` 中已有回归 | 复用其行为要求与失败场景，按新源码移植；不机械套用补丁 |

自研后可以减少 Xboard-Node 本身的兼容负担，但用户热更新、可靠上报和内核升级的维护责任会由我们承担。**更换为自研程序不会让以后任意 sing-box 版本自动兼容。**

## 后续技术验证的通过门槛

建议下一次若启动开发，只做一个隔离的 VLESS / Reality / Vision 最小验证，使用官方 1.14.4 固定提交和两名临时成员。以下条件全部满足后，才判断架构验证通过：

1. 自研控制入口能够应用空/非空用户快照；原样订阅在锁定的 Mihomo 与 sing-box 客户端通过 TCP、HTTPS、UDP。
2. 移除或轮换 A 的身份后，A 的新旧 TCP/UDP 均停止；B 的持续连接与计数保留；恢复 A 后可重新连接。
3. 上下行逐字节核对；大量短连接、采集断线及恢复后仍能说明每个成员的实际入账依据，不用连接历史容量掩盖缺口。
4. 确认丢失、重复报告、进程崩溃和重置后的原批次重放不重复扣量；磁盘写入失败明确报错。记录尚未采样/落盘的损失窗口，不宣称断电零丢量。
5. 用户替换、认证、关闭连接并发测试和 Go race 检查通过；配置重载失败不复活已撤销身份。

VLESS 通过后，Hysteria2、AnyTLS、TUIC 分项接入并验证稳定会话身份。全部完成后仍需按四协议 × 双客户端矩阵验收；本次研究和单协议原型都不能替代这些验收。

如果目标还包括把现有 60 秒轮询改为实时推送，应作为独立任务。采用 gRPC 本身不会自动改变面板计算授权、节点同步和流量入账的时序。

## 本次证据与限制

本次完成了官方发布状态核对、两版完整源码下载、关键接口和四协议实现阅读、12 文件逐字节比较，以及静态断言检查。静态断言确认了关键 RPC 存在、用户更新 RPC 缺失、独立 API 未注册 ManagedService、1000 条关闭连接历史上限及统计清零行为；它验证源码事实，不代表运行验收。

下载归档的 SHA-256（本次获取内容的标识，不作为官方二进制校验值）：

| 源码归档 | SHA-256 |
| --- | --- |
| `v1.14.4` | `0958ccd23b1ea9a141d715d15478b1e040fd04bcca19d8ff5529636b1b753e18` |
| `v1.15.0-alpha.13` | `29047987ed69ba790f2ae4eec62abf41bd1619d093af071f505b4ba081e06b44` |

未执行新二进制编译、性能测试、Go race、真实 TCP/UDP、强杀恢复或服务器操作；没有改动业务代码、数据库、节点构建或生产配置。本文是可行性结论与验证建议，不将自研后端登记为已支持，也不自动开始新功能。
