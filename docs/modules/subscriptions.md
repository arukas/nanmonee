# 订阅导出

验收日期：2026-10-19。T18 已完成；固定 Debian amd64 CLI 组合的实际下载、配置校验、原样加载及连接验收通过。

客户端配置由独立渲染器输出，共用成员身份、有效权益和节点访问组规则。成员获取链接、查看节点及轮换凭证的入口见[成员订阅](member-subscriptions.md)。

Mihomo 和 sing-box 导出 VLESS（Reality + Vision）、[Hysteria2](hysteria2.md)、[AnyTLS](anytls.md) 与 [TUIC v5](tuic.md)。N6 新增 Quantumult X 的完整配置和节点资源，覆盖其中的 VLESS、Hysteria2 和 AnyTLS。v2rayN 导出四种协议的 Base64 节点列表。Shadowrocket 导出四种协议的完整 YAML 配置，包含授权节点与分流规则。

## 节点显示名称

各格式及成员预览统一显示「地区旗帜 原节点名 [倍率x]」。地区依次取 VPS 的 `country_code`、已有 IP 查询的地区、VPS 名称最后一段的已知机房代号（tyo、hkg、sea、sjc、lax、oregon）。无法判断时省略旗帜。倍率取节点的 `traffic_multiplier`，保留有效小数。仅调整显示名称，计费和节点原名不变。旧接口的关键词和 sing-box 模板的组过滤仍匹配原名，组成员指向输出名称。客户端中手写的精确名称引用需要同步更新。

## 通用订阅链接

成员页提供一条明文链接 `GET /api/subscriptions?token=<订阅令牌>`（`subscriptions.auto`）。客户端每次刷新时，服务端根据请求的 `User-Agent` 选择格式，匹配时忽略大小写并解码 URL 转义。UA 只决定输出格式，成员身份、节点授权、格式开关和 IP 限流照常校验。

| 客户端标识 | 响应 |
| --- | --- |
| Sub-Store、substore | 仅明文模式，YAML `proxies` 节点列表 |
| Shadowrocket | 小火箭专用 YAML 模板，含节点与分流 |
| Quantumult X、QuanX、QX | `[server_remote]` 节点资源 |
| sing-box、singbox、SFM、SFI、SFA、Hiddify | sing-box JSON 完整配置 |
| Mihomo、Clash 系列 | Mihomo YAML 完整配置 |
| v2rayN、浏览器、空或未知 UA | v2rayN Base64 节点列表 |

已识别的格式关闭时返回 403，无法匹配可用协议时返回 409。关闭 v2rayN 后未知客户端也会收到 403。成功响应携带 `Vary: User-Agent`、用量和 24 小时刷新间隔，日志记录实际输出格式。仅接受单个 `token` 查询参数，旧 `/s/{token}` 的 `flag`、`types` 和 `filter` 只在该旧入口生效。旧入口现已识别 Shadowrocket，其他客户端沿用原响应。

age 订阅仍使用各自的专属链接和独立令牌。Sub-Store 切换到加密模式后，通用链接对 Sub-Store UA 返回 403。已发放的专属明文链接只在原模式和授权有效时可用。

浏览器手动下载使用 `GET /subscription/download/{format}`，仅接受已登录成员本人的 HTTPS 会话，不带令牌或其他查询参数。支持下表五个完整导出格式，Quantumult X 返回完整配置。该入口和客户端订阅共用权限、渲染器及限流。

## 兼容接口与默认配置

| HTTPS GET 路径 | 客户端版本 | 下载文件与默认入站 |
| --- | --- | --- |
| `/api/subscriptions/mihomo?token=<订阅令牌>` | Mihomo v1.19.32 | `nanmonee-mihomo.yaml`；仅回环 mixed 7890 |
| `/api/subscriptions/sing-box?token=<订阅令牌>` | sing-box v1.14.3 | `nanmonee-sing-box.json`；仅回环 mixed 1080 |
| `/api/subscriptions/qx?token=<订阅令牌>` | Quantumult X v1.9.0 build 965+ | `nanmonee-qx.conf`；完整配置 |
| `/api/subscriptions/qx/nodes?token=<订阅令牌>` | Quantumult X v1.9.0 build 965+ | `nanmonee-qx-nodes.txt`；`[server_remote]` 节点资源 |
| `/api/subscriptions/shadowrocket?token=<订阅令牌>` | Shadowrocket v2.2.81 | `nanmonee-shadowrocket.yaml`，节点与分流规则 |
| `/api/subscriptions/v2rayn?token=<订阅令牌>` | v2rayN v7.14.0 | `nanmonee-v2rayn.txt`；Base64 编码节点分享链接列表 |

完整配置命名路由为 `subscriptions.export`，节点资源路由为 `subscriptions.qx.nodes`。标准下载的查询字符串只包含一个 `token` 参数，值为 32 或 64 个小写十六进制字符。迁入成员使用原 Xboard 令牌，生成和轮换使用 [T11](member-credentials.md) 定义的 32 字节随机数。所有订阅地址共用每来源 IP 每分钟 60 次的限额。

订阅通过令牌独立鉴权。先匹配令牌 SHA-256，再读取当前连接 UUID 和授权节点。请求记录只保存访问元数据，凭证、用量、日期和节点通信字段照原业务规则独立更新。

成功返回带 `X-Subscription-Version` 的附件。Mihomo 和 Shadowrocket 使用 `application/yaml`，sing-box 使用 `application/json`，QX 和 v2rayN 使用 `text/plain`。所有成功及错误响应使用 `no-store, private`、`no-referrer` 与 `nosniff`；不设置订阅会话 Cookie，不提供 ETag/304 或缓存旧配置。代理查询日志必须保留 [节点鉴权](node-api-auth.md) 的过滤规则；应用继续使用 API 的固定错误与脱敏异常处理。

| 状态 | 含义 |
| --- | --- |
| 400 | 以非 HTTPS 请求抵达应用 |
| 401 | 令牌缺失、形状错误、旧/未知令牌或额外查询参数；GET/HEAD 带正文也拒绝 |
| 403 | 没有可下发的授权节点、对应格式未开启，或通过通用链接请求加密模式的 Sub-Store |
| 404 / 405 | 未支持的格式 / HTTP 方法 |
| 409 | 授权范围出现未知协议，或当前客户端没有可用协议（如 QX 仅获得 TUIC 节点） |
| 429 / 500 | 来源 IP 超限 / 解密或内部错误，正文均不包含 URL、令牌、密文或堆栈 |

## 权限与版本边界

[NodeAccess](../../app/Services/NodeAccess.php) 同时负责节点侧有效成员与订阅侧有效节点，共用权益和组查询：有效非管理员、未撤销且未到期的个人分配、仍有剩余额度或不限流量、至少一个启用的共同访问组。只导出启用节点，按管理员排序值、节点 ID 排序，重叠组不重复；模板后续变化不追溯个人实际组。通信超时不直接剔除配置，通信状态与代理可用性仍按 [T16](node-communication.md) 区分。

输出只包含当前成员的连接 UUID 和所属节点的连接参数：VLESS 使用 UUID、Reality 公钥及 short ID；Hysteria2 / AnyTLS 将成员 UUID 映射为连接密码；TUIC v5 同时输出成员 UUID 与同值连接密码，设置 h3、cubic / native UDP 并关闭 0-RTT。这三种证书协议均正常校验证书，不含 Reality 字段或服务器证书路径。地址、端口及 SNI 按所选协议输出；Reality 私钥、节点 API 密钥、订阅令牌/摘要、登录密码、其他成员 UUID 和其他组的节点均不输出。节点私钥、API 密钥及订阅令牌密文不为渲染而解密，只有 UUID 与 VLESS 节点的 short ID 需要解密。

业务查询不依赖客户端字段。[控制器](../../app/Http/Controllers/SubscriptionController.php) 将节点公开连接参数交给 [Mihomo](../../app/Subscriptions/Mihomo.php) 或 [SingBox](../../app/Subscriptions/SingBox.php) 渲染。最低客户端版本集中记录在 [SubscriptionFormat](../../app/Subscriptions/SubscriptionFormat.php)，每种格式使用一套映射。

Mihomo 和 sing-box 的内置配置提供一个只含授权节点的 `PROXY` 选择组，默认取排序第一项，全部请求走该组；不配置 TUN、系统代理、外部控制接口、自动测速、规则下载或订阅提供者。sing-box 以新版 `local` DNS 服务器和 `default_domain_resolver` 解析节点域名。Mihomo 使用 YAML 顶层映射与 JSON 流式值，避免新增 YAML 依赖并安全转义名称；节点标签原样使用管理员配置的名称，不附加节点 ID，重名节点保留相同名称；换行、引号、注释符不会变成配置指令或覆盖选择组。

格式字段依据 [Mihomo VLESS 文档](https://wiki.metacubex.one/config/proxies/vless/)、[sing-box VLESS 文档](https://sing-box.sagernet.org/configuration/outbound/vless/)与[路由文档](https://sing-box.sagernet.org/configuration/route/)，最终以固定二进制的实际校验和连接为准。公开契约样例为 [Mihomo YAML](../../tests/Fixtures/subscriptions/mihomo-1.19.32.yaml) 与 [sing-box JSON](../../tests/Fixtures/subscriptions/sing-box-1.14.3.json)，只使用保留域名及测试身份，不含实际站点凭证。

## N6 订阅模板与 Quantumult X

每种客户端有一份全站默认模板，可由管理员编辑。每名成员针对每种客户端可保存一份个人模板，完整配置按个人模板、全站默认、内置模板依次回退。成员恢复默认后跟随当前全站设置。保存或恢复模板后从原地址重新获取完整配置，授权节点随请求生成。

模板使用纯文本，最多 65,536 个 UTF-8 字符。`{{nodes}}` 必须保留一次。Mihomo 和 Shadowrocket 放在顶层 `proxies` 值位置，sing-box 放在 `outbounds` 数组内，QX 放在 `[server_local]` 的独立行。`{{node_names}}` 可插入策略组，Mihomo 和 sing-box 写作 `[{{node_names}}]`，QX 使用逗号分隔的原生标签。面板只替换这两个占位符，并检查节点位置及 JSON 语法。自定义的 DNS、策略和规则由对应客户端读取校验。

[QuantumultX](../../app/Subscriptions/QuantumultX.php) 按 [Sub-Store 2.44.31 的 QX 输出](https://github.com/sub-store-org/Sub-Store/blob/2.44.31/backend/src/core/proxy-utils/producers/qx.js)及 [QX 官方公告](https://t.me/QuanXNews/447)映射 VLESS Reality/Vision、AnyTLS 与 Hysteria2（含端口跳跃、Salamander 混淆及下行带宽 `download-bandwidth`；QX 协议行不含独立上行带宽参数，上行仅下发到 Mihomo `up` 与 sing-box `up_mbps`）。AnyTLS 和 Hysteria2 校验证书及 SNI。IPv6 地址加方括号，标签去除行分隔符和字段分隔符。TUIC 节点由 Mihomo 和 sing-box 下发。QX 节点资源按原生格式每行一个授权节点，可独立刷新，模板里的筛选和规则随完整配置下载。配置样例见 [QX CONF](../../tests/Fixtures/subscriptions/qx-1.9.0.conf)。

QX 1.9.0 build 965 首次在 TestFlight 提供原生 Hysteria2。N6 对照 Sub-Store 解析器验收输出，QX 实机验证另行安排。

sing-box 模板可在 `selector` / `urltest` 上使用 `include`、`exclude` 和 `fallback`。前两项按节点标签筛选授权节点，缺少匹配时按顺序尝试备用标签或模式。导出保留策略组中已有的固定出站，并将模板筛选字段转换为客户端可读取的出站列表。

2026-11-28 将旧 Xboard 的 Clash Meta 和 sing-box 模板设为 panel-host 的全站默认。Mihomo 使用原生 `include-all-proxies` 和 `filter` 映射原有节点筛选，sing-box 复用 `include`、`exclude` 和 `fallback`。两者的美国筛选都识别现有西雅图节点。对照旧模板和正式下载配置，除注入节点及策略组的动态节点选择外，固定策略、DNS、分流和其他设置均一致。Mihomo 有 27 条规则，sing-box 有 16 条规则和 14 个规则集。[Mihomo 策略组文档](https://wiki.metacubex.one/en/config/proxy-groups/)

旧站 6 份模板原件在目标机私有归档，摘要与旧站一致。Mihomo 和 sing-box 的原件对应已启用的模板，其他 4 份原件供后续使用。旧站 QX 提供节点资源，新站 QX 完整配置沿用 N6 内置模板。

## Shadowrocket 完整配置

通用链接按 User-Agent 识别 Shadowrocket，固定接口、旧链接和手动下载均使用[小火箭模板](../../resources/subscriptions/shadowrocket.stub)。与 Mihomo 共用节点编码，格式开关、全站和个人模板各自独立。旧链接的节点过滤同样作用于策略组。固定链接也返回用量、到期时间和刷新间隔。

模板使用规则模式。保留顶层 `proxies: {{nodes}}` 和策略组中的 `[{{node_names}}]`。保存时检查 YAML 语法、节点与策略组占位符和末尾 MATCH 去向。默认仅包含一个手选组，本地网络、.cn 和中国大陆 IP 直连，其余走 PROXY，无外部规则集。修改后在客户端更新配置。

[小火箭社区使用手册](https://github.com/LOWERTOP/Shadowrocket#配置文件)说明可通过 Clash YAML 一次导入节点和规则。之前使用首页节点订阅的成员需在「配置」中导入一次，详见[导入步骤](../guide/member.md#用小火箭添加订阅)。v2.2.81 是项目兼容目标，尚未用 iOS 真机验证。

[V2rayN](../../app/Subscriptions/V2rayN.php) 将授权节点编码为标准分享链接并做 Base64 编码：VLESS Reality/Vision 输出 `vless://`（`encryption=none`、`flow=xtls-rprx-vision`、`security=reality`、`fp=chrome`、`pbk`、`sid`、`type=tcp`），Hysteria2 输出 `hysteria2://`（含 `sni`、`insecure`、可选 `mport` 与 `obfs=salamander`/`obfs-password`），AnyTLS 输出 `anytls://`（`sni`、`insecure`），TUIC v5 输出 `tuic://`（`sni`、`alpn=h3`、`congestion_control=cubic`、`udp_relay_mode=native`、`allow_insecure`）。上传和 DNS-01 证书正常校验证书（`insecure=0` / `allow_insecure=0`）；自签证书节点按 `tls_insecure` 输出 `insecure=1` / `allow_insecure=1`，与 Mihomo、sing-box 及 Quantumult X 保持一致。节点名通过 RFC 3986 fragment 编码确保单行安全，IPv6 地址自动加方括号。配置样例见 [v2rayN TXT](../../tests/Fixtures/subscriptions/v2rayn-7.14.0.txt)。

## 旧链接兼容和请求日志

Nanmonee 将已保存的 Xboard 令牌迁入成员的主订阅凭证，更新凭证版本并删除单独的迁入字段。原 Xboard 链接换用 Nanmonee 域名即可沿用 `/s/{token}` 和查询参数。迁入成员先前从 Nanmonee 复制的 64 字符链接需重新复制。标准下载和兼容入口都查询当前令牌，重置后两个入口同时撤销原值。

兼容入口通过 `flag` 或 User-Agent 选择 Mihomo、sing-box、QX 节点资源、Shadowrocket 完整配置或 v2rayN 节点订阅。缺少可识别的客户端标识时默认下发 Mihomo。`types` 和 `filter` 在该成员的授权范围内筛选节点。套餐信息由 Nanmonee 生成。

管理员在「成员访问凭证」按需查看当前订阅令牌。「操作与任务记录 → 订阅请求」可按会员编号查看时间、来源 IP、User-Agent、客户端格式和状态码。到达应用的成功、失败和限流请求都会记录，会员字段在令牌匹配后填入。日志只保存脱敏元数据，入口网关须对 `/s/` 路径和所有订阅查询字符串脱敏，并提供可信的来源地址。

## 撤销与刷新

重置会同时更换订阅令牌和连接 UUID。标准、兼容和节点资源的旧订阅链接立即停止通过面板鉴权。使用新链接下载会取得新 UUID；节点成功轮询后撤销旧身份并关闭其既有连接，详见 [T15](node-access.md)。

停用账号、到期、撤销分配、用尽额度或移除有效组会使订阅不再下发节点。恢复权益后同一有效令牌可再次下载；到达重置日期本身不会在 GET 内清零，仍等待 [自动重置任务](automatic-resets.md)。拒绝订阅下载不能代替节点侧停权，客户端保存的旧文件也不会因 URL 失效自动消失。

## T18 验收与回退

本项没有迁移、模型变更或新依赖；141 个 PHP 文件的 Pint 修复/检查和生产构建通过。新增 40 项订阅测试、348 次断言，全套 603 项测试、5343 次断言通过；与节点同步一同执行的针对性回归为 70 项、520 次断言。覆盖两种脱敏契约、严格令牌边界、共同权益筛选、组隔离/去重/排序、空节点拒绝及恢复、两类轮换、未知 profile、解密失败、限流和完整业务表只读性。

指定 VPS 使用现有服务与请求校验创建两名不同额度、不同访问组的成员和三个临时节点；其中一个节点停用，两个启用节点使用相同且包含换行、引号、注释符的名称。两种真实下载文件均由锁定二进制校验后原样加载，无临时改写配置：

| 场景 | 两种客户端的实际结果 |
| --- | --- |
| 两名成员独立下载 | 各自只含所属启用节点，TCP、HTTPS、UDP/XUDP 均通过 |
| 只轮换订阅令牌 | 两个旧链接为 401；新文件与原文件字节相同；新下载与原已导入文件均继续连接 |
| 只轮换连接 UUID | 保留订阅令牌，两个旧文件在默认轮询同步后均拒绝新连接；重新下载的文件均完成三种连接 |
| 撤销与恢复个人分配 | 撤销后两种下载均为 403，另一成员仍为 200；恢复后原有效令牌可用 |
| 恢复并加入两个访问组 | 两个同名节点使用不同 ID 标签并按顺序导出，停用节点不出现；两种完整配置校验和三种连接均通过 |

本项没有修改后端二进制；沿用 `v1.13-nanmonee-access.1`，与固定两客户端的产物摘要重新核对一致。真实流量排空后，6 条收据、3 条每日记录与两名成员当前计数逐项相等，待发批次为 0。停止本次两个后端后，18 次有效/无效 GET/HEAD 请求前后的全部 28 张表摘要一致，节点通信字段和下发来源均未因订阅请求变化。24 份运行/访问日志及 Caddy journal 扫描了 18 种本次秘密，公开代码/契约/文档包亦无明文匹配。

已精确清理三个账号、两组、一模板、三节点、两分配/凭证、四条权益记录、四条凭证记录、五条节点记录及关联/流量元数据；原有 28 张表内容、共享环境及原节点/HAProxy 进程保留，SQLite 完整性/外键通过，`/up` 与 `/login` 为 200。本机原 28 张表和三个已有账号未变；两端临时秘密、配置、数据库副本和脚本已删除，测试端口无遗留。T18 验收时发布为 `releases/t18-20261018`，当前版本见 固定调试环境（本地记录）。

不含秘密的报告保留在 VPS 的 `/opt/nanmonee-debug/private/t18-*-check.json`，包括 `start`、`initial`、`new-token`、`old-import`、`old-uuid`、`new-uuid`、`revoked`、`expanded`、`process`、`accounting`、`readonly`、`log`、`source` 和 `cleanup`。页面、CSS 与 JS 保持原有资源，未新增订阅界面，未进行本项浏览器/窄屏验收；成员页面见 [T19](member-subscriptions.md)，固定版本 CLI 导入说明见 [T21](client-guide.md)，图形客户端仍需单独验收。

回退使用保留的 `releases/t17-20261018`，保留共享 APP_KEY、数据库及节点待发批次；T18 无数据库结构回退。回退会停止提供订阅接口，不会撤销已下发的连接凭证或删除历史用量。只有上述 Debian amd64 CLI 组合在本项验收，其他版本和 GUI 封装须分别核对差异与实测。
