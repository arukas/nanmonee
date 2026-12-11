# 节点 TLS 证书管理（N10）

## 范围与入口

管理员通过「基础设施 → 证书管理」维护证书，节点表单的 Hysteria2、AnyTLS、TUIC TLS 区域可下拉选择已签发且未过期的证书。VLESS 固定使用 Reality，不绑定 X.509 证书。

三种来源：

| 来源 | 输入 | 自动续期 |
| --- | --- | --- |
| 上传 | fullchain 与未加密私钥，支持 PEM 文件或粘贴文本 | 不自动续期；编辑时同时替换两份材料 |
| 自签 | 一个或多个 DNS SAN、加密格式（默认 ECDSA P-384，可选 RSA 2048/3072/4096），支持左侧通配符 | 365 天有效期，到期前 30 天按所选加密格式自动轮换 |
| Cloudflare DNS-01 | 域名、加密格式（默认 ECDSA P-384，可选 RSA 2048/3072/4096）、32 位 Zone ID、具备该 Zone DNS Write 权限的 API Token | 通过 Let’s Encrypt ACME v2 签发，到期前 30 天按所选加密格式自动续期 |

域名按小写规范保存并去重。`*.example.com` 只覆盖 `host.example.com`，不覆盖根域或 `a.b.example.com`。上传时从 leaf 的真实 SAN 读取域名，校验有效期、密钥匹配及链上每块证书可解析；非自签 leaf-only 输入会被拒绝，必须提供包含中间证书的完整链。CA 返回的 DNS-01 证书必须恰好覆盖申请集合。列表页与管理页只读解析公开证书链，展示加密格式、签名算法、签发机构、生效/到期时间、SHA-256 指纹与逐级证书链，不展示私钥内容或私钥封装格式。节点保存时再次检查证书状态及 SNI 覆盖，前端隐藏/禁用只用于交互，不承担安全校验。

## 存储与管理规则

- `certificates` 保存域名、材料、来源、状态、有效期和递增 `revision`。私钥、Cloudflare Token、ACME 账户私钥使用 Laravel `encrypted` cast，且从模型序列化隐藏。
- 表单验证失败不回闪证书、私钥、Token 或 ACME 密钥；编辑页不回显秘密。操作审计仅含名称、来源、域名、状态、到期时间、revision 和 Zone ID。
- 来源与既有域名不可直接修改；需要不同域名时新建证书。上传替换或续期不得移除引用节点正在使用的 SNI。
- 未引用证书可以删除；审计行的证书外键按 `nullOnDelete` 解除，操作历史仍保留。有引用时必须先调整节点。
- 节点同时只能使用一种 TLS 来源：`certificate_id` 与两个旧路径互斥。数据库 CHECK 在 SQLite 与 PostgreSQL 都强制执行；历史文件路径节点不需要迁移。

## 签发、续期与失败

DNS-01 创建后进入 `pending`，`RenewCertificate` 队列任务只携带证书 ID。ACMECert 3.8 处理账户、订单、CSR、验证和证书链；面板复用加密保存的 ACME 账户密钥，每次签发使用新的证书私钥。

每个挑战通过 Cloudflare API 创建 TTL 60 的 `_acme-challenge` TXT 记录，等待公共 DNS 出现对应值后通知 ACME 验证。清理只使用本次 API 返回的记录 ID，不删除同名旧 TXT。默认传播超时 180 秒；任务总超时 600 秒。可用环境变量 `CERTIFICATE_ACME_DIRECTORY` 指定隔离测试 CA，生产默认 Let’s Encrypt。

`certificates:renew-due` 每小时运行：到期前 30 天内的自签/DNS-01 进入队列，首次 DNS 失败也允许重试；同一证书一小时内不重复尝试，job 同时通过唯一锁防并发。续期成功才替换 PEM 并递增 revision。失败保留旧证书和 revision，记录不含原始 ACME 响应、Token 或 PEM 的安全错误；首次失败保持不可选，已有有效证书继续服务。

## 下发到 Agent 0.15.0

旧 `cert_mode=file` 响应完全保留。托管节点通过 `GET /api/node/v1/config` 声明：

```text
X-Nanmonee-Managed-Cert: nanmonee-managed-cert-v1
```

面板只向声明该能力的节点返回 `cert_mode=managed`、证书 ID、revision、完整证书链和私钥；否则返回 409，避免旧 Agent 将 PEM 误认为路径。未签发证书同样 409。响应继续使用正文 SHA-256 ETag、`no-store, private` 和 `no-referrer`。

Agent 在 ETag/pendingConfig 前移前完成：

1. 限制单份材料不超过 256 KiB，以 `tls.X509KeyPair` 验配，并显式检查 leaf 的 NotBefore/NotAfter。
2. 在 `<StateDirectory>/nanmonee-certs-v1/` 以内容 SHA-256 命名，临时文件写入、`fsync`、重命名及目录 `fsync` 后返回绝对路径。目录为 0700，材料为 0600。
3. 把 runtime 的证书/私钥路径替换为新材料。runtime、proto 和内核配置摘要不接触 PEM。

内容变化导致路径变化，现有 `ApplyPanel` 因而重建监听；仅成员快照变化仍走 `UpdateUsers`，不重读证书。材料无效按协议不兼容处理，磁盘故障保留最后接受的配置并在下一轮重试。首版保留旧内容寻址文件，不在重建/故障恢复路径中自动删除。

## 客户端与验收边界

订阅只增加 `tls_insecure` 布尔值，不包含证书路径、PEM、私钥、Cloudflare Token 或 ACME 密钥。上传及 DNS-01 证书继续正常验证。自签证书因不受公共信任，Mihomo 使用 `skip-cert-verify: true`，sing-box 使用 `tls.insecure: true`，Quantumult X 使用 `tls-verification=false`，v2rayN 使用 `insecure=1` / `allow_insecure=1`；证书来源下拉与节点证书下拉均标记告警图标并在选中后展示中间人攻击风险告警提示（提交时不拦截）。

本地验证使用真实 OpenSSL 材料、Laravel HTTP/双数据库、Cloudflare Http fake、可替换 ACME 客户端，以及 Go race 下三协议真实 runtime 的落盘、成员热更新、续期重建和故障保留。**没有把模拟 Cloudflare/ACME 交互宣称为真实 DNS 或公网 CA 签发；真实签发需要管理员提供目标 Zone 的 Token 后另行验收。** 自签节点只验证配置和 TLS 加载，未把它描述成公共信任连接。
