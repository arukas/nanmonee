# T21 双客户端导入说明

验收日期：2026-10-19。T21 已完成，对应已验收的 Debian 13 amd64 CLI 组合；其他系统、版本和图形客户端需另行确认兼容性。

## 页面与入口

登录后访问 `/help`（命名路由 `help`），成员和管理员共用只读说明，沿用账号状态、会话版本和首次改密限制。内容由仓库中的 Blade 维护，无新增知识库编辑器、数据表、操作记录或依赖。

主导航新增「使用说明」，[我的订阅](member-subscriptions.md)提供总说明和分格式的返回入口。成员教程分别指向 `/subscription#mihomo`、`/subscription#sing-box`，由本人页面检查权益、提供当前链接；未分配成员仍可阅读并查看不可用原因。管理员阅读相同说明，使用成员管理入口，不显示本人订阅。

说明不读取、生成或轮换凭证，不使用查询中的成员或令牌输入，不内嵌秘密。下载沿用 [T18](subscriptions.md) 的 HTTPS、当前令牌、共同授权及版本边界。

## 内容与版本

| 教程 | 固定版本与来源 | 配置与本地代理 |
| --- | --- | --- |
| Mihomo | [官方 v1.19.32](https://github.com/MetaCubeX/mihomo/releases/tag/v1.19.32)，Linux amd64-v1 | `nanmonee-mihomo.yaml`；`127.0.0.1:7890` |
| sing-box | [官方 v1.14.3](https://github.com/SagerNet/sing-box/releases/tag/v1.14.3)，Linux amd64，含 `with_utls` | `nanmonee-sing-box.json`；`127.0.0.1:1080` |

各自包含版本确认、本人下载、文件保护、校验、前台运行及 SOCKS5 HTTPS 检查。程序和摘要见 固定环境（本地记录）；客户端和节点内核分别锁定。

下载是完整配置。命令行不会自动更新订阅、设置系统代理或开启 TUN；默认使用排序第一的节点，没有自动测速或故障切换。更新须停止客户端、下载对应格式、替换正在加载的文件、重新校验并运行，保留个人修改副本。图形客户端需核对实际内核和完整配置导入能力，未虚构菜单步骤。

额度部分覆盖 GiB、上传加下载、1 倍、个人跨节点合计、0 与不限流量、六种规则、业务时区、月底/闰年锚点、有效期及历史保留。重置到业务日期、每小时检查，漏跑或未运行会延迟，常驻仍由 T23 配置；引导查看本人用量，不硬编码时区或承诺零点清零。FAQ 覆盖不可用状态、401/403/409/429、格式/版本、端口占用、通信与实际可用性、两种轮换及泄露处理。

## 代码与验收

- [路由](../../routes/web.php)、[说明页](../../resources/views/help.blade.php)、[导航](../../resources/views/layouts/app.blade.php)、[订阅页](../../resources/views/subscriptions/show.blade.php)。
- [说明测试](../../tests/Feature/ClientGuideTest.php)新增 6 项：两种角色、访客、停用、首次改密及旧会话；包含未分配入口、输入不反射及业务表只读。[订阅测试](../../tests/Feature/MemberSubscriptionTest.php)补充两种教程入口、对应卡片和返回锚点，继续检查实际导出及本人隔离。

针对性 33 项测试、228 次断言通过；全套 636 项 PHP 测试、5571 次断言通过。144 个 PHP 文件的 Pint 修复/检查、3 项原生 Node 链接测试及生产构建通过。无模型或结构变更，无需迁移或 IDE Helper。

VPS 发布为 `releases/t21-20261019`。临时成员从两种教程进入本人订阅，实际浏览器下载 YAML / JSON。从渲染教程读取每种格式的 6 条命令，由已核验摘要的锁定二进制执行；两种原文件的校验、启动和 HTTPS 代理均成功，响应含 `Success`，加载前后字节不变。复用 T15 后端，未重跑 UDP 校准、凭证轮换或 Go 竞态。

成员和管理员的 1280px / 390px 页面通过，可用宽度 1265px / 375px 与页面宽度一致，无横向溢出。目录、导入往返、六种规则及 5 项 FAQ 可读，按钮最小高 48px；管理员无订阅入口。截图：[桌面](../screenshots/t21-guide-desktop.jpg)、[Mihomo 窄屏](../screenshots/t21-guide-mihomo-mobile.jpg)、[sing-box 窄屏](../screenshots/t21-guide-sing-box-mobile.jpg)。浏览器未执行轮换，已退出、关闭临时标签并恢复视口。

首次登录将临时夹具 bcrypt cost 04 升为站点 cost 12，仅更新临时用户的哈希和时间。停止节点并完成登录后，单独重复说明 GET/HEAD、本人页面和双格式导出 GET/HEAD，前后全部 28 表摘要一致。1 条收据与每日/个人计数相等：上传 3824、下载 11698 字节，待发为 0。

另复现了既有节点启动附件的 JSON 斜杠转义问题，单独登记 [T25](../roadmap.md)，见 [节点鉴权模块](node-api-auth.md)。临时后端启动夹具重新序列化后使用，两份客户端下载文件始终原样加载。

已清理 14 行专属夹具（含两个账号）及关联流量元数据；原 28 表、共享环境和原节点/HAProxy 进程保留，完整性/外键通过，测试端口 31443/7890/1080 关闭，健康及登录页为 200。8 份日志和两个服务 journal 未匹配本次明文秘密；两端临时秘密、配置、副本及脚本已清理。本机原 28 表及三个既有账号保留，312 个交付文件无本次明文秘密，387 处相对文档链接有效。

非秘密报告保留为 VPS `/opt/nanmonee-debug/private/t21-*-check.json`，含 `deploy`、`browser`、`node`、`clients`、`accounting`、`readonly`、`log`、`cleanup`、`public`。回退可切回 `releases/t19-20261019`，保留共享 APP_KEY、数据库及现有凭证，无结构回退。
