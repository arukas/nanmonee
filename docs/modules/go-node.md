# 自研 Go node（T35—T43、T51）

## 仓库拆分（当前状态）

Go agent 的源码、三套内核补丁与构建脚本已迁到独立仓库 **`arukas/nanmonee-node`**，本面板仓库不再包含它们的副本。本仓库保留的节点相关内容只有面板侧契约：`/api/node/v1`（`app/NodeApi/`）、安装脚本 `app/Services/NodeInstallScript.php`、systemd 模板 `resources/deploy/nanmonee-node@.service`，以及 Xboard 历史补丁 `patches/xboard-node-v1.13/`。

| 用途 | 位置 |
| --- | --- |
| agent 源码、内核补丁、构建与验收脚本 | `arukas/nanmonee-node` |
| 固定发行版二进制与 `SHA256SUMS` | 该仓库的 `node-v*` Release（预发布，按标签固定） |
| 面板 API、安装脚本、systemd 模板 | 本仓库（不迁移） |
| 构建清单历史（`build-*.json`）与验收记录 | 本仓库 `docs/acceptance/` 保留；`build-*.json` 随源码树迁至节点仓库 |

节点仓库的 `node/` 目录层级、Go module 路径 `nanmonee/node`、proto `go_package` 与生成文件均保持原样。拆分当时面板 API 契约没有变化，因此旧 `0.10.0-n1` 可对接当时的面板；后续能力仍须按各版本门禁单独判断。

历史记录（T35—T43、N1）中出现的 `node/scripts/...`、`patches/sing-*` 路径描述的是**当时**的仓库布局，链接因此指向迁移前的最后一个面板提交 `历史提交`；对应的内容现在位于节点仓库的相同相对路径下。当前构建请使用节点仓库：

```sh
rtk ./scripts/prepare.sh
rtk ./scripts/generate-proto.sh
rtk ./scripts/build.sh
```

拆分过程和原始验收记录在本地归档。

## N13 服务解锁检测（2026-12-03）

Agent 0.19.0 新增 `nanmonee-unlock-v1` 能力：握手时声明 `unlock_protocol`，由面板按 VPS 选单个在线代表节点在 `GET /api/node/v1/unlock` 领任务，经 `internal/unlock` 在后台异步探测 14 项服务的本机直连出口（显式 `tcp4`/`tcp6`，禁用代理，跳过无 AAAA 的 IPv6 目标）并通过 `POST /api/node/v1/unlock` 上报。探测异常不影响流量上报与成员撤权；旧面板返回 404 时静默忽略。详见[VPS 服务解锁与地区判断](vps-unlock.md)。

## N10 托管证书（2026-12-02）

Agent 0.15.0 新增 `nanmonee-managed-cert-v1` 配置能力，支持 Hysteria2、AnyTLS、TUIC 接收面板 PEM。`internal/certstore` 负责验配、有效期检查、0600/0700 权限与原子持久化；worker 在接受 ETag 前把 PEM 转成内容寻址绝对路径。runtime/proto 保持纯路径，成员热更新不变，材料变化复用现有监听重建。磁盘失败保留旧配置，材料不兼容按节点拒绝处理。VLESS/Reality 不使用此能力，旧 file 模式无需迁移。详见[证书管理](certificates.md)。

## N1 全量复审修复（2026-11-05）

当前面板为 `n1-review-20261105`，六项复审问题已全部修复并发布，见 [报告](../reports/n1-full-review-fixes.md)、验收（本地记录）和清单（历史记录）。API 对可信节点身份独立限流，失败认证保留 IP 保护；安装脚本用 Python 3 保留任意合法控制秘密，systemd 单元只维护 `resources/deploy/nanmonee-node@.service`。在线重启验收检查队列身份，pending 数量只作观测；Hysteria2 负例已补齐单字段校验。

node-host 二进制仍为已验收的 `0.10.0-n1`；本轮仅改 Go 测试及部署工具，没有改运行时或重建二进制。四节点逐实例重启与各 9 项常驻检查通过，私密配置和 canonical 单元一致，最终空授权、pending=0。全部代码以快进方式收口到线性的 master，功能分支保留同步。

## 系统信息上报与自升级（2026-11-16）

`internal/sysinfo` 每 60 秒采一份主机快照（协议 `nanmonee-sysinfo-v1`）并 POST 到 `/api/node/v1/system`：系统/内核/架构/虚拟化、CPU 型号与核心数、内存/Swap 总量、CPU 使用率与三档负载、挂载点磁盘用量（跳过 pseudo 与 overlay，最多 8 个）、agent 进程 RSS/线程数/goroutine 数。CPU 使用率是两次 `/proc/stat` 采样的区间速率，首次采样回落到开机以来均值，避免把累计值当瞬时值上报。任何采集失败只降级该字段（如磁盘列空并给 `disk_error`），不影响流量上报与队列。

`internal/updater` 是独立的 root 侧程序 `nanmonee-node-updater`，不在 agent 内、也不共享 agent 权限：配置 `/etc/nanmonee-node/updater.json` 必须 0400 且只有已知字段，只允许 `https`，`POST /api/vps/updater/v1/check` 用 `X-Nanmonee-Vps-Id` + 该 VPS 的独立令牌鉴权（节点 API key 在这里无效）。拿到 `install` 指令后：下载到 `releases/.<version>.incoming-*` → 校验 SHA-256 与 ELF 类型/架构 → 整个目录 `rename` 为 `releases/<version>`（不会出现半成品）→ 原子切换 `current` 符号链接 → 逐个 `systemctl restart nanmonee-node@<数字>.service` 并做健康检查；任一步失败即切回上一版本、重启已重启过的单元，并回报 `failed`。行动范围硬编码为 `nanmonee-node@<数字>.service`，其他 unit 名一律拒绝。没有可执行请求时回 `noop`，从不猜测。

两个容易踩到的部署细节（首次隔离验收时都真实失败过）：升级器单元用 `UMask=0077`，`MkdirAll`/`OpenFile` 的 0755 会被压成 0700，而节点单元以非 root 运行，重启就会 `CHDIR`/exec 失败——所以 `releases/`、`releases/<version>/`、`bin/` 与三个产物在写完后再显式 `chmod 0755`，测试用 `syscall.Umask(0077)` 复现生产 umask 并断言模式。健康检查也不要加 `--quiet`：它不输出状态串，失败时面板只能看到空错误，现在回报形如 `nanmonee-node@1.service is not active (failed)`。

Agent 版本随之升到 `0.11.0-n1`，新增构建产物 `nanmonee-node-updater`（`scripts/build.sh` 与 `write_manifest.py` 同步）。已部署的 `0.10.0-n1` 不需要改动即可继续对接：新端点、新协议名都是增量，旧 agent 只是不调用 `/system`。

2026-11-17 这条升级路径在生产上真的走了一遍：面板登记 `0.11.0-n1`（下载目录取 GitHub 发布）并提交请求后，node-host 的 `nanmonee-node-updater` 06:53:29 取到 `install`、06:53:33 暂存、06:53:34 完成切换与四单元重启，`upgrade_outcome = succeeded`；31—34 的 `current` 全部指向 `releases/0.11.0-n1`，并在同一秒上报 `nanmonee-sysinfo-v1` 与 `agent_version 0.11.0-n1`，二进制 SHA-256 与 Release 产物一致。升级前该操作曾因面板侧审计列宽返回 500 而整体回滚（与升级器无关），修复记录见 [VPS 模块](vps.md#审计动作列宽2026-11-17)和验收（本地记录）。

## N1-3 节点 API 收敛（2026-11-05）

Go agent 与面板统一到 `/api/node/v1/*`：`handshake`、`config`、`users`、`report`。鉴权改为 `Authorization: Bearer <token>` 与 `X-Nanmonee-Node-Id: <id>` 请求头，token 不再出现在 URL 或正文；协议名统一为 `vless`/`hysteria2`/`anytls`/`tuic`，启动配置字段由 `node_type` 改为 `protocol`，`hysteria` 别名删除。

`XboardNode113` 命名空间、UniProxy 路径、旧握手/上报路由与 `NodeProfile` 已删除；旧路径返回 404，不做回退。Agent 版本升至 `0.10.0-n1`，配置/用户 ETag、能力协商、TUIC 版本门禁、批次幂等与队列语义不变。构建清单为 `build-n1.json`（历史记录），产物 `nanmonee-node` `0e8d4250…a925`、`nanmonee-nodectl` `915abd41…6731`；Go 全量测试（含 `with_quic with_utls`）与 PHP 793 项通过。

## T51 身份索引性能修复（2026-11-04，已完成源码验收）

`Runtime.prepareUsers` 原先为每个成员扫描全部现有身份，10,000 名成员会产生 1 亿次内层比较。现在先建立一次 `memberID → identity` 索引，再按成员直接查找；UUID 变化、撤权后重加和 generation 单调规则不变。Go 全量 race 测试通过。

本次没有修改内核补丁、协议、版本号或构建清单，没有重建或部署节点；node-host 四节点继续运行 `0.9.0-t43`。若要把该优化发布到节点，需另立发布任务并重新构建、核对产物和做必要实机回归。

## T43 T35—T42 全量复审、修复与发布（2026-10-31，已完成）

本轮复审 `历史提交..历史提交` 的 23 个提交，确认并处理 8 项问题，详细场景、修法及取舍见 [审查报告](../reports/t43-review.md)。Go agent 升至 `0.9.0-t43`，内核、sing-quic/sing-anytls 的上游提交及客户端版本保持固定，构建见 `build-t43.json`（历史记录）。

- 用户更新不再重新要求已加载的 TLS 证书文件可读；新建/重建监听仍完整校验。运行中丢失证书不能挡住成员撤权。
- Hysteria2 用户表更新会关闭失效代次的整个 QUIC 会话，认证串行化，TCP/UDP 都核对当前身份；同一客户端可以重新拨号恢复。旧 T37 关于必须手动重启客户端的限制由本任务重新验收。
- AnyTLS 的第三个补丁同时核对密码摘要与认证身份，关闭回调在关闭之后安装也恰好执行一次；源码准备、精确输出校验与补丁测试入口同步覆盖。
- `RevokeAll` 失败标记用于后续空快照重试；两个写入入口均拒绝改变进程的启动协议。
- 发布清单增加依赖、proto、控制器、补丁及实际产物核对；备份入口拒绝活动 storage 脱离共享目录的部署，发布时恢复正确的共享链接。

最终产物：node `5177b250…1c44`、nodectl `dc359481…a97a`；独立源码重建逐字节一致（复用 Go 缓存，未重做空缓存下载）。当前已通过 Go 全套与内核 race、源码准备 15 项、清单 3 项、备份门禁、PHP 722 项 / 6542 断言，以及最终产物的两成员 × 四协议 × 双客户端 16 组实测。实现提交 `历史提交` 已签名并推送；node-host 四个常驻单元全部切到 `/opt/nanmonee-node/releases/0.9.0-t43`，面板切到 `t43`。私密配置、状态目录、APP_KEY、数据库、队列与独立服务保留。四节点均 configured、空授权、无错误且 pending=0。

真实撤权 63.05 s、恢复 45.70 s，额度耗尽停权 59.04 s、恢复 58.61 s；均保持同一客户端进程，B 始终可用。精确计量每节点每成员 230/146 字节，四节点合计 920/584；重放 200/200、篡改 409，收据/每日/分配一致。临时数据与隔离目录清理。storage 已恢复 shared 链接，8 份持久文件完整；修复后完整备份 `20261031T102954882163Z` 的隔离恢复（30 表、序列、文件、解密及 HTTP）通过。详见 T43 验收（本地记录）。

## T42 构建清单来源记录修复与复审遗留加固（2026-10-31）

T41 复审给出两条结论：一条发布前必须修正的清单缺陷，以及 8 项不阻塞发布的实现问题。本任务把两者一起处理，并把 agent 升到 `0.8.0-t42`。验收记录见 T42 验收（本地记录），构建清单见 `build-t42.json`（历史记录）。

**清单缺陷（阻塞）**：`build-t41.json` 的 `source_files_sha256`、`panel_files_sha256` 是手工维护的清单，到 `历史提交` 已有 14 项与源码不符，新增的 `node/scripts/test_kernels.sh` 没被收录，`SyncController.php` 也已过期，`base_commit` 还停在 T39。现在由 `node/scripts/write_manifest.py` 遍历需要描述的目录（Go 源码、`node/scripts`、`app/NodeBackends`、profile 枚举、节点表单与 GoNode 测试）生成指纹，`--check` 可核对清单，`build.sh` 在 `NANMONEE_MANIFEST` 指向发布清单时强制执行该检查。`build-t42.json` 的所有指纹都由该脚本从当前检出机械生成。

| 编号 | 问题 | 修法 |
| --- | --- | --- |
| M2 | 自管模式 gRPC 的 `NodeConfig` 只有 VLESS/Hysteria2，AnyTLS/TUIC 无法通过控制面上线 | 在 proto 与本文档明确接口范围：AnyTLS/TUIC 入站变更只走面板快照 |
| M3 | 握手不检查 `node_backend_version`，带旧 TUIC 缺陷的二进制也能握上手 | Go agent 必须上报可解析的版本，TUIC 节点最低 `0.7.0` |
| M4 | 配置重建失败后 `configured` 仍为 true，与实际无内核状态不符 | 失败路径清掉 `configured` |
| M5 | 去重条件用 `lastError`，面板拉取失败会让下一次相同快照多做一次 `UpdateUsers` | 单独记录 `applyFailed`，拉取错误不再破坏去重 |
| M6 | 成员 generation 计数只增不删 | 不在快照里的计数折算进单调 floor 后删除，回归成员仍拿到新 generation |
| M7 | VLESS 按 UUID 字符串查重，同一 UUID 的不同写法可绕过 | 解析成 16 字节再比对 |
| M8 | 节点 unit 描述还写着 T36 | 改为不带任务号 |

验证：`gofmt`/`go vet` 干净，`go test -race` 7 包通过（新增 3 个 runtime 回归），`test_kernels.sh` 5 包通过（含同 UUID 不同写法），`php artisan test` 723 项通过（GoNode 31 项，新增 2 项握手版本测试），清单 `--check` 通过，产物 `nanmonee-node` `0804c903…`、`nanmonee-nodectl` `564869c7…`。

**部署**：`0.8.0-t42` 已发布到 node-host 的四个常驻单元。先把两个二进制传到 `/opt/nanmonee-node/releases/0.8.0-t42/bin/` 并核对 sha256，再逐个把 `current`、`current-hysteria2`、`current-anytls`、`current-tuic` 指过去并 `systemctl restart`；四个单元仍以 `nanmonee-node` 用户运行、配置未改，状态均为 `agentVersion 0.8.0-t42`，监听 31470/TCP、10443/UDP、31472/TCP、20443/UDP，旧 release 全部保留可回退。四个节点当前没有挂 access group，状态是 `RUNTIME_STATE_EMPTY`——该状态只表示授权成员为空，内核照常监听。面板在节点之后切到 `t42`，切换后四个节点一分钟内全部以新版本重新握手成功，说明版本门禁按预期放行 `0.8.0-t42`。因为握手门禁比旧面板严格，顺序固定为**先节点、后面板**。

## T41 内核补丁缺陷修复（T40 复审遗留，2026-10-31）

T40 复审把 6 项内核补丁缺陷单列成本任务。它们都在固定内核补丁里，修复必然改动 `patched-files.sha256` 与两份二进制，所以必须重建并重跑内核回归。验收清单见 T41 验收（本地记录），构建清单见 `build-t41.json`（历史记录）。

| 编号 | 缺陷 | 修复 |
| --- | --- | --- |
| K1（高） | sing-quic TUIC 在 `handle()` 里注册会话又立即 `defer` 注销，`revokeUnauthorized()` 看不到活会话：撤权只断开流与 UDP 关联，QUIC 会话本身不关闭，客户端继续复用旧传输 | 注册移到 `handleConnection`，等 `connDone` 再注销；另加传输结束监听，经无日志的 `closeConn` 释放 |
| K2（中） | 同一函数把未完成认证的握手也当撤权对象关闭 | 只关 `authenticated && !authorized` 的会话（新增 `revocable()`），未认证握手交给 `LookupUser` 判定 |
| K3（低） | `tuic/service_packet.go` 无锁直读 `s.authUser`；`setAuthenticated` 已是死代码 | 改用 `authentication()`；删除死代码 |
| K4（低） | TUIC `NewInbound` 复用了热更新校验，文件配置里缺名、空密码或重复 UUID 从「能启动」变成「启动失败」 | 构造期改走宽松的 `buildTUICUsers`（空名给 `@index:N`、密码原样传），严格规则只留在 `UpdateUsers` |
| K5（低） | VLESS `UpdateUsers` 只查非空名，重复名、重复 UUID、非法 UUID 会静默覆盖凭据表 | 新增 `validateVLESSUsers`：UUID 必须可解析，名字与 UUID 都必须唯一 |
| K6（低） | VLESS/Hysteria2 的索引兜底名是 `"0"`/`"1"`，既可能与显式名冲突，也把 `metadata.User` 从空串改成数字 | 兜底名改为保留前缀 `@index:N` |

同时补上一直缺失的验证入口：补丁自带的内核测试此前从未被运行过——sing-box 的 `go.mod` 指向官方 sing-quic/sing-anytls，而 `LookupUser` 等热更新 API 只存在于补丁树，这些测试在官方依赖下根本编译不过。新增 `node/scripts/test_kernels.sh`：把 sing-box 复制到 `.build/kernel-tests`，注入与 `node/go.mod` 相同的 replace 后运行四个协议包与 sing-quic 的 TUIC 包。

验证：旧补丁下 `TestTUICRealQuicSessionIdentityRotationRevocationAndReadd` 在「revocation left the QUIC session alive」失败（5 s 内客户端从未重拨），新补丁下通过；另新增 5 个边界测试（VLESS 重复/非法凭据与兜底名冲突、Hysteria2 兜底名冲突、TUIC 构造期宽松与 `revocable()` 判定）；`go test -race` 7 个包、`test_prepare.py` 14 项、`test_kernels.sh` 5 个包全部通过。agent 升至 `0.7.0-t41`，产物 `nanmonee-node` `3ca605d4…f12e`、`nanmonee-nodectl` `af5e9902…d506`。生产、node-host 常驻服务与 T40 隔离环境都未改动；实机四协议回归与生产发布仍需另列任务。

## T40 隔离常驻与四协议整体回归

T40 不再引入协议，而是回答三个问题：这套 Go node 能否像普通服务一样被独立、可重启地常驻；同一提交能否在干净环境重复构建出同一产物；同一份构建能否让四种协议在两个真实客户端上同时成立。验收清单见 T40 验收（本地记录），构建清单见 `build-t40.json`（历史记录）。

### 可复建性

仓库里提交的是固定输入：内核与依赖的提交号、补丁文件摘要、构建标签、容器镜像 digest，以及产物 SHA-256。验收时从 `历史提交` 做两次完全独立的克隆（空目录、无 `.cache`、无 `.build`），各自跑 `node/scripts/build.sh`，两次产物与工作区构建三者逐字节一致：

- `nanmonee-node` `871a222d94d25c9bc00597ffac2f612c371453041c5b9afe3176e1711036b55f`
- `nanmonee-nodectl` `2e1ac3ab418ce1e8957e2c82bb21b272061c16b1cd55a63f28a858006d13b2ad`

构建清单同时记录上一份清单的摘要（`build-t39.json`），便于追溯“这次只多了什么”。

### 生命周期的实测行为

| 场景 | 操作 | 结果 |
| --- | --- | --- |
| 正常停止/启动 | `systemctl stop` 后 `start` | 状态经 inactive 回到 active，`nodectl` 回到 `RUNTIME_STATE_RUNNING` |
| 异常退出 | `systemctl kill -s SIGKILL` | `Restart=on-failure` 在 3 s 后换新 MainPID，单元恢复 active |
| 缺失配置 | `-config` 指向不存在的文件 | `open startup config: ... no such file or directory`，退出码 1，不进入 active |
| 错误权限 | 0644 的配置副本、或把目录当配置 | `startup config must be a regular owner-only file`，退出码 1 |
| 崩溃后补报 | 真实流量落盘后 SIGKILL，再 `start` | spool 中 1 批待发在重启后精确投递一次，面板增量与探测字节一致，无重复行 |

“崩溃后补报”这项第一次做时踩了自己的坑：脚本杀的是 `runuser` 包装进程，真正的节点还活着并继续推送，于是重启的实例报 `traffic spool already in use`（单写者锁，符合预期）。改成先定位真实节点进程再杀、确认端口关闭后重做，才得到上面的结论。

### 四协议 × 双客户端实机矩阵

面板为两个临时成员（A、B，同一节点组、各 64 MiB 配额）签发真实订阅，客户端只做“过滤到目标节点 + 改本地 socks 端口”，凭证全部来自订阅：Mihomo v1.19.32 与 sing-box v1.14.3 各跑四个协议，两个成员都跑，共 16 组。

| 检查 | vless | hysteria2 | anytls | tuic |
| --- | --- | --- | --- | --- |
| TCP echo | 110 发 / 70 收 | 110 / 70 | 110 / 70 | 110 / 70 |
| 外部 HTTPS | 200 | 200 | 200 | 200 |
| 原生 UDP | — | 5 发 / 3 收 | — | 5 发 / 3 收 |
| 16 MiB 内容 | SHA-256 一致 | 一致 | 一致 | 一致 |
| Vision 分段头（1 MiB，首 300 字节单字节写） | 一致 | — | — | — |

16/16 组全部通过，A、B 使用同一批节点且各自计量互不串号。计量用“纯 echo”再跑一遍：不掺外部 HTTPS 的不确定字节后，每人恰好 900 上传 / 572 下载（vless、anytls 各 2×(110/70)；hysteria2、tuic 各 2×(110+70+5+3)）；B 逐字节吻合，A 多出的 110/70 是验收脚本自己的一次额外探测，可对账。

真实额度耗尽与撤权在本轮同样用真实流量验证：额度设为“当前用量 + 1 MiB”后跑 16 MiB 传输，A 在 86 s 内被停权、B 全程正常，恢复额度后 60 s 内复原；把 A 移出成员组后 52 s 停权、B 无中断，重新加入后 45 s 内恢复。同一批次重放两次都是 200 且计数不变、只有一行记录，改一字节后 409。最后把批次逐条相加、每日汇总相加分别与面板计数对比，两者都逐字节相等，四个节点的待发队列归零。

### 限制

- 授权仍按约 60 s 的拉取周期生效：本次撤销 52—86 s、恢复 45—60 s，这是观测窗口而不是时延上界；已建立的会话在下一次拉取前仍可用。
- 采样 10 s；SIGKILL 落在采样窗口内会丢掉该窗口未落盘的字节，已落盘批次保证精确一次。
- 内容校验是 16 MiB / 次，不是 GiB 级压测，也没有做 CPU、内存与并发基准。
- 若面板侧删除了批次而节点 spool 仍持有，节点会在下次推送时补回；这是节点侧事实的恢复，不属于重复入账。
- **生产未切换**：隔离环境验收不改变 panel-host 的 `current`、不发布面板代码、不迁移任何既有节点。生产发布需要单独任务、单独备份与单独验收。

## T40 复审修复（T35—T40，2026-10-31）

对 `历史提交..历史提交` 的 19 个提交逐条复审，修掉 7 项逻辑问题，另有 6 项内核补丁缺陷明确留待后续任务。验收记录见 T40 复审（本地记录）。

### 已修

- **批级冲突不再当成节点级拒绝**：面板对重复/冲突批次的 409 原先映射为节点拒绝，worker 会 `RevokeAll` 撤掉全部成员，同时该批仍留在队列头部，后续流量被永久堵死。现在 `panel.ErrBatchRejected`/`BatchRejectedError` 单独分类，`spool.drain` 只丢弃被拒的那一批并记日志，其余错误照旧上抛（`node/internal/panel/client.go`、`node/internal/traffic/spool.go`）。
- **握手能力必须互斥**：Hysteria2/AnyTLS/TUIC 分支原先只校验自己的能力字段，会接受另外两种协议的能力；现在每个分支拒绝其余两个字段（`validateHandshake`）。
- **gRPC 不再静默忽略未知配置**：`ApplySnapshot` 收到非空但不含 `vless`/`hysteria2` 的 `NodeConfig` 时返回 `InvalidArgument`，而不是当作「本次不改监听」回 Ok。
- **补丁树可恢复**：`prepare.sh` 在脏项 ⊆ 补丁产物时（即被打断的半应用状态）自动 checkout + clean 并用固定补丁重打；超出补丁路径时仍失败并打印两条精确恢复命令。
- **部署流程可执行**：重写 `node/deploy/README.md`，补齐 `releases/<version>/bin` 与 `share`、`current` 链接、先 `daemon-reload` 再 enable、四协议 JSON 模板与 env 生成、证书 `0750/0444/0440` 归属、`nodectl -op` 用法与完整卸载；`nanmonee-node.env.example` 增加每实例说明。
- **验收记录纠偏**：T40 清单里的 go 版本改为「go.mod 1.25.5，容器 go1.26.8」，受保护文件拆成 HEAD 与工作树两份哈希并注明分支从未修改。
- **PHP 测试与注释**：删掉一段在 api_key 校验处就 401、永远测不到门禁的断言并把测试改名；修正 `SyncController` 关于 `version: 2` 适用范围的误导注释。

### 未修（需另立任务）

以下 6 项都在内核补丁里。改补丁会改 `patched-files.sha256` 与两份二进制摘要，使 T37—T40 的构建清单和实机验收产物失配，必须重建二进制并在 node-host 重跑四协议回归，因此不在本次复审中夹带：

1. **HIGH** `sing-quic` TUIC：会话注册表在 `handle()` 中登记并 defer 注销，而 `handle()` 立即返回，`revokeUnauthorized()` 永远看不到活会话，撤权不会关闭 QUIC 会话（断流仍由 per-stream 校验和 tracker 保证）。修法：在 `handleConnection` 登记、等 `connDone` 再注销，并用 `quicConn.Context().Done()` 做无日志清理。
2. **MEDIUM** 同一函数把未认证的握手也当作「未授权」关闭，每次成员表更新会打断正在握手的连接；只应在 `authenticated && !authorized()` 时关闭。
3. **LOW** `service_packet.go` 直读 `authUser` 绕过锁；`setAuthenticated` 是死代码。
4. **LOW** TUIC 构造期改为强制 name/password/UUID，使原本可启动的文件配置拒绝启动，与 VLESS/Hysteria2 只在校验 `UpdateUsers` 的约定不一致。
5. **LOW** VLESS `UpdateUsers` 不查重复名、不解析 UUID，重复名会让两个 UUID 共用一个身份键。
6. **LOW** 索引兜底名可能与显式名冲突，并让未命名用户的 `metadata.User` 从空串变成数字。

本次修复未改内核补丁内容，因此 `nanmonee-node` `871a222d…b55f`、`nanmonee-nodectl` `2e1ac3ab…3b2ad` 仍是当前代码的产物，T40 的构建清单与实机结论继续有效。

## T39 Go TUIC v5 接入

T39 增加第四种协议 TUIC v5：QUIC 上的多路复用流与原生 UDP，TLS 证书由 TUIC unit 自己持有。仍然「一个进程 = 一个节点身份 + 一种协议」；TUIC 以独立 unit、独立启动配置、独立状态目录与 VLESS、Hysteria2、AnyTLS 并存，三者都没有迁移、改造或停机。验收清单见T39 验收（本地记录），构建清单见 `build-t39.json`（历史记录）。

### 版本与固定组合

| 项目 | 固定值 |
| --- | --- |
| Go agent | `0.5.0-t39`（`node/`，构建清单记录二进制 SHA-256） |
| 内核 | 官方 sing-box `v1.14.4`，提交 `c005f35300ce76427dc285481ec5695f5b179cd2`，Tags `with_quic with_utls` |
| QUIC 依赖 | sing-quic `7e0a5869a5f49ed0a685143345dfda0448bbc708`，加 `0001-hysteria2`、`0002-tuic-hot-update.patch` |
| 协议 | `vless`、`hysteria2`、`anytls`、`tuic`，一个进程只取其一；TUIC = QUIC + TLS + UUID/密码 + 原生 UDP |

`node/scripts/prepare.sh` 在准备阶段校验三份内核补丁目录与 sing-box 源码树的 SHA-256，并拒绝源码树中的额外改动；`test_prepare.py` 12 项覆盖，其中三项专门拒绝缺失 TUIC inbound 补丁、缺失 TUIC service 补丁与缺失 AnyTLS hook-race 补丁。

### 身份、认证与撤权

TUIC 用 UUID + 密码认证，T39 固定 **UUID 与密码都等于成员的连接 UUID**（`connection_uuid`），订阅令牌只用于下载订阅。内核看到的用户名不是 UUID，而是 `m{member_id}.g{generation}`，与 Hysteria2/AnyTLS 一致，因此轮换连接凭证会得到新的 `generation`，旧会话的身份在热更新后立即消失。

- `0004-tuic-hot-update.patch` 给 sing-box 的 TUIC inbound 增加 `UpdateUsers`：整表替换、拒绝空身份与重复身份、空表清空授权。
- sing-quic 的 `0002-tuic-hot-update.patch` 给 TUIC service 增加带锁的身份表与会话注册表：`UpdateUsers` 安装新表后关闭身份消失或变化的会话；建流时再次校验授权，撤销后旧会话不能继续新建流或 UDP 关联。
- `0002-client-hook-race.patch`（sing-anytls）顺带修掉同一轮 race 检查暴露的 die-hook 并发安装/执行问题，保证四协议撤权路径在 `-race` 下干净。
- 0-RTT 固定关闭：客户端与内核都不启用，避免重放语义和安全边界不清。

### 面板接入

- `App\Enums\NodeProfile` 末尾追加 `NanmoneeGoV1Tuic = 'nanmonee_go_v1_tuic'`，原有值一个不动；新增 `usesTUIC()` 与对应标签。
- `NanmoneeGoV1\BootstrapConfig` 输出 `node_type=tuic`，`traffic.data_dir` 增加 `/var/lib/nanmonee-node-tuic`；每个协议各持独立队列与单写者锁。
- `HandshakeController`：TUIC profile 必须携带 `tuic_identity_protocol=nanmonee-tuic-identity-v1`，缺失即拒绝；其他 Go profile 携带该字段返回 `409`。`SyncController` 对 TUIC 返回 `version=2` 的证书配置。
- `GoNodeTuicTest` 覆盖 profile/握手/同步互斥、证书绝对路径、协议字段与旧 profile 不变。

### 实机验收结果

2026-10-30 在 node-host 用真实导出订阅与两台真实客户端逐项验收（临时成员/组/套餐与流量批次已按精确 ID 清理，常驻 TUIC 节点保留为空授权）：

| 项目 | 结果 |
| --- | --- |
| Mihomo / sing-box 经 TUIC 的 TCP、外部 HTTPS、UDP | 两种客户端全部通过：TCP 110/70 字节、外部 HTTPS 200、UDP 5/3 字节；`uuid == password`，ALPN h3，`udp-relay-mode: native`，cubic，0-RTT 关 |
| 字节级计量 | A、B 各 230/146 字节，面板个人计数与探测字节逐字节一致，每批一条记录，每日用量一致 |
| 撤销隔离 | A 移组后既有流在一个拉取窗口内关闭、后续探测 short read；B 的既有流与新建探测全程不受影响 |
| 恢复与轮换 | 重新授权、连接 UUID、订阅令牌、配额、到期、停用、移组各自生效并可恢复；B 始终保留 |
| 重放与补报 | 同批重发两次返回同一 `batch_id`，篡改 409，只入库一次；SIGKILL 前落盘的待发批次重启后精确补报一次 |
| 故障 | API 密钥轮换后旧密钥被拒、换新密钥恢复；面板不可达时状态 DEGRADED 但缓存授权继续转发，恢复后回到 RUNNING；带开放流重启时流在重启边界关闭，客户端约 20 s 重连 |
| 回归 | 同构建 VLESS（TCP/HTTPS）、Hysteria2（TCP/HTTPS/UDP）、AnyTLS（TCP/HTTPS）全部通过 |

### 限制

- 授权约每 60 s 拉取，撤销不是实时保证；本次约 1—5 s 生效并关闭流，均在窗口内，不是硬上限。
- 采样间隔 10 s，SIGKILL 发生在采样窗口内会丢失该窗口未落盘字节；已落盘批次保证精确一次。
- 服务端关闭会话后客户端需重新握手；本次恢复都用新进程，未测同一进程自动重连时延。
- TUIC 一个成员只有一个凭证，轮换会让该成员所有客户端同时失效。
- 未做 GiB 级大流量、限速/设备限制、真实断电或多路复用流数压测。

## T38 Go AnyTLS 接入

T38 增加第三种协议 AnyTLS：TLS 之上的多路复用流，密码认证，UDP 经 uot v2 桥接到同一 TCP 连接。仍然「一个进程 = 一个节点身份 + 一种协议」；AnyTLS 以独立 unit、独立启动配置、独立状态目录与既有 VLESS、Hysteria2 并存，两者都没有迁移、改造或停机。验收清单见T38 验收（本地记录），构建清单见 `build-t38.json`（历史记录）。

### 版本与固定组合

| 项目 | 固定值 |
| --- | --- |
| Go agent | `nanmonee-node` / `nanmonee-nodectl` `0.4.0-t38`（构建期常量 `0.4.0-t38`） |
| 协议 | `vless`、`hysteria2`、`anytls`，一个进程只取其一；AnyTLS = TLS + 密码 + 多路复用流 |
| API 节点类型 | `node_type=anytls`（客户端类型字符串同为 `anytls`） |
| 身份协议 | 新增 `nanmonee-anytls-auth-v1`；VLESS 与 Hysteria2 的握手门禁原样保留 |
| 内核 | 官方 sing-box `v1.14.4`，提交 `c005f35300ce76427dc285481ec5695f5b179cd2` |
| 内核补丁 | `0001-vless`、`0002-hysteria2` 内容未变；新增 `0003-anytls-hot-update.patch`（`Inbound.UpdateUsers`，拒绝空用户名/密码、重名与重复密码，`nil` 清空） |
| AnyTLS 库 | sing-anytls `v0.0.11`，提交 `130d2e61b8895727bfed4942c535e91b246a9603`（MIT），加 `0001-anytls-hot-update.patch` |
| 客户端 | Mihomo `v1.19.32`、sing-box `v1.14.3`，各自读取真实导出订阅 |
| 构建 | Linux amd64-v1、`CGO_ENABLED=0`、`-tags 'with_quic with_utls'`、`-mod=readonly -trimpath -buildvcs=false` |

`node/scripts/prepare.sh` 在准备阶段校验内核与 AnyTLS 两份补丁目录的 SHA-256，并拒绝 sing-anytls 源码树中的额外改动；`test_prepare.py` 12 项覆盖（含 AnyTLS 补丁、TUIC 两份补丁、清单与未跟踪源码）。

### 身份、认证与撤权

AnyTLS 用密码认证，T38 固定用成员的**连接 UUID**（`connection_uuid`）作为密码，订阅令牌只用于下载订阅，两者轮换互不影响。内核看到的用户名不是 UUID，而是 `m{member_id}.g{generation}`：

- `generation` 只在成员重新获得授权时递增；撤权后重新授权同一 UUID 得到新代次，旧会话不能借旧代次复活。
- AnyTLS 补丁把用户表放进 `RWMutex`、维护会话注册表：`LookupUser` 在认证时校验密码与身份，`registerSession` 在建会话后二次校验，`revokeUnauthorized` 在热更新时关闭已撤权用户的会话，`cmdSYN` 发现流所属用户已消失时直接关闭，而不是继续转发。
- 热更新走 inbound 的 `UpdateUsers` 与库内 `UpdateUsers`，不重启进程、不断开其他成员；只有内核级失败才回到重建路径。
- 会话写与关闭存在竞态：撤权可能正好在一帧写一半时关闭流。补丁把 `dieErr` 改为 `atomic.TypedValue[error]`，并在真实撤权用例下通过 `-race`；该文件同时进入补丁与校验和清单。
- 证书与私钥必须是绝对路径、普通文件且对服务用户可读；启动前校验，失败即拒绝启动，不做静默降级。

### 面板接入

- `App\Enums\NodeProfile` 末尾追加 `NanmoneeGoV1AnyTls = 'nanmonee_go_v1_anytls'`，原有值一个不动；新增 `isGoAgent()`、`usesAnyTLS()`，标签为「自建 Go 节点 v1 · AnyTLS / TLS（面板托管）」。
- `NanmoneeGoV1\BootstrapConfig` 输出 `node_type=anytls`，`traffic.data_dir` 按协议用 `match` 分开：VLESS `/var/lib/nanmonee-node`、Hysteria2 `/var/lib/nanmonee-node-hysteria2`、AnyTLS `/var/lib/nanmonee-node-anytls`，三者各持独立队列与单写者锁。
- `HandshakeController`：AnyTLS profile 必须携带 `anytls_auth_protocol=nanmonee-anytls-auth-v1`，缺失即拒绝；Go VLESS/Hysteria2 携带该字段返回 `409`；未知 profile 仍 `409`。`SyncController` 对 Hysteria2 或 AnyTLS 返回 `version=2` 的证书配置。
- 订阅导出 `type=anytls`，`password` 为连接 UUID，`udp=true`；Mihomo 与 sing-box 都直读该导出，不手工改写代理定义。旧四 profile 输出逐字节不变。
- 节点表单按 `usesCertificateFiles()` 显示 TLS 证书路径/私钥路径，不出现 Reality 字段。

### 实机验收结果

2026-10-30 在 node-host 用真实导出订阅与两台真实客户端逐项验收（临时管理员/成员/套餐/组与两条临时节点已按精确 ID 清理，常驻 AnyTLS 节点保留为空授权）：

| 场景 | 结果 |
| --- | --- |
| Mihomo + sing-box 经 AnyTLS 的 TCP / 外部 HTTPS / UDP | A、B 两个成员 × 两种客户端全部通过：TCP 每请求上传 110 / 下载 70 字节，外部 HTTPS 200，UDP 5 / 3 字节 |
| 面板字节级对账 | 节点快照、面板分配计数与每日汇总逐字节一致（A 3994/14383、B 3994/14382），只有 1 条批次 |
| A 撤权，B 保持 | 既有 hold 流在 36.8 s 时被服务端关闭（约撤权后 20 s），旧会话新建流被拒；B 的既有流保持到 100 s 探针结束，TCP/HTTPS/UDP 不受影响 |
| 重新授权 A | 新客户端进程立即恢复；本次未测同一进程的自动重连时延 |
| UUID 轮换 | 旧 UUID 失效，B 不变，新订阅包含新 UUID 并可连 |
| 订阅令牌轮换 | 旧 URL `401`，新 URL `200`，既有连接与计量不中断 |
| 配额耗尽（真实流量） | 配额设为当前用量 + 300 字节，再传一轮后撤权；B 不受影响；恢复配额后可连 |
| 到期 / 停用 / 移出访问组 | 三者均在下一轮拉取后撤权，B 正常；逐项恢复后可连 |
| 持久重发幂等 | 同批次 ID 同内容重放返回原批次、计数不变；同 ID 篡改内容 `409`；该批次仍 1 行 |
| SIGKILL / 重启 | 强杀前 1 条 pending 批次保留，重启后精确补报一次（+1997 / +7214），无重复入账，`runtime_id` 更新 |
| API 密钥轮换 | 旧密钥使节点 `DEGRADED` 并清空授权、保留队列；换新密钥重启后 `RUNNING`，流量恢复 |
| 面板不可达 | 阻断面板 IP 的 443 期间状态 `DEGRADED`、保留最后授权，TCP/UDP 继续可用、外部 HTTPS（example.com / Cloudflare trace）200；恢复后 `RUNNING` 且 pending 清空 |
| 运行中重启 | 重启时既有流被断开（hold 在 15.2 s 关闭），重启后两个客户端新建 TCP/UDP/HTTPS 均正常 |
| 同构建 VLESS 回归 | `0.4.0-t38` 二进制以临时 VLESS 节点运行，两种客户端 TCP/HTTPS/UDP 全部通过，随后删除该节点与 unit |
| 同构建 Hysteria2 回归 | `0.4.0-t38` 二进制以临时 Hysteria2 节点（UDP 10543）运行，两种客户端全部通过，随后删除该节点与 unit |

### 限制

- 授权每 60 s 拉取一次，撤权不是实时保证；36.8 s 的流关闭与约 20 s 的撤权延迟都在该窗口内，不是硬上限。
- 服务端关闭会话后，客户端需要重新握手；本次恢复都用新客户端进程，未测量同一客户端进程的自动重连时延（Hysteria2 实测 90 s 内未恢复，AnyTLS 未测）。
- UDP 只统计 uot 桥中的有效载荷字节（请求 5 / 应答 3），不统计 TLS/多路复用开销；未认证的 UDP 表现为超时而不是明确错误。
- 空授权的常驻节点报告 `RUNTIME_STATE_EMPTY`（进程健康、无成员），加入成员后为 `RUNTIME_STATE_RUNNING`，与验收时的状态一致。
- 未做 GiB 级大流量、限速/设备限制、真实断电、AnyTLS padding 参数与多路复用流数压测。
- 一个进程仍只服务一个节点身份；三协议并存是三个独立 unit，而不是一个进程服务三种协议。


## T37 Go Hysteria2 接入

T37 在 T36 的 panel-owned 运行时上增加第二种协议 Hysteria2，仍然保持「一个进程 = 一个节点身份 + 一种协议」：同一进程不会同时服务 VLESS 与 Hysteria2，`nanmonee-node` 的配置用 `Config{Protocol, Vless, Hysteria2}` 明确二选一。原有 VLESS 常驻节点没有迁移、没有改造、也没有停机；新协议以独立 unit、独立启动配置、独立状态目录并存。验收清单见T37 验收（本地记录），构建清单见 `build-t37.json`（历史记录）。

### 版本与固定组合

| 项目 | 固定值 |
| --- | --- |
| Go agent | `nanmonee-node` / `nanmonee-nodectl` `0.3.0-t37`（构建期常量 `0.3.0-t37`） |
| 协议 | `vless` 与 `hysteria2`，一个进程只取其一；Hysteria2 = QUIC + TLS + 密码认证 |
| API 节点类型 | `node_type=hysteria`（客户端类型字符串仍为 `hysteria2`） |
| 身份协议 | 新增 `nanmonee-hysteria2-identity-v1`，VLESS 与旧握手门禁原样保留 |
| 内核 | 官方 sing-box `v1.14.4`，提交 `c005f35300ce76427dc285481ec5695f5b179cd2` |
| 内核补丁 | `0001-vless-hot-update.patch` 内容未变；新增 `0002-hysteria2-hot-update.patch`（Hysteria2 用户热更新与旧会话认证/流门禁） |
| QUIC 依赖 | sing-quic 固定提交 `7e0a5869a5f49ed0a685143345dfda0448bbc708` + `0001-hysteria2-hot-update.patch`（`userAccess` 读写锁、会话认证状态、流/UDP 授权检查） |
| 客户端 | Mihomo `v1.19.32`、sing-box `v1.14.3`，各自读取真实导出订阅 |
| 构建 | Linux amd64-v1、`CGO_ENABLED=0`、`-tags 'with_quic with_utls'`、`-mod=readonly -trimpath -buildvcs=false` |

`with_quic` 对 Hysteria2 是硬要求；`with_utls` 保留以维持 VLESS 回归。`0002` 与 sing-quic 补丁分开存放，`node/scripts/prepare.sh` 在准备阶段同时校验两个补丁文件的 SHA-256，任一文件被额外修改即失败（`test_prepare.py` 7 项覆盖）。

### 身份、认证与撤权

Hysteria2 用密码认证，T37 固定用成员的**连接 UUID**（`connection_uuid`）作为密码，订阅令牌只用于下载订阅，两者轮换互不影响。内核看到的用户名不是 UUID，而是 `m{member_id}.g{generation}`：

- `generation` 只在成员重新获得授权时递增，因此在撤权后重新添加同一 UUID 会得到新代次，旧 QUIC 会话不能借旧代次复活。
- 认证表与计量都以这个身份为键：`tracker` 从 `metadata.User` 取字节数，撤销时按身份关闭已建立的流，并在 sing-quic 层拒绝该会话上新建的流与 UDP 会话。
- 热更新走 `hysteria2.Service[string].UpdateUsers` 与 sing-quic 的认证映射，不重启进程、不断开其他成员；普通授权变化只更新用户表，只有内核级失败才回到重建路径。
- 证书与私钥必须是绝对路径、普通文件且对服务用户可读；启动前校验，失败即拒绝启动，不做静默降级。

### 面板接入

- `App\Enums\NodeProfile` 末尾追加 `NanmoneeGoV1Hysteria2 = 'nanmonee_go_v1_hysteria2'`，原有值一个不动；`usesCertificateFiles()`、`usesHysteria2()`、`apiNodeType()`（`hysteria2` → `hysteria`）按 profile 判断。
- `NanmoneeGoV1\BootstrapConfig` 输出 `node_type=hysteria`；`traffic.data_dir` 按协议分开：VLESS 仍为 `/var/lib/nanmonee-node`，Hysteria2 为 `/var/lib/nanmonee-node-hysteria2`。两个进程各自持有独立队列目录与单写者锁，避免同一 `data_dir` 下两个 agent 争用 spool。
- `XboardNode113\BootstrapConfig::nodeType()` 经 `apiNodeType()` 映射，未知 profile 仍 `409`；`HandshakeController` 要求 Hysteria2 profile 携带对应 capability，非 Hysteria2 的 Go profile 若声明 Hysteria2 即拒绝；`SyncController` 对 Hysteria2 返回 `version=2` 的证书配置。旧四 profile 的输出逐字节不变。
- 节点表单按 `usesCertificateFiles()` 切换 TLS 字段集（证书路径/私钥路径），Reality 字段不再出现；Hysteria2 使用真实证书而不是 Reality。

### 实机验收结果

2026-10-30 在 node-host 用真实导出订阅与两台真实客户端逐项验收（临时管理员/成员/套餐/组均已按精确 ID 清理，Hysteria2 常驻节点保留）：

| 场景 | 结果 |
| --- | --- |
| Mihomo + sing-box 经 Hysteria2 的 TCP / 外部 HTTPS / UDP | 两者均通：TCP 每请求上传 110 / 下载 70 字节，外部 HTTPS `HTTP/1.1 200 OK`，UDP 回显成功 |
| 面板字节级对账 | 节点 `GetUsageSnapshot` 与面板分配计数逐字节一致（A 2046/6732、B 3652/13183），每日汇总 5698/19915，批次 2 条 |
| A 撤权，B 保持 | 撤权后 16 s 内既有流被关闭，旧 QUIC 会话上的新流被拒（0 字节），B 的既有流与新建 TCP/HTTPS/UDP 全部正常 |
| A 恢复 | 重新授权后新会话可连；**同一客户端进程不会自动重建被服务端关闭的会话**，需要客户端重新建链（本次重启客户端后恢复） |
| UUID 轮换 | 旧 UUID 在下一轮拉取后失效，新订阅包含新 UUID 并可连，B 不受影响 |
| 订阅令牌轮换 | 旧订阅 URL `401`，新 URL `200`，既有连接与计量不中断 |
| 配额耗尽（真实流量） | 配额设为当前用量 + 300 字节，继续传输后触发撤权；恢复配额后可连 |
| 到期 / 停用 / 移出访问组 | 三者均在下一轮拉取后撤权，B 正常；逐项恢复后可连 |
| 持久重发幂等 | 同一批次 ID 与内容重放返回原批次、个人计数不变；篡改任一字节返回 `409`；库中该批次仍只有 1 行 |
| SIGKILL / 重启 | 重启前 6 个待发批次全部保留，重启后精确补报为 6 条新批次，无重复入账；`runtime_id` 更新、授权摘要不变 |
| API 密钥轮换 | 旧密钥使节点转 `DEGRADED` 并撤空成员；换新密钥重启后恢复 `RUNNING`，待发批次补报 |
| 面板不可达 | 断网期间保留最后授权（流量继续可用）、状态 `DEGRADED` 且记录网络错误；恢复后自动回 `RUNNING` 并清空 pending |
| 同构建 VLESS 回归 | 同一 `0.3.0-t37` 二进制以临时 VLESS 节点运行，Mihomo 与 sing-box 的 TCP/HTTPS/UDP 全部通过 |

### 限制

- 授权默认每 60 s 拉取一次，撤权不是实时保证；本次实测撤权生效 16 s 属于该窗口内的正常值，不是硬上限。
- 同一客户端进程在服务端关闭其 QUIC 会话后不会立即重新握手（Mihomo 实测 90 s 内未恢复），需要客户端重新建链；这是客户端会话复用行为，不是节点放行旧凭证。节点侧保证的是旧会话新流被拒、新会话按新代次认证。
- UDP 只统计有效载荷字节（请求 5 / 应答 3），不统计 QUIC 头与重传开销；Hysteria2 的 UDP 语义是静默丢弃，失败表现为超时而不是明确错误。
- 未做大流量 GiB 级矩阵、限速/设备限制、实时推送、真实断电（用 SIGKILL 与只读目录作为代理）；面板已入账但确认丢失的窗口复用 T36 的幂等机制，本次以「同 ID 重放 / 篡改 409」验证，未重新构造 ACK 丢失竞态。
- 原 VLESS 节点没有转换，也没有双协议进程；Hysteria2 与 VLESS 的并存是「两个独立 unit」而不是一个进程服务两种协议。

## T36 审查修复

本地修复版为 `0.2.2-t36-reviewfix1`，agent 版本常量与构建清单一致。见审查验收（本地记录）及构建清单（历史记录）。本轮按用户要求审查、修复并提交；没有推送、发布或操作两台服务器，下方 `0.2.1-t36-spoolfix` 部署记录仍是此前验收结果。

- 退出先关闭内核及连接，再最终采样、有限时上报；主进程等待 worker 完成后才释放队列锁。最终落盘/上报错误会记录到日志。
- 配置/用户拉取与流量上报的 401/403/409 都立即清空授权和 ETag、保留原批次；撤权先关闭授权门禁，即使内核更新失败也不保留旧 TCP/UDP。
- 缺失或为 `null` 的 `users`、缺少协议/transport/flow 的配置响应视为通信故障，保留最后成功授权；只有明确的 `users: []` 才表示清空。显式不支持的 flow 会拒绝，避免静默改成 Vision。
- 损坏队列在完整字段、身份、版本及检查点校验通过前不接管；`{}` / `null` / 缺字段文件不会被初始化默认值覆盖。
- 10 秒采样仅持久化，60 秒上报每轮最多 16 批；整轮网络请求共享 20 秒期限，退出上报共享 10 秒期限。满队列先处理原批次，成功腾出空间后立即保存等待样本，失败仍保留原错误类型及调用方所有权。
- 版本化 systemd 模板同步为面板托管，移除 `ExecStartPost` 并声明 `StateDirectory=nanmonee-node` / `StateDirectoryMode=0700`；去掉未使用的 `ApplyPanel` 布尔参数及 worker observer 配置。

关键路径已先复现失败，再验证修复：不完整用户/队列、上报拒绝、最终上报前仍接入、内核撤权失败。另补等待最终采样、采样/上报分离和真实容量的满队列回归。Go 全套 race、受影响内核 VLESS race、vet、gofmt、5 项准备脚本测试，tamadock PHP 702 项 / 6236 断言及 166 文件 Pint 检查全部通过；两个 Linux amd64 产物在独立源码副本重建一致。

本轮没有修改 PHP 或页面、没有重跑远程双客户端流量/布局/断电矩阵。发布时需携带新构建清单并保留现有配置、队列和共享数据；T37 仍待开始。

## T36 面板接入与可靠上报

T36 交付 `0.2.1-t36`（agent 版本常量 `0.2.0-t36`）。节点从面板取得真实启动配置与有效成员，按持久批次准确上报，并遵守既有权益规则。验收清单见T36 集成验收（本地记录），构建清单见 `build-t36.json`（历史记录）。

### 版本与固定组合

| 项目 | 固定值 |
| --- | --- |
| Go agent | `nanmonee-node` `0.2.1-t36`（构建期常量 `0.2.0-t36`） |
| 后端协议 | `nanmonee-node-v1`（握手新增 `node_backend_protocol` / `node_backend_version`） |
| 计量 / 访问协议 | `nanmonee-traffic-v1` / `nanmonee-access-v1`（不变） |
| 新 profile | `nanmonee_go_v1_vless`，显示名「自建 Go 节点 v1 · VLESS / Reality / Vision（面板托管）」 |
| 内核 | 官方 sing-box `v1.14.4`，提交 `c005f35300ce76427dc285481ec5695f5b179cd2`，补丁 `0001-vless-hot-update.patch` 内容未变 |
| 协议 | 仅 VLESS / TCP / Reality / `xtls-rprx-vision`，保留 XUDP |
| 构建 | Linux amd64-v1、`CGO_ENABLED=0`、`-tags 'with_quic with_utls'`、`-mod=readonly -trimpath -buildvcs=false` |

`with_quic with_utls` 不是可选项：缺少它们时 `kernel_test.go` 会因 Reality 需要的 uTLS 未编入而失败，`runtime` / `worker` 测试则报 `VLESS configuration` 应用失败。任何临时测试命令都要带这两个标签，否则得到的是假失败。

### 面板接入

不新增独立后端框架，也不改 `SyncController`、`TrafficReportController`、`SaveNodeRequest` 或 `routes/api.php`：

- `App\Enums\NodeProfile` 追加 `NanmoneeGoV1Vless = 'nanmonee_go_v1_vless'`（枚举末尾，旧值不变），并提供 `isGoAgent()`、`backendProtocol()`、`usesReality()`。
- `App\NodeBackends\NanmoneeGoV1\BootstrapConfig` 生成启动附件 `{panel, agent, traffic}`，常量 `BACKEND_PROTOCOL=nanmonee-node-v1`、`KERNEL=singbox`、`DATA_DIR=/var/lib/nanmonee-node`。附件**故意不含 `control` 段**，gRPC secret 不离开节点主机。
- `App\NodeBackends\XboardNode113\BootstrapConfig::nodeType()` 只增加 Go profile → `vless` 映射，旧四协议的输出逐字节不变。
- 握手分流：`HandshakeController` 在原三项校验**之后**追加 Go 分支；非 Go 后端若携带 `node_backend_protocol` 一律 `409`。旧组合的契约没有被放宽。
- `NodeController::downloadApiConfig()` 用 `getRawOriginal('profile')` 解析枚举，`NodeProfile::tryFrom` 失败即 `409`，未知 profile 明确失败而不是回落到旧后端。
- 节点表单的 Reality 字段集改为按 `usesReality()` 判断，并对 Go profile 显示面板托管提示。

### worker 与 gRPC

`internal/worker` 是唯一授权写入方：握手 → 60 秒拉取配置/用户 → 10 秒采样落盘 → 60 秒上报、每轮最多发送 16 批。`internal/runtime` 增加了面板所有权模式：

- 面板模式在首次成功快照之前**不启动内核**，本机 `config.json` 只保留 `control` / `panel` / `agent` / `traffic`，不再有 `vless` 段。
- 外部 `ApplySnapshot` 永久返回 `FailedPrecondition`；`GetStatus` / `GetUsageSnapshot` 保持可用。
- 明确拒绝（401/403/409）→ `RevokeAll`：保留内核与配置、清空成员、写入 `lastError`，状态转 `RUNTIME_STATE_DEGRADED`。网络错误、5xx、解析失败则保留最后成功授权并报错，绝不伪造空快照。
- 配置与授权摘要沿用稳定身份；`runtime_id` 每次重启都会变化，重启后从零计数。

### 持久队列

按 T14 已验证的算法移植，代码带 MPL-2.0 来源标注：

- 队列目录 `<data_dir>/nanmonee-traffic-v1/<sha256(panel.url|node_id|node_type)>`，目录 0700、`pending.json` 0600、flock 单写者。身份不含 API 密钥，轮换密钥不丢队列。
- 检查点与 pending 批次放在同一份原子状态文件里：临时文件 → 文件 fsync → 原子 rename → 目录 fsync。rename 成功而随后的 fsync 报错时按实际状态恢复，不会把流量加回内存再造一个批次。
- 只有新批次被持久接管后才推进检查点；已发送批次的 ID、采样窗口与业务内容保持不变，新流量进入后继批次。
- 上限沿用：状态文件 8 MiB、每批最多 1000 名成员、每轮最多 16 批、正文不超过 262144 字节。满队列时先处理已持久批次，未接管的新流量由累计计数与检查点差值保留。
- 仅精确 200 且返回 `protocol` 与 `batch_id` 都匹配时才删除；409 内容冲突保留证据，不重新编号掩盖。损坏文件、身份不符、锁被占用时明确拒绝启动，保留现场。
- 正常退出先阻止新接入、关闭连接、最终采样落盘，再在有限时间内尝试上报；网络不可达时保留待发批次，不无限阻塞退出。

`Spool` 用两把锁：`mu` 只保护状态与落盘，`drainMu` 序列化上报。上报期间**不持有**状态锁，因此面板不可达时 `GetStatus` 仍能立即返回（见下方缺陷记录）。

### 2026-10-29 实机验收

在 panel-host（面板）与 node-host（节点）两台真实机器上执行 23 个场景，全部通过。夹具为 1 个访问组、1 个 1 GiB 套餐、2 名成员、2 个 Go 节点；订阅由真实 HTTPS 端点生成，客户端为 Mihomo `v1.19.32` 与 sing-box `v1.14.3`。

| 场景组 | 结果 |
| --- | --- |
| 启停忠实 | 停止即不服务；重启后配置与授权摘要不变、`runtime_id` 更新，TCP 与 UDP 均可用 |
| 字节级计量 | 6 次往返（两客户端交替）上传 660 / 下载 420，面板增量完全相等；UDP 按载荷计 5/3 |
| 撤销与恢复 | 撤权后既有连接被关闭、新连接被拒；两条探测均在一个拉取周期内失效，重新授权后恢复 |
| 配额耗尽 | 用量达配额后一个拉取周期内失效，另一名成员不受影响 |
| 重置 | 用量重置清空计数、后续流量继续精确计量 |
| 重放幂等 | 同批次重发返回 200 且不重复计费；同批次改内容返回 409；面板增量仍只有一份 |
| 跨节点共享配额 | 第二条节点的合法批次计入同一成员用量，增量为 8192 |
| 三次 SIGKILL | 每轮客户端 440/280，面板增量逐轮精确相等，进程均恢复为 `RUNTIME_STATE_RUNNING` |
| 面板不可达 | 期间仍服务并排队；20 次 `status` 调用 0 次失败；恢复后精确补报并清空 pending |
| 只读数据目录 | `chmod 0500` 后不丢账，恢复可写后补齐 |
| API Key 轮换 | 面板轮换后节点以新密钥继续工作并继续计量 |
| 真实订阅 | 两种格式 × 两种客户端四组均可用；到期、账户停用、移出访问组、UUID 轮换、订阅令牌轮换分别验证失效与恢复 |

撤销类变更的实测生效时间：到期 54.8 s、停用账户 60.1 s、移出访问组 60.0 s、UUID 轮换 56.3 s；恢复为 25.4 / 55.5 / 58.2 s。这些是观测值，不是硬性上限——默认 60 秒拉取周期决定了下界。

### 验收中发现并修复的缺陷

| 缺陷 | 症状 | 根因与修复 |
| --- | --- | --- |
| `spool` 状态锁跨网络持有 | 面板不可达时 `status` 间歇 `DeadlineExceeded` / `RST_STREAM CANCEL`（场景 8b 发现） | `Report` 在 `s.mu` 内做最长 20 s 的 HTTP 往返；改为锁内封样、锁外 drain，drain 用独立互斥量并仅在读队首/提交删除时短暂取状态锁，删除前复核批次 ID。回归测试 `TestStatusStaysResponsiveWhileAPanelReportIsStalled` |
| 部署架构错误 | systemd `Exec format error`（`status=203/EXEC`） | 首次重建用了宿主默认架构；改走 `node/scripts/build.sh`，它固定 `GOOS/GOARCH/GOAMD64` |

### 限制

- 冷启动且面板不可达时，31470 端口在首次快照成功前不可达——这是「没有有效授权就不放行」的必然结果。
- 面板托管模式下外部 `ApplySnapshot` 永久 `FailedPrecondition`，只有查询类 RPC 可用。
- SIGKILL 或断电只丢失「自最后一次成功持久接管以来」的窗口，不宣称零丢失。
- 已部署 `0.2.1-t36-spoolfix` 在约 10 s 节拍上报；本地审查修复版恢复约定的 10 s 采样 / 60 s 上报。授权默认每 60 s 拉取，慢请求及故障可延长周期，撤销不是实时的。
- 未覆盖：大流量 GiB 级矩阵（配额耗尽用等于当前用量的字节预算）、限速/设备限制、实时推送、Hysteria2/AnyTLS/TUIC、真实断电（用 SIGKILL 与只读数据目录作为代理）。

## T35 审核修复

基线 `0.1.1-t35`，见修复构建清单（历史记录）及审核修复验收（本地记录）。原 `0.1.0-t35` 清单与下方首轮实机记录作为历史保留。

- Reality short ID 的解码长度上限修正为 8 字节。原校验放行 9—16 字节会在内核的固定数组解码处 panic；真实 gRPC 回归在修复前复现，修复后明确返回 `InvalidArgument`，原状态与监听保持。
- 构建准备脚本校验两个补丁后文件的完整 SHA-256，并在应用前拒绝未跟踪文件。五项独立临时源码测试覆盖首次/重复准备、已补丁文件内额外修改、其他文件修改及前后未跟踪文件；旧脚本有两项失败，修复后全过。
- 全套 Go race、vet、gofmt、受影响内核 VLESS race、两份二进制独立复建一致通过。`panel-host` 独立端口重跑完整双客户端矩阵，新增 9/16 字节非法 short ID 下既有 TCP/UDP 与状态保持场景全部通过；临时秘密清理，日志命中 0，原 Xboard PID 935 与站点健康保持。

用户 2026-10-29 已另行授权把最新代码部署到 `panel-host.example.com` 的现有站点，并明确子节点部署到 **`node.example.com`**。两项均已部署；下文 2026-10-28 的同机隔离边界描述首轮 T35。当前部署证据见双机发布清单（本地记录）。

## 2026-10-28 首轮隔离验收边界

按用户 2026-10-28 当时指定，T35 实机调试在 `panel-host.example.com` 进行。该主机同时运行生产站点 `https://panel.example.com`，但本次只在 `/opt/nanmonee-t35-20261028` 和独立空闲端口使用合成成员配置：不读取或修改业务数据库，不修改、重启或切换现有 Xboard-Node、HAProxy、Caddy、PHP、PostgreSQL、Valkey、Horizon 或调度器，不建立常驻服务。`node.example.com` 的既有工具和历史环境记录保留，不是该首轮验收目标。

T35 不修改 PHP、数据库、面板 UI 或节点 profile，不实现面板 worker、持久批次、断电恢复或额度联动，不使用生产订阅。实机连接配置均由验收脚本临时生成。

## 固定组合（T35 基线）

| 项目 | 固定值 |
| --- | --- |
| Go agent / API | `nanmonee-node` `0.1.1-t35` / `nanmonee-node-v1` |
| 内核 | 官方 sing-box `v1.14.4`，提交 `c005f35300ce76427dc285481ec5695f5b179cd2` |
| 内核适配 | `0001-vless-hot-update.patch`（历史记录），稳定字符串身份、完整用户热更新及不可变认证快照 |
| Go 工具链 | Go `1.26.8`，固定镜像 `golang@sha256:eb36c1664dd974cde625f736e02c204383deebe03977365caaec5bf49f794348` |
| gRPC / Protobuf | gRPC `v1.79.1`、Protobuf `v1.36.11`；protoc `33.1`、`protoc-gen-go v1.36.11`、`protoc-gen-go-grpc v1.5.1` |
| 客户端 | Mihomo `v1.19.32`、sing-box `v1.14.3` |
| 协议 | 仅 VLESS / TCP / Reality / `xtls-rprx-vision`，保留 XUDP |
| 发行构建 | Linux amd64-v1、`CGO_ENABLED=0`、`with_quic with_utls`、`-mod=readonly -trimpath -buildvcs=false` |

当前输入和产物摘要见 `build-t36.json`（历史记录）；T35 的原 `build-t35.json`（历史记录） 与 `build-t35-fix1.json`（历史记录） 保留为历史。官方许可证保留在补丁目录；`.cache/` 的源码和 `.build/` 的二进制不进入 Git。

## 构建与生成

在 **`arukas/nanmonee-node`** 的 `node/` 目录执行（迁移前的本节命令 `rtk node/scripts/*.sh` 指向面板仓库根目录，已不再适用）：

```sh
rtk ./scripts/prepare.sh
rtk ./scripts/generate-proto.sh
rtk ./scripts/build.sh
```

准备脚本只接受固定官方提交。补丁尚未应用时先检查再应用；已经完整应用时幂等退出；遇到其他未识别修改会拒绝覆盖。生成脚本固定 protoc 归档摘要和两个插件版本，已验证重生成文件摘要不变。独立副本已重新克隆官方源码、应用补丁并构建，两个二进制与首次构建的 SHA-256 完全一致（`nanmonee-node` `14f0fd72…`、`nanmonee-nodectl` `07b06624…`）。

## 运行时与 gRPC

`nanmonee.node.v1.NodeControl` 提供三个 RPC：

| RPC | T35 行为 | T36 面板托管行为 |
| --- | --- | --- |
| `GetStatus` | 返回 agent/API/core 版本、支持协议、`runtime_id`、`state_revision`、运行/空/降级状态及配置和授权摘要；不返回 UUID、Bearer secret 或 Reality 私钥 | 增加 `panelOwned`、`backendProtocol`、队列积压摘要；面板不可达期间仍须立即返回 |
| `ApplySnapshot` | 校验预期 runtime/revision、presence、固定 VLESS 配置和完整用户快照；串行应用，支持空启动、清空、轮换、撤权和恢复；重复当前快照不重复重载 | 永久 `FailedPrecondition`，仅查询可用 |
| `GetUsageSnapshot` | 返回本 runtime 内按稳定成员 ID 保存的不清零累计上传/下载；不代表面板已入账 | 同左；面板入账以 `pending.json` 与上报确认为准 |

gRPC 仅接受显式回环地址，使用独立 Bearer secret 和 1 MiB 请求上限，不开放反射。启动 JSON 必须是 0600/0400 的常规文件；secret 不通过命令行或 URL 传递。`nodectl` 复用同一配置文件，支持 `status`、`usage` 和 `apply`。

成员在内核中使用 `m<成员ID>.g<代次>` 的非秘密稳定身份，不再以用户数组下标关联旧会话。热更新前先限制移除/轮换身份并关闭其 TCP/UDP，新增身份在安装成功前保持拒绝。普通校验失败不改变状态；进入撤权后发生错误时不复活旧授权，状态转为 degraded。配置变更允许重建监听并影响连接，不把它当作用户热更新；修复配置后需显式重试。VLESS 热更新先构造不可变认证 service，再以短时指针锁替换，连接 handler 不持有该锁，避免其他成员的 XUDP 生命周期阻塞更新。tracker 的授权检查与连接注册使用同一锁，撤权后迟到注册仍被拒绝；Close 幂等且不在关闭回调所需锁内执行。

TCP/UDP 使用真实复制与解包回调计量，UDP 覆盖缓存数据报和快速复制路径；撤权、轮换和同进程配置重建不删除成员累计计数。计数溢出会明确报错，不会截断或回绕。

## 自动化检查

T36 已完成：

- `go test -mod=readonly -tags 'with_quic with_utls' ./...`；
- `go test -mod=readonly -race -p=2 -count=1 -tags 'with_quic with_utls' ./...`；
- `go vet -mod=readonly -tags 'with_quic with_utls' ./...`；
- `gofmt -l api cmd internal` 为空；
- `node/scripts/prepare.sh` 与独立副本复建，两份二进制摘要一致；
- `composer format` / `composer format:check` 通过（166 文件）；
- PHP 全套测试 `702 passed / 6236 assertions`，含新增 `GoNodeProfileTest` 与 `GoNodeHandshakeTest`。

Go 测试经过真实 TCP gRPC 传输和真实 sing-box 实例，覆盖鉴权、缺失/非法/超限消息、旧 runtime/revision、取消后状态核对、空启动、清空恢复、并发应用、稳定身份、撤权迟到注册、重复 Close、失败热更新、失败配置重建、UDP 非对称与缓存复制、累计计数及溢出。另有确定性阻塞 handler 回归：其他成员连接处理期间，用户更新不得等待其结束。T36 新增面板契约测试：握手双向协议确认、未知组合拒绝、304 复用、拒绝状态区分、密钥轮换与队列身份不变，以及上报期间状态查询不被阻塞。

## 2026-10-28 首轮实机验收（历史）

实机脚本为 `t35_vps_acceptance.py`（历史记录），只使用合成配置，最终构建 SHA-256 为 `1362000c32ba17dede905a198954c79f22cf60d9514994e333a0ba5a9098e9ca`。完整机器可读结果见 `t35-go-node-vless.json`（本地记录）。

| 场景 | 最终结果 |
| --- | --- |
| 空用户启动 | 两种客户端的 A/B 均拒绝；首次非空快照恢复 |
| Mihomo A/B、sing-box A/B | 四组均通过原始 TCP、外部 HTTPS 和 XUDP；每次 TCP 上传 81 / 下载 70 字节、UDP 上传 5 / 下载 3 字节，gRPC 累计计数精确匹配 |
| A 撤权、B 保持 | 两种客户端的 A 既有 TCP/UDP 均关闭且新连接拒绝，B 的既有 TCP/UDP 继续可用；A 尾部 4/3 字节保留，观测耗时分别约 0.010 / 0.016 秒 |
| UUID 轮换与恢复 | 旧 UUID 的既有和新连接均失效，新 UUID 恢复；B 保持。场景计时约 5.37 / 5.24 秒，包含旧连接拒绝探测超时，不作为断连硬上限 |
| 配置失败 | 实际占用新端口时返回错误并显示 degraded；移除的 A 不复活，释放端口后显式修复成功，随后恢复原端口与双方授权 |
| 清理 | 临时进程和测试端口全部停止，私密配置删除，日志秘密扫描命中 0；原 Xboard-Node PID 935 与既有服务保持，生产 `/up` 为 200 且 TLS 校验通过 |

实机首次发现 XUDP 处理会长时间持有认证读锁，使其他成员的 UDP 生命周期阻塞热更新。已增加修复前失败的阻塞 handler 回归，并改为不可变认证 service 快照加短时指针锁；最终构建重跑上述完整矩阵通过。验收编排中合成路由直连和跨客户端 UUID 代次问题也已修正，未用这些测试配置问题替代或掩盖内核验证。

## 限制

累计计数只存在于当前进程，重启生成新 `runtime_id` 并从零开始；面板入账以持久批次为准。配置变更允许重建监听并断开既有连接，只有用户热更新保证其他成员连接保持。T36 已覆盖真实面板附件/双格式订阅直载、持久批次、面板原子入账、强杀与面板不可达恢复、只读数据目录、配额耗尽与重置、跨节点共享配额、订阅与令牌轮换；T37/T38 分别把 Hysteria2、AnyTLS 纳入同一套机制（见上表）。TUIC 已由 T39 覆盖，四种协议由 T40 统一回归。未覆盖限速、设备限制、实时推送、真实断电与 GiB 级大流量矩阵。下一步是生产发布（必须另立任务）；内核补丁的最后 6 项缺陷已在 T41 修复。
