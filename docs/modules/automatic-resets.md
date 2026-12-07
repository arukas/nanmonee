# 自动流量周期重置（T05）

自动重置按**业务日期**计算，不要求精确到分钟。周期在站点业务时区当天零点到期，Laravel Schedule 每小时检查一次，通常在一小时内执行；停机、维护或执行失败时会更晚，下次检查补到当前周期。实际清零发生在检查时，检查前的计数整体归档后清零，下一次仍取日历边界，不按实际执行时间顺延一个月。分配有效期继续独立精确到分钟。

## 日历规则

| 个人规则 | 自动边界 |
| --- | --- |
| 跟随站点默认 | 解析为站点的具体规则，保存个人标识不变 |
| 每月 1 日 | 业务时区每月 1 日零点 |
| 按分配日期每月 | 只取 `assigned_at` 转为业务时区后的日，不沿用时分秒 |
| 不重置 | 无下次日期，只允许管理员手动清零 |
| 每年 1 月 1 日 | 业务时区每年 1 月 1 日零点 |
| 按分配日期每年 | 只取 `assigned_at` 转为业务时区后的月和日 |

31 日、2 月 29 日在目标周期不存在时取该周期最后一天，每次从原始锚点重新计算，后续恢复 31 日或闰日。夏令时跳过午夜时采用该日首个有效时刻，重复日期不会重复清零；存储时间统一为 UTC。

个人规则变化只重新计算未来日期，保留当前用量。站点默认变化仅重算跟随站点的分配，业务时区变化重算所有未撤销分配；设置、重算和对应审计在一个事务中。额度调整、延期或同规则更换模板保留已有待执行周期。撤销暂停自动重置，重新分配保留用量、原始锚点及已处理日期，重新计算未来边界。

到期、停用和不限流量分配仍按规则维护计数，清零不会启用账号、延期或恢复撤销的分配。管理员分配页显示业务时区的下次日期；逾期时提示「已到期，待检查」，不重置和撤销状态分别显示。成员自己的展示已由 [T06 成员权益与用量](member-usage.md)接入。

## 数据、补跑与重复保护

增量迁移为 `member_assignments` 增加带索引的 `next_reset_at` 和业务日期 `last_reset_period`。这两个内部字段不接受表单赋值。旧分配第一次检查若没有下次日期，仅初始化未来日期，保留已有用量；迁移本身不清零。

每个分配先取得已有的 SQLite 写锁，再重新读取分配和站点规则。到期时在同一事务内归档计数、清零、推进下次日期并写 `auto_reset` 操作记录；系统操作者 `actor_id = null`，人工操作继续记录管理员 ID。前后快照含精确字节数、锚点、规则、有效期、原待执行日期、已处理日期及新日期，实际执行时间为记录的 UTC `created_at`。旧历史不删除；[T14](node-traffic.md) 已实现每日汇总，[T17](traffic-history.md) 提供历史查询。

- 漏跑多个周期时只补一次到当前周期，归档全部待清计数，不逐月制造多次清零。
- 即使当前计数为 0，也推进自动周期并写记录，后续新增用量不会在同周期再次清零。
- 持久化的已处理业务日期防止重复运行、时钟回退及切换时区后重放同一个日期；数据库事务同时保护并发执行。
- 手动清零遇到已到期的自动周期时一并标记该周期已处理，避免稍后的定时检查再次清掉新增用量；提前手动清零仍保留原定自动日期。两项计数都为 0 时继续遵守 T04 的不操作约定。
- 审计失败全部回滚，仍保留待执行日期。命令报告失败并继续其他分配，返回非零退出码，下一次检查可重试；异常写入 Laravel 日志。

`member_assignment_operations.actor_id` 改为可空，保留外键。已有系统重置记录时，迁移回滚会明确拒绝把操作者恢复为必填，避免为回滚删除历史。

## Schedule 与运行方式

`routes/console.php` 注册：

```php
Schedule::command(ResetDueUsage::class)->hourly()->withoutOverlapping(60);
```

命令分批检查到期或待初始化分配，每份分配单独事务；没有新增依赖、每成员队列任务或专用重置 worker，无需 Horizon 来执行该命令。Schedule 的缓存锁防重叠，数据库状态继续负责周期去重。参见 [Laravel 13 调度文档](https://laravel.com/framework/docs/13.x/scheduling)。

从 `~/Workspace/code/tamadock` 检查配置或手动补跑：

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace php artisan schedule:list
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace php artisan usage:reset-due
```

持续运行需要触发器：本地可按 [环境说明](../environment.md)启动 `schedule:work`；生产已由 T23（本地记录） 启用每分钟调用 `schedule:run` 的 systemd timer。流量检查仍只在每小时整点被调度。T05 验证了调度事件与命令子进程，T23 已补充常驻、重启和健康验收。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `app/Services/ResetCalendar.php` | 具体规则解析、日历边界与已处理日期保护 |
| `app/Services/MemberAssignmentService.php` | 自动重置、规则变化重算、手动重置衔接与事务审计 |
| `app/Console/Commands/ResetDueUsage.php` | `usage:reset-due` 分批执行、失败隔离及退出码 |
| `routes/console.php` | 每小时 Schedule 配置 |
| `app/Http/Controllers/SiteResetSettingController.php` | 站点变化与重算同事务 |
| `database/migrations/2026_10_16_000001_add_automatic_usage_resets.php` | 日程字段与系统操作者 |
| `resources/views/members/assignment.blade.php` | 下次日期、业务时区及待检查状态 |
| `tests/Feature/ResetCalendarTest.php` | 月底、闰年、日历精度和夏令时 |
| `tests/Feature/AutomaticUsageResetTest.php` | 六种模式、补跑、重算、回滚、去重和访问状态保留 |
| `tests/Feature/MemberAssignmentConcurrencyTest.php` | 独立 SQLite 双进程交错 |

## 验收记录

2026-10-16，tamadock workspace（PHP 8.5.9）：

- 实际 SQLite 增量迁移、IDE Helper、PSR-12 修复/检查及生产构建通过；保留原账号与站点设置。
- 本次新增 39 项测试：16 项日历边界、16 项自动行为、7 项并发交错；全套 209 项测试、1919 次断言通过。最后调整手机端日期显示后，自动行为 16 项/237 次断言和构建再次通过。
- 并发测试使用独立 PHP 进程及隔离的临时 SQLite，验证自动清零前/后递增、前/后调整额度、两个自动重置、手动与自动先后交错；保留增量、锚点和单次周期记录。
- `schedule:list` 确认 `0 * * * * usage:reset-due`。在隔离 SQLite、数组缓存及测试环境中运行真实 Schedule 事件及其 Artisan 子进程，两次执行只写一条系统重置记录，执行后的 7/9 字节增量保留。临时数据库已移除，不连接实际 Redis。
- 实际 HTTPS 使用已授权临时管理员，检查成员 A 的 31 日锚点、待检查状态和补跑结果：上传 `3000000000`、下载 `5000000000` 字节清零，已处理日期为 2026-09-30，下一次恢复为 Asia/Singapore 的 2026-10-31。额度、有效期及原始 2024-01-31 锚点不变，成员 B 的分配完全不变。这些是验收计数，不代表节点上报已实现。
- 核验两条原分配记录和一条系统重置记录，操作者为空、目标及前后用量正确；重复检查无新记录。1280×900 桌面和 390×844 窄屏均通过，无横向溢出，日期可完整阅读。
- 退出、关闭临时标签并恢复浏览器尺寸；清理三个临时账号、一个模板、两份分配、三条验收记录及临时脚本/状态文件，恢复原有 2 个账号、0 个模板/分配/业务记录，站点设置及时间戳不变。

截图为已清理的临时验收数据：

![自动补跑后的下一次业务日期](../screenshots/automatic-reset.png)

窄屏：[390px 下次重置日期](../screenshots/automatic-reset-mobile.png)。

T05 交付时尚未启用常驻触发器或进行节点联调；T23 已补齐生产常驻，节点上报与停权验收见 T14/T15。PHP 8.3 未实跑。当前进度与下一项以 [任务计划](../roadmap.md)为准。
