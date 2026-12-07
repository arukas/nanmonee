# 节点配置与有效用户同步（T13）

日期：2026-10-18。配置/有效用户同步已完成；455 项测试/4290 次断言、124 个 PHP 文件的 PSR-12 检查及生产构建通过。指定 VPS 的固定修复后端、Mihomo 与 sing-box 真实联调及只读桌面/窄屏页面验收通过。

本页保留 T13 交付证据；当前后端要求包含 T14 可靠上报的 T15 停权构建，见 [流量模块](node-traffic.md)与[停权模块](node-access.md)。配置/用户字段不变，用户快照现在另记录不含凭证的首次下发来源。

T29—T31 的 [Hysteria2](hysteria2.md)、[AnyTLS](anytls.md) 与 [TUIC v5](tuic.md) 沿用相同用户快照、ETag 和业务筛选；配置分别映射 `hysteria`（`version=2`）、`anytls`、`tuic`，只返回各自的 TLS SNI、证书文件路径和公共轮询设置，不包含 Reality/Vision 参数。TUIC v5 由固定内核锁定，不使用 Hysteria2 的版本字段。各自使用固定修复构建，下方接口表保留 VLESS 基线。

## N1-3 当前接口（2026-11-05）

配置与有效用户改由 `GET /api/node/v1/config`、`GET /api/node/v1/users` 提供，使用 `Authorization: Bearer` 与 `X-Nanmonee-Node-Id` 请求头；不再使用 `token/node_id/node_type` 查询参数。配置中的协议为规范名 `vless`/`hysteria2`/`anytls`/`tuic`，ETag/304、排序、授权组过滤、grants 写入与响应脱敏规则保持不变。旧 `v1/server/UniProxy/*` 已删除并返回 404。以下 T13 段落保留历史接口说明。

## N10 托管证书同步（2026-12-02）

Hysteria2、AnyTLS、TUIC 节点选择面板证书后，`cert_config.cert_mode` 为 `managed`，响应含证书 ID、递增 revision、完整证书链和私钥。新 Agent 以 `X-Nanmonee-Managed-Cert: nanmonee-managed-cert-v1` 声明能力；旧 Agent 未声明时返回 409，不降级为 file。原文件路径模式不变。ETag 仍覆盖完整正文，续期改变 PEM/revision 后不会错误返回 304。

Agent 0.15.0 在校验与原子落盘后才接受新 ETag，再把路径交给原 runtime：材料变化触发监听重建，普通成员更新继续热更新。VLESS 不携带证书配置。详见[证书管理](certificates.md)。

## sing-box 出站规则

管理员在「VPS 管理 → 全局出站规则」保存适用于所有受管节点的规则，在节点编辑页补充该节点的规则。两处配置都是 JSON 数组。每条使用 `action: reject` 和 `port`、`domain` 或 `domain_suffix`，各匹配字段可填一个值或数组。`domain_suffix` 包含域名本身及其子域名。同一条同时指定端口与域名时，两者均须匹配。留空或 `[]` 清除当前范围的规则。[sing-box 路由规则](https://sing-box.sagernet.org/configuration/route/rule/)

全局端口规则示例

```json
[{"port": 25, "action": "reject"}]
```

单节点域名规则示例

```json
[{"domain_suffix": "google.com", "action": "reject"}]
```

全局规则与当前节点的规则一起写入配置快照和 ETag，自建 Agent 0.12.0 起随 `X-Nanmonee-Egress-Protocol: nanmonee-egress-v1` 请求配置。有效规则非空时，未声明该协议的节点收到 409，并按既有撤权流程暂停代理。配置成功变更后，节点重新加载内核，已建立代理连接会断开。规则作用范围为受管 sing-box 转发流量。

UDP 按数据报检查目的端口与明确指定的目标域名。域名规则也匹配新连接路由时可识别的 HTTP Host、TLS SNI 和 QUIC SNI。直接使用 IP 且路由时没有可识别域名的流量，仍可按端口过滤。其他目标交给默认 `direct` 出站。[sing-box 路由动作](https://sing-box.sagernet.org/configuration/route/rule_action/)

Agent 0.13.0 起支持单独以 `ip_cidr` 拒绝 IPv4/IPv6 目标，直连域名解析后也检查地址。

Agent 0.16.0 起以内置 sing-box 用户态 WireGuard Endpoint（`system: false`）取代原外置 `warp_port`（wireproxy SOCKS5）：
- 管理员在节点编辑页粘贴 `wgcf generate` 生成的 `wgcf-profile.conf`（可选填写 `reserved` / `client_id`、调整 `mtu` / `workers` / `persistent_keepalive` / `ipv6_enabled`），面板加密存储在 `nodes.warp_config`（页面与审计快照不回显私钥）。
- 节点规则（JSON）支持 `action: "reject"` 与 `action: "route"` + `outbound: "warp" | "direct"`（允许省略 `action` 直接写 `outbound`），匹配字段扩展为 `domain`、`domain_suffix`、`domain_keyword`、`domain_regex`、`port`、`ip_cidr`、`network`（`tcp`/`udp`）。全局规则仍仅允许 `reject`，并在节点规则之前按数组顺序生效。
- 完整支持 TCP 与 UDP（含 UDP DNS、QUIC/HTTP3）；命中 `warp` 的流量经隧道内 `1.1.1.1` 解析并在 WARP 断开时直接失败，不回退宿主机 `direct`。
- 节点启用 WARP 或使用新路由规则语法时，配置请求必须声明 `X-Nanmonee-Warp-Protocol: nanmonee-warp-v1`，旧版 Agent 返回 409 fail-closed。
- **破坏性迁移说明**：已移除 `nodes.warp_port` 字段及旧版硬编码 Google 分流逻辑；原使用 `warp_port` + `wireproxy` 的节点在升级至面板新版本与 Agent 0.16.0 后，需在节点编辑页粘贴各自独立的 `wgcf-profile.conf` 并在节点规则（JSON）中配置所需分流规则，随后可停用并卸载宿主机 `wireproxy`。

Agent 0.17.0 起支持按嗅探协议匹配出站规则（当前白名单支持 `protocol: ["bittorrent"]`，覆盖 TCP BitTorrent 握手、UDP uTP 与 BEP-0015 UDP Tracker）：
- 全局与单节点规则均可使用 `protocol` 字段（单值或数组，大小写不敏感，归一化为小写）。
- 当合并后的规则包含 `protocol` 字段时，配置请求必须声明 `X-Nanmonee-Protocol-Egress: nanmonee-egress-protocol-v1`，旧版 Agent 返回 409 fail-closed；不含 `protocol` 的规则继续兼容旧版 Agent。

Agent 0.18.0 起可使用「基础设施 → 规则集管理」中的远程 HTTPS 二进制规则集（`.srs`）。填写标签和来源 URL 后启用，在全局或节点出站规则中用 `rule_set` 引用一个或多个标签，例如 `{"rule_set":"geosite-telegram","outbound":"warp"}`。全局规则使用 `reject`。规则集有引用时可编辑 URL，停用、改名或删除前须移除引用。面板只下发当前节点用到的定义和 URL，定义变更更新配置 ETag。旧 Agent 在有引用时收到 409，配置全局引用前应先升级所有启用节点。

规则集由 sing-box 直连下载，域名通过节点本地解析器引导。命中 WARP 的代理流量继续使用隧道内 DNS。首次下载失败会阻止应用该配置，定期刷新失败保留内存中上次成功加载的版本。规则集来源可控制分流结果，应由管理员选用可信来源。[sing-box 规则集](https://sing-box.sagernet.org/configuration/rule-set/)

反向代理接入可在节点表单填写独立公网连接端口。订阅使用公网端口，Agent 仍监听节点端口。

从 Xboard 接管现有 VLESS Reality 节点时，按[节点迁移手册](xboard-node-migration.md)并行验证、切换 HAProxy 与回退。

## 固定协议

沿用 [T09 固定组合](../node-integration.md) 和 [T12 节点鉴权](node-api-auth.md)。单节点模式通过有效 HTTPS 拉取以下接口；API 密钥、节点 ID、`vless` 类型及启用/profile 检查都先于条件响应，不接受管理员会话替代节点密钥。

真实联调发现原版 v1.13 从空用户启动后不能仅靠用户轮询启动内核：`applyUserUpdate` 在更新新用户状态前调用 `ensureRunning`，旧状态为空便直接返回。T13 增加了最小控制流程修复及失败回滚测试，仍使用相同 API 与嵌入内核；Go 单元/竞态、构建及真实恢复已通过，补丁、版本和产物摘要见 [固定修复构建](node-backend-build.md)。界面已明确要求同步修复构建，不把未修复的原版当作完整同步验收组合。

实际兼容目标为 `www.apple.com:443`、相同 SNI、`chrome` 指纹和独立 Reality 密钥/short ID。新建表单使用这个已验证默认值；已有节点参数不自动改写。本次 `www.microsoft.com` 返回的证书记录长 8273 字节，超过固定内核所用 metacubex/utls v1.8.4 的 8192 字节握手读取上限；T09 的普通 TLS 检查不足以证明 Reality 可用。更换目标或目标 TLS 行为变化后须重新实测两种客户端。

| 接口 | 完整响应 |
| --- | --- |
| `GET /api/v1/server/UniProxy/config` | VLESS、TCP、Reality、Vision、监听 `::` 与节点端口、SNI、握手目标、此节点私钥和 short ID、`kernel_type: singbox` 及 60 秒轮询/上报间隔 |
| `GET /api/v1/server/UniProxy/user` | `users` 数组，每项仅包含成员数字 ID、连接 UUID、`speed_limit: 0`、`device_limit: 0`；后两项表示没有额外限速/设备数限制 |

节点 API 字段映射只存在于 `app/NodeBackends/XboardNode113/SyncController.php`，依据固定 [面板客户端](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/panel/client.go)、[报文类型](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/panel/types.go)和 [sing-box 内核配置映射](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/kernel/singbox/config.go)。没有增加其他后端版本或机器模式；[T18 客户端渲染器](subscriptions.md)独立于此映射，复用 `NodeAccess` 的同一权益与访问组查询。

配置响应有意只向鉴权节点提供它自己的 Reality 私钥；用户响应有意只向所属节点提供有效连接 UUID。两者都不包含节点 API 密钥、其他节点私钥、订阅令牌或密码，也不使用模型通用序列化返回秘密。响应为 `no-store, private`、`no-referrer`；保留 T12 的代理查询日志过滤及固定错误内容。

## 业务筛选

`app/Services/NodeAccess.php` 负责业务规则，不依赖 Xboard/sing-box 字段。以一个 SQL 查询取得已保存的连接凭证，要求：

- 账号为启用的普通成员；存在个人分配及凭证。
- 分配未撤销，且没有到期时间或到期时间严格晚于本次查询时间；到期时刻本身即失效。
- 额度为 `null`，或上传加下载仍严格小于额度；零额度、恰好用尽和超额均不下发。有限额度通过减法比较，避免两个大整数计数相加溢出。
- 个人实际分配和此节点至少共用一个启用的访问组；无绑定、只匹配停用组或属于另一节点组的成员均不下发。多组匹配不重复，结果按成员 ID 排序。

只采用个人分配，不追溯模板后续的名称、额度、启停或默认组变化。登录密码和 Web 会话版本也不改变独立连接 UUID 的授权；账号停用仍会排除成员。旧成员缺少凭证时不自动补建，不清零到期周期、不写业务审计。T13 交付时轮询完全只读；T14 在响应构造成功后幂等写入节点/成员首次下发来源，304 保留首次时间，后续撤组保留历史来源以接收迟到流量，业务权益不变。T16 另在有效 200/304 后记录当前节点最后通信，仍不改变配置更新时间、权益或审计，见 [通信状态](node-communication.md)。

## 条件响应与撤权边界

每次根据实际响应正文计算带引号的 SHA-256 ETag，支持 `If-None-Match` 和 304。没有条件头时始终返回完整快照。成员到期、资格或访问组变化、订阅及连接凭证重置都会重新计算用户快照。

从非空变为空时返回 **200 `{"users":[]}`** 及新的 ETag，不能返回 `null`，也不能沿用非空快照的 304。固定后端把空数组当作完整替换，把 304 当作保持原值。已取得空快照的客户端再次携带该空快照的 ETag，才可得到 304。

正常通信下默认每 60 秒拉取配置与用户，节点本地可覆盖轮询间隔。配置变化会触发内核重载；用户变化更新授权集，对同步后的新连接生效。解析/数据库错误返回固定 500，不伪造空用户成功或 304；固定后端在通信失败时保留已加载快照，因此通信故障期间不能保证撤权时限。

T13 交付时 `POST /api/v2/server/report` 返回 404，真实流量尚未计入面板；后续 T14 已接入可靠批次上报及入账，旧格式握手拒绝 409，尚未实现的状态等处理器仍返回 404。按用户强制断开既有连接见 [T15](node-access.md)。原服务节点未切换到新面板，联调进程使用独立端口和目录。

## 代码与契约入口

| 文件 | 用途 |
| --- | --- |
| `app/Services/NodeAccess.php` | 个人权益和启用组筛选、稳定去重 |
| `app/NodeBackends/XboardNode113/SyncController.php`、`routes/api.php` | 固定配置/用户映射、条件响应 |
| `tests/Feature/NodeSyncTest.php` | 29 项协议、权益、缓存、组隔离、轮换、失败及只读行为测试 |
| `tests/Fixtures/xboard-node-v1.13/config-response.json`、`users-response.json` | 使用合成测试秘密的响应契约，不含实际环境凭证 |
| `tests/Feature/NodeApiAuthenticationTest.php`、`MemberCredentialTest.php` | 更新原 404 边界和凭证页提示的既有回归 |

T13 复用原有表、模型与关系，无新增迁移或模型注释变化。本机业务数据应与本次开始前的摘要一致；T14 的新增结构另见流量模块。

## 验收结果

- PSR-12 修复/检查与生产构建通过，全套 455 项测试/4290 次断言通过。
- 自动化覆盖协议契约、真实 GET 传输、仅节点自身秘密、权限先于 ETag、启用/profile/轮换后的条件请求拒绝；覆盖到期精度、零/不限/最大额度及大计数、停用/撤销/未分配/无凭证、模板独立、组隔离/去重/停用/空绑定、空快照和恢复、连接/订阅分别轮换、解密失败及只读轮询。
- VPS `releases/t13-20261017` 使用 `v1.13-nanmonee-sync.1`，配合 Mihomo v1.19.32 与 sing-box v1.14.3。空用户启动先拒绝连接，新增两个有效成员后默认 60 秒轮询在 47.37 秒后放行；两名成员在两种客户端均通过 TCP、外部 HTTPS 及各 38 字节 UDP/XUDP 证明流量。证明服务临时绑定 VPS 公网地址，保留后端默认私网阻断规则。
- 后续边界验收仅把节点本地拉取间隔覆盖为 2 秒：账号停用、零额度、到期、撤销、组停用和个人组移除均拒绝目标成员的新连接，恢复后可用，另一成员保持可用。两种客户端均拒绝其他组成员；两个节点的用户范围和 API 密钥隔离通过。
- 非空变空返回 200 新 ETag 并撤销双方新连接，恢复后重新放行；配置/用户的真实 304、UUID 轮换后旧值拒绝/新值可用、端口重载到 31444 并恢复通过。API 解密失败返回 500，已加载代理继续可用；修复后再次停用成员证明轮询恢复。原官方后端在非空状态回退及修复后端恢复均通过，原版空用户缺陷保留在回退限制中。
- 获授权的临时管理员只读查看节点列表、编辑/新建表单及凭证提示；1280px 桌面与 390px 窄屏通过，无页面横向溢出、明文密钥或 UUID。初次只读验收前后九张业务表摘要相同；浏览器未执行凭证轮换或秘密下载，最终已退出。
- 临时四个账号、三个组、一个模板、三份分配/凭证、两个节点及四条凭证记录已清理，临时进程、端口和秘密文件已移除。VPS 原有 25 张表内容与验收前一致，完整性/外键通过；本机原有 25 张表内容不变。共享环境、原节点二进制及原节点/HAProxy 进程保留。

不含秘密的远端证据保留于 `/opt/nanmonee-debug/private/t13-sync-check.json`、`t13-browser-check.json`、`t13-cleanup-check.json`；源码和修复构建保留在独立工具目录。页面截图：桌面（本地记录）、390px 表单（本地记录）、[390px 凭证提示](../screenshots/t13-credentials-mobile.jpg)。

T13 交付时的下一项为 T14；可靠上报和既有连接断开分别见 [T14](node-traffic.md)与[T15](node-access.md)，当前进度以路线图为准。
