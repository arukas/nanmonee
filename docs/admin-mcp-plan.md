# 管理员 MCP 可行性与完整交付方案

M1–M8 已验收，含生产 Bot 联调、DNS-01 公网签发与续期，以及 gc-tyo 正式发布。[验收记录](admin-mcp-acceptance.md)

建议在现有 Laravel 面板增加远程 MCP 服务。管理员在「站点设置 → MCP 接入」签发个人 Token，复制服务地址，把 Token 存进客户端的凭证配置，即可查询和操作后台。交付终点是管理员能通过 MCP 完成下文全部业务动作，网页和 MCP 对同一操作给出相同的权限判断、状态变化和业务记录。

本文是开发方案。核对基线为 2026-12-07 的 `master@921fc79`。各批进度见[路线图](roadmap.md#第二十一阶段管理员-mcp)，实际登记见[路由覆盖](admin-mcp-coverage.md)。

## 可行性与实施依据

- **依赖已验证。** 在 tamadock 的 PHP workspace 中复制项目的 Composer 清单和锁文件到临时目录，执行 `composer require laravel/mcp --dry-run`，依赖解析成功。结果新增 `laravel/mcp v1.3.0` 和 `symfony/yaml v8.1.13`，已有包升级、移除均为 0。开发时锁定通过集成测试的版本。Laravel 官方包提供 Web MCP、工具注册与中间件入口。[Laravel MCP 文档](https://laravel.com/docs/13.x/mcp)
- **权限和业务服务可以复用。** `UserPolicy::update` 只允许管理员操作普通成员；用量、套餐分配、成员凭证、订阅模板和 Telegram 已有可调用的服务。部分事务、并发校验、限流仍在 Controller 中，接入对应模块时再提取共用动作。[成员权限](../app/Policies/UserPolicy.php) · [现有服务](../app/Services) · [升级入口](../app/Http/Controllers/VpsUpgradeController.php)
- **范围已经盘点。** 本机 Artisan 实际列出 162 条路由。112 条是面板管理、个人页面和相关表单，22 条属于 Horizon；另有 15 条机器通信、回调或订阅交付，6 条成员专属或管理员重定向，7 条登录、会话、文件服务和健康入口。表单、页面和动作存在多对一关系，工具数量由业务动作决定。下方索引可用于核对全部 162 条。[Web 路由](../routes/web.php) · [机器接口](../routes/api.php) · [启动路由](../bootstrap/app.php)
- **联调依赖明确。** 握手、客户端工具发现、反向代理传递 Authorization、大工具目录、敏感附件交付要在真实客户端验证。升级、解锁上报和安装脚本要以另一位 agent 修复合并后的行为为准。

## 管理员体验和授权

1. 管理员用面板账号登录，在「MCP 接入」填用途名称、有效期、授权范围。每个客户端单独发一枚，可同时持有多枚以便轮换。可选 1、7、30、90、365 天。剩余不足 3 天或已过期时，本人可在网页续期。有效 Token 从原到期时间顺延，过期则从当前时间起算；保持原 Token 和权限，撤销或账号版本失效后不能续期。创建成功页显示 HTTPS 地址、Token 明文一次、使用环境变量的配置示例。列表只显示名称、前缀、权限、到期、最近使用和撤销时间。
2. 默认开「查询」。可选「管理」执行日常业务写入。「读取敏感内容」单独勾选，允许读取面板原已开放的订阅令牌和部署附件。「基础设施运维」须配合管理权限，涵盖发布物来源和摘要变更、升级、签发升级器、Horizon 重试。每项旁边写实际影响。凭证创建、续发或扩大权限均由网页上的管理员操作。
3. 服务端为每个受保护请求校验 Token 哈希、过期、撤销、归属、签发时的 `auth_version` 和当前账号的启用与管理员标志。新建专用无会话认证中间件设置 Laravel 当前用户，再对具体对象调用现有 Gate/Policy。网页的 `EnsureAccountIsActive` 读取 session，不能直接移到 MCP 通道。撤销或账号改密后，下一个请求立即失效；重新启用账号也不能恢复旧版本 Token。[网页会话校验](../app/Http/Middleware/EnsureAccountIsActive.php)
4. `tools/list` 按当前授权发现工具，`tools/call` 独立鉴权。查询 Token 可以查凭证版本，完整订阅令牌需要查询加敏感权限；普通节点安装附件同理。VPS 探针脚本会换发探针凭证，需管理加敏感权限；升级器脚本还需运维权限。含密钥的输入可用于有权限的创建或替换，返回值只给状态和版本。
5. 操作者问「把小王换到家庭套餐」，先搜索成员、套餐，按唯一 ID 写入，重名时展示候选。同一输入里的“保留本周期用量”和“清零本周期用量”是不同动作意图。结果写明成员、套餐、用量处理和记录号。问「本月用了多少」查自然月历史；问「额度还剩多少」查当前计费周期。两个周期在界面和输出中分别标注。

## 服务和数据设计

**传输。** 在 `routes/ai.php` 注册单一 HTTPS 路径 `/mcp/admin`，使用官方实现的 Streamable HTTP，经代理向 PHP 传递 Bearer Header。初始化协商版本，支持工具发现和结构化调用。无效凭证在 HTTP 层返回 401，明确禁止的来源拒绝；对携带 Origin 的浏览器请求执行可信来源检查。Web 设置页继续使用 session 和 CSRF。机器 API、订阅 Token 与 MCP Token 分别认证。首个验收客户端为支持自定义 Bearer 的 Codex 客户端，记录实测版本及配置；客户端与服务器协议版本以实测协商为准。[MCP 传输规范](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)

**代码落点。** MCP Server 和工具放 `app/Mcp/`。每个工具声明输入 schema、所需权限、只读性和结果字段。查询显式选择字段，写入依次执行权限、共用校验、业务动作、审计。已有 Service 直接调用；Controller 内含事务或字段规则时，把那一段提为 Web 和 MCP 都能调用的方法。网页继续负责 redirect、flash 和 HTML。对依赖路由模型、表单布尔值、上传文件或 session 的校验逐项适配，保留跨字段校验、锁、限流和提交后派发。后台展示页有附带写入的情况，例如 Telegram 设置页会同步候选群，MCP 查询单独读取已存状态。

**持久化。** 增量增加两张表。建议 `admin_mcp_tokens` 存归属用户、名称、展示前缀、唯一 SHA-256 摘要、授权、账号版本、有效期、撤销和最近使用时间。Token 用安全随机源生成至少 256 位随机值。建议 `admin_mcp_calls` 存调用编号、Token ID、管理员 ID、工具、目标、时间、结果码、业务记录或外部任务编号。Token 保留撤销记录供追溯，后台操作记录可按来源或 Token 筛选；记录签发和撤销。按 Token 和来源限流，无效认证按来源限流，业务已有的成员、VPS 和外部服务限流由网页及 MCP 共享。

**返回和失败。** 列表支持筛选、稳定分页和页大小上限。对象查找、写入一律使用明确 ID。以十进制字符串传输可能超出 JavaScript 安全整数范围的字节数，日期附业务时区，过期和执行时间含时区。工具业务失败用 MCP tool error 给出稳定原因，如 `validation_failed`、`conflict`、`rate_limited`、`not_ready`，附安全字段提示或可重试时间。协议格式错误由协议层处理。审计、访问日志、验证错误和队列异常只使用允许字段，过滤请求头、输入原文、秘密、完整订阅 URL 和脚本正文。

例如 `member_plan_assign` 的输入含 `member_id`、`plan_id`、`business_timezone`、可空的 `expires_at`，换套餐时显式指定 `usage_handling=keep|reset`，并传入本次写入的幂等键。成功返回 `call_id`、成员 ID、原/新套餐 ID、用量处理结果；成员为管理员或时区已变化时返回对应错误且数据不变。异步的 `vps_upgrade_request` 返回 `call_id`、`vps_id`、`upgrade_request_id` 和受理状态；后续查询须按同一请求号匹配，目标已被替换时返回已被替换，避免把下一次升级结果算给本次。

**写入重试。** 改密、轮换凭证、清零、签发、创建、升级、发布、派发和重试任务等会重复产生效果的调用带 `idempotency_key`。在调用表为 Token 和该键建立唯一约束；比较工具、目标与规范化参数的服务端 HMAC。相同请求重放返回原记录号与安全结果，同键改参数返回冲突。数据库变更和本次成功记录同事务，保留原业务操作记录。外部动作先持久记录意图，再投递；优先使用已有任务 ID、去重标识和上报状态。外部接受后本地超时且无法判定结果时标为“待核实”，通过查询协调，避免自动重发公告、升级或队列任务。客户端断线后能凭调用号查询。

**密钥和附件。** 普通查询仅返回白名单摘要。完整订阅令牌走显式敏感工具；为兼容现有页面，输出范围限于页面允许查看的字段。生成的部署 JSON、脚本可通过 MCP 返回文件类型、名称、过期时间和临时资源 URI，再用同一 Bearer 经 `resources/read` 领取。URI 绑定 Token、目标与操作，每次取件重新鉴权；需跨请求暂存的内容加密并短期清理，幂等重试复用同一未过期附件。客户端若仅支持工具，则提供同权限的专用取件工具。管理员主动导出的内容会进入接收客户端的信任范围，客户端留存策略应在发 Token 页面说明。凭证、附件和数据库业务字段均不进入调用记录原文。

## 各模块交付清单

下列组名用于开发分工。每组内按动作定义具名工具，如 `members_list`、`member_usage_get`、`member_plan_assign`、`vps_upgrade_request`。创建表单里的可选项、当前值和校验约束一并提供给客户端。

1. **管理员本人、成员和凭证。** 本人账号信息、使用说明、本人改密；成员搜索/详情、配发、启停、重置密码、查询当前用量；查看凭证状态、为旧成员补建、显式读取订阅令牌、按网页语义同时轮换订阅与连接凭证。本人改密由工具发起，返回面板的短期办理链接，绑定调用编号和签发人。管理员在已登录的同账号页面提交当前密码和新密码；共用改密事务登记完成状态、消费链接，旧 Token 随账号版本失效。结果在页面及新 Token 的本人调用历史可查。这样主账号密码只经过面板。成员操作继续拒绝管理员目标；凭证查询遵守当前页面的可见字段。
2. **套餐、访问组和流量。** 模板与组的列表、详情、创建、修改和启停，模板关联组；成员分配查询、首次绑定、换套餐、到期时间、保留或重置用量、撤销、单独清零；按日、成员、节点查询历史及汇总。沿用业务时区、精度、停用引用、确认字段与历史保留规则。验收用同一成员对比两个入口操作后的权益和历史。
3. **站点设置、公告和操作记录。** 查询与更新站点周期和时区；按当前格式枚举读取、保存和恢复全局订阅模板，目前为 Mihomo、sing-box、Quantumult X；公告列表/草稿/详情、创建、编辑、发布、撤回；业务操作、任务失败、订阅请求及 MCP 调用查询。审计字段脱敏及订阅模板占位符校验复用原逻辑。[订阅格式](../app/Subscriptions/SubscriptionFormat.php)
4. **Telegram。** 站点设置和投递摘要、从环境导入、替换 Bot Token、启停、日报时间、Webhook 注册/删除、诊断、候选群添加/刷新/设为目标/清空。管理员本人还可看绑定状态、生成/取消票据、确认归属、改通知偏好、解绑。票据由现有服务签发，一次展示秘密，随后用票据 ID 和持有人查询状态；保留原 TTL、私聊授权和站点总开关。诊断、刷新和投递等有外部效果的动作单独授权为管理。
5. **规则、探针和证书。** 规则集列表/详情、创建、改名、启停、删除、全局出站规则读写和引用保护；探针目标增改删、启停、排序和各节点采样矩阵。证书列表、详情、引用节点、上传/替换证书链与私钥、自签、DNS-01、配置更新、续期、状态和受引用删除保护。上传支持 PEM、以及按原上传大小限制解码的文件内容，复用格式配对校验。续期按证书状态与 revision 查询结果。
6. **VPS 和节点。** VPS 筛选、详情、新建、修改、启停，包含从网页可见的节点、系统、流量、网络和解锁详情；提交网络刷新、签发探针脚本、请求解锁刷新并读回结果。节点列表/详情、指定 VPS 创建、协议参数更新、排序、倍率、访问组、证书、启停、通信状态、API Key 生成/轮换、部署说明、安装脚本和 API 配置附件。沿用 VLESS Reality + Vision、Hysteria2、AnyTLS、TUIC 的现有组合。停用 VPS 返回实际连带停用节点数；重新启用后逐节点启用，沿用网页行为。
7. **版本登记与升级。** 版本列表与引用、登记、从 GitHub 同步、修改、退役；对指定 VPS 请求升级、读取状态、撤销、签发升级器脚本。申请成功返回 `upgrade_request_id`，以现有目标、回报时间和 outcome 区分待执行、已报告成功、失败与当前状态未知；撤销需命中仍有效的同一请求。申请已受理时只报告已受理。升级器消费原面板接口。
8. **Horizon 运维。** 复用 `viewHorizon` Gate 与 Horizon 已安装版本的仓储/调度接口。提供概要、工作负载、supervisor、队列与 job 指标、监控标签增删及分页、待处理/完成/静默/失败任务列表与详情、批次和详情、重试指定任务或批次。结果白名单保留 ID、状态、计数、时间和安全错误摘要；重试需运维权限且按原 ID 去重。测试使用专用队列和无业务副作用的失败任务。[Horizon 权限](../app/Providers/HorizonServiceProvider.php)

## 路由核对索引

同一组中的创建页和编辑页分别对应工具的输入选项和对象详情。实现时把下面每一项展开为“路由 → 工具名或归属说明 → 权限 → 测试”，用实际注册表比对。新增路由须能在清单中找到归属，合并节点修复后更新一次基线。

- 成员与账号：`account`、`help`、`password.{edit,update}`、`members.{index,create,store,edit,status,password,usage}`、`members.credentials.{show,tokens,store,reset}`。
- 套餐与流量：`plans.{index,create,store,edit,update,status}`、`access-groups.{index,create,store,edit,update,status}`、`members.assignment.{edit,update,revoke,usage.reset}`、`traffic.history`。
- 设置与记录：`settings.reset.{edit,update}`、`settings.subscription-templates.{edit,save,reset}`、`announcements.{index,create,store,edit,update,publication}`、`operations.{index,failures,subscriptions}`。
- Telegram：`settings.telegram.{edit,import,token.update,status,schedule.update,webhook.update,webhook.delete,diagnostics,chats.store,chats.refresh,chats.select,target.clear}`、`telegram.{show,ticket,ticket.cancel,confirm,preferences,unbind}`。
- 规则、探针、证书：`rule-sets.{index,create,store,edit,update,destroy}`、`vps.outbound-rules.{edit,update}`、`probes.{index,store,update,destroy}`、`certificates.{index,create,store,edit,update,renew,destroy}`。
- VPS、节点、升级：`vps.{index,create,store,show,edit,update,status,network.refresh,network.download,unlock.refresh,nodes.create,upgrade.request,upgrade.cancel,updater.install}`、`nodes.{index,create,store,edit,update,status,api-key.update,deploy,install,api-config}`、`releases.{index,store,sync,update,retire}`。
- Horizon：`horizon.{index,stats.index,workload.index,masters.index,monitoring.index,monitoring.store,monitoring-tag.paginate,monitoring-tag.destroy,jobs-metrics.index,jobs-metrics.show,queues-metrics.index,queues-metrics.show,jobs-batches.index,jobs-batches.show,jobs-batches.retry,pending-jobs.index,completed-jobs.index,silenced-jobs.index,failed-jobs.index,failed-jobs.show,jobs.show,retry-jobs.show}`。
- 成员专属或跳转：`usage` 对管理员跳到成员列表；`subscription.{show,reset,templates.edit,templates.save,templates.reset}` 受成员身份 Policy 限制。其后台对应能力为成员用量、管理员凭证操作和全局模板。
- 独立调用方：`node-api.{config,handshake,probes,probes.report,report,system,unlock.task,unlock.report,users}`、`vps.updater.check`、`vps.network.report`、`telegram.webhook`、`subscriptions.{export,qx.nodes,legacy.path}`。后台可以查询或发起相应业务，采样上报、升级回报、Webhook 和订阅下载沿用各自身份。
- 基础入口：`home`、`login`、无名 `POST /login`、`logout`、`storage.{local,local.upload}`、无名 `GET /up`。分别归属导航、网页会话、框架文件服务与健康检查。MCP 的身份入口是后台签发与撤销 Token。

## 执行顺序与各批验收

按项目约定一次接一个叶子任务。下列批次给出依赖和退出条件；一个批次有多个模块时，按上文能力组拆为独立提交。批次通过只更新该批进度，整个功能在第 8 批通过后交付。

1. **M1 接入与真实客户端。** 安装并锁依赖，新增 Token 管理页、增量表、无会话认证、来源校验、工具注册、调用记录，以及本人的身份和成员用量查询。用真实客户端完成初始化、发现、查询、撤销；验证普通成员、旧版本 Token、伪造工具名和禁用账号均无法操作。桌面和窄屏均能完成创建、复制和撤销。
2. **M2 成员与权益。** 依赖 M1。先用套餐分配实现共用的写入去重与调用结果查询，再交付能力组 1、2 的其余工具和敏感取件通道。以测试成员做创建、分配、换套餐、精确统计、清零、撤销、轮换及改密。检查网页与 MCP 的权限、记录和数据相同，并发重放不重复轮换、清零或创建。
3. **M3 站点与通信。** 依赖 M1，个人绑定复用 M2 的敏感交付。交付能力组 3、4；三种模板均做有效与无效样例，发布、撤回及任务记录可核对。用测试 Bot、测试群和测试私聊验证 Webhook、绑定、投递及结果，保留环境开关阻止外部调用的用例。
4. **M4 证书、探针与规则。** 依赖 M1 与敏感交付。交付能力组 5，验证已引用规则/证书保护、探针矩阵、证书链校验以及续期队列最终状态。DNS-01 对接测试域名和受限测试凭证。
5. **M5 VPS 与节点。** 依赖 M2、M4，并在 agent 修复合并后复核受影响的入口。交付能力组 6；验证停用级联、版本并发校验、网络/解锁请求、脚本签发和取件权限。在隔离 VPS 核验节点能消费所生成配置，解锁和探测结果能回到同一对象。
6. **M6 发布与升级。** 依赖 M5 和修复后的 updater。交付能力组 7；用登记版本和隔离 VPS 跑请求、上报、撤销、失败、旧请求迟到和重复提交。核对修复交接中的停用/启动及升级行为，网页和 MCP 指向同一请求和结果。
7. **M7 Horizon。** 依赖 M1 与写入去重。交付能力组 8，在测试 worker 上重试一个任务和一个批次，核对标签与指标读写、重复重试、权限及敏感字段过滤。此批可先于 M5/M6 开发。
8. **M8 全量验收与发布。** 依赖 M1–M7。锁定目标提交、依赖、客户端版本和完整工具清单。逐条核对索引与 `route:list`，每个业务动作关联实际工具及通过的测试，每个归属例外带理由。用真实客户端枚举全部获授权工具并跨模块调用，测试仅工具模式的附件取回。若客户端截断工具列表，则按业务域提供同一注册表的分组入口并实测全部分组。完成下列发布检查及回退演练。

## 测试、发布与收口

- **每一批都过双数据库。** 增量迁移后按仓库约定运行 `composer ide-helper`（涉及模型/字段时）、`composer format`、`composer format:check`、`composer test`、`composer test:pgsql`。PHP/Composer 统一在 tamadock 的 workspace 执行。改动前端时做生产构建并检查窄屏。鉴权矩阵覆盖访客、成员、启用/停用管理员、只读/管理/敏感/运维权限的组合及过期/撤销/旧账号版本；同一工具同时测发现与直接调用。
- **覆盖功能等价和失败。** 以相同初始数据分别经 Web、MCP 操作，核对数据库、业务审计、队列次数、最终外部状态。至少演练幂等键并发与改参、跨 Token 取件、附件过期、业务版本冲突、异步投递后超时、服务重启后查询同一调用。用已知测试秘密搜索 MCP 回包的普通字段、访问日志、数据库调用记录和失败摘要，确认数量为零。
- **隔离并行工作。** 实施阶段从最新 `master` 建独立 `codex/admin-mcp` 工作树。并行验证采用独立 SQLite 文件、PostgreSQL 测试库、Redis/队列前缀；容器挂载路径须对应该工作树。M1–M4、M7 可先行。M5/M6 开始前核对另一位 agent 的实际合并提交、受影响路由/控制器、脚本和测试，复用修复后的实现；节点侧契约的变化只在面板适配层处理。
- **发布顺序。** 按本地发布约定备份，先部署增量迁移和默认关闭的 MCP 入口；启用后签发短期验收 Token，做网页健康、机器 API 原鉴权、MCP 握手/发现/查询、隔离对象写入和撤销冒烟，再开放签发。生产上的真实成员、群发、证书、节点升级均使用专用验收对象或在隔离环境完成。回退演练关闭 MCP 入口和签发页、撤销验收 Token、回退应用版本，保留增量表及审计。提交给外部系统的任务按既有状态查询和撤销能力处置，关入口不会撤回已受理的操作。
- **完成凭据。** 交付路由与工具对照清单、脱敏客户端配置、双库测试报告、真实客户端操作记录、隔离 VPS/Telegram/证书/Horizon 联调结果、发布与回退记录。所有后台能力有已验证的归属，所有需实机的链路有最终结果；缺测试 Bot、域名、VPS 或目标客户端时，相关批次保留待验状态，其他批次可继续。
