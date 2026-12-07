# N1-0：VPS 与节点数据、数据库迁移设计

日期：2026-11-04。N1 大任务为「VPS 管理与节点层级重构」，本文件是 0 号子任务的设计交付；总方案见 [VPS 重构计划](vps-management-plan.md)，状态见 [roadmap](roadmap.md#第十阶段n1vps-管理与节点层级重构)。

本文件确定表结构、关系、索引、数据重置、迁移顺序、调用方修改和验收要求。**这是迁移设计；Laravel migration、模型和重建命令的代码在 N1-1 实现，本轮不执行迁移或清库。** 生产实际重建与发布属于 N1-4。

## 1. 数据模型与边界

```mermaid
erDiagram
    VPS ||--o{ NODES : contains
    VPS ||--o{ VPS_OPERATIONS : records
    USERS ||--o{ VPS_OPERATIONS : performs
    NODES ||--o{ NODE_OPERATIONS : records
    NODES ||--o{ ACCESS_GROUP_NODE : grants
    ACCESS_GROUPS ||--o{ ACCESS_GROUP_NODE : includes
    NODES ||--o{ NODE_TRAFFIC_BATCHES : reports
    NODES ||--o{ TRAFFIC_DAILY_USAGES : accounts
    NODES ||--o{ NODE_TRAFFIC_GRANTS : authorizes
```

- 一台 VPS 有零到多个节点；节点必须且只能属于一台 VPS，不允许无归属或多归属。
- 一台 VPS 可以有多个相同协议的节点，名称和端口由管理员分别配置。
- 节点独立持有 API 密钥、Reality 参数、授权名单、队列和账本。VPS 不持有共享节点密钥，不复制成员额度。
- 首版保持每个节点独立进程，运行实例以节点 ID 标识。节点的所属 VPS 与协议创建后不可修改；更换机器或协议时新建节点。
- 数据库保留正常运行产生的审计与流量记录，不通过运行时兼容旧节点数据实现重构。

## 2. 新增 `vps` 表

模型使用 `App\Models\Vps`，显式指定表名 `vps`，不依赖缩写的英文复数推导。

| 字段 | 数据库类型 | 空值 / 默认 | 用途与限制 |
| --- | --- | --- | --- |
| `id` | Laravel `id()` | 主键、自增 | VPS 稳定标识 |
| `name` | `varchar(100)` | 非空、无默认 | 显示名称，不要求唯一；表单拒绝空白名称 |
| `public_address` | `varchar(253)` | 非空、无默认 | 公网 IP 或 ASCII 域名；规范化后唯一 |
| `notes` | `varchar(1000)` | 可空 | 仅管理员可见的备注；空字符串归一为 NULL |
| `created_at`、`updated_at` | Laravel `timestamps()` | 由模型维护 | 应用统一 UTC |

索引：主键 `id`、唯一索引 `vps_public_address_unique`。列表默认按 `id` 倒序，不增加没有查询用途的索引。

地址规则：IP 使用规范文本格式，域名转小写；不含协议、端口、路径、用户信息或尾随点。输入在服务端校验并规范化，不执行 DNS 解析、探测或按 DNS 结果自动合并服务器。节点使用另一连接域名时填节点覆盖值，不重复创建同地址 VPS。

模型关系：`Vps::nodes(): HasMany`、`Vps::operations(): HasMany`；VPS 只允许管理端访问，不直接加入成员订阅响应。

## 3. 重构 `nodes` 表

`nodes.id` 和所有节点外键继续使用现有类型。删除旧 `profile` 和必填 `server_address`，不保留同名访问器、双字段兜底或旧值转换。

| 字段 | 数据库类型 | 空值 / 默认 | 用途与限制 |
| --- | --- | --- | --- |
| `id` | Laravel `id()` | 主键、自增 | 实例、队列、审计和流量的共同身份；不复用旧 ID |
| `vps_id` | `foreignId()` → `vps.id` | 非空、无默认 | `RESTRICT ON DELETE`；没有「默认 VPS」 |
| `name` | `varchar(100)` | 非空、无默认 | 节点显示名；订阅继续按节点 ID 区分同名节点 |
| `protocol` | `varchar(16)` | 非空、无默认 | 仅 `vless`、`hysteria2`、`anytls`、`tuic` |
| `transport` | `varchar(3)` 存储生成列 | 由 `protocol` 生成 | VLESS / AnyTLS 为 `tcp`，Hysteria2 / TUIC 为 `udp`；不可写入 |
| `port` | `integer` | 非空、无默认 | 1–65535；同时作为本期监听与成员连接端口 |
| `connect_address` | `varchar(253)` | 可空 | 节点连接地址覆盖；NULL 表示继承 VPS 公网地址 |
| `server_name` | `varchar(253)` | 非空、无默认 | SNI，有效域名；独立于 VPS 地址 |
| `handshake_address` | `varchar(253)` | 可空 | VLESS 必填：Reality 握手目标域名或 IPv4 |
| `handshake_port` | `integer` | 可空 | VLESS 必填：1–65535 |
| `reality_private_key` | `text` | 可空 | VLESS 创建时生成，加密存储；不进页面或审计 |
| `reality_public_key` | `varchar(43)` | 可空 | VLESS 公钥 |
| `reality_short_id` | `text` | 可空 | VLESS 创建时生成，加密存储；仅受控配置/订阅出口使用 |
| `tls_certificate_path` | `varchar(1024)` | 可空 | 其余三种协议必填；节点机证书绝对路径 |
| `tls_private_key_path` | `varchar(1024)` | 可空 | 其余三种协议必填；节点机私钥绝对路径，不存文件内容 |
| `sort_order` | `integer` | 非空、默认 0 | 0–2147483647；全局和 VPS 内都按该值、ID 排序 |
| `is_active` | `boolean` | 非空、默认 false | 新节点默认停用；不作为端口唯一约束的过滤条件 |
| `api_key` | `text` | 非空、无默认 | 创建时生成的独立面板密钥，加密存储 |
| `api_key_hash` | `char(64)` | 非空、无默认 | 用于查找和校验，唯一；与密钥同事务生成/轮换 |
| `api_key_version` | `integer` | 非空、默认 1 | 1–2147483647；本次删除无密钥旧节点状态 |
| `api_key_rotated_at` | `timestamp` | 非空、无默认 | 最近生成/轮换时间 |
| `last_seen_at` | `timestamp` | 可空 | 最近成功通信时间，由服务端维护 |
| `created_at`、`updated_at` | Laravel `timestamps()` | 由模型维护 | 应用统一 UTC |

### 3.1 数据库约束和索引

生成列表达式固定为：

```sql
CASE WHEN protocol IN ('vless', 'anytls') THEN 'tcp' ELSE 'udp' END
```

配合以下 CHECK 和唯一索引，未知协议不能通过 ELSE 分支进入数据库：

| 名称 | 内容 |
| --- | --- |
| `nodes_protocol_check` | `protocol IN ('vless', 'hysteria2', 'anytls', 'tuic')` |
| `nodes_port_check` | `port BETWEEN 1 AND 65535` |
| `nodes_handshake_port_check` | `handshake_port IS NULL OR handshake_port BETWEEN 1 AND 65535` |
| `nodes_sort_order_check` | `sort_order BETWEEN 0 AND 2147483647` |
| `nodes_api_key_version_check` | `api_key_version BETWEEN 1 AND 2147483647` |
| `nodes_protocol_fields_check` | VLESS 的五个 Reality 字段均非 NULL、两个证书字段均为 NULL；其他三协议恰好相反 |
| `nodes_vps_transport_port_unique` | 唯一 `(vps_id, transport, port)` |
| `nodes_api_key_hash_unique` | 唯一 `api_key_hash` |
| `nodes_vps_sort_order_id_index` | `(vps_id, sort_order, id)`，用于 VPS 详情节点列表 |
| `nodes_sort_order_id_index` | `(sort_order, id)`，保留全局列表排序 |

五个 Reality 字段指 `handshake_address`、`handshake_port`、`reality_private_key`、`reality_public_key`、`reality_short_id`。CHECK 必须显式使用 `IS NULL` / `IS NOT NULL`，避免 SQL 的 NULL 三值逻辑放过缺失参数。私钥、域名、路径的内容合法性仍在 Form Request、生成逻辑和 Go 配置边界校验。

`nodes_protocol_fields_check` 的完整表达式为：

```sql
(
    protocol = 'vless'
    AND handshake_address IS NOT NULL AND handshake_port IS NOT NULL
    AND reality_private_key IS NOT NULL AND reality_public_key IS NOT NULL
    AND reality_short_id IS NOT NULL
    AND tls_certificate_path IS NULL AND tls_private_key_path IS NULL
) OR (
    protocol IN ('hysteria2', 'anytls', 'tuic')
    AND handshake_address IS NULL AND handshake_port IS NULL
    AND reality_private_key IS NULL AND reality_public_key IS NULL
    AND reality_short_id IS NULL
    AND tls_certificate_path IS NOT NULL AND tls_private_key_path IS NOT NULL
)
```

VLESS / AnyTLS 的 UDP 业务经协议承载，不额外占用 UDP 监听端口；Hysteria2 / TUIC 的 TCP 业务经 QUIC 承载，不额外占用 TCP 监听端口。同一 VPS 的同号 TCP / UDP 可以并存，停用节点仍保留端口。

端口和排序不用数据库 `unsignedSmallInteger` 表示跨驱动范围：PostgreSQL 的整数范围与 SQLite 类型行为不同，统一使用 `integer` + 显式 CHECK。`transport` 使用 `storedAs` 生成，不在 PHP 维护另一份可变的网络类型。当前仓库 Laravel 的 SQLite / PostgreSQL grammar 均提供该生成列能力；实际迁移仍须双库验收。

非 root 部署需与端口范围配套：N1-2 的 systemd 只授予监听低端口所需的 `CAP_NET_BIND_SERVICE`，其余能力继续收紧；本机控制入口保持独立回环高端口，不开放公网管理接口。实际端口已被其他服务占用时启动明确失败。

### 3.2 有效连接地址和查询

业务统一使用 `Node::connectionAddress()` 返回 `connect_address ?? vps.public_address`；空覆盖值保存为 NULL，不在各个订阅渲染器复制继承逻辑。`server_name` 不参与地址继承。

`Node::vps(): BelongsTo` 是必需关系；订阅查询、成员节点页、全部节点列表和 VPS 详情按需预载 `vps`，避免按节点逐条查询。改变 VPS 地址只影响继承地址的订阅与页面，不重写节点行，也不触发无关节点的授权或流量重置。

节点 Form Request 接受名称、协议、端口、覆盖地址、SNI、对应协议参数、排序和访问组；创建时从经过权限检查的 VPS 路由取得 `vps_id`。忽略或拒绝请求注入的归属、`transport`、秘密、密钥版本和通信时间。更新时不接受 VPS 或协议变更。

## 4. VPS 审计与现有节点附表

新增 `vps_operations`：

| 字段 | 类型 / 约束 |
| --- | --- |
| `id` | Laravel `id()` |
| `vps_id` | 非空外键 → `vps.id`，`RESTRICT ON DELETE` |
| `actor_id` | 非空外键 → `users.id`，`RESTRICT ON DELETE`，操作者必须为有效管理员 |
| `action` | `varchar(16)`，本期 `created` / `updated` |
| `values_before` | 可空 JSON |
| `values_after` | 非空 JSON |
| `created_at` | 非空 timestamp，无 `updated_at` |

增加 `(vps_id, created_at, id)` 索引。快照仅含 `name`、`public_address`、`notes`；创建/修改与审计同事务，相同内容不重复写记录。`OperationHistory` 新增 VPS 来源和公开字段白名单。

节点审计快照改为保存 `vps_id`、`protocol`、`connect_address` 及现有公开字段，删除 `profile` / `server_address`；不写私钥、short ID、API 密钥或哈希。首版不新增 VPS HTTP 硬删除功能；有节点或审计引用时外键阻止硬删除。

以下附表结构、去重语义与节点外键保留，本次只清理旧数据并让新节点使用它们：

| 表 | 继续保留的关键约束 |
| --- | --- |
| `access_group_node` | 主键 `(node_id, access_group_id)`，两侧外键 RESTRICT |
| `node_operations` | 节点/操作者外键 RESTRICT；同事务审计 |
| `node_traffic_grants` | 主键 `(node_id, user_id)`；保留历史下发来源，允许已撤权成员的迟到流量入账 |
| `node_traffic_batches` | 唯一 `(node_id, batch_id)`；同批次不同内容拒绝 |
| `traffic_daily_usages` | 唯一 `(usage_date, node_id, user_id)`；现有成员/节点日期索引 |

不新增 VPS 配额、VPS 总流量明细表、协议参数 JSON 包或可变的后端版本配置表。VPS 汇总由节点计数/现有账本查询得到。

## 5. Laravel migration 文件与执行顺序

保留已经执行的历史 migration 文件，不改其内容或伪造迁移记录；新增 N1 的增量 migration。历史 migration 的存在不要求运行时代码支持旧 profile。

| 顺序 | 拟新增文件 | `up()` 责任 |
| --- | --- | --- |
| 1 | `2026_11_04_100001_create_vps_and_operations.php` | 在任何 DDL 前检查重建前提；创建 `vps`、`vps_operations` 及其约束/索引 |
| 2 | `2026_11_04_100002_restructure_nodes_for_vps.php` | 再检查前提，记录节点 ID 自增高水位；删除 `profile` / `server_address`，增加归属/协议/覆盖地址/生成列与全部约束；收紧现有密钥字段非空；恢复高水位并检查外键 |

时间戳为拟定文件名；实现时如有更晚的已提交 migration，只向后调整文件名前缀，保持上述顺序。

两份 migration 都不清数据、不调用外部 API、不读取 SSH 凭据、不自动给旧节点分配 VPS。第一份检查必须在建任何新表之前完成，避免已有数据的正常 `migrate` 留下半套新结构。

**重建前提**：`nodes` 及上述五张节点附表均为空，所有 `member_assignments.upload_bytes` / `download_bytes` 都为零。任何一项不满足就明确失败，提示先按发布重建流程处理；不以 nullable `vps_id`、默认 VPS 或旧 profile 转换绕过。

新安装的空数据库通过历史迁移后自然满足前提；带旧数据的现有环境先执行下一节的显式重建命令，然后再迁移。N1-1 的开发验收使用隔离数据库，不能为了让迁移通过而默认清本地业务库。

### 5.1 两种数据库的实现要求

- PostgreSQL：结构变更使用迁移事务；外键、CHECK 和唯一约束落在数据库中，名称与本文件一致。
- SQLite：针对新增存储生成列及 CHECK 使用一次受控的 `nodes` 表重建，显式列清单复制结构；不能仅做应用层校验，也不能让 Laravel 的表重建丢失外键/生成列/索引。
- SQLite 外键开关如需暂时调整，只能在隔离的迁移连接和事务外完成，退出时恢复；重建后执行 `foreign_key_check` 和完整性检查。有失败不能继续启动应用。
- 保留已有节点 ID 的自增高水位，包括已删除节点占用过的 ID；SQLite 表重建后恢复 `sqlite_sequence`，PostgreSQL 保留/恢复原序列。新 ID 必须大于旧高水位，不通过重置序列复用旧实例路径。
- 不将生成列放进 INSERT / UPDATE 数据；N1-1 需验证 Eloquent 创建后重新读取节点能取得 `transport`。

### 5.2 回退

这次是破坏性结构收敛，两份 N1 migration 的 `down()` 在任何写入前明确拒绝逆向迁移，说明必须恢复整套备份；不临时重造旧 profile 或猜测丢失的数据。

生产回退恢复面板、数据库、节点二进制、配置与队列的同一备份组。开发中需要重建测试库时，只对明确隔离的测试数据库执行 fresh；普通 `migrate:rollback` 不能伪装成数据恢复。

## 6. 显式重建命令与数据清单

N1-1 编写一次性维护命令 `nodes:prepare-rebuild`，同时提供只读清单模式和显式执行模式（如 `--apply --actor=<管理员ID>`）；N1-4 才在生产执行。命令只准备数据，不切 release、不执行迁移、不操作远程服务。

### 6.1 外部准备

1. 完整备份并验证隔离恢复，记录旧节点 ID 高水位、表行数、成员当前计数和服务/目录清单；备份含秘密，放私有目录。
2. 进入应用维护窗口，暂停本项目队列和定时写入，停止本项目旧节点接收新连接；完成最后采样及可确认的待发入账，随后停止旧实例和旧节点 API 写入。
3. 未能排空的旧队列记录批次清单并离线封存，作为本次重建明确放弃的旧账本内容；新实例不能挂载或重放它们。独立 Xboard/HAProxy 等服务不在停止或清理范围。

命令本身不假定能够隔空证明节点已经停机；实际停机和入口封锁在 N1-4 逐项核对。

### 6.2 命令事务

要求有效管理员操作者，并拒绝在已经完成 N1 结构收敛的新结构上再次执行。开始前输出将处理的表、行数、非零分配数及原节点高水位；不输出密钥或流量 entries 内容。

在同一个数据库事务内：

1. 取得 SQLite 写锁；PostgreSQL 按固定顺序锁定节点、用户与当前分配，防止与上报、自动重置、管理写入交错。
2. 对所有当前分配中上传或下载非零的记录保存完整前后快照，仅清零这两个计数字段并更新必要的模型时间；写现有 `member_assignment_operations` 的 `usage_reset` 操作。已经为零的记录不重复写操作。
3. **保留** `quota_bytes`、套餐快照、有效期、撤销状态、访问组、`assigned_at`、`reset_mode`、`next_reset_at`、`last_reset_period`。不直接调用当前 `MemberAssignmentService::resetUsage()`：该方法可能在规则到期时推进周期，与本次只重建计数的要求不同。
4. 依次清理 `node_traffic_grants`、`node_traffic_batches`、`traffic_daily_usages`、`access_group_node`、`node_operations`，最后 `nodes`。使用明确表清单和 DELETE，不使用外键级联扩散或重置序列的 TRUNCATE。
5. 检查节点表/附表为空、所有当前上传下载为零；任何失败回滚整个事务，审计写入失败也必须回滚。

重建清单关联本次新增的 `usage_reset` 操作 ID，说明这是 N1 节点子系统重建。复用现有动作可以继续作为新流量收据的 reset 边界，不增加另一套重置语义。清理后旧分配/重置审计保留，但旧节点每日历史已删除，页面不能承诺仍能查询旧节点流量。

### 6.3 保留与清理范围

| 对象 | 处理 |
| --- | --- |
| 旧节点、节点密钥、绑定、节点审计、授权来源、收据、每日统计 | 按上述顺序重置 |
| 全部当前分配的上传/下载计数 | 非零的清零并写 `usage_reset`，其他分配字段保留 |
| 用户、密码、会话版本、连接 UUID、订阅令牌 | 保留，不轮换成员凭证 |
| 套餐、访问组本身、个人访问组、站点重置设置 | 保留 |
| 账号/个人分配/成员凭证等非节点审计 | 保留 |
| 公告、Telegram Token/设置/绑定/目标与既有投递记录 | 保留；维护窗口内暂停相关写入，恢复后日报按新的空历史计算，不回填旧流量 |
| APP_KEY、storage、Redis 队列 | 保留；仅封存本项目旧节点本机队列，不执行 Redis 全库清空 |

清理完成后执行两份 migration，运行 IDE Helper 和格式检查，部署配套版本，重新创建 VPS 与节点。新节点获得新密钥和 Reality 参数，客户端更新订阅；成员 UUID / 订阅令牌保持原值不代表旧导入文件自动兼容新节点。

## 7. N1-1 必须同步修改的调用方

| 位置 | 修改要求 |
| --- | --- |
| 模型和枚举 | 新增 Vps / VpsOperation、Node 的必填关系与地址方法；用四值 NodeProtocol 替换 NodeProfile；PHPDoc 由 IDE Helper 生成 |
| 节点管理与 VPS 管理 | 新增 VPS 页面、路由、Policy、Form Request、事务审计；节点创建必须从 VPS 路由进入，修改所有表单字段 |
| 现有节点握手/配置/用户/上报与启动附件 | 当前 HTTP 契约暂由原入口提供，但全部改读新协议字段；删除旧后端专用分支，不能保留 profile 访问器或新旧字段兜底；N1-3 再整体替换 API 路径及命名空间 |
| NodeAccess / 订阅控制器 / 成员订阅页 | 预载 VPS、读取有效地址和新枚举，保持原权益筛选与令牌边界 |
| Mihomo / sing-box 渲染器与页面脚本 | 使用统一 DTO；字段名和协议切换改为新模型，保持两种锁定客户端格式 |
| OperationHistory | 新增 VPS 来源，节点白名单改用 `vps_id` / `protocol` / `connect_address`，保留秘密过滤 |
| 测试、夹具与验收脚本 | 先创建 VPS；所有旧 profile / 地址写入改用新结构，删旧后端兼容断言，保留安全、可靠上报与撤权行为测试 |
| 构建与运维资料 | 更新来源指纹所覆盖的文件、重建步骤和配置示例；N1-2 完成多实例路径，N1-3 完成新 API 契约 |

N1-1 不能只提交一份让现有创建/订阅/节点 API 全部损坏的 migration；本子任务确定设计，下一子任务将 schema 与所有受影响调用方一起落地，使每次提交可运行。N1-3 不再二次更改数据库协议字段。

## 8. 设计与实现验收

N1-0 的完成标准是字段、关系、NULL/默认、协议参数归属、约束、迁移/重置/回退顺序和调用方清单已经确定，任务编号与计划一致，文档链接及约束原型自检通过。**N1-0 完成不表示迁移代码已存在或已在真实数据库通过。**

N1-1 必须在 SQLite 和独立 PostgreSQL 数据库验收：

1. 空库完整 migrate 得到同样的字段、生成列、CHECK、唯一索引与外键；端口 1、443、32768、65535 可入库，0、65536 拒绝。
2. 缺 VPS、无效协议、手写 transport、同 VPS 同 transport 同端口以及不完整/混用的协议参数均拒绝；两个并发创建只有一个成功，返回可理解的字段错误。
3. 同 VPS 的 TCP 443 与 UDP 443、不同 VPS 的相同端口允许；同协议不同端口允许；停用节点继续占端口。
4. 新节点自动生成独立秘密并默认停用；更新不能更换 VPS 或协议；审计失败回滚管理写入。
5. VPS 地址继承/覆盖在页面和两种订阅一致；修改 VPS 地址只影响继承节点；普通成员不得读取管理详情。
6. 带旧节点、附表数据或非零计数时，migration 在任何 DDL 前失败；只读清单不改数据；显式重建完整清理并保留规定字段，失败回滚、重复执行不重复写清零记录。
7. 用节点历史 ID 高水位验证 SQLite 重建与 PostgreSQL 序列：重建后新 ID 不复用；旧密钥拒绝，新实例不读取旧队列。
8. `down()` 明确拒绝；从同一备份组在隔离环境恢复旧结构、计数和服务配置。数据修改后执行必要迁移、IDE Helper、Pint、相关回归与构建。

四协议真实连接、低端口实际监听、同协议多实例队列隔离、强杀/网络恢复和最终发布分别在 N1-2 / N1-4 验收，不能用本设计的约束自检代替。

本轮实际检查：5 份文档的任务编号、父子状态及 202 个本地链接通过；将本文的生成列表达式和 6 个 CHECK 用于 SQLite 内存约束原型，26 个正常/拒绝场景通过，外键与完整性检查通过。未编写 migration PHP，未执行应用数据库迁移，未连接 PostgreSQL 或服务器；这些实现验收继续归入后续子任务。
