# 操作审计与任务失败查询（T22）

更新日期：2026-10-19。管理员入口为「操作与任务记录」，提供只读审计和失败摘要；普通成员不可访问。沿用有效账号、会话版本和首次改密限制，没有增加角色或依赖。

## 查询与对象编号

- `GET/HEAD /operations`：汇总账号、个人分配、成员凭证、套餐模板、访问组、节点、站点重置设置和公告八类现有操作记录；不复制旧记录或补造历史。
- 可组合筛选对象类型、该类型的对象编号、操作及日期。编号是对应对象主键：分配用 `member_assignments.id`，凭证用 `member_credentials.id`，并非成员账号编号；展开变更可查看保存的成员编号。
- 业务时区取当前站点设置。日期同时填写，包含首尾两天；将本地开始零点、结束日次日零点转成 UTC 后按半开区间查询，兼容夏令时。留空查询全部时间。
- 每页 15 条，数据库 `UNION ALL` 查询，按时间倒序、对象类型、记录编号稳定排序；翻页保留有效筛选。非法输入返回明确反馈且不展示默认结果，空结果有独立提示。
- 展开每条记录可查看允许展示的字段前后值；账号标志、版本、额度、用量、日期和访问组编号等保留原始精度。模板额度单位为整数 GiB，个人分配与用量为整数字节；值 `null` 的额度表示不限。
- 仅按各类记录的字段白名单展示变更，不向视图传递原始快照。密码、哈希、连接 UUID、订阅令牌和节点私钥/API 密钥不展示；公告正文也不展开。Blade 转义所有文本，没有通用 JSON 导出或删除接口。

## 账号审计

新增 `user_operations`，与实际账号写入处于同一事务。记录对象、操作者、动作、时间和变更前后四项状态：是否管理员、启用、下次必须改密、会话版本；不记录密码、哈希、remember token 或输入原文。

| 入口 | 动作与操作者 |
| --- | --- |
| 管理员配发成员 | `created`，管理员；同时保留原有凭证生成事务 |
| 启用/停用成员 | `enabled` / `disabled`，管理员 |
| 重置成员临时密码 | `password_reset`，管理员 |
| 本人首次或常规改密 | `password_changed`，本人；保留原版本条件更新及当前会话续用 |
| `app:admin` 创建/恢复 | `admin_created` / `admin_recovered`，操作者为空，显示「系统 / 本地命令」 |

审计写入失败会回滚整个变更，不留下已改密码却没有记录的状态。管理员启停及重置先取得 SQLite 写锁，再读取实际旧状态；仍沿用原有每次启停请求使会话失效的规则，重复提交也会记录真实版本变化。校验失败、越权或改密版本冲突不写成功记录。外键限制删除被引用的账号，不提供账号硬删除。

## 任务失败摘要

`GET/HEAD /operations/failures` 支持队列/计划任务类别与日期筛选，沿用上述日期、分页和只读规则。

- 队列复用 Laravel 已有 `failed_jobs` 的数字编号与失败时间；查询不读取载荷、异常原文、UUID、连接或队列名。页面显示「队列执行失败」，具体诊断仍查受保护的运行日志。队列条目随框架的重试、遗忘或清理更新，不作为永久任务历史。
- 新增 `scheduled_task_failures`，只存固定任务名和服务器时间。Laravel `ScheduledTaskFailed` 事件仅接受命名的 `usage:reset-due` 与 `horizon:snapshot`；不保存事件命令、异常或输出。命令返回非零（含自动重置部分失败）或调度执行抛错均由框架发出该事件。
- 计划任务成功重跑不会删除旧失败记录。手动直接运行 Artisan 命令不产生 Schedule 事件；调度器没运行、进程被强杀或记录数据库不可用时可能没有记录。无失败条目不代表 worker/调度器健康，常驻与重试验收由 T23 接续。
- 节点同步和流量入账目前是节点主动调用 HTTP API，不伪造成队列任务；通信状态继续使用 [T16 页面](node-communication.md)。本功能不新增浏览器重试、清理、异常全文或通用日志查看器。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `app/Services/OperationHistory.php` | 八类来源、动作、字段白名单及两类失败查询 |
| `app/Http/Requests/OperationHistoryRequest.php` | 类型、动作、编号、日期与页码校验 |
| `app/Http/Controllers/OperationHistoryController.php` | 业务日期、分页及安全变更展示 |
| `app/Models/UserOperation.php` | 账号状态快照与审计写入，模型提示由 IDE Helper 生成 |
| `app/Http/Controllers/MemberController.php`、`PasswordController.php`、`app/Console/Commands/CreateAdmin.php` | 六个账号写入入口及事务 |
| `app/Providers/AppServiceProvider.php`、`routes/console.php` | 固定命名计划任务及失败事件 |
| `database/migrations/2026_10_19_000001_create_account_and_schedule_records.php` | 两张增量记录表 |
| `resources/views/operations/index.blade.php` | 两个只读查询页面、变更展开、空/错误状态 |
| `tests/Feature/AccountAuditTest.php`、`OperationHistoryTest.php` | 写入/回滚、八类来源、筛选、保密、失败生命周期与权限 |

## 验收

2026-10-19：

- 新增 26 项行为测试，全套 **662 项 PHP 测试 / 5807 次断言**、151 个 PHP 文件的 Pint 修复/检查、3 项既有 JS 测试及生产构建通过。覆盖六个账号写入入口的审计失败回滚、管理员与本人版本归属、既有改密竞态、八类来源、GiB/字节、夏令时首尾边界、稳定分页、异常输入/权限和秘密字段隐藏。
- 本地数据库增量迁移与 IDE Helper 通过；本机原 28 表内容（迁移表只增本项一行）及 3 个既有账号保留。VPS 使用其一致性副本在 tamadock 生成、验证增量结构，再在原表摘要保护下应用到共享库；未替换数据库、APP_KEY 或环境。
- 在该副本上，通过真实一次性数据库 worker 产生一条受控失败，通过退出码 17 的 Schedule 子进程产生一条计划失败；新事件只保存固定任务名/时间，待处理队列为零。两条记录作为隔离夹具在指定 VPS 页面读取，没有启动常驻进程。
- VPS 实际 HTTPS 创建成员、18 次启停、管理员重置、本人改密得到 **21 条账号记录**，版本连续 1—21，前后状态相接，最后一条归本人，其余归管理员。七类业务共 29 条记录用于查询；普通成员访问两页均 403。
- 管理员 12 次 GET/HEAD 的列表、分页、组合查询与失败类别查询全为 200，前后 **30 表摘要一致**。浏览器实际筛选、第二页 14 条、版本 19→20 展开、日期错误后无默认结果、未来日期空状态、失败类别及往返入口通过；所有浏览器读取后再次核对 30 表一致。
- 1280×900 和 390×844 两页通过；文档可视/滚动宽度分别 1265/1265 与 375/375，控件最小 44px，表格在自身容器内横向滚动。截图为已清理的临时数据。
- 八类审计快照、4 份日志和 2 个服务 journal 核对 6 个临时秘密值，无明文匹配；交付文件亦检查临时密码。退出浏览器和 HTTP 会话，删除本次 42 行夹具；原 28 表保留、两张新表为空，完整性/外键检查通过，原节点与 HAProxy PID、共享环境不变，`/up`、`/login` 为 200。

当前调试版本为 `releases/t22-20261019`，不含凭证的验收摘要为 VPS `private/t22-{deploy,http,browser,log,cleanup,public}-check.json`；临时账号、数据库副本、脚本与秘密已清理。不修改后端/客户端，未重跑代理、UDP 校准或 Go 竞态；最低 PHP 8.3 未另行实跑。该项交付时下一项为 T23；T25 后续已按本地范围修复，新服务器的原附件直载复验留到 T24，见 [说明](node-api-auth.md)。

![操作审计桌面](../screenshots/t22-audit-desktop.jpg)

[审计窄屏](../screenshots/t22-audit-mobile.jpg) · [任务失败桌面](../screenshots/t22-failures-desktop.jpg) · [任务失败窄屏](../screenshots/t22-failures-mobile.jpg)
