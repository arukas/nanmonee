# 升级与备份

以下流程适用于[生产部署](./deploy.md)中的单机安装。选择维护窗口，先确认备份可恢复，再更新代码。使用自动发布系统时，沿用其版本目录和切换流程。

## 更新前检查

```sh
cd /var/www/nanmonee
git status --short
git rev-parse HEAD
git fetch origin master
git log --oneline HEAD..origin/master
git diff --stat HEAD..origin/master -- database/migrations composer.lock package-lock.json .env.example
```

记下当前提交和目标提交，先处理工作区改动。检查新增迁移能否与旧代码共用，比较 `.env.example` 的变化并逐项补充本地配置。不要用模板覆盖 `.env`。如果只有手册变更，面板无需发版。

## 停止写入与备份

维护期间面板和节点接口会暂时不可用。先通知使用者，确认队列中没有即将超时的重要作业。按示例使用文件维护模式时，常规调度任务会跳过维护期。检查已有任务已结束，并暂停其他写入来源。

```sh
sudo -u www-data php artisan down --retry=60
sudo systemctl stop nanmonee-horizon.service
BACKUP="$HOME/nanmonee-backups/$(date -u +%Y%m%dT%H%M%SZ)"
(
    set -e
    umask 077
    mkdir -p "$BACKUP"
    git rev-parse HEAD > "$BACKUP/commit.txt"
    cp .env "$BACKUP/panel.env"
    sudo tar -czf - storage/app > "$BACKUP/storage-app.tar.gz"
)
```

数据库按实际驱动**二选一**。PostgreSQL 示例与部署篇的本机连接相同，通过提示或受保护的密码文件认证。

```sh
pg_dump -h 127.0.0.1 -U nanmonee -d nanmonee -Fc -f "$BACKUP/panel.dump"
pg_restore --list "$BACKUP/panel.dump" | head
```

SQLite 示例使用 SQLite 的在线备份接口，并检查备份副本。如果自定义了 `DB_DATABASE`，先改成对应文件路径。

```sh
sqlite3 database/database.sqlite ".backup '$BACKUP/panel.sqlite'"
sqlite3 "$BACKUP/panel.sqlite" 'PRAGMA integrity_check;'
```

确认每条命令成功，SQLite 检查返回 `ok`。PostgreSQL 的目录清单只能说明归档可读，仍需[做恢复演练](#恢复演练与回退)。单独保存 Nginx、systemd、cron 和证书等站点配置。另行备份外部注入的密钥、持久队列和节点状态，特别是尚未上报的流量批次。备份加密后异地保存，密钥与数据库副本分开保管。

## 更新面板

以下命令假设工作区干净、依赖下载可用、已审核 `origin/master`，且备份验证通过。逐条执行，有错误时保持维护状态。`git merge --ff-only` 拒绝分叉历史，遇到失败先查原因。

```sh
sudo -u www-data php artisan config:clear
git merge --ff-only origin/master
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
npm ci --include=dev
npm run build
test -s public/build/manifest.json
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan migrate:status
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan view:cache
sudo systemctl reload php8.5-fpm
sudo systemctl start nanmonee-horizon.service
sudo -u www-data php artisan horizon:status
sudo -u www-data php artisan up
```

检查 `/up`、登录、样式、订阅更新、节点通信和下一次调度日志。用 `php artisan queue:failed` 查看是否新增失败，保留旧版本和备份至确认稳定。

## 只修改环境配置

先核实没有切换数据库、Redis 地址或队列前缀。若切换了队列连接，先用服务管理器停掉旧进程并规划未完成任务的处理。一般配置变更可执行下列命令。

```sh
sudo -u www-data php artisan config:cache
sudo systemctl reload php8.5-fpm
sudo systemctl restart nanmonee-horizon.service
sudo -u www-data php artisan horizon:status
```

使用常驻 `schedule:work` 时，还要重启该进程。共享 Redis 时避免 `cache:clear`、`optimize:clear` 或全库清空，以免清掉其他应用的数据。

## 恢复演练与回退

1. 准备独立空库、隔离的应用目录与 Redis，关闭外发通知、节点通信和调度。PostgreSQL 示例要求 `nanmonee_restore_test` 是新建的专用空库，连接角色拥有该库的建表权限。

   ```sh
   pg_restore --exit-on-error --no-owner --no-privileges -h 127.0.0.1 -U nanmonee -d nanmonee_restore_test "$BACKUP/panel.dump"
   ```

2. SQLite 则复制备份文件到独立目录。用备份对应的代码、`APP_KEY` 和 `storage/app`，把环境变量改为演练地址和隔离库。确认没有带入生产配置缓存，再核对迁移、登录、成员数量及加密字段能否正常读取。
3. 更新失败且还未改库，或确认新结构兼容旧版本时，可以从记录的提交另建发布目录，按该版本的锁文件重装依赖并重建前端，切换回旧版后重启服务。
4. 若迁移与旧代码不兼容，先保持停写，留下失败现场的备份。在隔离库验证恢复结果，评估备份时间之后的新增数据，再决定切换。不要直接执行 `migrate:fresh`、盲目回滚迁移或覆盖现网数据库。
