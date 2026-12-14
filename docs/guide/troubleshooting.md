# 故障排查

先确认异常出在哪一步。`/up` 能返回 200，只能说明应用能启动。登录还依赖会话和数据库，后台任务还需要调度与队列。

## 页面打不开或没有样式

| 现象 | 检查顺序 |
| --- | --- |
| 主页可用，`/login` 404 | 核对 Web 根目录是否指向 `public/`，检查 Nginx 的 `try_files` 和 `index.php` 入口 |
| 502 | 检查 PHP-FPM 服务、socket 路径和 Web 服务用户的连接权限 |
| 500 或 `Permission denied` | 查应用日志。核对 `.env` 可读、`APP_KEY` 正确、运行用户能写 `storage/` 和 `bootstrap/cache/`，再查迁移状态 |
| `Vite manifest not found` 或资源 404 | 在项目根目录按锁文件安装前端依赖并构建，确认发布完整的 `public/build/`，生产目录没有残留 `public/hot` |
| `could not find driver` | 对照 `DB_CONNECTION` 检查 `pdo_sqlite` 或 `pdo_pgsql`。分别检查 CLI 和 FPM 加载的扩展，安装后重载 FPM |

```sh
sudo nginx -t
sudo systemctl status php8.5-fpm --no-pager
sudo tail -n 50 storage/logs/laravel.log
php artisan migrate:status
test -s public/build/manifest.json
```

示例使用默认的单文件日志。自定义日志通道时改查对应位置。排查生产故障时保持 `APP_DEBUG=false`，对外分享日志前移除域名、用户标识、请求参数和认证信息。

## 登录后回到登录页或出现 419

1. 用同一个域名和协议打开 `/login`。生产的 `APP_URL` 应与实际 HTTPS 地址一致，`SESSION_SECURE_COOKIE=true`。仅限 `127.0.0.1` 的本地 HTTP 试用可暂时设为 `false`。
2. 检查系统时间、浏览器是否允许 Cookie、`SESSION_DOMAIN` 是否匹配。若刚切换域名，清除该站点的旧 Cookie 后重新登录。
3. `Connection refused` 通常要查地址和端口，`NOAUTH` 要查 Redis 认证。容器中的 `127.0.0.1` 指向容器自己。单库 Valkey 要将 `REDIS_DB` 和 `REDIS_CACHE_DB` 都设为 `0`。
4. 修改 `.env` 后按[配置重载步骤](./maintenance.md)处理。忘记管理员密码见[常用命令](./commands.md)，请保留原 `APP_KEY`。

## 后台任务没有执行

```sh
php artisan schedule:list
sudo tail -n 30 storage/logs/scheduler.log
php artisan horizon:status
php artisan horizon:supervisors
php artisan queue:failed
sudo journalctl -u nanmonee-horizon.service -n 50 --no-pager
```

- **调度日志没有新增记录**。检查 `/etc/cron.d/nanmonee` 的用户列、结尾换行、PHP 路径和写日志权限，确认 cron 服务已启动。使用 systemd timer 时用 `systemctl list-timers --all` 核对最近和下次触发时间。
- **到期流量没有重置**。看成员的重置模式、业务时区和下次重置日期。`usage:reset-due` 每小时检查并直接写库。确认确实已到期后再[手动补跑](./commands.md)。
- **有调度记录但消息或证书还在等待**。核对 Horizon 是否暂停，是否能看到 `default` 和 `telegram`，以及进程与面板的 Redis 配置是否一致。Telegram 还需要服务开关、站点 Bot 和投递目标。证书需检查来源、最近尝试时间及签发错误。
- **`/horizon` 返回 403**。先用有效管理员账号登录。普通成员和未登录用户没有访问权限。

## 成员没有节点或无法连接

1. 「我的可用节点」为空时，管理员先检查账号、套餐绑定、有效期、可用额度、启用的共同访问组和节点状态。周额度有余时也可能触发 5 小时限额。
2. 节点可见但订阅更新失败时，核对[客户端格式、订阅开关和状态码](./member.md)。如果重置过凭证，需要在所有设备上换成新链接。
3. 订阅更新成功但连接失败时，查看[节点实例和通信状态](./nodes.md)。确认实际连接地址、端口映射、证书域名及客户端协议支持。面板最近收到通信时，客户端仍可能无法连接。
4. 提供给管理员的排查信息只需时间、客户端版本、现象和脱敏错误。不要发送完整订阅 URL、私钥、安装脚本或数据库备份。
