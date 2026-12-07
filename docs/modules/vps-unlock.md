# VPS 服务解锁与地区判断（N13）

日期：2026-12-03。管理员在「VPS 详情 → 服务解锁与地区判断」（`/vps/{vps}#unlock`）与「节点详情页」（`/nodes/{node}/edit`）查看该 VPS 直连出口对 14 项服务的地区归属与解锁判定及最后检测时间；成员在「我的订阅」（`/subscription`）的可用节点列表查看对应 VPS 的 5 项核心服务与最后检测时间。

## 范围与边界

- **执行载体**：复用自研 Go Agent `0.19.0`（`nanmonee-unlock-v1`）在本机直接发起 HTTPS 探测，不引入额外 Python 探针或系统依赖。旧版 Agent 不上报 `unlock_protocol`，握手与代理不受影响。
- **检测出口**：仅检测 VPS 本机直连出口（禁用系统代理，不含节点内置 WARP 分流）。显式区分 `tcp4` / `tcp6` 拨号，仅在主机存在公网 IPv6 出口时探测 IPv6，且自动跳过上游本身无 AAAA 记录的服务。
- **多节点防重**：同一 VPS 存在多个启用节点时，面板仅向「启用、近 180 秒有通信、支持 `nanmonee-unlock-v1`」中 `id` 最小的代表节点下发 `should_run: true`，其余同机节点跳过。
- **调度与冷却**：自动周期为每 6 小时；管理员在 VPS 详情页可点击「立即检测」（5 分钟防抖冷却，记 `vps_operations.action = unlock_check_requested` 审计），代表节点在下一次 60 秒轮询时异步执行并在后台上报，不阻塞流量计量与用户撤权。

## 服务清单与状态口径

| 分类 | 服务 | 关键判定 |
| --- | --- | --- |
| 基础与位置 | Google、YouTube | 地区归属与人机验证；识别为 `CN` 时高亮标注 `CN · 送中` |
| 社交平台 | Facebook、X (Twitter)、Instagram、TikTok、Reddit | Meta / X / TikTok 地区识别与机房封锁检测（Facebook 复用同栈 Meta 地区避免重复触发限流） |
| AI 服务 | OpenAI / ChatGPT、Claude Code、Google Gemini | 地区识别、地区不支持与封锁拦截判定 |
| 流媒体 | Netflix、Disney+、Amazon Prime Video、Spotify | Netflix 区分完整解锁与仅自制剧并提取重定向地区前缀；Disney+ / Spotify 检验公开注册/设备端点识别机房封锁；Prime Video 读取 `currentTerritory` |

状态枚举：`unlocked`（可用）、`restricted`（受限 / 仅自制剧 / 送中 / 人机验证）、`blocked`（不可用 / 地区不支持 / IP 被拦截）、`error`（超时或解析失败）。

## 数据、API 与权限隔离

- **数据库迁移**：`2026_12_03_000002_add_vps_unlock_data` 在 `vps` 表新增 `unlock_snapshot`、`unlock_checked_at`、`unlock_check_requested_at`，在 `nodes` 表新增 `unlock_protocol`。修改 VPS `public_address` 时自动清空解锁快照与时间戳。
- **节点 API**：
  - `POST /api/node/v1/handshake`：可选接收 `unlock_protocol: "nanmonee-unlock-v1"`，不修改握手响应结构（兼容旧版 Agent `decodeStrict`）。
  - `GET /api/node/v1/unlock`：复用 `AuthenticateNode`，按代表节点与到期条件返回任务清单或 `{"should_run": false}`。
  - `POST /api/node/v1/unlock`：严格校验公网出口 IP、白名单服务键、状态枚举、两位大写地区码、120 字说明上限及 `sampled_at` 时间窗；按 `unlock_checked_at < sampled_at` 条件更新防旧样本覆写。
- **用户隐私边界**：`/subscription` 经 `VpsUnlock::memberSummary()` 严格投影，仅输出 **Google、Facebook、TikTok、OpenAI、Google Gemini** 五项状态/地区与最后检测时间（按站点业务时区格式化），不输出出口 IP、VPS 名称、公网地址、上报节点名或其余 9 项服务。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `config/vps-unlock.php`、`app/Services/VpsUnlock.php` | 服务白名单、代表节点选举、任务生成、状态展示与成员隐私投影 |
| `app/NodeApi/UnlockController.php`、`app/NodeApi/HandshakeController.php` | 节点能力协商、任务拉取与上报校验 |
| `app/Http/Controllers/VpsUnlockController.php` | 管理员手动触发、冷却与审计 |
| `resources/views/vps/unlock.blade.php`、`resources/views/vps/show.blade.php`、`resources/views/nodes/form.blade.php`、`resources/views/subscriptions/show.blade.php` | 管理后台 VPS/节点详情展示与用户订阅页核心 5 项展示 |
| `tests/Feature/VpsUnlockTest.php` | 握手、代表节点、周期/手动刷新、严格校验、改址清理与成员隐私隔离测试 |
