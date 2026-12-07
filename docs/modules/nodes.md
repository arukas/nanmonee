# 节点配置管理（T10）

## N1-4 生产状态（2026-11-05）

VPS 层级、四值协议、自研 API 与按节点 ID 部署已配套发布。生产节点 31—34 归属 VPS 1，四种协议常驻；无临时成员、分配、访问组或额外实例。原有非节点业务逐表摘要与迁移前备份一致，节点 ID 高水位继续保留。当前空授权，管理员需绑定业务访问组并配发成员才能获得订阅。

版本在 2026-11-17 由升级器更新为 `0.11.0-n1`（31—34 同一秒上报新版本与整机数据，见 N4-1（本地记录）），此前的 `0.10.0-n1` 是该段生产状态的当时记录。

发布、桌面/窄屏页面与跨机验收见 N1-4（本地记录）；部署修复见 [复审报告](../reports/n1-review.md)。


日期：2026-10-17。T10 已完成，自动化测试、生产构建、VPS 固定内核配置冒烟及管理员真实页面验收通过。后续调试按用户要求统一使用 `node.example.com`，见 调试环境（本地记录）。

2026-10-21 更新：已接入 VLESS（Reality + `xtls-rprx-vision`）、[Hysteria2 / TLS](hysteria2.md)、[AnyTLS / TLS](anytls.md) 和 [TUIC v5 / TLS](tuic.md)，表单只显示并启用所选协议的参数，已有节点不能更换协议。白名单仅限这四种协议。

2026-11-04 N1-1 更新：节点改为归属 VPS，必须先有 VPS 再创建节点；同一 VPS 可有多个相同或不同协议节点。`profile` / `server_address` 被 `protocol` / 可空 `connect_address` 取代，`transport` 由协议生成；管理入口与模块说明见 [VPS 管理](vps.md)。

## 管理流程

管理员从「节点配置」进入 `/nodes`，可列表、创建、编辑、单独启停。新配置默认停用，启用只表示面板配置状态，不表示服务器已部署或代理可用。节点鉴权、有效用户同步及可靠上报分别见 [T12](node-api-auth.md)、[T13](node-sync.md)和 [T14](node-traffic.md)；既有连接强制断开见 [T15](node-access.md)，最后通信和 180 秒超时状态见 [T16](node-communication.md)，双格式订阅见 [T18](subscriptions.md)、[T29](hysteria2.md)、[T30](anytls.md)及 [T31](tuic.md)。

维护已登记的 [固定联调组合](../node-integration.md)：VLESS 使用 [T27 Vision 修复构建](node-backend-build.md)，Hysteria2 使用独立的 [T29 身份修复构建](hysteria2.md)，AnyTLS 使用独立的 [T30 认证修复构建](anytls.md)，TUIC 使用独立的 [T31 身份/认证修复构建](tuic.md)，均保留流量队列目录。VLESS 新建默认 SNI/握手目标为实测通过的 `www.apple.com`，Hysteria2 / AnyTLS / TUIC 填写自己的证书域名与文件路径。协议以 `NodeProtocol` 四值枚举保存，数据库 CHECK 只允许这四值；不保存外部配置包或旧 `profile` 标识。

- 所属 VPS：创建后不可更换；VPS 必须先存在。
- 节点名称：必填，最多 100 个字符。
- 连接地址覆盖（可选）：ASCII 域名、IPv4 或不带方括号的 IPv6，最多 253 个字符；留空继承 VPS 公网地址，填写后仅该节点使用。不含协议、端口或路径，域名转小写，不执行 DNS 查询。
- 节点端口：1–65535 的整数，同时作为该实例的监听和客户端连接端口。同一 VPS 内按传输区分：TCP 节点之间、UDP 节点之间 `(vps_id, transport, port)` 唯一，同号 TCP 与 UDP 可并存；停用节点仍占用端口。
- TLS / Reality SNI：有效域名；VLESS 默认 `www.apple.com`，Hysteria2 / AnyTLS / TUIC 填证书覆盖的域名。
- 握手目标及端口：域名或 IPv4、1–65535，VLESS 默认 `www.apple.com:443`。固定后端的 `dest` 解析直接拆分冒号，故拒绝 IPv6 目标字面量；节点连接地址仍支持 IPv6。依据为 [固定后端配置构建器](https://github.com/cedar2025/Xboard-Node/blob/0a29338e1f102a462363ce3527417029f89bab28/internal/kernel/singbox/config.go)。
- Hysteria2 / AnyTLS / TUIC 可在「面板证书」下拉选择已签发证书，或留空后填写节点上的证书/私钥绝对路径。两种来源互斥；路径各最多 1024 字符且不含控制字符。托管证书必须覆盖当前 SNI，私钥加密保存并只下发给引用节点，详见[证书管理](certificates.md)。
- 「流量倍率」支持 0–100，最多两位小数，默认 1.00。0 表示免计费。保存时记录前后倍率，面板按新批次首次入账时的设置计算成员用量。详见[流量上报](node-traffic.md#计量来源与事务)。
- 排序：0–2147483647，数值越小越靠前，同值按节点 ID 排列；每页 15 条。
- 访问组：复用多选组件及选择校验；可清空，未选择表示没有配置成员访问范围。停用组只能保留原绑定，不能新增；省略该字段保留原绑定，明确提交空值则清空。

访问组状态在事务内重新核对，编辑前取得 SQLite 写锁后重新读取节点和绑定。修改名称、连接参数或分组不改变启停状态；启停不改变参数、密钥和分组。相同内容与相同状态的重复提交不改时间戳或新增记录。

## 密钥、权限与记录

VLESS 创建时通过 PHP Sodium 生成独立 X25519 密钥对及 8 字节随机 short ID，使用无填充的 URL-safe Base64 编码密钥。Sodium 扩展已明确列入 Composer 运行要求，未新增 PHP 包。密钥不接受表单夹带值；本项不提供私钥导出、导入或密钥轮换入口。

私钥与 short ID 使用 Laravel `encrypted` 转换写入 TEXT 字段，并从模型数组/JSON 序列化隐藏；页面不返回两者或密文。节点创建和编辑只接受已校验的管理字段，状态、操作者和生成密钥均不接受内容请求覆盖。校验失败不回填私钥或 short ID 字段；原有密码不回填规则保持有效。

`node_operations` 记录 `created`、`updated`、`enabled`、`disabled`、操作者、UTC 时间、前后公开配置、节点公钥及访问组 ID，排除私钥与 short ID。节点、绑定和记录同事务提交；记录失败则全部回滚。操作记录及绑定的受限外键保护节点、访问组和操作者，不开放 HTTP 硬删除入口。停用保留节点标识、配置和操作历史，后续流量按该标识保留。

六条管理路由均要求有效管理员，并沿用停用账号、首次改密、会话版本和 CSRF 校验。普通成员不能查看节点管理页或调用管理接口；后续订阅节点筛选单独按成员实际权益实现。

**加密数据恢复需同时保留数据库和对应 `APP_KEY`。** 调试环境的共享 `.env` 与数据库独立于代码发布目录，更新代码不覆盖密钥或数据；密钥和实际数据库不提交 Git。

## 代码入口

| 文件 | 职责 |
| --- | --- |
| `app/Enums/NodeProtocol.php` | 四值协议、传输、Reality/证书需求与旧别名映射 |
| `app/Models/Vps.php`、`VpsOperation.php` | VPS 归属、地址继承与影响审计 |
| `database/migrations/2026_11_04_100001_*`、`2026_11_04_100002_*` | VPS 表、节点重建、生成列、CHECK 与唯一约束 |
| `app/Models/Node.php` | 协议、加密、序列化隐藏、VPS/组关系与连接地址 |
| `app/Models/NodeOperation.php` | 脱敏快照和节点/操作者关系 |
| `app/Policies/NodePolicy.php` | 管理员权限 |
| `app/Http/Requests/SaveNodeRequest.php` | 归属、协议、连接地址覆盖、端口、TLS/Reality、排序及组输入校验 |
| `app/Http/Requests/UpdateNodeStatusRequest.php` | 独立启停校验 |
| `app/Http/Controllers/NodeController.php` | 生成密钥、事务变更、排序和记录 |
| `app/Services/AccessGroupSelection.php` | 复用停用组保留规则 |
| `app/Http/Controllers/VpsController.php`、`SaveVpsRequest.php`、`VpsPolicy.php` | VPS 列表、详情、创建、编辑与审计 |
| `app/Services/NodeInstallScript.php`、`resources/views/nodes/deploy.blade.php` | 节点部署说明、安装脚本与启动配置下载 |
| `routes/web.php`、`resources/views/nodes/`、`resources/views/vps/` | VPS 与节点入口、列表/表单/部署页 |
| `bootstrap/app.php` | 新增私钥、short ID 校验失败不回填 |
| `tests/Feature/NodeManagementTest.php` | 业务、密码学格式、权限、边界、脱敏与回滚验证 |

## 验收结果

- 实际增量迁移、IDE Helper、PSR-12 修复与检查通过；原应用表行数和内容摘要未变，实际新节点、组关联和节点操作记录均为 0，SQLite 完整性及外键检查通过。
- 新增 56 项测试、523 次断言通过；全套 363 项测试、3420 次断言通过，包括既有 SQLite 双进程并发回归。测试不连接实际业务数据库或 Redis；生产构建通过。
- 覆盖完整配置/启停流程、密钥对与随机性、加密密文、序列化/页面/记录不泄密、字段注入、无效组合及地址/端口/名称/排序边界、组绑定保留与清空、组状态事务内复核、重复请求、权限、审计失败回滚、排序分页、转义、404 和硬删除保护。
- 使用实际创建逻辑在全新内存库生成一次性参数，经 SSH 传至指定 VPS；OpenSSL 从私钥独立导出公钥并核对通过。固定 Xboard-Node v1.13/sing-box 以独立 standalone 配置成功启动，检查临时监听后停止，临时配置、用户 UUID 和秘密已删除。该检查验证参数能被固定内核接受，未验收面板 API、真实代理连接或流量核算。
- VPS 已运行隔离调试站点 `https://node.example.com`，Caddy、PHP-FPM 8.4、SQLite 和独立 Redis 前缀；HTTPS 健康检查及登录页为 200，`.env` 为 404，TLS 证书校验通过。使用全新隔离验收库，不复制本机真实账号、数据库或 `.env`。
- 经用户明确授权，临时管理员在该 HTTPS 站点完成空列表、新建、非法地址反馈与表单回填、地址规范化、双组绑定、启用、修改名称/排序/组、重复保存、停用及列表回显。保存配置保留启用状态，停用保留参数和组；普通成员与其他权限边界由自动化测试覆盖。
- 1280×900 桌面和 390×844 窄屏的表单、列表及导航验收通过；窄屏表格独立横向滚动，表单与列表页面宽度均为 390，无整页横向溢出。截图见 桌面表单（本地记录）、窄屏表单（本地记录）、桌面列表（本地记录）、窄屏列表（本地记录）。
- 核对四条 `created/enabled/updated/disabled` 记录的操作者、前后公开配置及组 ID，均无私钥或 short ID；重复保存不新增记录。已退出登录，精确清理两个临时账号、两个组、一个节点、关联和四条记录；隔离库对应表均为空，SQLite 完整性及外键检查通过。本机原数据、VPS 原节点及 HAProxy 进程保留，31443 无临时监听。
- VPS root 专用目录保留不含秘密的 `t10-kernel-check.json` 与 `t10-browser-check.json` 验收摘要；共享环境、数据库结构和工具保留供后续调试，临时配置及本机验收凭据已清理。

T10 交付时的下一项为 T11「成员访问凭证管理」。后续实现/验收见 [T12 鉴权](node-api-auth.md)、[T13 同步](node-sync.md)与 [T14 流量](node-traffic.md)；双格式订阅仍待 T18。启用配置不等于服务器已接入。
