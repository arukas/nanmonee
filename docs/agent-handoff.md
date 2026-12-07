# 开发交接

- 管理员 MCP M2 套餐分配叶子任务已验收。网页与 MCP 共用套餐分配、撤销和清零服务及 Form Request 校验。重复请求返回原调用及业务记录号，双进程并发只写一条操作，清零重放保留新入账流量。SDK 验证首次绑定、换套餐、重放及调用查询。双库各 1027 项、9498 次断言和 Pint 通过。下一项为成员账号、凭证与敏感取件。

- 管理员 MCP M1 已接通。Laravel MCP 1.3.0，默认关闭入口，网页签发时仅返回一次明文，后续每个 Bearer 请求检查账号版本、状态、授权和撤销。Codex CLI 0.174.0-alpha.17 与 MCP SDK 1.32.2 均已发现并查询本地隔离数据，撤销后原 Codex 会话调用失败。桌面与 390 px 窄屏通过签发、复制和撤销。路由从 162 条增至 168 条，见[覆盖清单](admin-mcp-coverage.md)。SQLite 与 PostgreSQL 18 各 1022 项、9420 次断言，Pint、9 项 JS 测试及构建通过。下一叶子任务为 M2 套餐分配、写入去重和调用结果查询，生产反向代理及发布验收留 M8。

- 2026-12-03 N12 已实现规则集管理，面板下发启用且被节点引用的远程 HTTPS 二进制规则集。全局和节点均可引用，停用、改名或删除前须移除引用。SQLite/PostgreSQL 各 1001 项，Go 竞态、HTTPS 二进制规则集 TCP/UDP 回归和隔离 VLESS 联调均通过。引用规则集要求 Agent 0.18.0；在旧 Agent 升级前保持规则集无引用，尤其是全局出站规则。WARP 运行时归属另行推进。见 [节点同步](modules/node-sync.md#sing-box-出站规则)。

- 2026-12-02 N10 节点证书管理已完成双仓源码实现：面板支持上传、自签、Cloudflare DNS-01、30 天续期窗口和每小时重试；Hysteria2/AnyTLS/TUIC 可下拉绑定，旧 file 路径兼容。Agent 0.15.0 校验 PEM、有效期和密钥匹配，原子写入 StateDirectory 并在材料变化时重建监听。私钥、CF Token 和 ACME 账户密钥加密且脱敏。双数据库各 990 项 / 8775 断言、9 项 JS、Go race/内核/32 项脚本、固定构建与真实面板响应驱动三协议 runtime 的首发/续期联调通过；真实浏览器创建自签、节点下拉选择/路径隐藏和手机布局通过，临时实例与页面已清理。真实 Cloudflare/公网 CA 未实测，后续使用目标 Zone Token 做首次真实签发；旧内容寻址证书文件暂未自动 GC。详见[证书模块](modules/certificates.md)。

- 2026-12-01 全部 11 台 VPS 已升级到 Agent 0.14.1，面板均为 `succeeded` 且启用节点通信在线，当前进程 panic 为 0。rn-sea 仅启用 VLESS US-2（31），SNI 与 US-1 同为 `download-porter.hoyoverse.com`，公网端口 443，HAProxy 后端统一为 127.0.0.1:30443；32–34 保持面板停用并停止/禁用单元。真实 sing-box 验证出口 IP、HTTPS 204 与 XUDP DNS 均通过。最新发布前备份为 `/root/nanmonee-backups/20261201T054007167513Z`，临时账号已清理，含真实用户的混合流量批次原样保留。
- 2026-12-01 「全部节点」与「版本登记」列表完成紧凑响应式重排：节点由 10 列合并为 6 列，长地址自动换行，窄容器使用带字段标签的卡片，保留全部状态与操作。SQLite/PostgreSQL 各 955 项测试、Pint、9 项 JS 及构建通过；签名提交 `f108a58` 已推送并发布至 gc-tyo `responsive-tables-f108a58`，桌面/手机正式站验收通过，临时账号已清理。
- 2026-11-30 Hysteria2 普通新建/编辑节点支持可选端口跳跃范围，保存至既有 `hysteria2_ports` 并纳入操作审计；范围校验、清空和其他协议隔离已接入，三种订阅输出保持不变。面板仍不配置 NAT，VPS 须把公网 UDP 范围转发到 Agent 的单监听端口。见 [Hysteria2 模块](modules/hysteria2.md#保留迁移节点的连接参数)。
- 2026-11-30 「版本登记」新增管理员手动「从 GitHub 同步」，分页导入全部缺失的正式及预发布 Release，并校验三个二进制资产和 `SHA256SUMS`。已有、停用及自定义镜像记录不变；同步不指定 VPS 目标、不触发升级。见 [VPS 模块](modules/vps.md#系统信息上报与-agent-升级2026-11-16)。
- N9 首阶段已实测接入现有 wireproxy，并将 Xboard VLESS Reality 节点迁入 Nanmonee。保留旧客户端连接配置的查验、部署与回滚流程见[节点迁移手册](modules/xboard-node-migration.md)。
- N8 管理员与成员可在一次操作中更换订阅令牌和连接 UUID。旧链接立即失效，节点下次成功同步后撤销旧连接身份。全局及节点 sing-box 拒绝规则随节点配置下发，Agent 0.12.0（节点提交 `e589194`）可执行。规则默认空，变更触发内核重载。双数据库测试、Pint、前端测试及构建、Go 竞态和真实 TCP/UDP 代理回归通过。见 [路线图](roadmap.md) 和 [规则说明](modules/node-sync.md#sing-box-出站规则)。
- 2026-11-29 非管理员「我的订阅」节点类型增加本地 Logo 与文字标签；VLESS / Hysteria2 使用项目公开图标，AnyTLS / TUIC 使用本项目原创 SVG，不依赖第三方热链。
- 2026-11-29 订阅下发的节点名称不再附加 `node-{ID}` 前缀，Mihomo、sing-box 与 Quantumult X 均使用原名称。非管理员「我的订阅」节点列表不再展示服务器地址和端口，改为复用通信状态并显示流量倍率。
- 2026-11-29 UI 精修与 Mihomo YAML 编辑器完成。面板导航、订阅卡片、用量与流量筛选、节点表单和移动表格样式随源码提交。Mihomo 模板按需加载 CodeMirror，保留原表单和服务端校验。部署与实机记录保存在本地忽略目录。
- Xboard 迁入令牌作为 Nanmonee 对应成员的主订阅凭证。`/s/{token}` 和标准下载共用该令牌，页面复制使用标准下载地址。迁移前备份原凭证。生产入口须脱敏路径令牌，实际部署与实测记录保存在本地忽略目录。[兼容入口与日志](modules/subscriptions.md#旧链接兼容和请求日志)
- 订阅支持 Mihomo、sing-box 和 Quantumult X。全站模板与成员模板按格式独立保存。Quantumult X 的节点资源可单独刷新，暂缺客户端实机验证。见[订阅导出](modules/subscriptions.md)。
- 本轮修复 sing-box 模板校验，保存时检查节点占位符位于顶层 `outbounds`，并以多个节点验证 JSON。新增回归覆盖嵌套占位符和只允许一个值的位置。
- Laravel 与四个 Symfony 组件已按 Composer 安全公告更新，锁文件记录了精确版本。
- 项目部署手册、运行信息及实机验收资料在本地维护。开发任务和依赖顺序见[路线图](roadmap.md)。
- 节点管理可配置流量倍率。面板按新批次首次入账时的倍率记入成员额度与每日历史，收据保存倍率和原始字节。[流量上报](modules/node-traffic.md#计量来源与事务)
