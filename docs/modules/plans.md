# 套餐模板基础管理（T01）

管理员从导航「套餐模板」进入 `/plans`，可查看分页列表、新建、编辑、停用和重新启用模板。沿用基础账号模块的 Blade 布局、表单反馈、深色与紫色样式，以及现有猫猫 logo。普通成员没有管理导航；直接请求所有管理页面和写入入口也会被服务端拒绝。

## 额度与模板规则

- 按用户要求沿用 Xboard 的单位约定：套餐模板的 `quota_gib` 直接保存整数 GiB，有限额度范围为 0–2147483647（32 位有符号整数上限）。列表和表单直接显示该整数，不接受小数。
- Xboard 的[套餐输入校验](https://github.com/cedar2025/Xboard/blob/4f48e61a2cbc6db5338872b6bdb45ef954ec1256/app/Http/Requests/Admin/PlanSave.php)要求整数；[个人分配服务](https://github.com/cedar2025/Xboard/blob/4f48e61a2cbc6db5338872b6bdb45ef954ec1256/app/Services/UserService.php)将模板额度乘以 1073741824，保存为个人字节额度。nanmonee 已在 [T03 个人分配](member-assignments.md)实现相同转换，使用 64 位整数。
- 勾选「不限流量」时无需填写额度，`quota_gib` 保存为 `null`，列表明确显示「不限流量」。0 GiB 表示没有可用流量，与不限流量不同。
- 不限流量仅来自显式选项；负数、超上限、科学计数法、小数或非法类型不会被转换成不限流量。有效选择不限流量时忽略额度输入。
- 模板保存名称、默认额度、重置方式、启用状态和时间戳，不包含收费字段。新建模板默认为启用，启停通过独立操作完成；创建和编辑不能注入启停状态、字节字段或操作者。
- 模板调整和停用不追溯修改已有个人分配；管理员从成员管理进入「套餐与额度」维护个人权益。不限流量的个人分配仍保留实际用量，并受停用、有效期和后续访问组等规则约束。
- [T08 访问组绑定](access-group-bindings.md)已支持多选默认组、保留已有停用组和明确清空；个人组独立保存，模板改组不追溯影响成员。列表展示当前默认组，节点授权仍待后续。

六种重置标识由 `App\Enums\ResetMode` 统一定义：

| 标识 | 显示名称 |
| --- | --- |
| `site_default` | 跟随站点默认 |
| `monthly_first_day` | 每月 1 日 |
| `monthly_assignment_day` | 按分配日期每月 |
| `never` | 不重置 |
| `yearly_first_day` | 每年 1 月 1 日 |
| `yearly_assignment_day` | 按分配日期每年 |

本模块只保存模板规则。站点默认和业务时区已由 [T02 站点重置设置](reset-settings.md)提供，实际周期执行已由 [T05 自动重置](automatic-resets.md)接续，按业务日期计算并每小时检查。

## 主要代码入口

| 文件 | 职责 |
| --- | --- |
| `routes/web.php` | `/plans` 路由、登录和 Policy 权限检查 |
| `app/Http/Controllers/PlanController.php` | 列表、创建、编辑、启停和事务内操作记录 |
| `app/Http/Requests/SavePlanRequest.php` | 名称、有限额度、不限流量和重置方式校验 |
| `app/Http/Requests/UpdatePlanStatusRequest.php` | 独立启停请求校验 |
| `app/Policies/PlanPolicy.php` | 仅管理员可管理模板 |
| `app/Models/Plan.php` | 模板字段、整数、枚举和布尔类型转换 |
| `app/Models/PlanOperation.php` | 操作者、模板、动作、变更前后值和时间 |
| `database/migrations/2026_10_14_000002_create_plans_and_plan_operations.php` | 套餐及操作记录表、关联外键 |
| `resources/views/plans/` | 列表与共用的新建、编辑表单 |
| `resources/js/app.js` | 不限流量选择与额度控件状态同步 |
| `tests/Feature/PlanManagementTest.php` | 管理流程、权限、输入边界和操作记录回归 |

## 操作记录

`plan_operations` 保存管理员 `actor_id`、模板 `plan_id`、UTC 时间、动作和限定字段的前后值：名称、整数 GiB 额度（`quota_gib`，不限流量为 `null`）、重置模式标识、启用状态。T08 起新增排序后的 `access_group_ids`，仅改组也记录，旧记录保留原样。动作使用 `created`、`updated`、`disabled`、`enabled`。

模板变更和记录写入放在同一数据库事务中；记录失败时整次变更回滚。编辑和启停在事务内重新读取模板后生成前值，不依赖路由绑定时的旧快照。重复保存相同值或重复提交同一启停状态不增加记录。外键保护记录关联，不提供模板删除入口。

记录不包含账号密码或其他凭证。本次只写入记录，查询页面按计划在 T22 实现，不引入通用事件系统。

## 验收记录

2026-10-15，tamadock workspace（PHP 8.5.9）：

- 实际 SQLite 的 `plans.quota_gib` 已按可空整数迁移，已有账号数据保留。本次调整前模板表及操作记录表为空，仅回滚并重跑本次尚未提交的 T01 建表迁移。
- 执行 `composer ide-helper`，生成模型 PHPDoc、Facade 与 PhpStorm 提示；格式修复和 `format:check` 通过，独立提示文件留在本地。
- 全套 `composer test -- --compact`：70 项测试、555 次断言通过。包含原有账号回归，以及六种模式、创建/编辑/启停、访客和成员越权、非法输入（含小数）、32 位 GiB 边界、零额度、不限流量切换、注入字段、名称转义、分页、重复请求和操作记录失败回滚。
- `rtk npm run build` 通过。

以上自动化结果、以下管理员页面及截图均已在本轮按 Xboard 调整后验证。

- 实际 HTTPS 页面完成「常用共享 / 100 GiB / 每月 1 日」创建和列表确认；2147483647 GiB 保存回显正确，2147483648 GiB 被拒绝并显示错误反馈；随后修改到 150 GiB 并停用。
- 创建不限流量模板，确认保存回显、额度控件禁用；取消不限流量并保存为 0 GiB，再切换回不限流量，三种状态在页面和数据库中一致。
- 普通成员和访客的六个管理入口由本轮自动化测试验证：成员返回 403，访客跳转登录，越权写操作不改变数据或新增记录。本轮成员浏览器登录被自动审批拒绝，原因是明确授权只覆盖临时管理员，未重复浏览器验收。
- 检查 1280px 桌面与 390px 窄屏表单、导航和列表。窄屏表单为单列，表格在自身区域横向滚动，页面无横向溢出。
- 在实际 SQLite 中核验 7 条验收操作记录的操作者、目标、UTC 时间和前后值，包含最大值及 `null → 0 → null`；非法越界请求未产生记录。管理员退出后关闭临时标签，恢复浏览器尺寸，清理两个临时账号、两个模板及其记录；数据数量恢复验收前的 2 个账号、0 个模板、0 条模板记录。

当前边界：个人分配、[手动清零](usage-resets.md)及自动重置代码已完成；常驻触发器、节点授权和审计查询页仍待接续。未在 PHP 8.3 环境实跑。

验收截图均使用临时数据，截图中的模板已清理：

![套餐模板列表](../screenshots/plans.jpg)

桌面编辑表单：[编辑与停用反馈](../screenshots/plans-edit.jpg)。窄屏表单：[不限流量编辑](../screenshots/plans-mobile.jpg)。

T02–T08 已完成，当前进度与下一项以 [任务计划](../roadmap.md)为准。
