# nanmonee

参考 Xboard 重新实现的小范围免费节点共享与流量配额管理项目。

管理员配发账号，手动分配套餐与额度，保留流量统计和多种重置方式，共用一套页面。

节点协议范围仅保留 **VLESS（Reality + `xtls-rprx-vision`）、Hysteria2、AnyTLS、TUIC**，四种协议均已接入并验收。Naive 已按用户要求取消。详见[协议白名单](docs/feature-selection.md#节点协议白名单)。

面板支持账号管理、流量配额与重置、访问组、节点同步与流量上报、历史查询、公告和 Telegram 通知。成员可以通过 Mihomo、sing-box 或 Quantumult X 获取订阅，并分别轮换订阅令牌和连接凭证。

面板使用 PHP 8.5、Laravel 13 和 Horizon。自动化测试覆盖 SQLite 与 PostgreSQL。节点运行时维护在独立的 [nanmonee-node 仓库](https://github.com/arukas/nanmonee-node)。开发环境见 [环境配置](docs/environment.md)。站点专用的部署手册和实机验收资料由部署者在本地维护。

- [免费共享功能范围与设计草案](docs/feature-selection.md)
- [全局任务计划与当前进度](docs/roadmap.md)
- [Go node 开发方案：架构、gRPC 契约、T35—T40 与完整 agent 提示词](docs/go-node-development-plan.md)
- [T09 节点联调方案：固定版本、双客户端与接口边界](docs/node-integration.md)
- [Hysteria2 节点接入：TLS、双格式订阅、固定身份修复构建与实机验收](docs/modules/hysteria2.md)
- [AnyTLS 节点接入：TLS、双格式订阅、固定认证修复构建与实机验收](docs/modules/anytls.md)
- [TUIC v5 节点接入：TLS、双格式订阅、固定身份/认证修复与实机验收](docs/modules/tuic.md)
- [节点配置：兼容组合、连接参数、访问组与密钥保护](docs/modules/nodes.md)
- [成员访问凭证：独立 UUID、订阅令牌和分别轮换](docs/modules/member-credentials.md)
- [节点接口鉴权：独立密钥、握手与日志保护](docs/modules/node-api-auth.md)
- [节点同步：配置、有效用户、条件响应与双客户端验收](docs/modules/node-sync.md)
- [可靠流量上报：持久批次、精确入账、去重与重置](docs/modules/node-traffic.md)
- [节点停权与恢复：既有 TCP/UDP 断开、生效时间与故障边界](docs/modules/node-access.md)
- [节点通信状态：最后通信、空闲轮询与超时离线](docs/modules/node-communication.md)
- [历史流量：本人查询、同区间成员/节点汇总与精确字节](docs/modules/traffic-history.md)
- [订阅导出：Mihomo、sing-box、Quantumult X 与模板](docs/modules/subscriptions.md)
- [我的订阅：本人链接复制/下载、可用节点与独立轮换](docs/modules/member-subscriptions.md)
- [使用说明：双客户端导入、更新、额度/重置与 FAQ](docs/modules/client-guide.md)
- [操作与任务记录：八类审计、账号事务与失败摘要](docs/modules/operations.md)
- [固定节点修复构建：同步、可靠上报与停权补丁、产物与回退](docs/modules/node-backend-build.md)
- [agent 提示词：每次推进一个功能](docs/agent-prompt.md)
- [环境变量与容器运行说明](docs/environment.md)
- [PostgreSQL / Valkey 运行兼容性](docs/modules/runtime-compatibility.md)
- [页面设计规范（Kraken）](DESIGN.md)
- [基础账号模块：功能、代码入口与使用方式](docs/modules/accounts.md)
- [套餐模板模块：额度、重置选项、操作记录与验收](docs/modules/plans.md)
- [站点重置设置：默认模式、业务时区与变更记录](docs/modules/reset-settings.md)
- [个人套餐与额度：分配、调整、延期、撤销与用量保留](docs/modules/member-assignments.md)
- [手动重置用量：独立清零、历史记录与并发保护](docs/modules/usage-resets.md)
- [自动重置：按业务日期、每小时检查、补跑与周期去重](docs/modules/automatic-resets.md)
- [成员权益与用量：自己的额度、余额、状态与下次重置](docs/modules/member-usage.md)
- [访问组管理：创建、改名、启停与操作记录](docs/modules/access-groups.md)
- [访问组绑定：模板默认组、个人覆盖与独立快照](docs/modules/access-group-bindings.md)
- [站内公告：草稿、发布、成员阅读与验收记录](docs/modules/announcements.md)
- 项目远端：[arukas/nanmonee](https://github.com/arukas/nanmonee)
- 参考项目：[cedar2025/Xboard](https://github.com/cedar2025/Xboard)

后端使用 Laravel 13，Redis 队列由 Horizon 管理。PHP 和 Composer 命令通过 `tamadock` 的 `workspace` 容器执行。

页面采用 Kraken 风格的深色背景、紫色强调和圆角按钮，成员和管理员共用一套样式。
