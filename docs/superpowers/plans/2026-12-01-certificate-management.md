# Certificate Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 在面板和 Go Agent 中交付上传、自签、Cloudflare DNS-01 证书，自动续期、节点下拉绑定及 PEM 安全下发。

**Architecture:** Laravel 持有证书生命周期和加密秘密，通过现有节点 config 轮询发送 managed PEM。Agent 在 worker 边界校验并原子落盘，再以内容寻址路径进入既有 runtime，触发监听重建而不把秘密放进 proto/runtime 摘要。

**Tech Stack:** PHP 8.5、Laravel 13、OpenSSL、ACMECert 3.8.x、Cloudflare API v4、SQLite/PostgreSQL、Blade、Go/sing-box、现有 Docker 固定 Go 工具链。

**Spec:** `docs/superpowers/specs/2026-12-01-certificate-management-design.md`

## Global Constraints

- 只改证书功能；保留两个原工作区已有改动，不在本次提交包含它们。
- VLESS/Reality 不变；Hysteria2、AnyTLS、TUIC 的 `file` 模式保持兼容。
- 私钥、Cloudflare Token、ACME 账户密钥加密、隐藏且不回填，不进入审计、日志或订阅。
- 自签与 DNS-01 到期前 30 天续期；调度每小时运行；节点默认约 60 秒轮询。
- PHP 使用 tamadock，所有 Shell 命令以 `rtk` 开头；PHP 改动后 Pint，模型/字段改动后 IDE Helper；SQLite 和 PostgreSQL 全套测试均须通过。
- 没有真实 Cloudflare 凭据时只宣称外部交互 mock 验收；真实 ACME/DNS 不作为已完成证据。

## Review Focus

- 上传证书无 SAN、过期、链不完整或密钥不匹配：明确拒绝，不能产生可选证书；Task 1 测试。
- 通配符 `*.example.com` 不得覆盖根域或多级子域，续期/替换不得使既有节点 SNI 失效；Task 1/3 测试。
- ACME 异常和 Cloudflare 响应不得泄露 PEM/Token，失败必须清理本次 TXT 且保留旧证书；Task 2 测试。
- managed PEM 落盘失败不得推进 ETag 或替换仍在使用的配置；Task 5 测试。
- 新旧协议混用、VLESS 夹带证书、旧 Agent 请求 managed 证书：服务端和 Agent 均 fail closed；Task 3/4 测试。

---

### Task 1: 证书领域模型、上传与自签

**Files:**
- Create: `app/Enums/CertificateSource.php`, `app/Models/Certificate.php`, `app/Models/CertificateOperation.php`, `app/Services/Certificates/CertificateMaterial.php`
- Create: `database/migrations/2026_12_01_000001_create_certificates.php`
- Modify: `app/Models/Node.php`, `tests/TestCase.php`
- Test: `tests/Feature/CertificateMaterialTest.php`, `tests/Feature/CertificateConstraintTest.php`

**Interfaces:**
- `CertificateSource`: `Upload`, `SelfSigned`, `Dns01`; `autoRenews(): bool`, `label(): string`。
- `CertificateMaterial::parseUploaded(string $certificatePem, string $privateKeyPem): array` 和 `generateSelfSigned(array $domains): array`，返回 `certificate_pem/private_key_pem/domains/issued_at/expires_at`。
- `Certificate::covers(string $serverName): bool`, `usable(): bool`, `needsRenewal(): bool`, `nodes(): HasMany`。

- [ ] 写上传 SAN/有效期/密钥匹配、自签 SAN/365 天、单标签通配符、模型加密/隐藏的失败测试。
- [ ] 运行两个测试，确认因类/表不存在而失败。
- [ ] 新增迁移、模型和 OpenSSL 服务；`certificates` 与 `certificate_operations` 使用 RESTRICT 外键，revision 从 1 开始。
- [ ] 给 `nodes` 加可空 `certificate_id`，双驱动演进 CHECK 为 VLESS 无证书、其他协议 managed XOR file；SQLite 保留 `sqlite_sequence` 高水位，down 遇到 managed 节点拒绝。
- [ ] 用约束助手验证 managed/file/VLESS 合法与非法组合、引用删除限制和 ID 高水位。
- [ ] 跑定向 SQLite 测试并确认通过。

### Task 2: Cloudflare DNS-01、签发任务与自动续期

**Files:**
- Create: `config/certificates.php`, `app/Services/Certificates/CloudflareDns.php`, `app/Services/Certificates/AcmeCertificateIssuer.php`, `app/Services/Certificates/CertificateIssuer.php`, `app/Jobs/RenewCertificate.php`, `app/Console/Commands/RenewDueCertificates.php`
- Modify: `composer.json`, `composer.lock`, `routes/console.php`, `app/Providers/AppServiceProvider.php`, `app/Services/OperationHistory.php`, `bootstrap/app.php`
- Test: `tests/Feature/CertificateIssuanceTest.php`, `tests/Feature/CertificateRenewalTest.php`

**Interfaces:**
- `CloudflareDns::createTxt(string $zoneId, string $token, string $name, string $value): string`; `deleteTxt(..., string $recordId): void`; `waitUntilVisible(string $name, string $value): void`。
- `AcmeCertificateIssuer::issue(Certificate $certificate): array`，返回 Task 1 的材料结构。
- `CertificateIssuer::issue(Certificate $certificate): Certificate`，成功原子替换 PEM、增加 revision；失败保留旧 PEM，只写安全错误和尝试时间。
- `RenewCertificate(int $certificateId)` 仅携带 ID；命令签名 `certificates:renew-due`。

- [ ] 用 Http fake 和 ACMECert 替换服务写首次签发、root+wildcard 多 TXT、仅清理本次记录、DNS 超时、ACME 失败脱敏的测试。
- [ ] 写 30 天边界、每小时失败重试、上传不续期、revision/ETag 输入变化、失败保留旧证书的测试。
- [ ] 运行测试确认失败，再以 `skoerfgen/acmecert:^3.8` 和 `ext-openssl` 实现；ACME 默认 Let’s Encrypt 生产目录，外部错误只保存安全摘要。
- [ ] 注册 hourly `certificates:renew-due`、`withoutOverlapping` 和任务失败记录；job 防同证书重复并发。
- [ ] 跑定向测试并确认通过。

### Task 3: 管理页面、权限、审计与节点下拉

**Files:**
- Create: `app/Http/Controllers/CertificateController.php`, `app/Http/Requests/SaveCertificateRequest.php`, `app/Policies/CertificatePolicy.php`, `resources/views/certificates/index.blade.php`, `resources/views/certificates/form.blade.php`
- Modify: `routes/web.php`, `resources/views/layouts/app.blade.php`, `resources/views/components/icon.blade.php`, `resources/views/nodes/form.blade.php`, `resources/js/app.js`, `app/Http/Requests/SaveNodeRequest.php`, `app/Http/Controllers/NodeController.php`, `app/Services/OperationHistory.php`
- Test: `tests/Feature/CertificateManagementTest.php`, `tests/Feature/NodeManagementTest.php`

**Interfaces:**
- 管理路由使用 `certificates.index/create/store/edit/update/destroy/renew`。
- 节点请求新增 nullable `certificate_id`；managed 时排除旧路径，file 时要求两个路径；服务端验证证书 usable 且 `covers(server_name)`。

- [ ] 写管理员 CRUD、成员/访客拒绝、秘密不回填/不进审计、引用删除阻止、手动续期、上传替换覆盖保护的失败测试。
- [ ] 写三协议下拉绑定、VLESS 排除、pending/过期/域名不匹配拒绝、旧路径兼容的测试。
- [ ] 实现请求、Policy、事务控制器、审计白名单和 Blade；DNS-01 新建先存 pending 再 dispatch，上传/自签立即可用。
- [ ] 节点表单用证书下拉，空值为节点文件路径；非空时隐藏并禁用路径输入，协议切换仍使用现有 `data-node-protocol`。
- [ ] 跑定向测试、前端测试和构建。

### Task 4: 面板 managed 同步与自签订阅

**Files:**
- Modify: `app/NodeApi/SyncController.php`, `app/Http/Controllers/SubscriptionController.php`, `app/Subscriptions/Mihomo.php`, `app/Subscriptions/SingBox.php`, `app/Subscriptions/QuantumultX.php`
- Test: `tests/Feature/ManagedCertificateSyncTest.php`, `tests/Feature/Hysteria2NodeTest.php`, `tests/Feature/AnyTlsNodeTest.php`, `tests/Feature/TuicNodeTest.php`, `tests/Feature/SubscriptionExportTest.php`

**Interfaces:**
- 能力头：`X-Nanmonee-Managed-Cert: nanmonee-managed-cert-v1`。
- managed `cert_config` 字段：`certificate_id`, `revision`, `certificate_pem`, `private_key_pem`, `domain`；不再包含 `cert_file/key_file`。
- 订阅节点仅新增 `tls_insecure: bool`。

- [ ] 写三协议 managed 响应、无能力 409、pending 409、revision/PEM 改变 ETag、file 不变、响应秘密不泄漏到其他节点或订阅的测试。
- [ ] 写三种客户端仅对自签启用跳过校验、公共 CA 仍正常校验的测试。
- [ ] 实现最小映射并跑定向测试。

### Task 5: Agent managed PEM 解析与 certstore

**Files（独立仓库 `/Users/Hakuryu/Workspace/code/nanmonee-node-certificates`）:**
- Create: `node/internal/certstore/store.go`, `node/internal/certstore/store_test.go`
- Modify: `node/internal/panel/types.go`, `node/internal/panel/client.go`
- Test: `node/internal/panel/client_test.go`, `node/internal/panel/hysteria2_test.go`

**Interfaces:**
- `certstore.Open(root string) (*Store, error)`; `Store.Put(certificatePEM, privateKeyPEM []byte) (certificatePath, privateKeyPath string, err error)`。
- `CertConfig` 支持 `cert_mode=managed` 及 PEM 字段；三种 runtime-bound panel config 携带 PEM，file 保持原字段。
- config 请求对 TLS 协议发送能力头；VLESS 不发送。

- [ ] 写有效 EC/RSA PEM、过期/未生效/不匹配/坏 PEM、0600/0700、幂等和原子写的失败测试。
- [ ] 写 managed 解析、file 兼容、字段混用/缺失/超限、能力头和 VLESS 隔离测试。
- [ ] 实现 certstore（`tls.X509KeyPair` + 显式 leaf 时间校验、内容 SHA-256、临时文件/fsync/rename/目录 fsync）和 panel 映射。
- [ ] 用固定 Go 镜像跑 certstore/panel 的 race 测试。

### Task 6: Agent worker 接入与续期重建

**Files:**
- Modify: `node/internal/worker/worker.go`, `node/cmd/nanmonee-node/main.go`, `node/deploy/README.md`, `README.md`
- Test: `node/internal/worker/worker_test.go`

**Interfaces:**
- worker 持有非空 `*certstore.Store`；managed 配置在 ETag/pendingConfig 更新前转成路径。
- `ApplyPanel` 和 runtime 源码不变。

- [ ] 写 PEM 落盘与路径替换、续期新内容导致 ConfigSHA256/revision 变化、仅用户更新配置不变、坏 PEM 拒收、磁盘失败不推进 ETag且保留旧配置测试。
- [ ] 实现 main 打开 `<data_dir>/nanmonee-certs-v1`，worker 调用 `Put` 后只替换对应协议路径。
- [ ] 跑 worker/runtime race 测试，确认普通成员热更新与 file 模式无回归。
- [ ] 更新部署文档，不增加旧证书 GC 或另一套控制协议。

### Task 7: 联调、文档、提交和 Release

**Files:**
- Modify: 面板 `docs/modules/nodes.md`, `docs/modules/node-sync.md`, `docs/modules/go-node.md`, `docs/modules/hysteria2.md`, `docs/modules/anytls.md`, `docs/modules/tuic.md`, `docs/roadmap.md`, `docs/agent-handoff.md`
- Modify: Agent `node/scripts/write_manifest.py` 及必要 CI 版本输入。

- [ ] 跑面板 Pint、IDE Helper、SQLite/PostgreSQL 全套、JS 与 Vite；跑 Agent gofmt/vet/race/proto/脚本测试和固定构建。
- [ ] 用真实面板配置响应驱动新 Agent，验证 Hysteria2/AnyTLS/TUIC managed TLS 加载、续期 revision 重建和旧 file 兼容；外部 Cloudflare/ACME 无凭据则明确标为未实测。
- [ ] 更新路线图为一项 N10 证书管理，记录真实验证与限制；检查秘密、生成文件和两原工作区已有改动未混入。
- [ ] 仅暂存本功能并签名提交；面板推送 master，Agent 推送 master 和 `node-v0.15.0`，确认 GitHub Release 三个二进制及 SHA256SUMS 发布成功。
- [ ] 仅在验收与 Release 全部通过后报告完成；未通过的生产部署、真实 DNS 或客户端项目明确列出。
