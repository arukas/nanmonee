# 证书管理设计

日期：2026-12-01。范围由用户直接指定：面板补齐上传、自签和 Cloudflare DNS-01 证书；自签及 DNS-01 到期前自动续期并下发到引用节点；Hysteria2、AnyTLS、TUIC 节点可下拉选择证书；Go Agent 同步改造，验收后推送并发布 Release。用户要求直接完成，不再逐项停下来确认。

## 目标与边界

- VLESS 继续使用 Reality，不绑定 X.509 证书。
- Hysteria2、AnyTLS、TUIC（用户所称 QUIC）支持面板托管证书，同时保留既有节点文件绝对路径模式，避免没有 PEM 的历史配置被破坏性迁移。
- 管理员可上传证书链和私钥、创建自签证书、通过 Cloudflare DNS-01 向 Let’s Encrypt 申请证书，查看域名、来源、到期时间、引用节点和最近错误。
- 自签和 DNS-01 证书在到期前 30 天进入续期窗口，调度每小时检查；失败保留现有可用证书并记录安全错误，成功后递增版本，节点在既有约 60 秒配置轮询内取得新 PEM。
- 私钥、Cloudflare Token 和 ACME 账户密钥加密存储并从序列化、表单回显、审计及日志排除。证书链可以明文存储，但不进入客户端订阅。
- 首版仅支持 ASCII 域名及左侧单标签通配符，不支持 IDN、IP 证书、其他 DNS 提供商、HTTP-01、证书自动吊销或通用 ACME CA 选择。Cloudflare 使用每证书 API Token 与 Zone ID。
- 自签证书不会被公共客户端信任；订阅仅对这类证书启用 `skip-cert-verify` / `insecure`，页面明确提示降级风险。上传和 DNS-01 证书继续正常校验。

## 方案取舍

1. **采用：面板保存加密 PEM，Agent 校验后原子落盘，运行时继续使用路径。** 现有 HTTPS 轮询、ETag、配置比较和内核重建可复用，私钥不会进入 runtime 配置摘要、proto 或客户端订阅。
2. 不采用 Agent 本地 ACME：会把 Cloudflare 凭据分发到每台 VPS，无法集中展示和续期，也不符合面板统一管理。
3. 不采用只下发 PEM 给 sing-box 的 inline 配置：会扩大 runtime/proto 秘密面，并需要改动四协议内核映射；落盘可用内容寻址路径天然触发重建。
4. 不用强制替换旧路径字段：历史面板只有路径，无法生成原证书；保留兼容模式是唯一无损路径。

## 数据与管理

新增 `certificates`：名称、来源、域名 JSON、证书链、加密私钥、状态、签发/到期/最近尝试时间、最近错误、递增 revision，以及 DNS-01 所需的加密 Cloudflare Token、Zone ID 和加密 ACME 账户密钥。新增 `certificate_operations` 保存管理员创建、更新、删除和手动续期动作；系统续期结果写证书状态和最近错误，计划命令失败进入现有任务失败记录。

`nodes.certificate_id` 为可空 RESTRICT 外键。证书协议必须满足二选一：选择有效证书且旧路径为空，或不选证书且两个旧路径均非空；VLESS 的 `certificate_id` 和旧路径都必须为空。SQLite 通过保留 ID 高水位的整表重建演进 CHECK，PostgreSQL 替换 CHECK；回滚遇到仍绑定证书的节点时拒绝，不静默删除业务配置。

上传时解析 SAN、有效期并校验证书/私钥匹配。自签使用 256 位 EC 私钥、365 天有效期及完整 SAN。DNS-01 域名、Zone ID 和 Token 经验证后先入队签发；签发任务只携带证书 ID。已签发证书的来源和域名不可改，上传替换或续期不得破坏现有节点的 SNI 覆盖。已被引用的证书不可删除。

## ACME 与 Cloudflare

使用固定版本 `skoerfgen/acmecert` 3.8.x 处理 ACME v2、账户、CSR、订单和证书链；应用只实现 Cloudflare TXT 记录适配。每个 `_acme-challenge` 记录由 API 创建并记录返回 ID，清理只删除本次创建的 ID；TTL 60，发布后轮询公共 DNS 直至解析到对应值或超时，再让 ACME 触发验证。Token 需要 Zone DNS Write，Zone ID 限制作用域。外部库和 Cloudflare 均通过可替换服务隔离，测试不访问真实服务、不写入真实 DNS。

## 节点同步协议

`cert_mode=file` 完全保持现状。托管模式返回：

```json
{
  "cert_mode": "managed",
  "domain": "node.example.com",
  "certificate_id": 1,
  "revision": 3,
  "certificate_pem": "-----BEGIN CERTIFICATE-----...",
  "private_key_pem": "-----BEGIN PRIVATE KEY-----..."
}
```

新 Agent 对三种证书协议的 config 请求声明 `X-Nanmonee-Managed-Cert: nanmonee-managed-cert-v1`。面板仅对声明该能力的 Agent 返回 managed 配置，否则 409；旧 Agent 不会误把 PEM 当路径。新 Agent 仍接受旧面板的 file 配置，握手的既有协议能力不变。

Agent 在 worker 映射后、ETag 前移前验证 PEM、有效期和密钥匹配，把证书与私钥分别以内容 SHA-256 命名，临时文件 0600、写入/fsync/rename/目录 fsync 后放入 `<data_dir>/nanmonee-certs-v1/`（0700）。随后将 runtime 配置改为这两个路径。内容变化使路径变化，现有 `ApplyPanel` 重建监听；成员变化不改变路径，继续走 `UpdateUsers`。解析/能力错误按现有契约拒绝并 fail closed，磁盘临时故障保留旧监听并在后续轮询重试。首版不增加旧证书文件 GC，避免误删仍被重建/回退引用的密钥。

## 页面与订阅

管理员基础设施导航新增「证书管理」，提供列表、新建、编辑、手动续期和未引用删除。节点表单在 TLS 区域提供「节点文件路径 / 面板证书」模式及证书下拉；只列出能覆盖当前 SNI 的已签发证书，服务端再次校验覆盖与状态，不能依赖前端隐藏保证安全。

订阅数组只增加是否自签的布尔值，不下发 PEM、私钥、Token 或节点路径。Mihomo、sing-box、Quantumult X 对自签节点设置各自的跳过校验选项，其余输出保持原样。

## 验证与发布

- 先写失败回归：上传解析/匹配、域名覆盖、自签生成与续期、ACME/Cloudflare 挑战清理、权限/审计/秘密脱敏、双驱动约束、节点绑定与 capability、ETag 变化、三种订阅。
- Go 覆盖 certstore 原子写/权限/无效及过期 PEM、worker 路径替换、续期触发配置变化、仅成员更新不变、磁盘失败保留旧配置。
- 通过 SQLite、PostgreSQL、Pint、IDE Helper、前端测试与构建；Go 使用固定镜像跑 vet、race、proto 一致性、脚本测试和可重复构建。
- 进行真实面板到 Agent 的 managed TLS 联调；没有真实 Cloudflare Token 时只把外部 DNS/CA 标为模拟验收，不宣称真实签发已通过。
- 仅提交本功能，保留两个原工作区已有改动。面板推送 `arukas/nanmonee`；Agent 推送 `arukas/nanmonee-node`，以 `0.15.0` / `node-v0.15.0` 发布。是否部署生产及升级 VPS 依用户当前明确范围执行，Release 不等于生产部署。
