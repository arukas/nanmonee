# TUIC v5 节点接入（T31）

> N10 当前行为：除原有节点文件路径外，也可选择面板上传、自签或 Cloudflare DNS-01 证书；自签和 DNS-01 支持自动续期，Agent 0.15.0 接收 PEM 并原子落盘。自签节点订阅使用跳过证书校验，公共 CA 证书仍正常验证。详见[证书管理](certificates.md)。下文保留 T31 的历史范围与验收记录。

更新日期：2026-10-23。T31 已完成 TUIC v5 管理、有效用户同步和 Mihomo / sing-box 双格式订阅，并通过指定 `node.example.com` 隔离环境的实机验收；T34（本地记录） 已完成生产发布与双客户端复验。下文保留 T31 的实现和隔离验收记录。

## 配置与版本边界

- 新组合 `xboard_node_113_singbox_tuic` 固定为 TUIC v5 / QUIC / TLS；管理员填写地址、端口、SNI、节点证书/私钥文件路径及访问组。复用现有可空证书字段，没有新表、字段或上行迁移；Reality 参数为 `null`，已有节点不能更换协议。
- 节点后端映射 `node_type=tuic`、`protocol=tuic`；v5 由固定内核的协议实现锁定，不借用 Hysteria2 的 `version=2` 字段。节点监听 UDP；TLS 正常校验证书，ALPN 固定 `h3`，拥塞控制 `cubic`、UDP relay 为 `native`，0-RTT 关闭，不增加这些选项的管理入口。
- 固定后端把成员连接 UUID 同时用作 TUIC 的 UUID 和连接密码，两个渲染器沿用该映射；订阅令牌仍只用于下载，不输出 TUIC v4 的 `token`。轮换现有连接凭证同时更换两者，不增加另一套个人秘密或业务规则。
- 复用共同权益、访问组、计量及可靠上报。客户端不含服务器证书路径、私钥内容、节点 API 密钥或 Reality/Vision 参数；证书续期由节点服务器负责。证书节点存在时拒绝回滚公共 TLS 字段，保留旧协议数据。

| 部件 | 固定验收组合 |
| --- | --- |
| 后端 | `v1.13-nanmonee-tuic.1`，access.1 基线及本项独立补丁 |
| 内核 | cedar2025/sing-box `v1.14.0-alpha.2.0.20260316103356-2e665cb7e295` |
| QUIC 库 | `github.com/sagernet/sing-quic v0.6.0`，TUIC `Version=5` |
| 客户端 | Mihomo `v1.19.32` YAML；sing-box `v1.14.3` JSON |

## 固定身份与认证修复

实际本地 QUIC 回归确认：旧内核把会话绑定用户数组下标，`[A,B]` 更新为 `[B]` 后，A 的旧 TCP 与 UDP 都被映射成 B。修复使新建和热更新后的认证直接保存字符串用户名，不再按当前数组查找。旧会话仍携带原身份，由现有节点连接跟踪器撤权；另一成员身份不随重排变化。

单独的真实并发认证回归还在旧 `sing-quic` 的 `UpdateUsers` / `handleUniStream` 之间发现 map 竞态。使用已有 `sync.RWMutex`，在同一读锁中取得 UUID 对应身份和密码，构建完整新映射后再加写锁替换；TLS 认证和网络处理不占用该锁。没有升级依赖或改协议字节。

双方握手必须确认 `tuic_identity_protocol=nanmonee-tuic-identity-v1`，拒绝旧构建接入该组合。T31 不合并 T27 Vision、T29 Hysteria2 或 T30 AnyTLS 的独立补丁，各协议继续使用自己的固定修复构建。

构建清单与补丁见 [build-tuic.1.json](../../patches/xboard-node-v1.13/tuic/build-tuic.1.json)和 [0001](../../patches/xboard-node-v1.13/tuic/0001-stable-synchronized-identity.patch)。二进制 SHA-256 `c9709888e80c6146c6428c1af0816e4d3979fea4517bfd8e91c859ce9b873c4a`，66822306 字节；两次同参数构建一致。1178 份完整源码的索引摘要为 `f9bc448c68a0e7ee5a09ff5f3d706a9a4ccce1a33c1b5fbe35feafe66928383c`，补丁重建逐字节一致，`go.sum` 不变。

复建时从固定 Xboard-Node 提交应用 `0001`—`0003` 基线补丁，把上述原版固定内核和 `sing-quic` 模块复制到可写的 `third_party/sing-box`、`third_party/sing-quic`，再应用本项补丁。使用清单中的固定 Go 镜像、Linux amd64/v1、CGO=0、五个标签及 UTC 构建时间；从后端根目录执行下列回归，使两个本地模块替换同时生效：

```sh
rtk go test -mod=readonly -p=2 -race -tags 'with_quic with_utls with_wireguard with_acme with_clash_api' github.com/sagernet/sing-box/protocol/tuic -run TestNanmoneeTUICUserReplacement -count=10
```

保留后端 MPL-2.0 来源声明，以及内核与 `sing-quic` 的 GPL-3.0-or-later LICENSE。完整对应源码、二进制与摘要保留在 `/opt/nanmonee-t31-20261021/{source,bin}`。

## 验收

本地 Laravel **691 项 / 6155 断言**、相关回归 **153 项 / 1339 断言**、Pint **163 文件**、3 项 JS 与资源构建通过。11 个 Go 内部包 `-race` 通过；新增真实 TUIC TCP/UDP 会话身份及并发认证回归连续 10 轮通过。新增行为测试覆盖必要参数、协议不可变、审计、能力协商、配置/ETag、双格式 UUID/密码/TLS、隐私、计量去重、超额筛选和回滚拒绝。

管理员经真实 HTTPS 下载启动附件；两成员的四份完整订阅均通过固定客户端解析。运行只将本机监听端口改为独立的 17831 / 10831，节点地址、TLS 与认证字段不变。TUIC 节点监听 UDP 31447，两客户端 TCP（上传 32768、下载 65536）、UDP（512 回显）和代理 HTTPS 通过；每人精确入账上传 **33296**、下载 **66048** 字节，含 16 字节探针头，默认 60 秒上报下 **57.333 秒**完成核对。旧构建能力握手返回 409，修复组合返回 200。

真实 1 GiB 耗尽、到期、连接 UUID 轮换和分配撤销均验证：A 的既有 TCP/UDP 关闭、新 TCP/UDP 拒绝，B 的既有及新 TCP/UDP 保持可用。重置、延期、更新轮换后的订阅和重新分配后，A 的 TCP/UDP 均恢复。撤权耗时从触发动作开始计量，包含真实流量传输及轮询等待。

| 动作 | A 客户端 | 撤权秒数 | 恢复秒数 |
| --- | --- | --- | --- |
| 真实 1 GiB 耗尽 | Mihomo | 78.115 | 55.148 |
| 到期 | sing-box | 64.295 | 55.135 |
| UUID 轮换 | Mihomo | 63.300 | 0.022 |
| 撤销 | sing-box | 59.297 | 55.137 |

可靠性验收让真实请求先被面板接收并入账，再向节点返回 503 丢失确认。磁盘保留一个待发批次后 SIGKILL 临时节点并重启，同一批次的内容与 ID 保持一致；收到第二次确认后待发归零。真实上传 33296、下载 66048 字节只入账一次，未重复扣量。

清理前 **11 份收据**与每日及当前周期计数一致，队列与待发均为 0。按精确 ID 删除三个临时账号、一个节点及关联记录，停止本项进程，删除全部临时秘密、证书副本、配置和数据库快照。原 **30 张表**的持久行一致，没有排除其他会话数据或回写旧库；原服务主 PID、共享 `.env` 摘要不变，临时监听全部消失，调试 `/up` 为 200。14 份报告/日志未发现所扫描的本次明文秘密。

管理员四种协议切换时无关字段隐藏并禁用，已有节点只保留当前协议。管理员编辑与成员本人订阅页的默认桌面、390px 视口只读验收通过，无整页横向溢出，订阅链接保持遮蔽；浏览器未提交业务变更或轮换。已退出临时账号、恢复视口并关闭临时标签。

- 管理员桌面截图（本地记录）、390px 截图（本地记录）
- 成员桌面截图（本地记录）、390px 截图（本地记录）

脱敏结果见机器可读摘要（本地记录）；完整脱敏报告保留在 root-only `/opt/nanmonee-t31-20261021/reports`，当前调试发布为 `/opt/nanmonee-debug/releases/t31-20261021`。入口为 `NodeProfile`、现有节点表单/校验、`XboardNode113` 适配目录和两个订阅渲染器；回归及隔离夹具为 `tests/Feature/TuicNodeTest.php`、`tests/Support/tuic-check.php`。

协议字段依据：[sing-box 入站](https://sing-box.sagernet.org/configuration/inbound/tuic/)、[出站](https://sing-box.sagernet.org/configuration/outbound/tuic/)和 [Mihomo TUIC](https://wiki.metacubex.one/config/proxies/tuic/)，实际兼容边界以固定源码和双客户端结果为准。

## 限制与接续

生产发布及复验结果见 T34（本地记录）；仅验收上述固定 CLI 组合，其他内核版本和 GUI 另行验证。默认 60 秒轮询，通信故障延迟撤权；证书发行/续期和既有未落盘采样窗口边界保持原约定。

限定范围内的 VLESS、Hysteria2、AnyTLS、TUIC 已逐项完成；T33 已完成生产发布准备，T34 已完成生产发布与四协议实机验收，见[任务计划](../roadmap.md)。Naive / T32 已按用户要求取消。
