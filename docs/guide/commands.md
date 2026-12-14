# 常用命令

在面板项目根目录执行。下面以 `php artisan` 为简写。沿用[生产部署](./deploy.md)的读者请使用 `sudo -u www-data php artisan …`，让命令、队列和 PHP-FPM 读取同一份配置。容器环境先按[本地安装](./install.md)进入工作区。

## 检查运行状态

```sh
php artisan about
php artisan migrate:status
php artisan horizon:status
php artisan horizon:supervisors
php artisan queue:failed
php artisan schedule:list
```

依次查看环境与缓存状态、迁移进度、Horizon、队列进程、失败任务和调度计划。`schedule:list` 显示下一次计划时间。确认是否实际执行，要查 cron 或 timer 日志。

```sh
php artisan list
php artisan help app:admin
php artisan help vps:refresh-network
```

## 创建管理员或找回密码

把 `admin` 换成实际登录名，按提示输入两次密码。保留交互终端，避免把密码写进脚本或命令历史。

| 目的 | 命令 |
| --- | --- |
| 创建新管理员 | `php artisan app:admin admin --name="站点管理员"` |
| 为已有管理员重置密码并恢复访问 | `php artisan app:admin admin --reset-password` |

**恢复前先确认账号拼写。** 恢复会重新启用管理员并使旧登录失效。指定的账号不存在时，这个命令会创建管理员。普通成员无法通过该命令提升权限，成员密码请在「成员管理」重置。

## 管理队列

| 目的 | 命令 | 影响 |
| --- | --- | --- |
| 本地前台运行 | `php artisan horizon` | 处理 `default` 和 `telegram` 队列。已由 systemd 管理时无需再开一份 |
| 暂停取新任务 | `php artisan horizon:pause` | 正在处理的任务可继续完成，新任务等待 |
| 恢复处理 | `php artisan horizon:continue` | 恢复此前暂停的队列 |
| 更新代码后重载 | `php artisan horizon:terminate` | 当前任务结束后退出。确认已配置自动重启，否则需自行重新启动 |
| 查看服务日志 | `sudo journalctl -u nanmonee-horizon.service -n 50 --no-pager` | 适用于本手册的 systemd 服务名 |

有效管理员还可以访问 `/horizon`。重试失败任务前，先检查证书、通知等外部操作是否已经成功，避免重复处理。

## 定时任务与补跑

本地用 `php artisan schedule:work` 常驻。生产用 cron 或 systemd timer **每分钟**触发 `php artisan schedule:run`。执行 `schedule:run` 会立即处理当前到期任务，无法用它预览，也不会自动执行所有错过的任务。

下表与[项目调度定义](https://github.com/arukas/nanmonee/blob/master/routes/console.php)对应。手动执行会产生实际变更，按需选择一项即可。

| 默认频率 | 手动命令 | 何时使用 |
| --- | --- | --- |
| 每分钟 | `php artisan telegram:scan` | 恢复漏入队的投递，清理过期绑定票据 |
| 每分钟 | `php artisan telegram:daily-report` | 检查是否有到期日报 |
| 每分钟 | `php artisan telegram:quota-alerts` | 检查低额度与用尽提醒 |
| 每分钟 | `php artisan telegram:expiry-reminders` | 检查套餐到期提醒 |
| 每 5 分钟 | `php artisan horizon:snapshot` | 采集队列指标快照 |
| 每小时整点 | `php artisan usage:reset-due` | 补跑已到期的流量周期，直接更新数据库 |
| 每小时整点 | `php artisan certificates:renew-due` | 将符合条件的自签证书、DNS-01 证书续期或初次签发重试放入队列 |
| 每 6 小时 | `php artisan vps:refresh-network` | 为已有网络快照的启用 VPS 排队复查 |

- **流量重置**按站点业务时区计算，漏跑时补到当前周期，同一周期不会重复清零。要单独清零一位成员，请在该成员的「套餐与额度」里操作，先确认清零范围。
- **指定 VPS** 可用 `php artisan vps:refresh-network 12`，把 `12` 换成 VPS 编号。指定编号后即使没有快照也会排队。
- **消息与证书**要区分已入队和已完成。看 Horizon 及对应业务页面确认结果。Telegram 默认关闭，只有需要通知时才配置[站点 Bot](https://github.com/arukas/nanmonee/blob/master/docs/modules/telegram.md)。

## 开发与测试

以下操作仅在开发环境执行，先安装 Composer 开发依赖和 `npm ci` 所需的前端依赖。

```sh
composer format:check
composer test
npm test
npm run build
```

`composer test` 默认使用内存 SQLite。另跑 `composer test:pgsql` 前须核实 `PGHOST`、`PGPORT`、`PGDATABASE`、`PGUSER`、`PGPASSWORD` 全部指向**可丢弃的专用测试库**。[测试脚本](https://github.com/arukas/nanmonee/blob/master/scripts/test-pgsql.sh)会执行 `migrate:fresh --force` 并重建表。测试命令还会清除配置缓存，切勿在生产目录执行。

需要发版时按[升级与备份](./maintenance.md)操作。`composer setup` 会生成密钥，`nodes:prepare-rebuild` 是历史迁移工具，两者都不用于日常更新。
