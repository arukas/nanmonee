# Xboard VLESS Reality 节点迁移手册

把 HAProxy 后的 Xboard 节点迁到 Nanmonee，沿用原公网地址、端口、Reality 参数和成员连接 UUID。先在另一监听端口验证 Nanmonee Agent，再切换 HAProxy 的单个后端。此流程已用 Agent 0.13.0 和 sing-box 1.14.3 实测。具体环境以 `AGENTS.local.md` 为准，生产操作与验收记录放在 `docs/local/handoff/`。[Agent 部署方式](go-node.md)

## 核对来源和迁移范围

1. 用 Xboard SQLite 的只读连接读取 `v2_server`。记录节点 `id`、`machine_id`、`group_ids`、`route_ids`、`host`、公网 `port` 和监听 `server_port`。读取 `protocol_settings`，确认 VLESS、TCP、Reality 和 `xtls-rprx-vision`。提取 SNI、握手目的地址与端口、公私钥、short ID。导入前用 X25519 从原私钥重算公钥并比对。
2. 在节点 VPS 核对运行中的旧 Agent、实际监听、HAProxy 的 SNI 匹配项及 `backend` 指向。查询同一个 `machine_id` 下的所有启用节点。一个 unit 服务多个节点时，保留 unit，按该版本的方式单独退役目标节点。
3. 查 `custom_routes`、`custom_outbounds` 和 `v2_server_route`。按已安装旧 Agent 的版本核对哪些规则实际生效，再映射到新节点的 `outbound_rules`。旧版可能把 `geosite:*` 当成字面 `domain_suffix`，先核对是否真的加载了规则集。用现有 wireproxy 时检查回环 SOCKS5 地址、端口和出口，核对 Google 分流及原有拒绝规则。[出站规则与 WARP](node-sync.md#sing-box-出站规则)
4. 按旧站实际下发条件筛出有访问权的成员，核对分组、账号状态、有效期和剩余额度。对 Xboard 同一个用户，订阅链接使用 `token`，节点连接使用 `uuid`。以原 token 的 SHA-256 匹配 Nanmonee `member_credentials.subscription_token_hash`，再核对目标为有效普通会员及其个人分配。检查一对一匹配、UUID 重复和目标其他会员的 UUID 冲突。最终清单仅含两站都允许的成员。
5. 确认是否允许用原 UUID 覆盖这些会员在 Nanmonee 的 `connection_uuid`。这个字段供该会员获授权的所有 Nanmonee 节点使用，写入后，持有此前 Nanmonee UUID 的客户端需要刷新订阅。记录此次获准的节点、成员范围和验收条件。[成员权益筛选](node-sync.md#业务筛选)

在 Xboard 用 SQLite URI `file:<数据库文件>?mode=ro` 与绑定参数读表。相同 `machine_id` 的节点可用这两条查询核对。

```sql
SELECT id, name, type, machine_id, host, port, server_port, group_ids, route_ids, enabled
FROM v2_server WHERE id = ?;

SELECT id, name, server_port FROM v2_server WHERE machine_id = ? AND enabled = 1;
```

传递 UUID、Reality 私钥、节点 API key 和安装脚本时用 SSH stdin 或服务账号专用的受限临时文件。用编号、数量和版本记录查验结果，部署地址和回退路径记录在本地交接中。

## 备份和确认版本

1. 在授权的生产窗口运行面板备份和隔离恢复检查。确认数据库行、序列、持久文件和应用健康均通过。记录当前 release、FPM、Horizon、调度器、入口服务及其他在役节点状态作为切换前基线。
2. 在 VPS 备份生效的 HAProxy 配置、旧 Agent unit 和配置、unit 的启用状态。用 root 专用目录保存。选空闲的候选监听端口，同时检查 `ss`、HAProxy 配置中的端口引用和防火墙，确保公网客户端仍经原入口访问。
3. 面板应支持独立的 `connect_port`、内置 WARP 与所用出站规则。使用 `ip_cidr` 拒绝规则需声明 `nanmonee-egress-v2`（Agent 0.13.0+）；使用内置 WARP 或自定义 `outbound` 路由规则需声明 `nanmonee-warp-v1`（Agent 0.16.0+）。现有节点仍用旧 Agent 时，先核对能力再修改会下发给它们的全局规则。
4. 按 VPS 架构选固定的 Agent Release，核对构建清单中的提交、发布的 `SHA256SUMS` 和 VPS 安装文件。新 VPS 将产物装到 `/opt/nanmonee-node/releases/<版本>/bin/` 后建立 `current`。已有 Nanmonee 实例共用 `current` 的 VPS 走现有升级流程，先核对会一起更换的单元。[已验收的 Agent 发行版](https://github.com/arukas/nanmonee-node/releases/tag/node-v0.13.0)

下面命令适用于已配置生产备份工具的环境。`MIGRATION_PANEL_SSH` 和 `MIGRATION_NODE_SSH` 取本地部署约定中的 SSH 目标，`MIGRATION_NODE_ID` 为新节点数字 ID。

```sh
rtk proxy ssh -o BatchMode=yes -o StrictHostKeyChecking=yes "$MIGRATION_PANEL_SSH" '
  set -eu
  backup=$(/usr/local/sbin/nanmonee-backup)
  test -f "$backup/COMPLETE"
  printf "%s\n" "$backup"
  /usr/local/sbin/nanmonee-check-backup "$backup"
'

rtk proxy ssh -o BatchMode=yes -o StrictHostKeyChecking=yes "$MIGRATION_NODE_SSH" '
  set -eu
  uname -m
  ss -Hlnpt
  systemctl is-active haproxy
  systemctl is-active xboard-node
'
```

如果现网面板缺少所需字段，先完成项目规定的验收，再按本地生产运维文档发布。签名提交用于生成干净源码包和前端构建，复用匹配锁文件的依赖。在受控停机窗口暂停调度和 Horizon，确认队列状态后做增量迁移和缓存重建。原子切换 `current`，重载 FPM，恢复服务并检查 `/up` 和 `/login`。[项目开发约定](../../AGENTS.md)

## 并行部署和验收

1. 在 Nanmonee 新建 VPS、节点及专用访问组。旧地址写入 VPS 公网地址或节点 `connect_address`，旧公网端口写入 `connect_port`，候选监听端口写入 `port`。导入原 Reality 参数并生成独立节点 API key。出站规则按节点保存，需要 WARP 时在节点编辑页粘贴独立的 `wgcf-profile.conf` 并在节点规则（JSON）中指定 `outbound: "warp"` 规则。启用节点，将专用组关联到节点，暂缓绑定会员。
2. Reality 私钥、short ID 和 API key 通过 `Node` 的加密字段写入，使用应用模型及其校验保存。需要操作脚本时，按本地生产运维约定用 `systemd-run` 以 `nanmonee` 身份和现有运行环境启动 Laravel，应用与数据库凭据留在服务端。
3. 从节点部署页生成安装脚本，按受限方式传给目标 VPS 后执行。脚本安装并启动 `nanmonee-node@<ID>.service`，节点配置为服务账号所有且权限 `0400`。检查面板握手与拉取成功。空访问组下 `configured=true`、`state=RUNTIME_STATE_EMPTY` 是预期状态。HAProxy 此时仍指向旧监听。
4. 在批准的隔离环境内用固定客户端复现原 VLESS Reality 配置。给独立实例使用临时用户快照、数据目录和监听端口，确认旧连接身份被接受。检查直连与拒绝规则。启用 WARP 时，同时确认 Google 204 和发往 wireproxy 的 SOCKS5 连接，HTTP 204 本身只能证明 Google 可达。需要验收流量上报时用隔离账本或测试面板收据。

下面命令在默认目录布局的生产面板上通过 stdin 执行迁移脚本，再从操作端查询新节点状态。`MIGRATION_IMPORT_SCRIPT` 指向受限的临时 PHP 脚本，脚本先加载 `vendor/autoload.php` 再启动 Laravel。核对 `AGENTS.local.md` 中的工作目录和运行环境文件。

```sh
rtk proxy ssh -o BatchMode=yes -o StrictHostKeyChecking=yes "$MIGRATION_PANEL_SSH" \
  'systemd-run --quiet --wait --pipe --collect --uid=nanmonee --gid=nanmonee \
    --property=WorkingDirectory=/srv/nanmonee/current \
    --property=EnvironmentFile=/srv/nanmonee/shared/config/runtime.env /usr/bin/php8.5' \
  < "$MIGRATION_IMPORT_SCRIPT"

rtk proxy ssh -o BatchMode=yes -o StrictHostKeyChecking=yes "$MIGRATION_NODE_SSH" \
  /opt/nanmonee-node/current/bin/nanmonee-nodectl \
  -config "/etc/nanmonee-node/nodes/$MIGRATION_NODE_ID.json" -op status
```

## 写入连接 UUID 并切换入口

1. 对匹配成员保留回退快照，包含凭证 ID、用户 ID、订阅令牌摘要、连接版本和原 UUID 加密字段。记录专用组与绑定范围，快照放在面板主机的受限备份目录。用候选 HAProxy 配置执行 `haproxy -c -f <候选配置>`，以 `diff` 确认差异仅为目标 `backend` 的 `server` 端口。
2. 在一个事务内锁定相关用户、凭证和分配，复核成员仍有效，凭证版本、密文和令牌摘要仍与快照一致。使用 `MemberCredential` 的 `encrypted` cast 写入对应旧 UUID，递增 `connection_version` 并更新 `connection_rotated_at`。在同一事务绑定专用组并记录凭证与分配审计，审计值仅含版本、时间、组 ID 等元数据。沿用现有订阅令牌各字段。面板日常凭证重置会更换两项凭证，因此此次导入通过专用事务完成。[凭证服务](../../app/Services/MemberCredentialService.php)
3. 等待新节点同步，必要时只重启新单元。用 `NodeAccess::members()` 对照源身份，确认完整授权集合及 UUID 一致。控制状态须为 `configured=true`、`RUNTIME_STATE_RUNNING`，最近成功拉取，`lastError` 为空。核对候选端口已监听。
4. 确认生效的 HAProxy 配置仍与备份一致，将候选文件以相同属主和权限原子替换生效配置。执行 `systemctl reload haproxy`，检查 reload 成功与实际后端端口。切换期间保留旧 Agent。
5. 从另一台主机使用旧客户端配置连接原公网地址和端口。至少一次用原 UUID 完成真实转发，核对目标连接归属于新 Agent。逐个核对迁移会员的旧站订阅和 Nanmonee 订阅，迁移节点的地址、端口、UUID、SNI、Reality 公钥和 short ID 要与原配置一致。
6. 确认旧监听的现有连接已排空，并确认该 unit 只服务本次迁移节点，再执行 `systemctl disable --now xboard-node`。重测外部连接和旧站订阅，并核对 HAProxy、WARP、面板健康、调度器、Horizon 和其他 Agent 的同步状态。

公开链路可做不发送应用数据的 TCP 验收。用独立主机上的 sing-box 以旧配置启动回环 SOCKS5，通过它发起 SOCKS CONNECT 到获准的可达 TCP 端点，保持连接。在 VPS 用 `ss -Htnp state established dst <目标IP> dport = :<端口>` 核对出站 socket 的 PID 与 `systemctl show nanmonee-node@<ID> -p MainPID --value` 一致。SOCKS 返回成功、普通 TLS 握手或面板显示在线均只能证明各自那一层正常。

## 失败时回滚

1. 新 Agent 同步、HAProxy reload 或外部连接验证失败时，先确认旧流量路径。若已切换入口，启动原 Agent 并确认原端口监听。检查备份 HAProxy 配置，原子恢复后重载，再用旧客户端复测公网入口。恢复旧 unit 备份中的启用状态。
2. 按需回撤 Nanmonee 的凭证改动。先确认事务是否提交。只对当前凭证仍与本次迁移后版本和 UUID 一致的记录恢复原加密 UUID。递增版本、更新时间、解除本次专用组绑定并写入审计。若有后续操作已更新凭证，保留其变更，核对冲突后再处理。
3. 若本次同时升级了面板且需要回退 release，先解除对新字段的运行依赖，再按面板发布回退流程切换 `current`。保留加法 schema 和迁移后无关业务数据。面板备份用于恢复预演及故障恢复，日常撤回此次 UUID 改动用上述定向快照。

## 留存验收记录

记录新旧节点 ID、入口与监听端口、旧 Agent 退役状态、二进制版本及校验和、授权和订阅核对数量、外网转发与 WARP 检查结果、备份路径和回退点。清理临时安装脚本、源数据文件、测试进程和临时 TLS 材料。操作完成后的主机信息与验收证据写入 `docs/local/handoff/`。
