# 环境配置

首次搭建请先看[本地安装](guide/install.md)或[生产部署](guide/deploy.md)。本页补充 tamadock 开发环境的配置、测试和格式化方法。PHP 版本和扩展以 `composer.json` 为准，使用 `composer.lock` 安装依赖。示例从 tamadock 目录执行，`rtk` 是可选的命令输出工具，未安装时从 `docker compose` 开始执行即可。

## `.env` 配置

全新安装时把 `.env.example` 复制为 `.env`，安装 Composer 依赖后仅在 `APP_KEY` 为空时运行一次 `php artisan key:generate`。已有站点请保留原密钥。`.env` 由 Git 忽略，设置权限使应用可读，限制其他用户访问。

| 变量 | 填写内容 |
| --- | --- |
| `APP_URL` | 填写实际 HTTPS 地址，例如 `https://nanmonee.test` |
| `SESSION_SECURE_COOKIE` | 已设为 `true`，会话 Cookie 仅通过 HTTPS 发送 |
| `DB_CONNECTION` | 已设为 `sqlite` |
| `DB_DATABASE` | 已设为 `database/database.sqlite`，框架按项目根目录解析文件路径 |
| `REDIS_HOST` / `REDIS_PORT` | 预填当前 Compose 服务 `redis:6379`；使用其他 Redis 时修改 |
| `REDIS_PASSWORD` | 按 Redis 实例配置；模板中保留 `null` |
| `REDIS_USERNAME` | 默认用户保留 `null`；使用 Redis ACL 用户时填写用户名 |
| `REDIS_DB` / `REDIS_CACHE_DB` | 预填队列/会话库 `0`、缓存库 `1`；可按现有 Redis 的分配调整 |

包含空格、`#` 等字符的值用双引号括起来。密钥和密码直接填入本地文件。

`QUEUE_CONNECTION`、`SESSION_DRIVER` 和 `CACHE_STORE` 已设为 `redis`；Horizon 使用 Redis 队列。[Laravel Horizon 文档](https://laravel.com/docs/13.x/horizon)要求 Redis，且不支持 Redis Cluster。

Redis 和 Horizon 键前缀分别为 `nanmonee_database_`、`nanmonee_horizon:`。在同一个 Redis 中部署多个实例时，各实例需使用不同前缀；共享 Redis 时不要执行全库清空操作。

数据库使用项目根目录下的 `database/database.sqlite` 文件，在容器中对应 `/var/www/nanmonee/database/database.sqlite`。不需要额外数据库服务，也不需要数据库主机、端口、用户名或密码。数据库文件及 SQLite 日志文件已被 Git 忽略；备份时仍需保留数据库内容。[Laravel SQLite 配置说明](https://laravel.com/docs/13.x/database#sqlite-configuration)。

## 本地 HTTPS

将本地 HTTPS 域名解析到开发环境，并在反向代理中将站点根目录设为项目的 `public/`。确保浏览器信任证书，`APP_URL` 与实际访问地址一致。tamadock 中的项目根目录为 `/var/www/nanmonee`。

## 运行方式

以下命令从本地 tamadock 目录执行。项目在容器中的路径为 `/var/www/nanmonee`。

清除旧配置并执行数据库迁移：

```sh
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan config:clear
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan migrate
```

首次安装时先创建空的 `database/database.sqlite` 文件；已有数据库时不要覆盖或清空该文件。

Horizon 和调度器分别在两个终端运行：

```sh
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan horizon
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace php artisan schedule:work
```

[调度表](guide/commands.md#定时任务与补跑)包含 8 项任务。Telegram 四项检查每分钟执行，Horizon 指标每五分钟采样，流量重置和证书续期每小时检查，VPS 网络信息每六小时刷新。`usage:reset-due` 直接写库，入队的任务还依赖 Horizon。生产选择 cron 或 systemd timer 每分钟触发一次 `schedule:run`，不要同时再启动 `schedule:work`。

检查计划或手动补跑自动重置：

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace php artisan schedule:list
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace php artisan usage:reset-due
```

重置按业务日期零点到期，每小时检查，允许稍晚；漏跑补到当前周期，重复检查不再次清零。旧分配缺少日程时先初始化未来日期，保留计数。具体规则、系统记录与运行边界见 [自动重置模块](modules/automatic-resets.md)。

运行框架测试：

```sh
rtk docker compose -p tamadock exec -T --user 1000:1000 --workdir /var/www/nanmonee workspace composer test
```

测试使用内存 SQLite、数组缓存和会话、同步队列，不连接 `.env` 中的数据库或 Redis。

## PHP 格式

PHP 代码统一采用 PSR-12，已在 `pint.json` 中配置 Laravel Pint 的 `psr12` 预设。每次修改 PHP 代码后，从 tamadock 目录执行自动修复和检查：

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer format
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer format:check
```

格式修复会写入源文件，使用 workspace 的默认用户执行。`format:check` 只检查；发现不符合规则的文件时返回失败。生成的运行缓存、依赖和 Blade 模板不参与本次 PHP 格式化。[Laravel Pint 文档](https://laravel.com/docs/13.x/pint)。

修改后执行格式修复的要求也已写入项目 `AGENTS.md`。

## IDE 提示与模型注释

已安装开发依赖 `barryvdh/laravel-ide-helper` 3.7.0。从 tamadock 目录执行一条命令，生成 Laravel Facade 提示、PhpStorm 容器类型提示和模型 PHPDoc，随后自动修复并检查 PSR-12 格式：

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer ide-helper
```

模型注释使用 `ide-helper:models --write --reset --no-interaction`，直接写入 `app/Models` 下的模型文件。字段类型、关系和访问器由当前模型代码及数据库表结构推导；修改表结构后先执行迁移，再生成注释。`--reset` 用于清理旧的生成标记并更新类型，模型类的 PHPDoc 由工具维护，手写说明放在方法或属性注释中。[IDE Helper 官方说明](https://github.com/barryvdh/laravel-ide-helper#automatic-phpdocs-for-models)。

模型源码中的注释随代码提交；`_ide_helper.php`、`_ide_helper_models.php` 和 `.phpstorm.meta.php` 是本地生成的 IDE 提示文件，已加入 Git 忽略及 Pint 排除列表。新增或修改模型、关系、访问器、类型转换或数据库字段后执行此命令的要求已写入 `AGENTS.md`。

## 运行兼容性

应用会话、缓存和 Horizon 队列可以使用 Redis 或 Valkey。数据库支持 SQLite 和 PostgreSQL，测试命令及隔离配置见 [运行兼容性](modules/runtime-compatibility.md)。

Horizon 面板位于 `/horizon`，开发和生产环境均仅允许已登录的有效管理员访问。生产设置 `APP_ENV=production`、`APP_DEBUG=false`，保留对应数据库的 `APP_KEY`。服务配置和上线检查见[生产部署](guide/deploy.md)。
