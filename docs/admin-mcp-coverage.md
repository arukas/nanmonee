# 管理员 MCP 路由覆盖

基线为 `921fc79` 上运行 `php artisan route:list --json` 的 162 条路由。在目标应用提交 `455d66c` 和生产分别复跑了 168 条路由，逐行对应。新增项为三个 MCP HTTP 方法和三个 Token 路由。Codex 和 MCP SDK 在全授权验收中发现全部 132 个工具，并在生产验证 117 个获授权工具。[工具注册表](admin-mcp-tools.json) · [验收记录](admin-mcp-acceptance.md)

每行以 HTTP 方法和路径唯一标识。命名路由另外列出路由名。工具权限均要求有效管理员 Token 和查询授权，其他授权与对象 Policy 按行补齐。

| HTTP / 路径 | 路由名 | MCP 工具或路由归属 | 权限 | 验收 |
| --- | --- | --- | --- | --- |
| `GET, HEAD /` | `home` | 网页导航 | 访客 | MemberUsageTest · 登录与主页 |
| `GET, HEAD /access-groups` | `access-groups.index` | access_groups_list | 查询 / AccessGroupPolicy::viewAny | AdminMcpPlanTest |
| `POST /access-groups` | `access-groups.store` | access_group_create | 管理 / AccessGroupPolicy::create | AdminMcpPlanTest |
| `GET, HEAD /access-groups/create` | `access-groups.create` | access_group_create · 输入约束 | 管理 / AccessGroupPolicy::create | AdminMcpPlanTest |
| `PUT /access-groups/{accessGroup}` | `access-groups.update` | access_group_update | 管理 / AccessGroupPolicy::update | AdminMcpPlanTest |
| `GET, HEAD /access-groups/{accessGroup}/edit` | `access-groups.edit` | access_group_get | 查询 / AccessGroupPolicy::update | AdminMcpPlanTest |
| `PATCH /access-groups/{accessGroup}/status` | `access-groups.status` | access_group_status_set | 管理 / AccessGroupPolicy::update | AdminMcpPlanTest |
| `GET, HEAD /account` | `account` | account_get | 查询 / 本人 | AdminMcpTest · 身份归属 |
| `GET, HEAD /announcements` | `announcements.index` | announcements_list | 查询 / AnnouncementPolicy::viewAny | AdminMcpSiteTest |
| `POST /announcements` | `announcements.store` | announcement_create | 管理 / AnnouncementPolicy::create | AdminMcpSiteTest |
| `GET, HEAD /announcements/create` | `announcements.create` | announcement_create · 输入约束 | 管理 / AnnouncementPolicy::create | AdminMcpSiteTest |
| `PUT /announcements/{announcement}` | `announcements.update` | announcement_update | 管理 / AnnouncementPolicy::update | AdminMcpSiteTest |
| `GET, HEAD /announcements/{announcement}/edit` | `announcements.edit` | announcement_get | 查询 / AnnouncementPolicy::update | AdminMcpSiteTest |
| `PATCH /announcements/{announcement}/publication` | `announcements.publication` | announcement_publication_set | 管理 / AnnouncementPolicy::update | AdminMcpSiteTest |
| `GET, HEAD /api/node/v1/config` | `node-api.config` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `POST /api/node/v1/handshake` | `node-api.handshake` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `GET, HEAD /api/node/v1/probes` | `node-api.probes` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `POST /api/node/v1/probes` | `node-api.probes.report` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `POST /api/node/v1/report` | `node-api.report` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `POST /api/node/v1/system` | `node-api.system` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `GET, HEAD /api/node/v1/unlock` | `node-api.unlock.task` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `POST /api/node/v1/unlock` | `node-api.unlock.report` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `GET, HEAD /api/node/v1/users` | `node-api.users` | Go 节点通信接口 | 节点 Key / 机器协议 | 原节点 API 测试 / M5 联调 |
| `GET, HEAD /api/subscriptions/qx/nodes` | `subscriptions.qx.nodes` | 成员订阅交付 | 订阅 Token | 原订阅测试 |
| `GET, HEAD /api/subscriptions/{format}` | `subscriptions.export` | 成员订阅交付 | 订阅 Token | 原订阅测试 |
| `POST /api/telegram/webhook` | `telegram.webhook` | Telegram 回调 | Webhook 专用密钥 | TelegramBotTest / 生产 Bot 实测 |
| `POST /api/vps/updater/v1/check` | `vps.updater.check` | 升级器回报与取目标 | VPS 升级器身份 | UpdaterApiTest / M6 联调 |
| `POST /api/vps/{vps}/network/v1/report` | `vps.network.report` | VPS 探针上报 | 专用探针凭证 | VpsNetworkTest / M5 联调 |
| `GET, HEAD /certificates` | `certificates.index` | certificates_list | 查询 / CertificatePolicy::viewAny | AdminMcpCertificateTest / 自签 TLS 实测 |
| `POST /certificates` | `certificates.store` | certificate_create | 管理 / CertificatePolicy::create / HTTPS | AdminMcpCertificateTest / 自签实测，DNS-01 公网实测 |
| `GET, HEAD /certificates/create` | `certificates.create` | certificate_options | 查询 / CertificatePolicy::create | AdminMcpCertificateTest / 自签 TLS 实测 |
| `PUT /certificates/{certificate}` | `certificates.update` | certificate_update | 管理 / CertificatePolicy::update / HTTPS | AdminMcpCertificateTest / 自签 TLS 实测 |
| `DELETE /certificates/{certificate}` | `certificates.destroy` | certificate_delete | 管理 / CertificatePolicy::delete | AdminMcpCertificateTest / 自签 TLS 实测 |
| `GET, HEAD /certificates/{certificate}/edit` | `certificates.edit` | certificate_get | 查询 / CertificatePolicy::update | AdminMcpCertificateTest / 自签 TLS 实测 |
| `POST /certificates/{certificate}/renew` | `certificates.renew` | certificate_renew / certificate_get | 管理续期、查询 revision / CertificatePolicy::update | AdminMcpCertificateTest / 自签实测，DNS-01 公网实测 |
| `GET, HEAD /help` | `help` | account_help | 查询 / 本人 | AdminMcpMemberTest · 账号工具 |
| `GET, HEAD /horizon/api/batches` | `horizon.jobs-batches.index` | horizon_batches_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `POST /horizon/api/batches/retry/{id}` | `horizon.jobs-batches.retry` | horizon_batch_retry | 管理 + 运维 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/batches/{id}` | `horizon.jobs-batches.show` | horizon_batch_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/jobs/completed` | `horizon.completed-jobs.index` | horizon_jobs_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/jobs/failed` | `horizon.failed-jobs.index` | horizon_jobs_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/jobs/failed/{id}` | `horizon.failed-jobs.show` | horizon_job_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/jobs/pending` | `horizon.pending-jobs.index` | horizon_jobs_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `POST /horizon/api/jobs/retry/{id}` | `horizon.retry-jobs.show` | horizon_job_retry | 管理 + 运维 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/jobs/silenced` | `horizon.silenced-jobs.index` | horizon_jobs_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/jobs/{id}` | `horizon.jobs.show` | horizon_job_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/masters` | `horizon.masters.index` | horizon_supervisors_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/metrics/jobs` | `horizon.jobs-metrics.index` | horizon_metrics_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/metrics/jobs/{id}` | `horizon.jobs-metrics.show` | horizon_metrics_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/metrics/queues` | `horizon.queues-metrics.index` | horizon_metrics_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/metrics/queues/{id}` | `horizon.queues-metrics.show` | horizon_metrics_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/monitoring` | `horizon.monitoring.index` | horizon_tags_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `POST /horizon/api/monitoring` | `horizon.monitoring.store` | horizon_tag_add | 管理 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/monitoring/{tag}` | `horizon.monitoring-tag.paginate` | horizon_tag_jobs_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `DELETE /horizon/api/monitoring/{tag}` | `horizon.monitoring-tag.destroy` | horizon_tag_remove | 管理 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/stats` | `horizon.stats.index` | horizon_stats_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/api/workload` | `horizon.workload.index` | horizon_workload_list | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /horizon/{view?}` | `horizon.index` | Horizon 网页导航 / horizon_stats_get | 查询 / viewHorizon | AdminMcpHorizonTest / 隔离 worker 实测 |
| `GET, HEAD /login` | `login` | 网页登录页 | 访客 | MemberUsageTest · 登录与主页 |
| `POST /login` | — | 网页登录动作 | 访客 / CSRF / 登录限流 | MemberUsageTest · 登录与主页 |
| `POST /logout` | `logout` | 网页登录会话退出 | 已登录账号 | AccountAuditTest · 会话 |
| `GET, HEAD /mcp/admin` | — | Streamable HTTP 方法处理 | Bearer / 来源校验 / 405 | M8 · 非 POST 方法 |
| `DELETE /mcp/admin` | — | Streamable HTTP 方法处理 | Bearer / 来源校验 / 405 | M8 · 非 POST 方法 |
| `POST /mcp/admin` | `mcp.admin` | Streamable HTTP 工具入口 | Bearer / 来源与限流 / 工具授权 | AdminMcpTest · 握手、发现、调用 |
| `GET, HEAD /members` | `members.index` | members_list | 查询 / UserPolicy::viewAny | AdminMcpMemberTest |
| `POST /members` | `members.store` | member_create | 管理 / UserPolicy::create | AdminMcpMemberTest · 事务与重放 |
| `GET, HEAD /members/create` | `members.create` | member_create · 输入约束 | 管理 / UserPolicy::create | AdminMcpMemberTest / MemberManagementTest |
| `GET, HEAD /members/{member}/assignment` | `members.assignment.edit` | member_assignment_get | 查询 / UserPolicy::update | AdminMcpAssignmentTest · 可选套餐 |
| `PUT /members/{member}/assignment` | `members.assignment.update` | member_plan_assign | 管理 / UserPolicy::update | AdminMcpAssignmentTest / MemberAssignmentConcurrencyTest |
| `DELETE /members/{member}/assignment` | `members.assignment.revoke` | member_assignment_revoke | 管理 / UserPolicy::update | AdminMcpAssignmentTest · 撤销保留用量 |
| `POST /members/{member}/assignment/usage/reset` | `members.assignment.usage.reset` | member_usage_reset | 管理 / UserPolicy::update | AdminMcpAssignmentTest · 确认与重放 |
| `GET, HEAD /members/{member}/credentials` | `members.credentials.show` | member_credential_get | 查询 / UserPolicy::update | AdminMcpMemberTest |
| `POST /members/{member}/credentials` | `members.credentials.store` | member_credential_create | 管理 / UserPolicy::update | AdminMcpMemberTest |
| `PUT /members/{member}/credentials/reset` | `members.credentials.reset` | member_credential_rotate | 管理 / UserPolicy::update | AdminMcpMemberTest · 重放与版本冲突 |
| `POST /members/{member}/credentials/tokens` | `members.credentials.tokens` | member_credential_token_export / resources/read / attachment_get | 查询 + 敏感 / UserPolicy::update / 同 Token 与 HTTPS | AdminMcpMemberTest / SDK TLS 实测 |
| `GET, HEAD /members/{member}/edit` | `members.edit` | member_get | 查询 / UserPolicy::update | AdminMcpMemberTest |
| `PUT /members/{member}/password` | `members.password` | member_password_reset | 管理 / UserPolicy::update | AdminMcpMemberTest |
| `PATCH /members/{member}/status` | `members.status` | member_status_set | 管理 / UserPolicy::update | AdminMcpMemberTest |
| `GET, HEAD /members/{member}/usage` | `members.usage` | member_usage_get | 查询 / UserPolicy::update | AdminMcpTest · 网页语义与大整数 |
| `GET, HEAD /nodes` | `nodes.index` | nodes_list | 查询 / NodePolicy::viewAny | AdminMcpNodeTest |
| `GET, HEAD /nodes/create` | `nodes.create` | node_create_options | 查询 / NodePolicy::create | AdminMcpNodeTest |
| `PUT /nodes/{node}` | `nodes.update` | node_update | 管理 / NodePolicy::update | AdminMcpNodeTest |
| `GET, HEAD /nodes/{node}/api-config` | `nodes.api-config` | node_api_config_get / attachment_get | 查询与敏感 / NodePolicy::update | AdminMcpNodeTest |
| `PUT /nodes/{node}/api-key` | `nodes.api-key.update` | node_api_key_rotate | 管理 / NodePolicy::update | AdminMcpNodeTest、MemberAssignmentConcurrencyTest |
| `GET, HEAD /nodes/{node}/deploy` | `nodes.deploy` | node_deploy_get | 查询 / NodePolicy::update | AdminMcpNodeTest |
| `GET, HEAD /nodes/{node}/edit` | `nodes.edit` | node_get | 查询 / NodePolicy::update | AdminMcpNodeTest |
| `GET, HEAD /nodes/{node}/install.sh` | `nodes.install` | node_install_script / attachment_get | 查询与敏感 / NodePolicy::update | AdminMcpNodeTest |
| `PATCH /nodes/{node}/status` | `nodes.status` | node_status_set | 管理 / NodePolicy::update | AdminMcpNodeTest |
| `GET, HEAD /operations` | `operations.index` | operations_list / mcp_calls_list | 查询 / 业务审计和本人 MCP 记录 | AdminMcpSiteTest |
| `GET, HEAD /operations/failures` | `operations.failures` | task_failures_list | 查询 / UserPolicy::viewAny | AdminMcpSiteTest |
| `GET, HEAD /operations/subscriptions` | `operations.subscriptions` | subscription_requests_list | 查询 / UserPolicy::viewAny / HTTPS | AdminMcpSiteTest |
| `GET, HEAD /password` | `password.edit` | account_password_change_request · 网页办理 | 管理 / 本人会话 | AdminMcpMemberTest · 链接归属 |
| `PUT /password` | `password.update` | account_password_change_request · 网页提交当前密码和新密码 | 管理 / 本人会话与 CSRF | AdminMcpMemberTest / AuthenticationTest |
| `GET, HEAD /plans` | `plans.index` | plans_list | 查询 / PlanPolicy::viewAny | AdminMcpPlanTest |
| `POST /plans` | `plans.store` | plan_create | 管理 / PlanPolicy::create | AdminMcpPlanTest |
| `GET, HEAD /plans/create` | `plans.create` | plan_options | 查询 / PlanPolicy::create | AdminMcpPlanTest |
| `PUT /plans/{plan}` | `plans.update` | plan_update | 管理 / PlanPolicy::update | AdminMcpPlanTest |
| `GET, HEAD /plans/{plan}/edit` | `plans.edit` | plan_get | 查询 / PlanPolicy::update | AdminMcpPlanTest |
| `PATCH /plans/{plan}/status` | `plans.status` | plan_status_set | 管理 / PlanPolicy::update | AdminMcpPlanTest |
| `GET, HEAD /probes` | `probes.index` | probe_targets_list / probe_target_get / probe_matrix_get | 查询 / NodePolicy::viewAny | AdminMcpInfrastructureTest |
| `POST /probes` | `probes.store` | probe_target_create | 管理 / NodePolicy::viewAny | AdminMcpInfrastructureTest |
| `PUT /probes/{probeTarget}` | `probes.update` | probe_target_update | 管理 / NodePolicy::viewAny | AdminMcpInfrastructureTest |
| `DELETE /probes/{probeTarget}` | `probes.destroy` | probe_target_delete | 管理 / NodePolicy::viewAny | AdminMcpInfrastructureTest |
| `GET, HEAD /releases` | `releases.index` | node_releases_list / node_release_get | 查询 / VpsPolicy::viewAny | AdminMcpReleaseTest |
| `POST /releases` | `releases.store` | node_release_create | 管理与运维 / VpsPolicy::viewAny | AdminMcpReleaseTest |
| `POST /releases/sync` | `releases.sync` | node_release_sync | 管理与运维 / VpsPolicy::viewAny | AdminMcpReleaseTest、GitHubReleaseSyncTest |
| `PUT /releases/{nodeRelease}` | `releases.update` | node_release_update | 管理与运维 / VpsPolicy::viewAny | AdminMcpReleaseTest |
| `PATCH /releases/{nodeRelease}/retire` | `releases.retire` | node_release_retire | 管理与运维 / VpsPolicy::viewAny | AdminMcpReleaseTest |
| `GET, HEAD /rule-sets` | `rule-sets.index` | rule_sets_list | 查询 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `POST /rule-sets` | `rule-sets.store` | rule_set_create | 管理 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `GET, HEAD /rule-sets/create` | `rule-sets.create` | rule_set_create · 输入约束 | 管理 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `PUT, PATCH /rule-sets/{rule_set}` | `rule-sets.update` | rule_set_update | 管理 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `DELETE /rule-sets/{rule_set}` | `rule-sets.destroy` | rule_set_delete | 管理 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `GET, HEAD /rule-sets/{rule_set}/edit` | `rule-sets.edit` | rule_set_get | 查询 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `GET, HEAD /s/{token}` | `subscriptions.legacy.path` | 成员订阅交付 | 订阅 Token | 原订阅测试 |
| `GET, HEAD /settings/mcp` | `settings.mcp.index` | 网页 Token 列表 | 启用管理员 / 本人 | AdminMcpTest · 列表与归属 |
| `POST /settings/mcp` | `settings.mcp.store` | 网页 Token 签发 | 启用管理员 / 会话与 CSRF | AdminMcpTest · 签发与权限 |
| `PATCH /settings/mcp/{token}/renew` | `settings.mcp.renew` | 网页 Token 续期，按 1、7、30、90 或 365 天顺延；过期从当前时刻起算 | 启用管理员 / 会话与 CSRF / 本人 / 剩余不足 3 天或已过期 | AdminMcpTest · 续期窗口、归属、撤销与重复提交 |
| `DELETE /settings/mcp/{token}` | `settings.mcp.destroy` | 网页 Token 撤销 | 启用管理员 / 会话与 CSRF / 本人 | AdminMcpTest · 即时撤销 |
| `GET, HEAD /settings/reset` | `settings.reset.edit` | site_reset_get | 查询 / SiteResetSettingPolicy::update | AdminMcpSiteTest |
| `PUT /settings/reset` | `settings.reset.update` | site_reset_update | 管理 / SiteResetSettingPolicy::update | AdminMcpSiteTest |
| `GET, HEAD /settings/subscription-templates/{format}` | `settings.subscription-templates.edit` | subscription_template_get / subscription_templates_list | 查询 / UserPolicy::viewAny / HTTPS | AdminMcpSiteTest |
| `PUT /settings/subscription-templates/{format}` | `settings.subscription-templates.save` | subscription_template_save | 管理 / UserPolicy::viewAny / HTTPS | AdminMcpSiteTest |
| `DELETE /settings/subscription-templates/{format}` | `settings.subscription-templates.reset` | subscription_template_reset | 管理 / UserPolicy::viewAny / HTTPS | AdminMcpSiteTest |
| `GET, HEAD /settings/telegram` | `settings.telegram.edit` | telegram_settings_get / telegram_chats_list / telegram_deliveries_list | 查询 / TelegramSettingPolicy::view | AdminMcpTelegramTest / 生产 Bot 实测 |
| `POST /settings/telegram/chats` | `settings.telegram.chats.store` | telegram_chat_add | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `POST /settings/telegram/chats/{telegramChat}/refresh` | `settings.telegram.chats.refresh` | telegram_chat_refresh | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `PUT /settings/telegram/chats/{telegramChat}/select` | `settings.telegram.chats.select` | telegram_chat_select | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `POST /settings/telegram/diagnostics` | `settings.telegram.diagnostics` | telegram_diagnostics | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `POST /settings/telegram/import` | `settings.telegram.import` | telegram_import | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `PATCH /settings/telegram/schedule` | `settings.telegram.schedule.update` | telegram_schedule_set | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `PATCH /settings/telegram/status` | `settings.telegram.status` | telegram_status_set | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `DELETE /settings/telegram/target` | `settings.telegram.target.clear` | telegram_target_clear | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `PUT /settings/telegram/token` | `settings.telegram.token.update` | telegram_token_replace | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest |
| `PUT /settings/telegram/webhook` | `settings.telegram.webhook.update` | telegram_webhook_register | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest / 生产 Bot 实测 |
| `DELETE /settings/telegram/webhook` | `settings.telegram.webhook.delete` | telegram_webhook_delete | 管理 / TelegramSettingPolicy::update | AdminMcpTelegramTest / 生产 Bot 实测 |
| `GET, HEAD /storage/{path}` | `storage.local` | 框架本地文件下载 | 框架文件服务校验 | M8 · 入口复核 |
| `PUT /storage/{path}` | `storage.local.upload` | 框架本地文件上传 | 框架文件服务校验 | M8 · 入口复核 |
| `GET, HEAD /subscription` | `subscription.show` | 成员专属网页。对应后台入口见凭证、全局模板。 | 成员本人 / Policy | MemberSubscriptionTest / SubscriptionTemplateTest |
| `PUT /subscription/reset` | `subscription.reset` | 成员专属网页。对应后台入口见凭证、全局模板。 | 成员本人 / Policy | MemberSubscriptionTest / SubscriptionTemplateTest |
| `GET, HEAD /subscription/templates/{format}` | `subscription.templates.edit` | 成员专属网页。对应后台入口见凭证、全局模板。 | 成员本人 / Policy | MemberSubscriptionTest / SubscriptionTemplateTest |
| `PUT /subscription/templates/{format}` | `subscription.templates.save` | 成员专属网页。对应后台入口见凭证、全局模板。 | 成员本人 / Policy | MemberSubscriptionTest / SubscriptionTemplateTest |
| `DELETE /subscription/templates/{format}` | `subscription.templates.reset` | 成员专属网页。对应后台入口见凭证、全局模板。 | 成员本人 / Policy | MemberSubscriptionTest / SubscriptionTemplateTest |
| `GET, HEAD /telegram` | `telegram.show` | telegram_binding_get / telegram_ticket_get | 查询 / 本人 | AdminMcpTelegramTest |
| `DELETE /telegram` | `telegram.unbind` | telegram_binding_unbind | 管理 / 本人 | AdminMcpTelegramTest |
| `PATCH /telegram/preferences` | `telegram.preferences` | telegram_binding_preferences_set | 管理 / 本人 | AdminMcpTelegramTest |
| `POST /telegram/ticket` | `telegram.ticket` | telegram_ticket_issue / attachment_get / resources/read | 管理 + 敏感 / 本人 / 同 Token / HTTPS | AdminMcpTelegramTest / 生产 Bot 实测 |
| `DELETE /telegram/ticket` | `telegram.ticket.cancel` | telegram_ticket_cancel | 管理 / 本人 | AdminMcpTelegramTest / 生产 Bot 实测 |
| `POST /telegram/ticket/{ticket}/confirm` | `telegram.confirm` | telegram_binding_confirm | 管理 / 本人 / 私聊授权 | AdminMcpTelegramTest / 生产 Bot 实测 |
| `GET, HEAD /traffic` | `traffic.history` | traffic_history_get | 查询 / 管理员历史筛选 | AdminMcpPlanTest |
| `GET, HEAD /up` | — | Laravel 健康检查 | 公开 | M8 · 发布冒烟 |
| `GET, HEAD /usage` | `usage` | 成员自用页面 / 管理员跳转 | 本人 / 会话 | MemberUsageTest |
| `GET, HEAD /vps` | `vps.index` | vps_list | 查询 / VpsPolicy::viewAny | AdminMcpVpsTest |
| `POST /vps` | `vps.store` | vps_create | 管理 / VpsPolicy::create | AdminMcpVpsTest |
| `GET, HEAD /vps/create` | `vps.create` | vps_create · 输入约束 | 管理 / VpsPolicy::create | AdminMcpVpsTest |
| `GET, HEAD /vps/outbound-rules` | `vps.outbound-rules.edit` | site_outbound_rules_get | 查询 / VpsPolicy::viewAny | AdminMcpInfrastructureTest |
| `PUT /vps/outbound-rules` | `vps.outbound-rules.update` | site_outbound_rules_update | 管理 / VpsPolicy::create | AdminMcpInfrastructureTest |
| `GET, HEAD /vps/{vps}` | `vps.show` | vps_get / vps_network_get / vps_unlock_get / vps_upgrade_get / traffic_history_get | 查询 / VpsPolicy::view、流量 Gate | AdminMcpVpsTest、AdminMcpUpgradeTest、AdminMcpPlanTest |
| `PUT /vps/{vps}` | `vps.update` | vps_update | 管理 / VpsPolicy::update | AdminMcpVpsTest |
| `GET, HEAD /vps/{vps}/edit` | `vps.edit` | vps_get / vps_update · 详情及输入约束 | 查询 / VpsPolicy::view；提交时管理 / VpsPolicy::update | AdminMcpVpsTest |
| `POST /vps/{vps}/network/probe` | `vps.network.download` | vps_network_script / attachment_get | 管理与敏感 / VpsPolicy::update | AdminMcpVpsTest |
| `POST /vps/{vps}/network/refresh` | `vps.network.refresh` | vps_network_refresh | 管理 / VpsPolicy::update | AdminMcpVpsTest |
| `POST /vps/{vps}/nodes` | `nodes.store` | node_create | 管理 / NodePolicy::create、VpsPolicy::view | AdminMcpNodeTest |
| `GET, HEAD /vps/{vps}/nodes/create` | `vps.nodes.create` | node_create_options · 指定 VPS | 查询 / NodePolicy::create、VpsPolicy::view | AdminMcpNodeTest |
| `PATCH /vps/{vps}/status` | `vps.status` | vps_status_set | 管理 / VpsPolicy::update | AdminMcpVpsTest |
| `POST /vps/{vps}/unlock/refresh` | `vps.unlock.refresh` | vps_unlock_refresh | 管理 / VpsPolicy::update | AdminMcpVpsTest |
| `POST /vps/{vps}/updater/install-script` | `vps.updater.install` | vps_updater_script / attachment_get | 管理、运维与敏感 / VpsPolicy::update | AdminMcpUpgradeTest |
| `POST /vps/{vps}/upgrade` | `vps.upgrade.request` | vps_upgrade_request / vps_upgrade_get | 管理与运维 / VpsPolicy::update，查进度需查询 / VpsPolicy::view | AdminMcpUpgradeTest、UpdaterApiTest |
| `POST /vps/{vps}/upgrade/cancel` | `vps.upgrade.cancel` | vps_upgrade_cancel | 管理与运维 / VpsPolicy::update | AdminMcpUpgradeTest |

MCP 专有调用查询使用 `mcp_call_get`。有效查询 Token 只能读取签发账号本人的安全调用结果，绑相同账号的后续 Token 可查询原记录。验收见 AdminMcpAssignmentTest。
