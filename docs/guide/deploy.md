# 生产部署

这份示例把面板部署在一台 Linux 服务器上，使用 Nginx、PHP-FPM、PostgreSQL、Redis 或 Valkey、systemd 和 cron。节点程序在各自的 VPS 上安装，见[节点接入](./nodes.md)。

## 准备服务器

下文假设站点目录为 `/var/www/nanmonee`，当前登录用户负责发布，PHP-FPM、Horizon 和调度器使用 `www-data`。根据发行版调整服务名、用户和 socket 路径。以下命令只适合新站点，已有数据请从[升级与备份](./maintenance.md)开始。

1. 配好域名解析、HTTPS 证书和 80/443 端口。安装 Git、Composer 2、PHP 8.5 CLI 和 FPM、Node.js 22.12+ 或 24 LTS、npm。PHP 扩展参考[安装要求](./install.md)，数据库驱动换成 `pdo_pgsql`。确认 FPM 和 CLI 启用了同样的应用扩展。
2. 准备 PostgreSQL 空库和专属角色，授予该库的迁移权限。若数据库在本机且由你维护，可用下面两条命令创建，按提示输入密码。
3. 准备独立的单机 Redis 或 Valkey。数据库和 Redis 仅允许面板访问。检查系统时间同步和 HTTPS 出站访问。

```sh
sudo -u postgres createuser --pwprompt nanmonee
sudo -u postgres createdb --owner=nanmonee nanmonee
```

## 安装代码与依赖

使用发布用户从公开仓库拉取源码，无需在服务器上配置 GitHub SSH 密钥。下列命令假设发布用户与 `www-data` 不同，代码目录尚不存在。后续的 `php` 应指向 PHP 8.5。

```sh
sudo install -d -m 0755 -o "$(id -un)" /var/www/nanmonee
git clone https://github.com/arukas/nanmonee.git /var/www/nanmonee
cd /var/www/nanmonee
cp -n .env.example .env
chmod 600 .env
```

用编辑器修改 `.env` 中的同名项，缺少的项再新增。将示例域名和服务地址换成实际值，**在本机补填 `DB_PASSWORD` 和所需的 Redis 认证信息**。含空格、`#` 的值要加引号。仅使用主机与端口配置时检查环境中没有残留的 `DB_URL`、`REDIS_URL` 覆盖它们。

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://panel.example.com
SESSION_SECURE_COOKIE=true
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=nanmonee
DB_USERNAME=nanmonee

REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_DB=0
REDIS_CACHE_DB=1
REDIS_PREFIX=nanmonee_prod_database_
HORIZON_PREFIX=nanmonee_prod_horizon:
REDIS_QUEUE_RETRY_AFTER=660
SESSION_DRIVER=redis
CACHE_STORE=redis
QUEUE_CONNECTION=redis
```

只开放 DB 0 时将 `REDIS_CACHE_DB` 也设为 `0`。多个实例各用独立前缀。证书续期作业允许执行 600 秒，因此这里把队列重试间隔设为 660 秒。Telegram 和管理员 MCP 默认关闭，初次部署可以保留默认值。

确认这是空库且 `APP_KEY=` 为空，再生成一次应用密钥。**保留原库恢复、迁移服务器和更新代码时都应沿用原密钥**，否则数据库中的加密字段会无法读取。请把密钥和数据库备份分开妥善保管。

```sh
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
php artisan key:generate
npm ci --include=dev
npm run build
test -s public/build/manifest.json
```

npm 的开发依赖用于编译前端。也可以在构建机上用同一提交编译并发布整个 `public/build/`。确认服务器上没有开发服务器留下的 `public/hot`。

## 授权、迁移与创建管理员

给运行用户读取配置的权限，仅将运行目录设为可写。以下 `sudo` 操作假设 PHP-FPM 使用 `www-data` 组。代码和 `public/` 保持运行用户只读。

```sh
sudo chgrp www-data .env
chmod 640 .env
sudo chgrp -R www-data storage bootstrap/cache
sudo chmod -R ug+rwX,o-rwx storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod g+s {} +
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan migrate:status
sudo -u www-data php artisan app:admin admin --name="站点管理员"
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan view:cache
```

管理员密码按提示输入两次。迁移列表应全部为 `Ran`。如果命令失败，先解决错误再开放站点。启用配置缓存后每次修改 `.env` 都要[重建缓存并重启队列](./maintenance.md)。

## 配置 HTTPS 入口

把下面的站点块加入 Nginx，替换域名、证书和 PHP-FPM socket。只对外提供 `public/`，PHP 入口限定为 `index.php`。示例直接在 Nginx 终止 HTTPS，站点关闭访问日志，以免记录订阅链接中的令牌。若有上游代理，也要同步处理日志和缓存。

```nginx
server {
    listen 80;
    server_name panel.example.com;
    access_log off;
    return 301 https://panel.example.com$request_uri;
}

server {
    listen 443 ssl;
    server_name panel.example.com;
    ssl_certificate /etc/letsencrypt/live/panel.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/panel.example.com/privkey.pem;
    root /var/www/nanmonee/public;
    index index.php;
    access_log off;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
    }
    location ~ \.php$ { return 404; }
    location ~ /\.(?!well-known) { deny all; }
}
```

```sh
sudo nginx -t && sudo systemctl reload nginx
```

## 启动队列和调度器

**Horizon 处理队列，调度器按时触发任务，两个都要运行。** 将以下内容保存到 `/etc/systemd/system/nanmonee-horizon.service`。检查 `/usr/bin/php` 是 PHP 8.5。停止等待时间需要覆盖最长的证书作业。

```ini
[Unit]
Description=nanmonee Horizon
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/nanmonee
ExecStart=/usr/bin/php /var/www/nanmonee/artisan horizon
Restart=always
RestartSec=5
KillMode=mixed
TimeoutStopSec=720
UMask=0027

[Install]
WantedBy=multi-user.target
```

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now nanmonee-horizon.service
```

启用系统 cron 服务。新建 `/etc/cron.d/nanmonee`，由 root 持有，权限 `0644`，末尾保留换行。这里使用系统级 crontab，包含运行用户列。日志文件要纳入轮转。

```text
* * * * * www-data cd /var/www/nanmonee && /usr/bin/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

如果已用 systemd timer 每分钟运行一次 `schedule:run`，跳过 cron。生产只保留一套调度入口，避免并行运行 `schedule:work`。

## 上线检查

将示例域名改为自己的域名。在项目根目录执行以下检查。

```sh
curl -fsS -o /dev/null -w '%{http_code}\n' https://panel.example.com/up
curl -fsS -o /dev/null -w '%{http_code}\n' https://panel.example.com/login
sudo systemctl is-active nanmonee-horizon.service
sudo -u www-data php artisan horizon:status
sudo -u www-data php artisan schedule:list
sudo tail -n 20 storage/logs/scheduler.log
```

- 两个 HTTP 状态都应为 200。用浏览器登录，刷新后会话仍然有效，页面样式正常。
- 服务应为 `active`，Horizon 应显示运行中。调度表应能看到[八项任务](./commands.md)。等待一到两分钟，核对日志中有新的执行记录。`schedule:list` 只能证明任务已注册。
- 进入[管理员操作](./admin.md)完成第一位成员的开通。若任一检查失败，先查[故障排查](./troubleshooting.md)。
