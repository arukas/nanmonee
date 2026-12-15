# nanmonee

小范围免费节点共享与流量配额管理面板，参考 Xboard 重新实现。管理员配发账号、绑定套餐、管理节点和流量重置。成员可查看用量、导入订阅、接收公告和 Telegram 通知。

**[在线文档](https://arukas.github.io/nanmonee/)** · [本地安装](https://arukas.github.io/nanmonee/install.html) · [生产部署](https://arukas.github.io/nanmonee/deploy.html) · [常用命令](https://arukas.github.io/nanmonee/commands.html) · [故障排查](https://arukas.github.io/nanmonee/troubleshooting.html)

在线手册支持中文搜索和代码复制。也可以直接在 GitHub 阅读[完整手册](docs/guide/README.md)。

## 从这里开始

| 目标 | 建议阅读顺序 |
| --- | --- |
| 第一次搭建面板 | [本地试用](docs/guide/install.md)或[服务器部署](docs/guide/deploy.md) → [创建管理员](docs/guide/commands.md#创建管理员或找回密码) |
| 开通第一位成员 | [访问组与套餐](docs/guide/admin.md) → [接入 VPS 与节点](docs/guide/nodes.md) → [配发账号](docs/guide/admin.md#配发账号并绑定套餐) |
| 已经拿到账号 | [导入与更新订阅](docs/guide/member.md) → [连接排查](docs/guide/troubleshooting.md#成员没有节点或无法连接) |
| 维护现有站点 | [队列、定时任务与补跑](docs/guide/commands.md) → [升级、备份和恢复](docs/guide/maintenance.md) |

面板使用 PHP 8.5、Laravel 13 和 Horizon，支持 SQLite 或 PostgreSQL，队列需要单机 Redis 或 Valkey。节点运行时维护在独立的 [nanmonee-node 仓库](https://github.com/arukas/nanmonee-node)。

支持 **VLESS（Reality + `xtls-rprx-vision`）、Hysteria2、AnyTLS 和 TUIC**。通用订阅可按客户端自动返回 Mihomo、sing-box、Quantumult X、v2rayN、Shadowrocket（小火箭）等格式，另提供 age 加密订阅。
