# 站点重置设置（T02）

管理员从导航「站点重置」进入 `/settings/reset`，设置跟随站点默认时使用的具体规则和业务时区。沿用现有 Blade 布局、表单反馈及深色样式；普通成员没有入口，直接访问或提交均返回 403。访客跳转登录，停用账号和尚未完成首次改密的账号仍受基础中间件限制。

## 设置与保存规则

`site_reset_settings` 的固定记录 `id = 1` 保存两个字段，由迁移初始化：

| 字段 | 初始值 | 允许的值 |
| --- | --- | --- |
| `default_reset_mode` | `monthly_first_day`（每月 1 日） | 每月 1 日、按分配日期每月、不重置、每年 1 月 1 日、按分配日期每年 |
| `business_timezone` | `Asia/Singapore` | PHP 时区列表中的 IANA 标识及 UTC，最长 64 个字符 |

重置标识复用 `App\Enums\ResetMode`，站点默认不能再次选择 `site_default`。页面仅提供五种具体模式，服务端同时拒绝递归默认、未知模式、非法时区、缩写、固定偏移和错误类型。业务时区使用原生下拉选择，保留标签、键盘操作和字段错误提示。

设置只通过校验后的两个字段更新；不能注入设置 ID、操作者或时间。保存时在事务内读取当前值，发生变化才写入设置和 `site_reset_setting_operations`。操作记录保存目标、管理员、UTC 时间及两个字段的前后值；记录失败则设置一并回滚。重复保存相同值不增加记录，也不更新设置时间戳。

业务时区独立保存在数据库，应用配置与记录时间继续使用 UTC。保存设置不修改套餐模板，不清零用量。[T03 个人分配](member-assignments.md)已接入业务时区的到期时间输入和 UTC 存储；[T05 自动重置](automatic-resets.md)已实现日历周期、规则变化后的下次日期和夏令时边界，每小时 Schedule 检查。修改默认模式只重算跟随站点的分配，修改业务时区重算全部未撤销分配，重算和站点审计保持同一事务；尚未启用常驻触发器。审计查询页由 T22 接续。

## 主要代码入口

| 文件 | 职责 |
| --- | --- |
| `routes/web.php` | GET/PUT `/settings/reset`，登录与 Policy 校验 |
| `app/Http/Controllers/SiteResetSettingController.php` | 设置页面、事务保存及变更记录 |
| `app/Http/Requests/UpdateSiteResetSettingRequest.php` | 具体模式与时区校验、中文错误反馈 |
| `app/Policies/SiteResetSettingPolicy.php` | 仅管理员可访问和修改 |
| `app/Models/SiteResetSetting.php` | 设置字段与重置枚举转换 |
| `app/Models/SiteResetSettingOperation.php` | 变更快照、操作者和设置关联 |
| `database/migrations/2026_10_15_000001_create_site_reset_settings.php` | 两张表、初始默认值和关联外键 |
| `resources/views/settings/reset.blade.php` | 默认模式、业务时区与保存反馈 |
| `tests/Feature/SiteResetSettingTest.php` | 保存、输入边界、权限、重复提交及回滚验收 |

## 验收记录

2026-10-15，tamadock workspace（PHP 8.5.9）：

- 实际 SQLite 增量迁移通过，原有账号与套餐数据保留。随后执行 `composer ide-helper`，生成模型 PHPDoc 及本地 IDE 提示；PSR-12 修复与检查通过。
- T02 专项 30 项测试、212 次断言；全套 `php artisan test --compact` 为 100 项测试、767 次断言通过。覆盖五种具体模式、UTC/IANA 时区、14 类非法输入及重定向后错误展示、角色与账号状态限制、字段注入、重复保存、模板保持原值和操作记录失败回滚。
- `rtk npm run build` 通过。
- 使用已授权的临时管理员在实际 HTTPS 页面将设置改为「不重置 / America/New_York」，确认成功反馈和刷新回显，再次保存不新增操作记录；通过窄屏表单恢复为「每月 1 日 / Asia/Singapore」。
- 检查 1280×900 桌面与 390×844 窄屏，表单、导航与保存操作正常，页面无横向溢出。非法输入及成员权限由自动化测试验收。
- 在实际 SQLite 核对两条变更记录的操作者、目标、UTC 时间和完整前后值；应用时区仍为 UTC。退出登录、关闭临时标签并恢复浏览器尺寸后，清理本轮临时管理员及其记录，恢复设置时间戳。最终为 2 个原有账号、0 个模板、0 条模板记录、1 条默认设置及 0 条设置记录，与验收前一致。

未在 PHP 8.3 环境实跑；自动周期执行和审计查询仍按后续任务推进。

截图使用临时管理员，验收账号已清理：

![站点重置设置保存反馈](../screenshots/reset-settings.jpg)

窄屏验收：[390px 设置表单](../screenshots/reset-settings-mobile.jpg)。

T03–T08 已完成，当前进度与下一项以 [任务计划](../roadmap.md)为准。
