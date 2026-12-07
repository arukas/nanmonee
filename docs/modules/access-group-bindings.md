# 模板与个人访问组绑定（T08）

管理员在「套餐模板」配置默认访问组，在「成员管理 → 套餐与额度」维护个人实际组。两处均可多选或全部清空，成员权益与用量页展示自己的已保存组。模板修改不追溯改变已有成员，调整组也不清零用量、不改变额度、有效期、分配锚点或重置日程。

## 复制、覆盖与停用

- 模板与个人分配各自保存组 ID 集合。旧模板和旧分配迁移后为空组，不自动授予访问范围；空组显示「未配置访问组」。
- 「载入模板默认值」仅预览当前启用的默认组，管理员可覆盖选择，点击保存才写入个人分配。正常打开已有分配时回显个人保存值。
- 首次分配、更换模板、撤销后重新分配，未提供组字段时复制所选模板当前启用的默认组；已有分配的普通调整若未提供字段，则保留个人组。模板更新未提供字段同样保留已有默认组，兼容原有调用与旧表单。
- 明确提交空数组或空值表示清空。浏览器表单通过隐藏空值区分「全部不选」和「未提交此字段」。非数组、非法/不存在的 ID 和重复选择被拒绝。
- 停用组保留已有绑定，可继续保留或移除，不能新增到其他模板或成员。加载模板默认值时排除停用组。表单在已有绑定旁标注「已停用，可保留或移除」，避免普通额度调整静默丢组；移除后不能再次添加停用组。
- 个人快照保存成员关系，组的名称和启停状态仍读取当前组；改组名称不会换掉成员的组 ID。选择项显示组 ID，区分同名组。
- 撤销和手动/自动重置保留组绑定。真实节点仍需后续接入，当前的组展示与停用状态不代表节点已经授权或断连。

沿用已有 PlanPolicy、UserPolicy 和账号中间件，只有有效管理员能更改绑定；成员仅可在自己的用量页读取自己的组，不能经表单或参数改变他人权限。

## 数据与事务

新增 `access_group_plan` 和 `access_group_member_assignment` 两张关联表，分别引用模板/个人分配与访问组，复合主键防止重复绑定，外键限制删除被引用的对象。独立关系由 `Plan::accessGroups()` 和 `MemberAssignment::accessGroups()` 提供，不修改既有审计 JSON 或回填旧绑定。

模板、个人字段、关联表和对应操作记录同事务写入。`access_group_ids` 以排序后的整数数组加入模板及个人操作的前后快照；仅调整组也记录，重复提交相同集合、只改变顺序不增加记录，写审计失败全部回滚。已有历史保留原样，旧记录没有该字段。

模板更新先取得 SQLite 写锁再读取状态；个人分配复用已有的成员写锁。`AccessGroupSelection` 在事务取得写锁后复查组是否存在及启用，防止表单加载后停用仍被新增。模板创建先写入模板取得锁，再校验并同步组；失败会回滚模板。该并发保护已在 SQLite 的真实双进程交错中验证。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `database/migrations/2026_10_16_000003_bind_access_groups_to_plans_and_assignments.php` | 两张增量关联表、受限外键和复合主键 |
| `app/Models/Plan.php`、`app/Models/MemberAssignment.php` | 独立的多对多关系 |
| `app/Services/AccessGroupSelection.php` | 两个写入入口共用的事务内组状态复查 |
| `app/Http/Controllers/PlanController.php` | 模板默认组、分页预载入和组审计 |
| `app/Services/MemberAssignmentService.php` | 复制/覆盖个人组、保留用量及完整快照 |
| `app/Http/Controllers/MemberAssignmentController.php` | 个人回显与模板默认值预览 |
| `app/Http/Requests/SavePlanRequest.php`、`SaveMemberAssignmentRequest.php` | 组列表与 ID 输入校验 |
| `resources/views/components/access-group-selection.blade.php` | 多选、空选择、旧值和错误反馈 |
| `resources/views/components/access-group-summary.blade.php` | 已保存组、停用与空组展示 |
| `resources/views/plans/`、`members/assignment.blade.php`、`usage/show.blade.php` | 模板与个人入口、权益页组信息 |
| `tests/Feature/AccessGroupBindingTest.php` | 复制、隔离、覆盖、清空、停用、权限与回滚 |
| `tests/Feature/MemberAssignmentConcurrencyTest.php`、`tests/Support/member-assignment-worker.php` | 隔离 SQLite 的真实并发与已有竞态回归 |

没有新增依赖或 JavaScript，复用现有表单、布局和操作记录模型；模型关系 PHPDoc 由迁移后的 IDE Helper 生成。

## 验收记录

2026-10-16，tamadock workspace（PHP 8.5.9）：

- 增量迁移、IDE Helper、PSR-12 修复/检查及生产构建通过。新增 16 项行为测试、170 次断言通过；新增四种真实 SQLite 双进程交错，完整并发测试共 18 项、251 次断言通过；全套 278 项测试、2587 次断言通过。
- 竞态覆盖两次个人组调整的连续审计、停用与等待中的新增绑定、模板改组先于/晚于首次分配。测试使用容器内独立临时 SQLite 与数组缓存/会话，退出后清理文件，不连接实际业务数据库或 Redis。
- HTTPS 使用已授权临时管理员创建 100 GiB 模板并选中普通共享、测试节点。成员 A 覆盖为 60 GiB、保留两组；B 为 150 GiB、只选测试组。模板随后改为额外节点，两名成员的组与个人数据均不变。
- 为临时成员单独设置验收计数：A 上传 3 GiB、下载 5 GiB，B 上传 1 GiB、下载 2 GiB。将 A 改为普通共享及额外节点后，仍有 52 GiB 剩余，用量、日期及 B 的数据不变。计数来自验收准备，未宣称节点上报已实现。
- 实际 SQLite 核验两条模板记录及三条个人分配记录的组 ID、操作者和前后值。1280×900 模板、390×844 个人多选表单及成员权益展示通过，无页面横向溢出；成员本人的读取与越权限制由自动化测试覆盖。
- 退出、关闭临时标签并恢复尺寸，按本次 ID 清理三个临时账号、三个组、一个模板、两份分配、关联和五条操作记录，移除临时脚本及凭据。清理事务核对其他全部数据未变，保留原有 3 个账号（含用户测试管理员），套餐/组/分配均为 0。暂停期间用户已将站点时区改为 UTC，当前设置及一条变更记录均保留，没有回写为验收前设置。

截图为已清理的临时验收数据：

![模板默认组](../screenshots/access-group-defaults.png)

窄屏：[390px 个人访问组与用量保留](../screenshots/access-group-assignment-mobile.png)。

节点配置、授权和客户端尚未接入，未在 PHP 8.3 实跑。下一步建议 T09 确定首版节点与客户端方案；输入未确认时，可直接开发的下一项为 T20「站内公告」。
