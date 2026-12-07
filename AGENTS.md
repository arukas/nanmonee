# 项目开发约定

- **`AGENTS.local.md` 优先**：部署目标、验收环境和生产变更边界由本地约定提供。将实际地址、凭据、部署记录和实机截图放在 Git 忽略的本地文件中。

- 当前主线为 `master`。

- 全局任务与验收标准见 `docs/roadmap.md`，执行提示词见 `docs/agent-prompt.md`。用户要求推进功能但未指定编号时，按计划选择第一个依赖满足、必要输入齐全的待开始任务；默认一次只做一个功能。文档或规划请求按其范围执行，不自动开始业务开发。
- 自研 gRPC 节点 T35—T43 已完成。接续节点开发前读 [交接](docs/agent-handoff.md)、[开发方案](docs/go-node-development-plan.md)、[Go node 模块](docs/modules/go-node.md) 与 [可行性调研](docs/node-grpc-research.md)，核对分支和 Git 状态。历史 T40 的验收结论只覆盖当时的隔离验证。
- 检查未通过时先修复，不提交、推送或发布未验收完成的功能。不混入用户已有改动，不自动继续下一个功能；破坏性迁移或生产数据重置须单列并获得明确授权。
- 节点协议范围只保留 VLESS（Reality + `xtls-rprx-vision`）、Hysteria2、AnyTLS、TUIC，四种协议均已接入并验收；VLESS 不扩展其他安全或传输组合。Naive 已按用户要求取消，不纳入项目范围或后续计划。
- 后续按 `docs/roadmap.md` 每次只推进并验收一项；完成后整理精简交接摘要（结果、验证、提交、限制与下一项），供对话上下文压缩后接续。
- 节点接入遵循 `docs/feature-selection.md` 的「节点版本兼容边界」：将节点后端 API、sing-box 等内核及客户端格式的版本差异隔离，业务规则不直接依赖外部配置或 API；首版节点接入只实现并验收一个明确的后端/内核版本组合，客户端同时支持 Mihomo YAML 和 sing-box JSON，各自锁定验收版本，后续按实际差异增加兼容。
- 所有 Shell 命令以 `rtk` 开头。
- PHP 代码遵循 PSR-12，以项目根目录的 `pint.json` 为准。
- PHP、Artisan、Composer 命令通过 tamadock 的 `workspace` 容器执行，项目路径为 `/var/www/nanmonee`。
- 每次修改 PHP 代码后，必须执行格式修复并确认检查通过。以下命令从 本地 tamadock 目录 执行：

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer format
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer format:check
```

- 测试必须在 SQLite 与 PostgreSQL 两端都通过，因为生产用 PostgreSQL 而 SQLite 会放过声明长度、CHECK 约束与外键报错等差异。改动业务代码或测试后，除默认的 `composer test` 外还要跑一次 `composer test:pgsql`；新增测试不得依赖 `sqlite_master`、`rowid`、SQLite 专用触发器 DDL 或自增 ID 从 1 开始，改用 `tests/Support/` 下的快照、约束与触发器助手。约定详见 [运行兼容性](docs/modules/runtime-compatibility.md#双驱动测试套件2026-11-17)。

- 新增或修改 Eloquent 模型、关系、访问器、类型转换或数据库字段后，先执行需要的数据库迁移，再从 tamadock 目录执行以下命令。它会重新生成模型 PHPDoc、Facade 提示和 PhpStorm 元数据，并自动修复、检查 PSR-12 格式：

```sh
rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace composer ide-helper
```

- 模型类上的 `@property`、`@method` 和 `@mixin` 由 IDE Helper 生成；手写说明放在方法或属性的注释中。生成的独立 IDE 提示文件留在本地，不提交到 Git。
