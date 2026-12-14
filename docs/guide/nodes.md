# VPS 与节点接入

在一台 VPS 上部署一个节点，核对面板通信、成员授权和客户端实际连接。

## 登记 VPS

1. 在「基础设施 → VPS 管理 → 新建 VPS」填写「名称」和「公网地址」。地址只填域名或 IP，去掉协议、端口、路径和末尾的点。点击「创建 VPS」。
2. 进入 VPS 详情，点击「新建节点」。一台 VPS 可运行多个独立节点。保存后无法更换所属 VPS 或协议，迁移时需在目标 VPS 新建节点。

## 填写节点配置

填写「节点名称」，选「协议」，设置「节点监听端口」。按下表在 VPS 防火墙和云安全组放行对应的公网业务端口。

| 协议 | 传输 | 「安全与握手」怎么填 |
| --- | --- | --- |
| VLESS（Reality + Vision） | TCP | 核对握手目标和端口，SNI 与目标匹配。创建时自动生成 Reality 密钥。 |
| AnyTLS | TCP | 选择受信任的面板证书，SNI 填证书覆盖的域名。 |
| Hysteria2、TUIC v5 | UDP | 同样核对证书与 SNI，并确认入口支持 UDP。 |

1. 直连时留空「连接地址覆盖」和「公网连接端口」，订阅使用 VPS 公网地址和节点监听端口。有端口转发时填写公网入口端口，确认转发到实际监听端口。同一 VPS 上同一传输协议不能重复占用端口，停用节点仍保留端口。
2. 在「允许使用此节点的访问组」勾选成员套餐使用的启用组，核对「流量倍率」（1 倍按原量扣费，0 倍不扣额度），点击「创建节点配置」。
3. **新节点默认停用。** 进入编辑页点击「启用节点配置」。若在「全部节点」找不到它，将筛选条件切到「全部状态」。

## 准备节点程序

在节点 VPS 上准备 systemd、Python 3、`flock` 和 `ss`。从[节点发布页](https://github.com/arukas/nanmonee-node/releases)选择与面板和机器架构兼容的固定版本。将同一版本的三个文件放到 VPS 的独立目录，运行 `sha256sum`，逐个比对可信发布记录里的 SHA-256。任何一项不符都先停止安装。

```sh
sha256sum nanmonee-node nanmonee-nodectl nanmonee-node-updater
```

以下命令仅用于**全新 VPS**。在三个已校验的文件所在目录执行，将 `VERSION` 换成实际版本号，去掉标签开头的 `node-v`。已有 `current` 链接的机器请沿用现有升级流程。升级器的定时服务需要另外配置。

```sh
VERSION=0.19.2
TARGET="/opt/nanmonee-node/releases/$VERSION"
sudo install -d -m 0755 "$TARGET/bin"
sudo install -m 0755 nanmonee-node nanmonee-nodectl nanmonee-node-updater "$TARGET/bin/"
sudo ln -sT "$TARGET" /opt/nanmonee-node/current
```

## 在 VPS 上安装实例

1. 确认 `/opt/nanmonee-node/current/bin/nanmonee-node` 可执行，且 VPS 能通过 HTTPS 访问面板。节点安装脚本不会下载程序。
2. 在「全部节点」找到目标节点，点「部署 → 下载安装脚本」。核对页面的实例和节点编号，将该节点的脚本安全上传到目标 VPS。脚本和「下载启动配置」附件含节点 API 密钥，请勿公开或跨节点复用。
3. 按「在 VPS 上执行」显示的命令，以 root 运行脚本。面板不会通过 SSH 代为安装。脚本会写入实例配置并启动服务，重复执行会重启该实例。
4. 按部署页给出的实例名执行 `systemctl status` 和 `journalctl -u` 对应命令，确认服务运行且近期日志没有鉴权或配置错误，再按页内 `nanmonee-nodectl` 命令核对本机状态。

## 核对通信和实际连接

回到「全部节点」，核对「实际连接地址」，等待一次同步后刷新「通信状态」。默认每 60 秒同步一次。

| 状态 | 接下来做什么 |
| --- | --- |
| 未通信 | 面板尚未收到有效请求。检查实例是否启动、VPS 能否访问面板、脚本是否属于该节点。 |
| 离线（超时） | 至少 180 秒没有成功通信。查实例日志和网络。若已轮换节点密钥，重新下载脚本并更新实例。 |
| 在线（通信） | 面板近期收到有效请求。继续验证成员能否获取节点并建立连接。 |

按[管理员开通流程](./admin.md)核对套餐与访问组，请成员[更新订阅](./member.md)后选中该节点实测。列表里没有节点时先查授权，节点可见但连不上时检查内核日志、公网端口、转发及握手参数。

停用 VPS 会同时停用其下所有启用节点。重新启用 VPS 后，需要逐个启用所需节点。后续操作见[日常维护](./maintenance.md)和[节点通信说明](https://github.com/arukas/nanmonee/blob/master/docs/modules/node-communication.md)。
