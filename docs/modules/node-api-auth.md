# 节点接口鉴权（T12）

日期：2026-10-17。T12 已完成。自动化、构建、指定 VPS 的真实节点握手、密钥撤销、日志脱敏及获授权的浏览器只读页面验收通过；临时数据已清理。

## N1-3 当前契约（2026-11-05）

旧 Xboard-Node v1.13 适配已删除，节点 API 只保留自研 agent 的一套契约：

- `POST /api/node/v1/handshake`
- `GET /api/node/v1/config`
- `GET /api/node/v1/users`
- `POST /api/node/v1/report`

鉴权统一使用请求头：`Authorization: Bearer <64 位小写十六进制密钥>` 与 `X-Nanmonee-Node-Id: <节点 ID>`。URL 查询、JSON 正文中的 token/node_id/node_type 不再参与鉴权；请求带查询参数、GET 带正文、POST 非 JSON 或 JSON 损坏均返回 401。协议从数据库中的节点读取，不信任请求声明的协议；规范值为 `vless`、`hysteria2`、`anytls`、`tuic`，`hysteria` 别名已删除。

握手仍要求 `node_backend_protocol=nanmonee-node-v1`、可解析的 `node_backend_version`，并按存储协议检查 Hysteria2/AnyTLS/TUIC 能力字段；TUIC 最低版本仍为 `0.7.0`。配置/用户响应继续使用 ETag 与 304，配置中的协议字段为规范名。旧 `/api/v1/server/UniProxy/*`、`/api/v2/server/*` 已返回 404，不再提供回退。

代码入口：`app/NodeApi/`（`AuthenticateNode`、`HandshakeController`、`SyncController`、`TrafficReportController`、`BootstrapConfig`）。启动附件字段由 `node_type` 改为 `protocol`。以下 T12/T13/T14 段落保留历史契约说明，不再代表当前接口。

## 节点密钥管理

每个新节点自动生成独立的 32 字节随机 API 密钥，表示为 64 个小写十六进制字符。旧节点不自动回填，管理员从节点编辑页手动生成；页面只显示版本与 UTC 时间。生成和轮换均要求显式确认及当前版本，旧页面与重复提交会拒绝。

密钥与 Reality 密钥、成员 UUID、订阅令牌分别保存和轮换。API 密钥只授权指定节点访问面板，轮换提交后旧密钥不再通过新的请求鉴权，不会直接终止既有代理连接。节点的地址、访问组、Reality 参数、启停与其他节点密钥保持原值。

`nodes` 新增 `api_key`（加密 TEXT）、`api_key_hash`（唯一 SHA-256 摘要）、`api_key_version` 和 `api_key_rotated_at`。默认版本为 0，原数据不回填；有效版本输入为 0–2147483646。密钥及摘要从模型数组/JSON 隐藏，普通表单不接受自定义秘密；校验失败不回填 `api_key`、摘要或 `token`。

沿用 `node_operations`：新节点的 `created` 快照包含公开版本/时间，补建与轮换分别记录 `api_key_created`、`api_key_rotated`，不记录秘密、摘要或密文。变更前先取得 SQLite 写锁，节点与记录同事务；记录失败全部回滚。

管理员可下载 `/nodes/{node}/api-config`：这是唯一有意返回节点 API 密钥的入口，要求有效管理员会话，返回附件、`no-store, private`、`no-referrer` 和 `nosniff`。文件包含 HTTPS 面板地址、此节点的 token/ID/type 及 `kernel.type: singbox`；[Hysteria2](hysteria2.md) / [AnyTLS](anytls.md) / [TUIC](tuic.md) 另含 SNI 和节点证书文件路径，不含证书私钥内容、Reality 私钥、成员身份或其他节点密钥。文件结构对应固定后端的 JSON/YAML 配置子集，T25 已为附件禁用可选的斜杠转义；修复及 T24 实机复验见下方说明。文件必须作为秘密保存；旧文件中的密钥轮换后会失效。

## 固定版本与请求契约

仅接入 [固定 Xboard-Node v1.13](../node-integration.md) 的单节点模式，协议字段集中在 `app/NodeBackends/XboardNode113/`。依据为固定 [HTTP 客户端](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/panel/client.go)及[握手类型](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/panel/types.go)；未来有真实差异时再增加对应适配。

- HTTPS 必须有效。POST 使用 JSON，`token`、`node_id`、`node_type` 都来自正文；不混入查询参数。GET 使用查询参数且不携带正文。
- `token` 必须为本项目生成的 64 字符密钥；`node_id` 为规范的正整数字符串或 JSON 整数；`node_type` 必须与已登记节点组合对应（`vless`、`hysteria`、`anytls` 或 `tuic`）。拒绝数组、布尔、溢出、机器模式字段；不使用 Web 会话或 Bearer 回退。
- 以请求 ID 查询节点，并用 `hash_equals` 核对密钥摘要。密钥不能跨节点使用；还须检查启用状态及已登记的 profile。后续处理器从 `authenticated_node` 请求属性取得可信节点身份，不能再次采用正文中的身份替代。
- 按 IP 每分钟限制 120 次 API 请求，限流键不包含密钥。API 路由不使用浏览器会话或 CSRF Cookie。
- T16 在成功响应（含 304）后按服务器时间更新当前节点的最后通信；失败、旧密钥版本和已失效的在途请求不更新。该运行元数据不进入管理操作记录，具体超时与展示见 [通信状态](node-communication.md)。

| 场景 | 返回 |
| --- | --- |
| `POST /api/v2/server/handshake` 鉴权及协议协商成功 | 200；关闭 WebSocket，拉取/上报间隔均为 60 秒；要求 `report_protocol: nanmonee-traffic-v1` 和 T15 的 `access_protocol: nanmonee-access-v1`，缺失、不匹配或错误类型为 409 |
| 缺少、伪造、错节点或不符合报文约定 | 401，固定 JSON 消息 |
| 有效密钥对应停用节点 | 403 |
| 有效密钥对应未登记 profile | 409，不猜测兼容版本 |
| 超过请求频率 | 429，保留重试时间头 |
| 鉴权通过但处理器尚未实现（如状态、机器模式） | 404，不返回伪造业务成功包 |

Hysteria2 另协商 `hysteria2_identity_protocol=nanmonee-hysteria2-identity-v1`，AnyTLS 另协商 `anytls_auth_protocol=nanmonee-anytls-auth-v1`，TUIC 另协商 `tuic_identity_protocol=nanmonee-tuic-identity-v1`，双方缺少对应修复能力时返回 409，见各协议模块。

握手响应契约样例在 `tests/Fixtures/xboard-node-v1.13/handshake-response.json`。`v1/server/UniProxy/*` 和 `v2/server/*` 范围复用同一鉴权中间件。T12 交付时仅实现真实握手；配置与有效用户见 [T13](node-sync.md)，可靠批次上报与提交后明确确认见 [T14](node-traffic.md)，不能将握手通过当作代理可用。

## 日志与错误保护

API 错误即使在调试模式也只返回固定状态说明，不返回异常文本、堆栈或请求内容。意外异常仅记录异常类型；鉴权失败不写包含请求内容的日志。后续节点接口也必须遵守这个边界。

订阅客户端通过 GET 查询参数传递令牌。因此 Caddy 的站点访问日志和全局运行日志都使用同一过滤器，将整个查询替换为 `?[redacted]`，保留路径及状态；包括重复或畸形参数也不依赖按参数名解析。配置片段见 [日志编码器](../../resources/deploy/node-api-logging.Caddyfile)，依据为 [Caddy v2.6.2 过滤器源码](https://github.com/caddyserver/caddy/blob/v2.6.2/modules/logging/filters.go)。后续部署应保留两处配置，不开启请求正文或原始 URL 日志。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `database/migrations/2026_10_17_000004_add_node_api_keys.php`、`app/Models/Node.php` | 字段、加密、隐藏及类型 |
| `app/Http/Controllers/NodeController.php` | 新节点生成、独立轮换、附件下载与事务记录 |
| `app/Http/Requests/UpdateNodeApiKeyRequest.php` | 确认及版本校验 |
| `app/NodeBackends/XboardNode113/` | 固定报文鉴权、握手和启动配置映射 |
| `routes/api.php`、`bootstrap/app.php` | 独立 API 路由、限流、固定错误及安全日志 |
| `routes/web.php`、`resources/views/nodes/` | 管理员入口、版本及轮换影响说明 |
| `tests/Feature/NodeApiAuthenticationTest.php` | 报文、密钥、权限、回滚、限流及脱敏测试 |
| `tests/Feature/MemberAssignmentConcurrencyTest.php`、`tests/Support/member-assignment-worker.php` | 复用隔离双进程工具验证补建/轮换竞争 |

## 验收结果

- 增量迁移、IDE Helper、121 个 PHP 文件的 PSR-12 修复与检查通过；前端生产构建通过。
- 新增 32 项行为测试和 2 项真实 SQLite 并发测试，共 34 项/394 次断言通过；全套 426 项测试/4126 次断言通过。包含原节点管理、凭证、个人权益及所有既有并发回归。
- 实测覆盖独立随机密钥、加密、序列化/页面/记录不泄密、受限附件、实际握手契约、GET/JSON 传输、伪造/跨节点/停用/未知组合拒绝、轮换立即拒绝旧密钥、另一节点不变、版本防重放、失败回滚、管理员会话限制、限流及调试异常文本不泄密。
- VPS 独立版本为 `releases/t12-20261017`，共享 APP_KEY 与数据库路径保留。锁定二进制真实解析握手、进入 REST 模式，并在尚未实现的配置请求处得到 404；旧密钥在轮换后握手失败，新密钥再次通过，另一节点保持有效。
- 实际 HTTPS 验证了 200/401/403/409 及未实现处理器的 404；访问与应用日志没有本次明文密钥。复用生产编码器在独立回环端口制造 502，运行错误日志同样脱敏；临时监听、进程和秘密配置已清理。

- 经用户授权，临时管理员在真实 HTTPS 页面查看密钥版本 2、UTC 时间、下载入口及默认未确认的轮换项；刷新后保持原值。旧节点显示「尚未生成」与生成入口，没有下载链接。1280×900 桌面、390×844 窄屏均无页面横向溢出，页面不显示明文 API 密钥。浏览器未生成、轮换或下载秘密；写操作及附件由隔离测试和真实服务调用验证。
- 浏览器退出后，核对节点及五条操作记录的完整摘要与只读验收前相同；清理一个临时管理员、三个节点、五条记录、临时配置、进程和本机凭据。VPS 对应表为空，SQLite 完整性及外键检查通过；共享环境、原节点及 HAProxy 原进程保留。本机原有业务表内容未变，仅增量记录新迁移。
- 非秘密验收摘要保存于 VPS 的 `/opt/nanmonee-debug/private/t12-auth-check.json` 和 `t12-browser-check.json`。截图：桌面密钥状态（本地记录）、窄屏密钥状态（本地记录）、旧节点空状态（本地记录）。

T12 交付时的下一项为 T13「节点配置与有效用户同步」，后续连接验收见 [同步模块](node-sync.md)，可靠入账验收见 [流量模块](node-traffic.md)。既有连接强制断开见 [T15](node-access.md)；明确节点 401/403/409 使下次轮询清空全部授权，普通网络故障会延迟生效。

## 启动附件斜杠转义修复（T25）

2026-10-19 T21 联调复核：管理员实际下载的原始 JSON 附件包含 `\/` 斜杠转义，固定 `v1.13-nanmonee-access.1` 后端按 YAML 解析时报告 `yaml: found unknown escape character`，无法直接启动。私有目录中将同一 JSON 对象重新序列化、去掉可选的斜杠转义后可启动；本次临时后端采用该方式，两种客户端订阅文件没有改写。

2026-10-19 按用户“先凭感觉修复”的安排，本次只完成本地代码修复与自动化回归，不部署或登录 VPS。`NodeController::downloadApiConfig()` 在现有 JSON 响应上增加 `JSON_UNESCAPED_SLASHES`，直接输出 `https://`；不对整份 JSON 做字符串替换，也不改节点配置映射、其他接口的编码选项或后端/客户端版本。管理员权限、HTTPS 地址校验、附件与防缓存/引用/类型保护头均保留。

新增两组原始响应字节回归：普通域名，以及 IPv6、非默认端口和子路径；两组在修复前均复现失败，修复后通过。检查实际响应不含 `\/`、URL 原字节、完整 JSON 字段、GET/HEAD 附件保护、HEAD 空正文、Reality 秘密不返回，以及节点与审计记录读取前后一致。节点鉴权相关 35 项测试/439 次断言，全套 **664 项测试/5859 次断言**、151 个 PHP 文件的 Pint 修复/检查通过；无结构、模型、依赖或前端修改，不运行迁移/IDE Helper/前端构建。

T25 本身按本地修复范围完成，未更新 `releases/t22-20261019` 调试站点。T23 已将修复随 `历史提交` 首次部署到新服务器；2026-10-20 T24 用临时管理员经真实 HTTPS 下载原始附件，固定后端 `v1.13-nanmonee-access.1` 直接 `-c` 加载，成功握手并同步两名成员，双客户端代理/计量/停权恢复通过。原附件未解析改写，下载和结束时 SHA 相同；实机记录及另列 T27 的一次首轮内容断言见 T24（本地记录）。
