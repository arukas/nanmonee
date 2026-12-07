# N11「节点配置与套餐绑定优化」开发计划

更新日期：2026-12-02。

本计划收录 2026-12-02 确认的四项面板功能演进，按 `docs/roadmap.md` 规则拆分为 `N11-1` 至 `N11-4` 四个叶子子任务，默认每次推进并验收一项，不跨项合并执行。

## 已确认的设计边界

1. **Hysteria2 上下行配置**：仅面板配置与订阅输出，不修改 Go Agent 契约或节点二进制；留空则订阅中不输出，客户端保持默认 BBR。
2. **节点列表状态筛选**：按节点配置启停状态（`is_active`）筛选，默认展示「已启用」，支持切换「已停用」或「全部」，并与现有 VPS 筛选组合。
3. **成员列表新增列**：新增「套餐」列与「到期时间」列，按站点业务时区展示到期时间与状态。
4. **成员套餐实时绑定**：去掉成员侧个人自定义额度、重置方式、访问组覆盖及两步预览流程；成员直接绑定一个套餐并实时跟随该套餐配置生效（修改套餐的额度、重置方式、访问组或名称后，所有绑定成员同步生效）。

---

## 任务拆分与详细设计

### N11-1：Hysteria2 节点上下行带宽配置与订阅输出

- **依赖**：N10、现有 Hysteria2 节点与三端订阅
- **范围**：仅面板与订阅输出，不改动 `nanmonee-node`
- **数据模型与迁移**：
  - `nodes` 表新增可空无符号整数列：`hysteria2_up_mbps`、`hysteria2_down_mbps`（单位 Mbps）。
  - `App\Models\Node` 将两列加入 `Fillable` 与 `integer` casts；执行迁移并运行 `composer ide-helper`。
  - `NodeController::snapshot()` 纳入两列，保留变更审计。
- **表单与校验**：
  - `SaveNodeRequest`：仅 `protocol === hysteria2` 生效，其他协议通过 `Rule::excludeIf(! $hysteria2)` 排除；允许留空（存为 `null`），填写时须为 `1–100000` 之间的整数（单位 Mbps）。允许仅填上行、仅填下行或同时填写。
  - `resources/views/nodes/form.blade.php`：在现有 `Hysteria2 连接增强` 分组内新增「上行带宽（Mbps，可选）」和「下行带宽（Mbps，可选）」，提示留空时不写入订阅（客户端默认使用 BBR），且该配置仅下发订阅、不改变节点端限速。
- **订阅输出**：
  - `SubscriptionController::publicNodes()` 为 Hysteria2 节点补充传递 `hysteria2_up_mbps`、`hysteria2_down_mbps`。
  - `App\Subscriptions\Mihomo`：有值时分别输出 `'up' => '<N> Mbps'`、`'down' => '<N> Mbps'`；留空则省略键。
  - `App\Subscriptions\SingBox`：有值时分别输出 `'up_mbps' => <N>`、`'down_mbps' => <N>`（整数）；留空则省略键。
  - `App\Subscriptions\QuantumultX`：实现前核对锁定版本 Quantumult X v1.9.0 / Sub-Store `qx.js` 是否支持 Hysteria2 带宽参数；支持则按实测键名输出，不支持则省略并在 `docs/modules/subscriptions.md` 注明，不编造无效参数。
- **验收标准**：
  - 覆盖新建、编辑、清空、单向/双向配置、非法值（0/负数/小数/超限）与非 Hysteria2 协议排除测试。
  - 覆盖 Mihomo / sing-box / Quantumult X 订阅输出及节点操作审计。
  - SQLite 与 PostgreSQL 全量测试、IDE Helper、Pint、Vite 构建及桌面/390px 表单检查通过。

---

### N11-2：节点列表配置状态筛选（默认已启用）

- **依赖**：N1-1
- **范围**：管理员全部节点列表（`GET /nodes`）
- **筛选规则**：
  - `NodeController::index()` 读取 `status` 查询参数，合法值为 `active`（已启用，默认）、`inactive`（已停用）、`all`（全部）。
  - 缺省或非法 `status` 参数一律安全回退为 `active`，不抛 422/500。
  - 按 `status` 过滤 `nodes.is_active`，并与既有 `vps_id` 筛选独立组合；分页保留全部查询参数（`withQueryString()`）。
- **界面与交互**：
  - `resources/views/nodes/index.blade.php` 工具栏新增状态下拉框（`已启用` / `已停用` / `全部`），默认选中 `已启用`。
  - 空状态标题和提示按当前筛选组合动态展示（如无已启用节点时给出「查看全部节点」快捷入口）。
- **验收标准**：
  - 默认访问 `/nodes` 仅返回 `is_active = true` 节点；切换 `inactive`、`all`、畸形参数及与 `vps_id`/分页组合均行为正确。
  - SQLite 与 PostgreSQL 全量测试、Pint、Vite 构建及桌面/390px 列表布局检查通过。

---

### N11-3：成员列表新增套餐列与到期时间列

- **依赖**：T03、T06
- **范围**：管理员成员列表（`GET /members`）
- **查询与展示**：
  - `MemberController::index()` 预加载 `assignment.plan`，并读取 `SiteResetSetting::findOrFail(1)` 获取业务时区。
  - **套餐列**：
    - 未分配：显示 `未分配`（弱化文案）。
    - 已分配：显示套餐名称（N11-4 完成前取快照名，N11-4 后统一实时取 `assignment->plan->name`）；已撤销时附带 `已撤销` 状态标识。
  - **到期时间列**：
    - 未分配或已撤销：显示 `—`。
    - `expires_at` 为空：显示 `长期有效`。
    - 有到期时间：转换为站点业务时区展示（`Y-m-d H:i`），表头标明当前业务时区；已过期时显示 `已到期` 状态标识。
  - 同步更新移动端卡片 `data-label` 及空状态 `colspan`（5 → 7）。
- **验收标准**：
  - 覆盖未分配、有效长期、有效未到期、已到期、已撤销五种状态的列表展示，验证业务时区转换、搜索和分页保留。
  - SQLite 与 PostgreSQL 全量测试、Pint、Vite 构建及桌面/390px 表格布局检查通过。

---

### N11-4：成员套餐实时绑定重构（移除个人自定义）

- **依赖**：T01、T03、T05、T08、N11-3
- **范围**：套餐与成员分配的核心业务模型、全部读写入口、迁移清理、文档与测试
- **数据模型与迁移边界**：
  - 成员绑定关系以 `member_assignments.plan_id` 为唯一套餐来源；成员专属状态保留 `user_id`、`plan_id`、`upload_bytes`、`download_bytes`、`assigned_at`、`expires_at`、`revoked_at`、`next_reset_at`、`last_reset_period`。
  - 迁移清理不再使用的 `access_group_member_assignment` 关联表，以及 `member_assignments` 表上冗余的 `plan_name`、`quota_bytes`、`reset_mode` 列。
  - `member_assignment_operations` 历史审计表与旧记录保留不删；新写入的审计快照继续记录 `plan_id` 与操作当时的套餐核心字段（名称、额度、重置方式、访问组 ID），便于后续追溯。
  - **破坏性变更说明**：该迁移会移除旧的个人额度/重置方式/访问组覆盖数据，既有成员将统一按其当前绑定的 `plan_id` 生效。执行生产部署前须核对线上成员是否与各自绑定套餐一致，并按规程先完成数据库备份与隔离恢复检查。
- **单一事实来源与跨驱动查询改造**：
  - `MemberAssignment` 提供统一的实时读取助手（或通过 `plan` 关联读取）：有效套餐名、有效额度字节（`plan->quota_gib === null ? null : $plan->quota_gib * BYTES_PER_GIB`）、有效重置方式（`plan->reset_mode`）、有效访问组（`plan->accessGroups`）。
  - `NodeAccess::members()` 与 `NodeAccess::nodes()` 改为联表 `plans` 与 `access_group_plan`，不再查询 `access_group_member_assignment` 或 `member_assignments.quota_bytes`。
  - **PostgreSQL 整数溢出防护**：SQL 中将 `plans.quota_gib` 换算为字节时，必须确保 64 位整数运算（例如 PostgreSQL 使用 `CAST(plans.quota_gib AS BIGINT) * 1073741824`，防止 `INT4 * 1073741824` 在 `quota_gib >= 2` 时溢出），并在双驱动测试中专项验证。
  - 同步改造 `MemberUsageService`、`ResetCalendar`、`MemberAssignmentService`、`SubscriptionController`、`MemberSubscriptionController`、`TelegramUsageService`、`PrepareNodeRebuild`、`OperationHistory` 及相关 Blade 视图（`members/index`、`members/assignment`、`usage/show`、`help`）。
- **套餐修改实时联动**：
  - `PlanController::update()` 在事务内更新套餐；当套餐 `reset_mode` 变更时，同步重算所有绑定该套餐且未撤销成员的 `next_reset_at`（保留各成员当前用量与 `assigned_at` 锚点）。
  - 修改套餐名称、额度或访问组后，成员用量页、节点授权同步、订阅列表与 Telegram 日报即刻反映最新配置（例如调低套餐额度导致已用超额的成员立即停权，调高后立即恢复）。
  - 停用套餐（`plans.is_active = false`）仍禁止用于新分配或换套餐目标；已绑定该停用套餐的既有成员保留绑定与原有效期调整能力。
- **成员分配页交互简化**：
  - `resources/views/members/assignment.blade.php` 移除独立的「载入模板默认值并预览」GET 表单，以及个人自定义额度（`quota_unlimited`、`quota_gib`）、重置方式（`reset_mode`）和个人访问组（`access_group_ids`）表单项。
  - 改为单表单直接提交：选择套餐（下拉列出所有启用套餐及其额度、重置方式与访问组概要）+ 到期时间（业务时区，留空长期有效）+ 更换套餐时的流量处理选项（`继承当前计费周期流量记录` / `重置当前计费周期流量为 0`，仅切换为不同套餐时生效），提交即写入绑定。
  - 右侧继续保留当前绑定套餐详情（实时展示绑定套餐的名称、额度、重置方式、访问组、已用流量、下次重置日期与到期时间）、撤销当前分配和手动重置当前用量入口。
- **文档与测试更新**：
  - 同步更新 `docs/feature-selection.md`、`docs/modules/plans.md`、`docs/modules/member-assignments.md`、`docs/modules/access-group-bindings.md`、`docs/roadmap.md` 中过时的「快照不追溯」规则说明。
  - 更新既有分配/访问组/重置/同步/订阅测试，新增「修改套餐实时生效（额度/超额停权/访问组/重置方式重算）」与「大额度 GiB 在 SQLite/PostgreSQL 双驱动下不溢出」专项回归测试。
  - SQLite 与 PostgreSQL 全量测试、IDE Helper、Pint、Vite 构建及桌面/390px 页面验收通过。
