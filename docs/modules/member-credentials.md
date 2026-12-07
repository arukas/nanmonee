# 成员访问凭证管理（T11）

日期：2026-10-17。T11 已完成，增量迁移、IDE Helper、PSR-12、生产构建、自动化、VPS 固定内核 UUID 配置检查及真实只读页面验收通过。

## 管理入口与范围

管理员从成员管理的「访问凭证」进入 `/members/{member}/credentials`。新配发成员与访问凭证在同一事务内创建；已有成员不自动回填，管理员可手动生成，重复生成保留原凭证与时间戳。查看页面不写数据，生成凭证也不赋予套餐、组或节点权限。

首版 [固定协议组合](../node-integration.md) 使用随机 RFC 4122 UUID v4 作为连接身份；订阅令牌独立使用 32 字节随机数，表示为 64 个十六进制字符。两者互不派生，每个成员单独生成，管理员账号不生成成员凭证。

普通访问凭证页面显示两个版本与更新时间。管理员可按需查看当前订阅令牌，查看页禁止缓存。每名成员只有一个订阅令牌，标准下载和 Xboard 兼容路径共用该令牌。订阅下载见[订阅导出](subscriptions.md)，本人重置入口见[成员订阅](member-subscriptions.md)。

## 一起重置与生效时间

管理员通过 `PUT /members/{member}/credentials/reset` 一次更换订阅令牌、令牌摘要和连接 UUID。表单需要明确确认并提交两个当前版本。版本在事务内校验，允许旧数据的版本不同，成功后分别加一，并写入同一个 UTC 时间。旧页面、重复请求、缺少凭证或版本不匹配会被拒绝。

旧订阅链接立即失效。节点成功同步后，旧连接身份会被拒绝，既有 TCP/UDP 连接会被关闭。成员使用新链接重新导入订阅。节点同步与连接撤权详见 [T13](node-sync.md) 和 [T15](node-access.md)。

## 数据与秘密保护

- `member_credentials` 每个成员唯一，保存加密的 `connection_uuid`、`subscription_token`，以及唯一 SHA-256 令牌摘要、各自版本和轮换时间。
- UUID 与令牌使用 Laravel `encrypted` 转换；它们及摘要均从模型数组/JSON 隐藏，嵌套用户关系序列化也不返回。恢复需同时保留数据库与对应 `APP_KEY`。
- 表单不接收自定义秘密、操作者或成员 ID；校验失败不回填 UUID、令牌或摘要，密码不回填规则继续有效。
- `member_credential_operations` 以 `credentials_reset` 记录操作者、UTC 时间及前后版本和更新时间。旧记录的 `subscription_rotated`、`connection_rotated` 仍可在操作记录中查询。
- SQLite 在读取前先取得成员行写锁，创建、轮换与操作记录同事务；失败全部回滚。新配发账号的记录失败也回滚账号，避免只配发半套数据。
- 成员、凭证和操作记录用受限外键保留；没有 HTTP 硬删除入口。四类路由均复用管理员 Policy、停用/首次改密/会话版本与 CSRF 保护，管理页返回 `Cache-Control: no-store, private`。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `database/migrations/2026_10_17_000003_create_member_credentials.php` | 独立凭证、索引和操作记录 |
| `app/Models/MemberCredential.php`、`MemberCredentialOperation.php` | 加密、隐藏、类型和关系 |
| `app/Models/User.php` | 单份成员凭证关系 |
| `app/Services/MemberCredentialService.php` | 生成、一起重置、锁、版本检查与脱敏记录 |
| `app/Http/Controllers/MemberController.php` | 新账号与凭证同事务创建 |
| `app/Http/Controllers/MemberCredentialController.php` | 管理页、补建与轮换入口 |
| `app/Http/Requests/RotateMemberCredentialRequest.php` | 显式确认及版本输入 |
| `routes/web.php`、`resources/views/members/credentials.blade.php` | 管理路由、状态及轮换影响说明 |
| `bootstrap/app.php` | 敏感输入不回填 |
| `tests/Feature/MemberCredentialTest.php` | 生成、独立性、加密、权限、失败回滚和数据保留 |
| `tests/Feature/MemberAssignmentConcurrencyTest.php`、`tests/Support/member-assignment-worker.php` | 复用隔离双进程工具，验证创建/轮换竞争 |

## 验收结果

- 增量迁移及 IDE Helper 完成，114 个 PHP 文件的 PSR-12 修复与检查通过。
- 新增 25 项行为测试及 4 项真实 SQLite 双进程测试，共 29 项、312 次断言通过；全套 392 项测试、3732 次断言通过，生产构建通过。测试使用隔离数据库、数组缓存/会话，不连接实际业务数据或 Redis。
- 覆盖新账号独立凭证、旧成员只读及幂等补建、UUID v4 格式、加密与序列化隐藏、分别轮换、旧摘要不再匹配、其他秘密/成员/权益/用量不变、重复轮换和非法输入拒绝、越权、字段注入、秘密不回填、审计失败完整回滚、外键及删除保护。
- 四种双进程交错验证同时补建只产生一份凭证/记录、同时轮换同类凭证只有一次成功、两类轮换均保留且操作记录前后连续。
- VPS 新发布目录为 `/opt/nanmonee-debug/releases/t11-20261017`，复用原共享环境、APP_KEY、SQLite 和 Redis 前缀。增量新增两表后导入本次隔离验收数据，HTTPS 健康检查及登录页为 200，TLS 校验通过；原节点与 HAProxy 保持运行。
- 使用实际生成及轮换后的 UUID，分别在指定 VPS 以固定 Xboard-Node v1.13/sing-box 的 standalone 配置成功启动；字段依据 [固定配置结构](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/config/standalone.go)。检查只验证 UUID 参数被内核接受，临时进程、配置和秘密已删除，31443 无遗留监听；没有据此宣称节点同步、代理连接或旧身份撤权已通过。
- 经用户授权，临时管理员完成真实成员入口导航、已生成状态、两类版本/UTC 时间、刷新回显、旧成员空状态及桌面 1280×900/窄屏 390×844 验收。页面无整页横向溢出，不显示 UUID、令牌或摘要；浏览器未执行生成或轮换操作，写操作由隔离自动化及实际服务调用验证。截图见 [桌面](../screenshots/t11-credentials-desktop.jpg)、[窄屏](../screenshots/t11-credentials-mobile.jpg)、[旧成员空状态](../screenshots/t11-credentials-empty-mobile.jpg)。
- 核对三条脱敏记录，浏览器查看前后凭证和记录的完整内容摘要未变。已退出并精确清理三个临时账号、一份凭证和三条记录；调试库对应表为空，SQLite 完整性与外键检查通过。本机原有 23 张表内容保持开发前状态，仅新增迁移记录与两张空表。
- 本机验收库、环境副本、秘密和上传包已清理；VPS 共享环境、数据库结构和调试版本保留。root 专用目录仅保留不含秘密的 `t11-kernel-check.json` 与 `t11-browser-check.json` 验收摘要，既有节点与 HAProxy 原进程保留。

T11 交付时的下一项为 T12「节点接口鉴权」，实现见 [鉴权模块](node-api-auth.md)。节点同步及旧 UUID 的新建连接验收见 [T13](node-sync.md)；持续连接强制断开见 [T15](node-access.md)，订阅旧令牌拒绝和已导入配置的区别见 [T18](subscriptions.md)。
