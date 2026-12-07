# PostgreSQL / Valkey 部署兼容性（T26）

更新日期：2026-10-19。状态：已完成。新环境交接后先完成本项，再部署应用并接续 T23。验收针对项目迁移和业务行为；PostgreSQL 的行锁能力按其既有事务语义使用。

以下部署状态记录 T26 结束时的环境；T23 已接续完成首次部署和常驻验收，当前状态见 生产运行说明（本地记录）。

## 环境与范围

| 项目 | 本次环境 |
| --- | --- |
| 目标主机 / 站点 | `panel-host.example.com` / `https://panel.example.com` |
| 交接运行版本 | Debian 13 amd64、PHP CLI/FPM 8.5.11、PostgreSQL 18.6、Valkey 8.1.1、PhpRedis 6.3.0 |
| PHP 验收入口 | 本机 tamadock `workspace`，PHP 8.5.9 / PhpRedis，经仅绑定回环的临时 SSH 转发连接目标服务 |
| 数据库隔离 | 新建 `nanmonee_t26_*` 临时数据库与独立受限角色；并发用例另建随机 schema |
| Valkey 隔离 | 单逻辑 DB0；缓存、会话、队列和 Horizon 均使用本次随机前缀 |
| 部署状态 | 正式应用尚未部署；`/srv/nanmonee/current` 尚不存在，Horizon 和 Schedule timer 保持 disabled |

没有将本机或原调试站点的业务数据搬到新服务器，没有修改真实 `.env`、APP_KEY、正式数据库或原有节点/HAProxy 配置。PG17 回滚集群及环境准备备份沿用交接记录，不在本项清理。

## 代码调整

- `MemberAssignmentService`：在分配、撤销和手动/自动重置前锁定已有分配；复制模板及默认访问组时使用共享锁；站点批量重排下次日期时锁定当前分配，避免使用过期快照。
- `AccessGroupSelection`：按 ID 顺序锁定实际可选组后再计数，保护校验到绑定之间的状态；不用带行锁的聚合查询。
- 站点设置更新先锁定设置记录；访问组与公告沿用项目已有的无值变更 UPDATE 取得写锁，再读取审计快照，兼顾 SQLite 与 PostgreSQL。
- 原有并发测试支持 PostgreSQL 随机 schema，保留 SQLite 文件隔离；节点上报契约夹具显式指定其固定成员编号，不依赖数据库是否回滚自增序列。
- 新增独立的 `ValkeyCompatibilityTest` 与一次失败后成功的测试作业，覆盖真实 Redis 驱动及 Horizon 元数据。默认 `composer test` 不连接外部服务。

没有新增依赖、业务表、模型字段或客户端格式；不需要业务库迁移或 IDE Helper 重生成。

## 验收结果

| 检查 | 结果 |
| --- | --- |
| SQLite 完整行为与并发回归 | 664 项 / 5859 次断言通过 |
| 节点上报夹具修正后的定向回归 | 44 项 / 242 次断言通过 |
| 最终访问组 / 公告锁定修复后的回归 | 50 项 / 514 次断言通过 |
| PostgreSQL 关键业务检查 | 14 项 / 230 次断言通过；访问组/公告完整操作与审计、全量建表迁移、个人分配与默认组、停用组、重排日程、自动重置、确认丢失重发、64 位字节与跨节点溢出、八类审计联合查询、双格式订阅秘密隔离 |
| Valkey / Horizon 真实驱动 | 1 项 / 25 次断言通过；DB0、缓存 TTL、Lua 锁、会话保存/恢复、实际 worker 首次失败后重试成功、队列清空及 Horizon 完成状态 |
| PHP 格式修复及检查 | 153 个 PHP 文件通过 |

PostgreSQL 当时只做了定向验收（14 项），并未在 PG 上执行全部 SQLite 测试；该限制已在 2026-11-17 由双驱动套件消除，见上一节。前端和节点后端未改动，未重复构建页面、代理流量或 Go 竞态验收。PHP-FPM 8.5.11 的应用请求、常驻 Horizon 的重启/恢复及实际定时触发留到 T23；备份恢复和首版联调留到 T24。

## 双驱动测试套件（2026-11-17）

T26 当时只对 PostgreSQL 做了定向验收（14 项），默认套件一直跑内存 SQLite，因此「本地全绿、线上 500」不是个例而是一类结构性问题：2026-11-17 的 `vps_operations.action = varchar(16)` 事故就是这么漏出去的——17 个升级测试全部通过，而 PostgreSQL 直接拒绝 17 字符的 `upgrade_requested`。

现在默认套件在两种驱动上都必须通过，并以 PostgreSQL 为准绳：

```sh
# SQLite（内存库，默认）
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer test

# PostgreSQL 18（tamadock 的 postgres 服务，独立测试库）
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace sh -c 'PGDATABASE=nanmonee_test composer test:pgsql'
```

`scripts/test-pgsql.sh` 先 `migrate:fresh` 重建测试库，再把 `DB_CONNECTION=pgsql`、连接参数、`CACHE_STORE=array`、`SESSION_DRIVER=array`、`QUEUE_CONNECTION=sync` 注入进程环境（不读 `.env`，也不碰 Valkey），然后 `exec php artisan test "$@"`，所以 `--filter`、`--parallel` 等参数照常透传。`PG*` 变量可按需覆盖；**绝不能指向正式库**，脚本会重建 schema。

两边保持一致的写法约定，新增测试不得依赖 SQLite 特有行为：

| 场景 | 不允许 | 改用 |
| --- | --- | --- |
| 列举表 / 整库快照 | `sqlite_master`、`orderbyRaw('rowid')` | `Tests\Support\DatabaseSnapshot::take()`（`Schema::getTables()` + 主键排序） |
| 断言约束拒绝写入 | 只匹配 SQLite 报错文本、直接执行失败语句 | `Tests\Support\AssertsDatabaseRestrictions`：在嵌套事务（PG 上即 savepoint）里执行，并匹配两种驱动的报错 |
| 模拟写入失败 | 裸 `CREATE TRIGGER ... RAISE(ABORT)` DDL | `Tests\Support\DatabaseGuards::failInsertsInto()`，按驱动分别生成 SQLite 触发器或 PL/pgSQL 函数 |
| 依赖自增 ID 的夹具 | 假设从 1 开始 | `Tests\TestCase::setUp()` 里的 `Sequences::reset()` 已把 PG 序列重置到 1 |

其中 savepoint 一项尤其重要：SQLite 报错后事务照常可用，PostgreSQL 会进入 `25P02`，如果测试吞掉异常后继续查询，后续断言会变成一片「current transaction is aborted」，掩盖真正的失败点。

`Sequences::reset()` 用 `ALTER SEQUENCE ... RESTART WITH 1`，该语句本身是事务性的，随 `RefreshDatabase` 回滚而失效，所以不会在测试之间留下状态。

**当前基线：SQLite 866 项 / 7473 断言，PostgreSQL 18 866 项 / 7473 断言，逐项一致；Pint 242 文件。** 两边数字相同即表示没有测试被驱动差异跳过。

本次修掉的 PostgreSQL 专属失败共 8 类 34 项：整库快照（3 个文件）、外键报错文本（3 处）、拒绝写入后的事务中毒（2 处）、`plan_id=1.5` 触发 `22P02`（面板侧同时改为先校验整数）、重建命令把默认连接写死成 `sqlite`、节点同步夹具依赖固定成员 ID、SQLite 专用触发器 DDL，以及两处与自增 ID 相关的分页/日期断言。

## 复验方式

从 tamadock 目录执行。先创建专用临时数据库与受限角色；将连接变量写入项目内被 Git 忽略、权限 0600 的 shell 环境文件 `.env.pgsql-test`，至少包含 `DB_CONNECTION=pgsql`、独立 `DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD`、`DB_HOST`、`DB_PORT`、`DB_URL=`。使用已有安全连接方式，不把数据库暴露到公网。Laravel 的 `RefreshDatabase` 会重建测试库，不能指向正式数据库。

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace sh -c 'set -a; . ./.env.pgsql-test; exec php vendor/bin/phpunit --filter="test_confirmation_loss_and_reordered_retries_keep_the_first_receipt_and_never_charge_twice|test_signed_64_bit_byte_limit_is_accepted_without_float_conversion"'
```

Valkey 使用另一份私密 `.env.valkey-test`，包含 `NANMONEE_RUNTIME_TEST=1` 和实际 `REDIS_HOST`、`REDIS_PORT`、`REDIS_USERNAME`、`REDIS_PASSWORD`。测试自行生成随机前缀，强制 default/cache/Horizon 为 DB0；只删除该前缀下的测试键，不执行 `FLUSHDB`。

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace sh -c 'set -a; . ./.env.valkey-test; exec php vendor/bin/phpunit tests/Integration/ValkeyCompatibilityTest.php'
```

本次验收后已删除临时数据库和角色；目标 PG18.6 的正式 `nanmonee.public` 仍为 0 张表。Valkey 8.1.1 本次随机前缀键及早期开发前缀的探针 Horizon 元数据均已归零；后者按测试作业 UUID 核对后清理。PHP-FPM、Caddy、PG18、Valkey、HAProxy 仍 active，Horizon/timer 仍 disabled，`current` 不存在。私密连接文件和临时 SSH 转发已清理；新环境的正式数据库与根私密配置文件始终保留。

## 下一项

T23：在该主机进行首次应用部署，安全映射私密 `POSTGRES_*` 到 Laravel `DB_*`，配置 Valkey DB0 和独立生产前缀，随后启用 Horizon / Schedule 并验证重启、失败重试及健康状态。自动重置保持每小时业务规则，systemd timer 每分钟调用 `schedule:run`；Horizon 停止等待时间须大于最长作业，worker timeout 须短于队列 retry_after。依据 [Laravel Horizon](https://laravel.com/framework/docs/horizon) 与 [调度说明](https://laravel.com/framework/docs/scheduling)。
