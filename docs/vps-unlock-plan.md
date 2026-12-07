# N13「VPS 服务解锁与地区判断」开发计划

更新日期：2026-12-03。

本计划收录 2026-12-03 确认的 VPS 服务解锁与地区归属判断功能，按 `docs/roadmap.md` 规则拆分为 `N13-1` 至 `N13-3` 三个叶子子任务，默认每次推进并验收一项，不跨项合并执行。

## 已确认的设计边界

1. **执行载体**：复用自研 Go Agent（`arukas/nanmonee-node`）在目标 VPS 本机执行探测并经 `/api/node/v1` 上报，不新增独立 Python 探针；旧版 Agent 不受影响，仍可正常握手与运行。
2. **检测出口范围**：首版仅检测 **VPS 本机直连出口**（不测 WARP 分流出口）；显式区分 `tcp4` / `tcp6` 拨号，存在公网 IPv6 时自动一并探测，无公网 IPv6 时仅记录 IPv4，避免双栈 Happy Eyeballs 导致结果抖动。
3. **同机多节点防重**：一台 VPS 下存在多个节点时，由面板在任务拉取阶段按 `vps_id` 选出**单个在线代表节点**执行（同 VPS 下启用、近 180 秒有通信、且声明支持 `nanmonee-unlock-v1` 的最小 `node_id`），其余节点跳过，结果归属该 VPS 共用。
4. **检测时间记录**：完整记录并展示最近一次检测时间（`unlock_checked_at`），管理后台与用户订阅页均清晰展示最后检测时间；按站点业务时区（`SiteResetSetting`）或明确标注时区呈现。
5. **首批检测服务（14 项）**：
   - **基础与位置**：Google（搜索/地区与送中/人机验证）、YouTube（地区与送中/Premium）
   - **社交平台**：Facebook、X (Twitter)、Instagram、TikTok、Reddit
   - **AI 服务**：OpenAI / ChatGPT、Claude、Google Gemini
   - **流媒体**：Netflix、Disney+、Amazon Prime Video、Spotify
6. **展示位置与隐私边界**：
   - **管理后台 · VPS 详情页（`/vps/{vps}#unlock`）**：主管理面板，展示全部 14 项服务解锁与地区、出口 IPv4/IPv6、上报节点、最后检测时间、过期提示与「立即检测」操作（含 5 分钟防抖冷却）。
   - **管理后台 · 节点详情页（`/nodes/{node}/edit`）**：展示该节点所属 VPS 的完整解锁结果与最后检测时间，并提供跳转至所属 VPS 详情页 `#unlock` 发起检测的快捷入口。
   - **用户可见 · 我的订阅页（`/subscription`）**：在「可用节点」列表中新增「服务解锁」列，为每个节点展示其所属 VPS 的 **5 项核心服务**：**Google、Facebook、TikTok、OpenAI、Google Gemini** 及最后检测时间。用户页严格隔离管理员信息，**不输出**出口 IP、VPS 名称、VPS 公网地址、上报节点名或其余 9 项服务。

---

## 统一数据结构与状态口径

### 1. 服务状态枚举

每项服务按协议栈（`ipv4` / `ipv6`）上报统一对象 `{ status, region, detail }`：

| `status` | 含义 | 典型场景 |
| --- | --- | --- |
| `unlocked` | 正常可用 / 完整解锁 | Google `US`、Facebook `US`、Netflix 完整解锁 `JP`、OpenAI `US` |
| `restricted` | 部分可用或地区异常 | Google / YouTube 判为 `CN`（高亮标注 `CN · 送中`）、触发 `/sorry` 人机验证、Netflix 仅自制剧 |
| `blocked` | 不可用 / 地区不支持 / IP 被拦截 | OpenAI 403 / 地区不支持、TikTok 封锁、Reddit 403、Disney+ 不可用 |
| `error` | 检测失败 | 网络超时、DNS 解析失败、上游页面改版无法解析 |

- `region`：ISO 3166-1 alpha-2 两位大写国家/地区码（如 `US`、`JP`、`SG`、`HK`、`TW`、`CN`）或 `null`。
- `detail`：可选简短说明（上限 120 字符，如「仅自制剧」「触发人机验证」），不记录原始 HTML 或敏感响应头。

### 2. 数据库存储（`vps` 表增量迁移）

沿用 N2 `network_snapshot` / `network_measurement` 的简洁存储模式，在 `vps` 表新增三个可空字段（SQLite 与 PostgreSQL 行为一致）：

- `unlock_snapshot`（`json` / nullable）：保存最新一份结构化快照：
  - `schema_version`: `1`
  - `reported_by_node_id`: `int`
  - `agent_version`: `string`
  - `egress_ipv4`: `string|null`
  - `egress_ipv6`: `string|null`
  - `services`: `{ "<service_key>": { "ipv4": { "status": "...", "region": "...", "detail": "..." }, "ipv6": ... } }`
- `unlock_checked_at`（`timestamp` / nullable）：最新样本采样时间（UTC 存储），用于防旧样本覆盖与过期提示。
- `unlock_check_requested_at`（`timestamp` / nullable）：管理员最近一次点击「立即检测」的时间。
- 当 `VpsController::update()` 修改 `public_address` 时，清空以上三个字段；同时写入 `vps_operations` 审计动作（如 `unlock_check_requested`，22 字符，满足现有 32 字符列宽约束）。

### 3. 节点 API 增量契约（`/api/node/v1`）

- **握手能力声明（`POST /api/node/v1/handshake`）**：
  - 新版 Agent 上报 `unlock_protocol: "nanmonee-unlock-v1"`（类似 `nanmonee-sysinfo-v1`），面板记录该节点支持状态（或从握手/最新系统状态/能力字段判定）；旧版 Agent 不带此字段仍正常握手。
- **拉取检测任务（`GET /api/node/v1/unlock`）**：
  - 复用 `AuthenticateNode` 与节点可信身份限流，响应头 `Cache-Control: no-store, private`。
  - 面板按 `vps_id` 选出代表节点（启用、近 180 秒通信正常、支持 `nanmonee-unlock-v1` 的最小 `node_id`）。
  - 非代表节点，或距离上次 `unlock_checked_at` 未满自动周期（默认 6 小时）且不存在晚于 `unlock_checked_at` 的 `unlock_check_requested_at` 时，返回 `{"should_run": false}`。
  - 需要执行时返回：
    ```json
    {
      "should_run": true,
      "task_id": "2026-12-03T07:30:00Z",
      "services": ["google", "youtube", "facebook", "x", "instagram", "tiktok", "reddit", "openai", "claude", "gemini", "netflix", "disney_plus", "prime_video", "spotify"],
      "families": ["ipv4", "ipv6"],
      "timeout_ms": 8000
    }
    ```
- **上报检测结果（`POST /api/node/v1/unlock`）**：
  - 复用 `AuthenticateNode` 与节点限流；限制请求体上限（如 16 KB）。
  - 严格校验 `sampled_at` 时间窗（防重放与未来时间）、出口 IP 合法性（公网 IPv4 / IPv6）、白名单服务键、白名单状态枚举、两位大写地区码格式与 `detail` 长度。
  - 条件更新：`WHERE id = ? AND (unlock_checked_at IS NULL OR unlock_checked_at < ?)`，防止迟到样本覆盖更新样本；不修改 `vps.updated_at`。

---

## 任务拆分与详细设计

### N13-1：面板端数据模型、API 契约与管理/订阅界面

- **依赖**：N1、N2、N3、T19
- **范围**：仅面板仓库（`nanmonee`），不修改 Go Agent 二进制
- **配置与数据层**：
  - 新增 `config/vps-unlock.php`：定义 14 项服务白名单、分组、中文标签、成员订阅页展示的 5 项子集（`google`、`facebook`、`tiktok`、`openai`、`gemini`）、自动检测周期（6 小时）、手动冷却（5 分钟）与过期阈值（12 小时）。
  - 新增迁移为 `vps` 表增加 `unlock_snapshot`、`unlock_checked_at`、`unlock_check_requested_at`，以及记录节点能力所需字段（如 `nodes.unlock_protocol` 可空字符串，便于精确选举支持该能力的代表节点）。
  - 更新 `App\Models\Vps`、`App\Models\Node` casts 与关联，运行迁移与 `composer ide-helper`。
  - `VpsController::update()` 修改 `public_address` 时清空解锁字段。
- **节点 API 与手动触发**：
  - `HandshakeController` 增量接收并保存可选 `unlock_protocol`（仅接受 `nanmonee-unlock-v1` 或省略，未知协议明确拒绝）。
  - 新增 `App\NodeApi\UnlockController`（`task` / `report`）及路由 `GET/POST /api/node/v1/unlock`，实现代表节点选举、定时/手动触发判定、严格白名单校验与条件防覆盖写入。
  - 新增 `App\Http\Controllers\VpsUnlockController::refresh()`（仅管理员 `VpsPolicy` 授权，5 分钟防抖冷却，写 `unlock_check_requested_at` 与 `vps_operations` 审计）。
- **界面展示**：
  - 抽离共享展示组件/局部视图（管理后台完整 14 项视图 + 用户端 5 项精简徽章组件）。
  - **VPS 详情页**（`resources/views/vps/show.blade.php`）：在「网络体检」下方接入 `resources/views/vps/unlock.blade.php`（`#unlock`），展示完整 14 项、出口 IP、上报节点、最后检测时间、待执行状态与「立即检测」按钮。
  - **节点详情页**（`resources/views/nodes/form.blade.php`）：在已存在节点的详情视图中展示所属 VPS 的解锁结果与最后检测时间，附带跳转至所属 VPS `#unlock` 的快捷链接。
  - **用户订阅页**（`resources/views/subscriptions/show.blade.php` 与 `MemberSubscriptionController::show()`）：预加载 `vps` 与站点业务时区，在「可用节点」表新增「服务解锁」列，仅展示 `Google`、`Facebook`、`TikTok`、`OpenAI`、`Google Gemini` 五项及最后检测时间；未检测时显示「暂无检测记录」；同步移动端 `data-label` 与窄屏布局。
- **验收标准**：
  - 覆盖握手能力协商（新/旧/非法协议）、代表节点选举与同 VPS 多节点防重、定时到期与手动触发、防旧样本覆盖、非法 payload/超限拦截、改地址清空快照、手动刷新冷却与审计、管理员与普通成员权限隔离。
  - 覆盖成员订阅页仅渲染 5 项服务与最后检测时间、不泄露出口 IP/VPS 名称/公网地址/其余 9 项服务。
  - SQLite 与 PostgreSQL 18 双驱动全量测试、`composer ide-helper`、`composer format:check`、Vite 构建及 1280×900 / 390×844 页面布局检查通过。

---

### N13-2：Go Agent 解锁检测模块与可复现构建

- **依赖**：N13-1 确定的 API 契约
- **范围**：节点仓库（`arukas/nanmonee-node`）
- **核心模块**：
  - 新增 `node/internal/unlock` 包：
    - 统一 HTTP 客户端：禁用系统代理（`Proxy: nil`）、显式按 `tcp4` / `tcp6` 拨号、关闭不必要长连接、限制单次响应体读取上限（防大页 OOM）、每项独立超时（默认 8 秒）与总并发上限（如 4）。
    - 出口 IP 探查（IPv4 与 IPv6 分别检测，无 IPv6 连通性时优雅跳过 `ipv6`）。
    - 逐项实现 14 项服务的公开端点检测与解析逻辑，实现前在目标网络环境实测校准每项响应特征，避免误判。
  - `node/internal/panel`：
    - 握手报文追加 `unlock_protocol: "nanmonee-unlock-v1"`。
    - 新增 `UnlockTask(ctx)`（`GET /api/node/v1/unlock`）与 `ReportUnlock(ctx, report)`（`POST /api/node/v1/unlock`）。
  - `node/internal/worker`：
    - 在现有 pull 周期内顺带查询 `UnlockTask`；收到 `should_run: true` 且当前无在途任务（并避免重复执行同一 `task_id`）时，启动独立后台 goroutine 执行探测并上报。
    - 任何探测异常仅记日志，绝不阻塞或干扰配置同步、用户撤权与流量上报。
  - 升级 Agent 版本号（如 `0.19.0`），更新构建清单并生成可复现产物与 `SHA256SUMS`。
- **验收标准**：
  - 为全部 14 项服务编写基于本地 `httptest.Server` fixture 的单元测试（覆盖正常解锁、送中/受限、封锁、超时/非预期响应、无 IPv6 跳过）。
  - `worker` 单飞行防重入、相同 `task_id` 去重、失败不影响流量上报的并发测试。
  - `gofmt`、`go vet`、`go test -race ./...`、内核回归脚本及可复现构建校验全部通过。

---

### N13-3：端到端联调、Agent 发布与实机验收

- **依赖**：N13-1、N13-2
- **范围**：面板发布、节点升级与真实 VPS 验收
- **验收项**：
  - 面板发布后，在「版本登记」登记新版 Agent 并经 `nanmonee-node-updater` 推送到目标 VPS。
  - 实机核对同 VPS 多节点仅由代表节点执行 1 次检测，14 项服务的实测结果与手工 `curl` 复核一致（重点核对 Google / YouTube 地区与送中、Facebook、X、Instagram、TikTok、OpenAI、Gemini、Netflix、Prime Video）。
  - 验证管理后台 VPS 详情页手动「立即检测」能在约 1 分钟内完成并更新最后检测时间、5 分钟冷却生效、节点详情页同步展示。
  - 验证普通成员登录 `/subscription` 后正确看到 5 项核心解锁与最后检测时间，页面源码不含出口 IP 或 VPS 内部信息，桌面与 390px 移动端无横向溢出。
  - 整理交接记录并更新模块文档（`docs/modules/vps-unlock.md`、`docs/modules/go-node.md`、`docs/roadmap.md`）。
