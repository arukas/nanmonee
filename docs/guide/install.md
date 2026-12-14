# 本地安装

这条路径用 SQLite、单机 Redis 或 Valkey 跑通开发环境，最后用新建的管理员登录。要搭建对外提供服务的面板，直接看[生产部署](./deploy.md)。

## 准备环境

| 组件 | 需要准备的内容 |
| --- | --- |
| PHP | PHP 8.5 CLI、Composer 2。启用 `pdo_sqlite`、`redis`、`mbstring`、`openssl`、`sodium`、`dom` 等扩展。Horizon 需要 `pcntl` 和 `posix`，Windows 请使用 WSL 或 Linux 容器 |
| 前端 | 推荐 Node.js 22.12 以上的 22.x 或 24 LTS，使用 npm 和仓库里的 `package-lock.json` |
| Redis | 启动单机 Redis 或 Valkey。即使用 SQLite，默认的会话、缓存和队列也需要它。Horizon 不支持 Redis Cluster |
| 代码 | 安装 Git。使用下方 HTTPS 地址可直接克隆公开仓库，已检出代码的读者从项目根目录继续 |

```sh
git clone https://github.com/arukas/nanmonee.git
cd nanmonee
```

以下命令在项目根目录执行。已配置 tamadock 的开发者可以先从 **tamadock 目录**进入工作区，再执行 PHP 和 Composer 命令。新开的每个终端都要进入同一工作区。保留交互终端，方便后面输入密码。

```sh
docker compose -p tamadock exec --workdir /var/www/nanmonee workspace sh
```

如果容器中没有对应版本的 Node.js，可以在宿主机同一份源码的根目录运行 npm 命令。项目本身不附带 tamadock 配置。

## 初始化空项目

仅在新安装时执行。已有 `.env` 或数据库时，先核实它们对应哪个环境，保留原 `APP_KEY`，按[升级与备份](./maintenance.md)操作。

```sh
cp -n .env.example .env
chmod 600 .env
composer install
composer check-platform-reqs
npm ci
npm run build
```

编辑 `.env`，按你的访问方式选择一列。直接在本机试用时用左列，已经配好本地域名、证书和反向代理时用右列。

| 配置项 | 本机回环 HTTP | tamadock 本地 HTTPS |
| --- | --- | --- |
| `APP_ENV` | `local` | `local` |
| `APP_URL` | `http://127.0.0.1:8000` | `https://nanmonee.test` 或实际域名 |
| `SESSION_SECURE_COOKIE` | `false`，仅限本机 HTTP | `true` |
| `REDIS_HOST` | `127.0.0.1` | `redis` 或服务名 |
| `REDIS_PORT` | `6379` 或实际端口 | 容器网络中的服务端口 |

- 保留 `DB_CONNECTION=sqlite`、`DB_DATABASE=database/database.sqlite`。确认 PHP 进程可写入 `database/`、`storage/` 和 `bootstrap/cache/`。若 CLI 和 FPM 使用不同用户，需让 FPM 也能读 `.env`，可按[生产部署](./deploy.md)设置专用组权限。
- 按实例填写 `REDIS_PASSWORD`，使用 ACL 时也填写 `REDIS_USERNAME`。只能使用 DB 0 的实例还需设 `REDIS_CACHE_DB=0`。不要复用生产 Redis。
- 模板已将 `SESSION_DRIVER`、`CACHE_STORE` 和 `QUEUE_CONNECTION` 设为 `redis`。其他字段的说明见[环境配置](https://github.com/arukas/nanmonee/blob/master/docs/environment.md)。

确认 `.env` 里的 `APP_KEY` 仍为空、数据库指向本地新文件，再执行下列命令。`key:generate` 只在首次安装时执行一次。

```sh
test -f database/database.sqlite || touch database/database.sqlite
php artisan config:clear
php artisan key:generate
php artisan migrate
php artisan app:admin admin --name="站点管理员"
```

按提示输入两次密码，输入时终端不回显。用户名为 3 至 32 位，以小写字母或数字开头，其余还可使用 `_`、`.`、`-`。密码至少 8 个字符，最多 72 字节。多字节字符也计入字节上限。

## 启动并登录

直接在本机运行时，在第一个终端启动开发服务器。已经使用 Caddy 或 Nginx 的读者将站点根目录指向 `public/`，跳过此命令。

```sh
php artisan serve --host=127.0.0.1 --port=8000
```

另开两个终端，分别在项目根目录启动下面两个常驻进程。用 `Ctrl+C` 停止对应进程。

```sh
php artisan horizon
```

```sh
php artisan schedule:work
```

访问 `APP_URL` 对应地址的 `/login`，登录后应看到成员列表。检查 `/up` 返回 200，再运行 `php artisan horizon:status` 确认队列工作正常。需要前端热更新时另开终端运行 `npm run dev`，仅试用时上面的静态构建已经够用。

接着按[管理员操作](./admin.md)创建访问组和套餐，再[接入节点](./nodes.md)。如果登录后又回到登录页，先[检查 Cookie 与 Redis](./troubleshooting.md)。
