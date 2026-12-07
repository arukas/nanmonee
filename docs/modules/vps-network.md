# VPS 网络体检（N2）

管理员在「VPS 管理 → 网络体检」查看结果。`正式站 VPS 1 实测页`沿用正式站账号。实施范围见 [N2 计划](../vps-network-plan.md)，实测记录见 发布验收（本地记录）。

| 页面内容 | 数据口径 |
| --- | --- |
| 起源 ASN / 前缀 | [RIPEstat Network Info](https://stat.ripe.net/docs/data-api/api-endpoints/network-info.html)；登记域名优先选一个公开 IPv4，否则选一个公开 IPv6。只查询所显示的 IP。 |
| 运营组织与 IP 风险 | [IPQuery](https://ipquery.io/developers/fields) 返回组织、0–100 分、等级、覆盖状态与机房/VPN/代理/Tor 分类。零分或未命中表示该来源没有相关信号，机房分类本身不计风险分。 |
| Tier 1 | [RIPE RIS Looking Glass](https://stat.ripe.net/docs/data-api/api-endpoints/looking-glass.html) 的 AS 路径与项目维护的常见 Tier 1 名单比对。只使用匹配起源 ASN 和前缀的路径，折叠重复 ASN，区分直邻和远端经过，保留路径证据。 |
| 公开测试点 → VPS | [Globalping](https://github.com/jsdelivr/globalping#globalping-rest-api) 的东京、香港、新加坡、洛杉矶、法兰克福、悉尼探针各发送 3 个 ICMP 包，展示实际城市、网络、平均 RTT 和丢包。探针动态分配，可能缺席。 |
| VPS → 中国大陆三网 | 在 VPS 本机向北京电信、北京联通、上海移动的固定公开 IPv4 做 ICMP ping/traceroute，使用 [Team Cymru DNS](https://www.team-cymru.com/ip-asn-mapping) 匹配回应跳点的 ASN。最后回应跳点的 RTT 不当作目标 RTT。 |

公开查询由 `RefreshVpsNetwork` 交给 Horizon。管理员可手动提交，同一地址间隔 5 分钟；已查询的 VPS 每 6 小时更新。公网 IP 与公开查询位置会发送给列出的提供方，Globalping 保存其测量结果。某来源失败时保留同一 IP 的上次成功数据和时间；IP 变化时不复用旧结果。页面区分无探针、无回应、线路未识别、数据源暂不可用和数据过期。

三网探针用独立凭证向 `POST /api/vps/{vps}/network/v1/report` 发送结果，不依赖节点进程。面板只保存令牌的 SHA-256，下载附件不缓存并写入不含凭证的审计。API 限流，限制报告大小、时间、目标和数据类型，只接受该 VPS 的新报告。保存不同登记地址会清除两份结果和旧探针凭证，重新下载也会撤销旧凭证。迁移只新增四个可空字段，快照写入不改 VPS 的配置更新时间。

安装：在 VPS 上准备 Python 3、`ping`、`traceroute`、`dig`（Debian 对应 `python3 iputils-ping traceroute dnsutils`），下载详情页的专属脚本后执行 `sudo python3 vps-<id>-network-probe.py --install`。凭证文件由 root 按 0600 保存，systemd 用动态用户和 `CAP_NET_RAW` 执行；探针无监听端口。安装后可移除下载副本。探针仅上报公网跳点，出口 IPv4 由 ipify 取得；入口和出口不同会在页面提示。

- 手动实测：`systemctl start nanmonee-network-<id>.service`。查看最近结果：`journalctl -u nanmonee-network-<id>.service -n 20`。
- 查看下一次实测：`systemctl list-timers nanmonee-network-<id>.timer`。暂停：`systemctl disable --now nanmonee-network-<id>.timer`。
- 手动排队公网查询：`php artisan vps:refresh-network <id>`。无参数时只处理已有快照的 VPS。

正式站发布为 `n2`，VPS 1 的探针向正式站上报。回退面板前先暂停此探针及面板调度、优雅停止 Horizon，再切回上一 release 并重载 FPM；保留 N2 新增字段和快照，无需撤销增量迁移。发布路径与备份见 生产运行（本地记录）。

首版大陆测试为单向 IPv4、每家一个目标，不代表所有地区或线路时段；未见某 ASN 可能是跳点不回应。RIPE RIS 直邻不能证明转接采购或对等关系，线路标签不能据此断言 CN2 GIA 等产品等级。使用独立连接地址的节点不自动并入 VPS 测量。
