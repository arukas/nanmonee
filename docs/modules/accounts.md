# 基础模块：管理员配发账号

这个模块先实现完整的账号流程，作为后续业务代码的样例。使用 Laravel 13、Blade 和 SQLite，会话与登录限流使用已有 Redis。

## 已实现

- 账号密码登录、退出登录、查看自己的账号信息。
- 管理员配发成员账号，按账号或名称搜索，分页查看成员。
- 停用与重新启用成员，重置成员的初始密码。
- 管理员配发的初始密码可以继续使用，不强制首次改密；成员也可以随时自行修改。
- 设置密码的输入框提供眼睛按钮，可临时查看明文；初始密码与本人新密码均至少 8 个字符。
- 成员修改自己的密码时需要验证当前密码。
- 管理员通过本地命令创建或恢复；网页不能创建管理员、停用管理员或重置管理员密码。
- Horizon 页面和接口仅允许已登录的有效管理员访问，包括本地环境。
- T22 已为配发、启停、管理员重置、本人改密和本地管理员命令接入事务审计；仅保存状态/会话版本，不记录密码材料，失败回滚整次变更，见 [操作与任务记录](operations.md)。

没有公开注册、验证码、邮箱、密码找回邮件或第三方身份服务。[个人套餐与额度](member-assignments.md)已在 T03 接入成员管理；[T06 成员权益与用量](member-usage.md)已接入成员首页与管理员只读入口。[可靠上报](node-traffic.md)与[历史查询](traffic-history.md)已分别在 T14/T17 接通。

成员登录后，经首页默认进入 `/usage`，导航提供「我的用量」；`/account` 保留账号信息。使用初始密码的成员会在页面顶部看到提示，可继续使用，也可前往 `/password` 设置自己的密码或点「暂不修改」返回。管理员默认进入成员列表，从管理成员或个人分配页查看该成员的权益与用量。

## 建议阅读顺序

| 文件 | 职责 |
| --- | --- |
| `routes/web.php` | 路由、登录要求和权限入口 |
| `app/Http/Requests/StoreMemberRequest.php` | 配发账号的输入校验 |
| `app/Policies/UserPolicy.php` | 管理员能管理哪些账号 |
| `app/Http/Controllers/MemberController.php` | 查询、配发、停用和重置密码 |
| `resources/views/components/field.blade.php` | 表单输入、错误提示与密码明文切换 |
| `app/Models/User.php` | 可写字段、密码哈希和类型转换 |
| `app/Models/UserOperation.php` | 安全账号快照与同事务操作记录 |
| `app/Http/Middleware/EnsureAccountIsActive.php` | 检查账号状态与登录有效性 |
| `tests/Feature/MemberManagementTest.php` | 管理员操作与成员越权的行为测试 |
| `resources/views/members/index.blade.php` | 列表页面与搜索、分页 |

控制器直接使用 Eloquent，输入校验放在 Form Request，权限放在 Policy，页面使用 Blade。配发、改密、重置及管理员命令先对外部密码输入显式执行 `Hash::make()`，模型保留 `hashed` 类型转换供内部数据使用；即使输入长得像现成哈希，也按明文密码处理。角色、状态和会话版本不在模型的可批量写入字段中；配发接口只写入经过校验的账号、名称和密码。

页面共用一个布局和输入组件，沿用项目 `DESIGN.md` 的深色背景、紫色强调、表格和表单样式。表单保留标签、键盘焦点、错误提示和 CSRF 校验；小屏幕使用单列布局，表格可横向滚动。

## 登录失效规则

登录时将账号的 `auth_version` 保存到会话。每次网页请求都检查账号是否启用，以及会话版本是否一致。

停用、重新启用、管理员重置密码及本地恢复管理员时，递增数据库中的版本；已有登录会在下一次请求时失效。重新启用不会恢复旧登录。成员自己改密时，也递增版本，同时更新当前会话，所以当前设备继续使用，其他设备需要重新登录。

版本递增和相关账号字段通过同一次数据库更新保存。成员改密只在读取时的 `auth_version` 仍匹配时写入；期间发生管理员重置、停用或其他改密时，拒绝旧请求并提示重新登录。成功改密的当前会话只记录本次写入的版本。成员可以继续使用初始密码，也可以随时自行修改，服务端不再强制首次改密。

密码至少 8 个字符，不超过 72 个 UTF-8 字节，不允许空字符。字节上限对应当前 Bcrypt 的限制，中文密码同样按实际字节检查。验证失败时，当前密码、密码和确认密码不会写入表单的旧输入。登录按 IP 及账号与 IP 的组合限流。

这里的失效规则作用于已实现的 Web 登录；节点授权和订阅凭据会在对应模块中接入。

## 本地使用

前端依赖已安装并构建；本地地址为 `https://nanmonee.test`，由 tamadock 的 Caddy 和 PHP-FPM 提供。尚未配发正式账号，先在终端创建管理员。以下 PHP 命令从 `~/Workspace/code/tamadock` 执行：

```sh
rtk docker compose -p tamadock exec --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan app:admin owner --name=管理员
```

命令会隐藏输入密码并要求再次确认。密码不通过命令参数传递，也不会在完成后输出。默认 `DatabaseSeeder` 不创建演示账号；管理员由上述命令创建，成员由管理页面配发。

管理员忘记密码或需要恢复访问时：

```sh
rtk docker compose -p tamadock exec --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan app:admin owner --reset-password
```

该命令只能恢复已有管理员，不能将已有成员升级为管理员。恢复时会启用账号并使旧登录失效。

无需启动 `artisan serve`。域名、Caddy 配置位置与重载方式见[环境配置](../environment.md#本地-https)。前端修改后从项目根目录运行 `rtk npm run build` 并刷新页面；全新安装可先执行 `rtk npm ci --ignore-scripts`。

## 检查

从 tamadock 目录运行：

```sh
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan test
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace composer format:check
```

测试使用内存 SQLite、数组缓存与会话，不使用实际 Redis 和数据库，也不需要先构建前端。覆盖登录限流、初始密码继续使用与改密、密码明文切换、8 位下限、管理员命令、成员越权、额外字段注入、停用后重新启用、密码重置后的会话失效和 Horizon 权限。审计回归覆盖所有密码写入入口的哈希格式输入、改密与管理员重置交错执行，以及默认 Seeder 不创建账号。

基础模块初始化检查通过：32 个测试、191 次断言，Pint 检查通过，前端生产构建通过。原初始化验收已通过浏览器验证实际 Redis 会话登录和退出，以及成员列表、配发和管理表单在默认宽度与手机宽度下的布局；当时使用的两个临时账号及凭据文件已清理。后续全套验收结果见 [任务计划](../roadmap.md)。

验收时的成员列表截图：

![成员管理页面](../screenshots/accounts.jpg)
