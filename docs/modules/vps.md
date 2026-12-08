# VPS 管理（N1-1）

N2 在 VPS 详情新增 [网络体检](vps-network.md)：公网 ASN、风险、Tier 1 路径、公开测试点延迟与大陆三网实测。N13 在 VPS 详情、节点详情与成员订阅页新增 [服务解锁与地区判断](vps-unlock.md)。

## N1-4 最终验收与发布（2026-11-05）

VPS → 节点 → 安装附件 → 独立实例已在 panel-host/node-host 配套验收并发布。生产保留 VPS 1 与节点 31—34；同协议临时 35/36 的并发安装、控制秘密/端口/状态隔离、停止端口保留和幂等重装通过，随后清理。安装时使用 VPS 本地 `flock`，并排除其他配置保留的控制端口。

真实 HTTP 订阅在 VPS 改地址后同步更新继承节点，节点覆盖地址保持；两种客户端格式均通过，原地址已恢复。IPv6 scp 主机使用方括号，网络仍须按所选传输协议放行业务端口，脚本不管理防火墙。详见 N1-4 验收（本地记录）与[复审报告](../reports/n1-review.md)。


日期：2026-11-04。N1-1 已完成，VPS 成为节点的一级归属：先登记服务器，再在其下创建多个节点。本项只实现面板侧配置、归属、地址继承和审计，不执行 SSH、远程安装或主机探测。

## 大陆三网线路与标称带宽

在 VPS 新建或编辑页分别选择电信、联通、移动的线路。每家一个标签，适用去回程，支持跨运营商选择。可选直连、绕路、163、CN2、CN2 GIA、4837、9929、CMI 和 CMIN2。入站与出站按整机端口填写整数 Mbps，相同带宽合并显示。可清空单项，历史 VPS 默认留空。所有所属节点（含独立连接地址）在成员订阅页与 Telegram 展示最新的 VPS 配置，节点端与客户端的带宽设置独立。

## 数据与关系

- `vps`：`name`、`public_address`（唯一，ASCII 域名/IPv4/不含方括号的 IPv6）、`notes`、`is_active`（布尔，默认启用）、时间戳。一个 VPS 可有多个节点。
- `vps_operations`：`vps_id`、`actor_id`、`action`（`created` / `updated` / `enabled` / `disabled` / `deleted` 等）、`values_before` / `values_after` 脱敏快照、UTC 时间。
- `nodes.vps_id` 非空，`ON DELETE RESTRICT`：有节点的 VPS 不能硬删除；面板不提供硬删除入口，改由停用保留历史记录。
- **VPS 启停（2026-12-04）**：通过 `PATCH /vps/{vps}/status` 启停。停用 VPS 时在同一事务内停用其下全部已启用节点并分别写入 `vps_operations`（`disabled`）与各受影响节点的 `node_operations`（`disabled`），成员订阅与节点 API 立即生效排除，定时网络刷新与升级器轮询跳过已停用 VPS；停用态下禁止新建节点、启用节点或提交升级。重新启用 VPS 仅恢复 VPS 本身，不自动恢复其下节点，需按需手动启用。`/vps` 列表默认筛选已启用，支持切换「已停用 / 全部状态」。
- `nodes.connect_address` 可空：为空时继承 `vps.public_address`，填写后为该节点独立覆盖；订阅与部署配置始终使用 `Node::connectionAddress()`。
- 修改 VPS 公网地址会在保存前提示受影响节点数，并写入 `vps_operations`；继承地址的订阅随 VPS 变化，覆盖地址不受影响。

## 页面与权限

- `/vps` 列表、`/vps/create`、`/vps/{vps}` 详情、`/vps/{vps}/edit`；详情页展示服务器信息、继承地址节点数和所属节点表格，并提供「＋ 新建节点」。
- 节点入口为 `GET /vps/{vps}/nodes/create` 与 `POST /vps/{vps}/nodes`；`/nodes` 保留为全部节点列表，可按 `vps_id` 筛选。
- 管理导航顺序为「VPS 管理」→「全部节点」。
- 仅管理员可访问；沿用停用账号、首次改密、会话版本和 CSRF 校验。`VpsPolicy` 与 `NodePolicy` 分开授权。

## 迁移与重建

- `2026_11_04_100001_create_vps_and_operations`：创建 `vps` / `vps_operations`，并检查旧节点子系统是否为空、当前分配计数是否为零。
- `2026_11_04_100002_restructure_nodes_for_vps`：SQLite 走重建表 + 外键/完整性检查，PostgreSQL 走 `ALTER TABLE`；新增 `vps_id`、`protocol`、`connect_address` 和生成列 `transport`，删除 `profile` / `server_address`。
- 普通 migration 在 `nodes` 或子表有数据、或任一分配计数非零时整体拒绝，不做隐式清理。维护窗口先执行 `php artisan nodes:prepare-rebuild --apply --actor=<admin-id>`：
  - 只读模式打印各表行数、非零分配计数/字节、节点 ID 高水位；
  - `--apply` 在一个事务内为每个非零分配写 `usage_reset` 审计并只清除 `upload_bytes` / `download_bytes`，不调用会推进周期的 `MemberAssignmentService::resetUsage()`；
  - 按子表优先顺序清空节点子系统，保留账号、套餐、访问组、凭证、订阅令牌、公告、Telegram 数据与分配锚点；节点 ID 序列不重置。
- 迁移后 `nodes.protocol` 只允许 `vless` / `hysteria2` / `anytls` / `tuic`；`transport` 由协议生成（VLESS/AnyTLS→`tcp`，Hysteria2/TUIC→`udp`）；同一 VPS 内 `(vps_id, transport, port)` 唯一，TCP 与 UDP 可同号。

## 部署说明与安装脚本（N1-2）

- 节点页「部署说明」展示实例 ID、`nanmonee-node@<id>.service`、配置 `/etc/nanmonee-node/nodes/<id>.json`、状态目录 `/var/lib/nanmonee-node/<id>` 和安装前提。
- `GET /nodes/{node}/install.sh` 返回 `node-<id>-install.sh`：脚本检查共享二进制、创建用户/目录、首次生成控制秘密和 39480–39579 的空闲回环端口，重复执行复用；写 0400 配置、安装模板单元、只重启该实例。
- 脚本不下载二进制、不接收 SSH 凭据，控制秘密不进入面板数据库；低端口由 systemd `CAP_NET_BIND_SERVICE` 支持。
- 模板与运维：systemd 模板由本仓库 `resources/deploy/nanmonee-node@.service` 维护；部署、排障与卸载说明见节点仓库 `arukas/nanmonee-node` 的 `node/deploy/README.md`（迁移前的副本见历史提交（历史记录））。

## 系统信息上报与 Agent 升级（2026-11-16）

节点每 60 秒上报一次主机信息到 `POST /api/node/v1/system`（协议 `nanmonee-sysinfo-v1`，需 `0.11.0` 及以后版本的 agent）：系统/内核/架构/虚拟化、CPU 型号/核心数/频率、内存与 Swap 总量、CPU 使用率与三档负载、各挂载点磁盘用量、agent 进程 RSS/线程数。使用率是两次采样的区间速率，首次采样回落到开机以来均值。面板按 `node_id` 只保留最新样本，`sampled_at` 早于已存样本的上报返回 `accepted:false`（`stale_sample`），不覆盖新数据；`/api/node/v1/system` 的响应不可缓存。

升级由 VPS 上的 root 定时器执行，面板只登记意图：

- 「版本登记」`/releases` 记录版本号、`https` 下载目录与三个产物的 SHA-256，停用后不能再被选为目标。下载目录留空时按版本号推出 GitHub 发布的目录 `https://github.com/arukas/nanmonee-node/releases/download/node-v<version>`（`config/node-release.php`，可用 `NODE_RELEASE_GITHUB_OWNER`/`NODE_RELEASE_GITHUB_REPOSITORY`/`NODE_RELEASE_GITHUB_TAG_PREFIX` 覆盖）；只有产物放在别处时才需要手工填写。
- 管理员可点击「从 GitHub 同步」，从 `https://github.com/arukas/nanmonee-node/releases` 对应的 REST API 分页读取全部正式及预发布版本，忽略草稿，并从每个缺失版本的固定下载目录读取 `SHA256SUMS`。只有 Tag 符合现有版本格式、三个二进制与 `SHA256SUMS` 资产齐全且三个摘要均有效时才登记；摘要从发布文件提取，不下载大型二进制重算。已存在版本（包括停用版本与自定义镜像）不更新、不重新启用，重复同步幂等。单个版本资产或摘要异常会列出原因，Release 列表请求失败则不写入。同步有 60 秒冷却，只登记版本，不指定 VPS 目标或触发升级。
- VPS 详情「Agent 版本与升级」显示每个节点的上报状态、运行版本与目标版本；提交升级会写入 `node_release_id`、`upgrade_request_id`、请求人，并记 `upgrade_requested` 审计；结果回来前可撤销（记 `upgrade_cancelled`）。
- 下载升级器安装脚本会轮换该 VPS 的升级令牌，数据库只存 SHA-256（`updater_token_hash`，已在模型隐藏）；脚本写入 0400 的 `/etc/nanmonee-node/updater.json` 并启用 `nanmonee-node-updater.timer`。同一 VPS 只跑一份共享二进制，因此目标是按 VPS 设定的。
- 升级令牌与节点 API key 完全分离：`POST /api/vps/updater/v1/check` 只接受 `X-Nanmonee-Vps-Id` + 该令牌，节点密钥在这里无效，被拿下的节点无法触发二进制替换。

隔离验收（panel-host，2026-11-16）发现并已修复两处面板/升级器衔接问题：升级表单以字符串提交版本 ID，而 `integer:strict` 只接受 int，真实浏览器提交会一直 422（现在先规范化再严格校验，并有字符串 ID 的回归测试）；升级器单元 `UMask=0077` 会把发布目录与产物压成 0700，非 root 的节点单元随即 exec 失败，现在写入后显式 `chmod 0755` 并在测试里复现 umask。健康检查也用 `systemctl is-active` 的完整输出，失败时面板能看到 `(failed)`/`(activating)` 之类的状态。

安全边界：agent 永不提权；升级器只能重启 `nanmonee-node@<数字>.service`，产物校验 SHA-256 与 ELF 类型/架构后才 `rename` 进 `releases/<version>/`，切换 `current` 失败或重启后健康检查失败即回滚到上一版本并回报 `failed`；面板没有可执行请求时一律回 `noop`。

### 审计动作列宽（2026-11-17）

`upgrade_requested` 与 `upgrade_cancelled` 都是 17 字符，而 `vps_operations.action` 只有 `varchar(16)`。SQLite 忽略声明长度，所以升级的 17 项测试全绿；PostgreSQL 直接以 `value too long for type character varying(16)` 拒绝写入，而审计行与升级请求在同一个事务里，所以线上每次「提交升级」都整体回滚成 500，`node_release_id` 与 `upgrade_request_id` 一个都没落库。

迁移 `2026_11_17_000001_widen_operation_action_columns` 把七张审计表的 `action` 统一放宽到 32（`telegram_setting_operations` 原为 24），`down()` 在发现超长历史记录时拒绝回退以免截断审计。`tests/Feature/OperationActionWidthTest.php` 按文件名顺序重放迁移的 `up()` 再核对每张表的最终宽度，并检查 `OperationHistory::ACTIONS` 里最长的动作不超过该宽度——本地 SQLite 看不到声明长度，这项检查只能从迁移源码读。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `app/Models/Vps.php`、`VpsOperation.php` | VPS 模型、节点/审计关系 |
| `app/Http/Controllers/VpsController.php` | 列表、详情、创建、编辑、影响提示与审计 |
| `app/Http/Requests/SaveVpsRequest.php` | 名称、公网地址、备注校验与规范化 |
| `app/Policies/VpsPolicy.php` | 管理员授权 |
| `routes/web.php`、`resources/views/vps/` | VPS 页面与节点创建入口 |
| `app/Console/Commands/PrepareNodeRebuild.php` | 只读盘点与显式重建清理 |
| `database/migrations/2026_11_04_100001_*`、`2026_11_04_100002_*` | 两份 N1 迁移 |
| `app/Services/NodeInstallScript.php`、`resources/views/nodes/deploy.blade.php` | 按节点 ID 的安装脚本与部署说明 |
| `tests/Feature/VpsManagementTest.php`、`NodeRebuildCommandTest.php`、`NodeDeploymentTest.php` | 业务、审计、约束、重建命令与部署脚本 |
| `app/NodeApi/SystemStatusController.php`、`app/Models/NodeSystemStatus.php` | 系统信息上报与最新样本 |
| `app/NodeApi/UpdaterController.php`、`app/NodeApi/AuthenticateVpsUpdater.php` | 升级器轮询、令牌鉴权与请求/结果状态机 |
| `app/Http/Controllers/VpsUpgradeController.php`、`app/Services/GitHubReleaseSync.php`、`app/Services/VpsUpdaterInstallScript.php`、`app/Models/NodeRelease.php`、`config/node-release.php` | 版本登记与 GitHub 同步、升级请求、安装脚本与令牌轮换 |
| `resources/deploy/nanmonee-node-updater.{service,timer}`、`resources/deploy/vps-updater-install.sh` | 升级器 systemd 单元与安装脚本 |
| `tests/Feature/SystemStatusApiTest.php`、`UpdaterApiTest.php`、`VpsUpgradeTest.php`、`tests/Node/test_updater_install_script.py` | 上报、升级器协议、面板操作与脚本 |

## 验收结果

- 全量 PHPUnit 796 项 / 6763 断言、Pint 212 文件通过。
- 本地 SQLite 增量迁移成功；独立 SQLite 内存库与 PostgreSQL 18 均完成两份迁移，生成列、CHECK、唯一索引和外键行为一致；N1 管理/约束测试在两种驱动均通过。
- `nodes:prepare-rebuild` 在 SQLite 与 PostgreSQL 的旧 schema 上完成只读盘点、`--apply` 清零与审计、幂等复跑、迁移守卫；节点 ID 高水位保留。
- 管理员真实页面（本地 `https://nanmonee.test`）在 1280×900 与 390×844 检查 VPS 列表、详情、节点创建页和部署说明页；截图见 `docs/screenshots/n1-*.png`。表格在窄屏使用自身横向滚动区域，页面无横向溢出。
- N1-2 在 node-host 用临时节点 29/30 验收：非 root 监听 444/445、控制入口 39480/39481、独立状态目录、重复安装只重启目标、SIGKILL 自动拉起并保留 spool；临时实例和生产临时节点已清理，原四单元 active。
- **限制**：N1-1/N1-2 未发布生产、未清理真实旧节点数据、未重建任何服务器实例；这些属于 N1-4。VPS 地址修改的订阅同步只做自动化验证；N1-2 未生成真实成员流量，待发批次只验证 spool/index。
