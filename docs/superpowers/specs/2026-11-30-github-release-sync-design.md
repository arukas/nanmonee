# GitHub Release 同步设计

日期：2026-11-30

## 目标与边界

在管理员的「版本登记」页增加手动「从 GitHub 同步」，把 `arukas/nanmonee-node` 的所有尚未登记 Release 写入现有 `node_releases` 表。页面来源默认为 `https://github.com/arukas/nanmonee-node/releases`，后端使用对应的 GitHub REST API，不解析 HTML。

本次只做管理员显式触发的同步，不增加定时任务、Webhook、VPS 目标分配或升级执行，也不改变现有手工登记和镜像地址能力。无需数据库迁移。

## 已选方案

采用「同步所有缺失版本」，不采用「只同步最新版本」。这样当前及历史 Release 都能补齐，重复同步保持幂等。已存在版本即使已停用、下载地址不同或摘要不同，也原样跳过，避免同步悄悄改变已审批的升级产物。

## 数据与校验

- 使用现有 `config/node-release.php` 的 owner、repository、tag prefix 派生 API、页面来源及下载地址；不允许请求表单指定任意 URL。
- 包含 prerelease（当前正式发布均为 prerelease），排除 draft；支持 Release 列表分页。
- 只接受符合现有 `NodeRelease::VERSION_PATTERN` 的 `node-v<version>` Tag。
- 每个候选 Release 必须提供 `nanmonee-node`、`nanmonee-node-updater`、`nanmonee-nodectl` 和 `SHA256SUMS` 资产。
- 从该 Tag 的固定 GitHub 下载地址读取 `SHA256SUMS`，严格解析三个必需产物的 64 位小写 SHA-256；缺失、重复、非法或网络失败均不登记该版本。
- 所有外部请求设置连接/总超时和响应大小上限，处理限流与服务端错误。先完成网络读取，再写数据库。
- 新记录包含版本、标准下载目录、三个摘要、来源说明和 `is_active=true`。同步结束报告新增、已存在及跳过数量与原因；失败不触发升级。

## 页面与权限

沿用 `/releases` 的管理员授权和 CSRF。列表工具栏显示来源链接及同步按钮，沿用现有样式和反馈区域；成员不能访问同步路由。同步请求增加短冷却时间，避免连续点击消耗 GitHub 限额。

## 验证

使用 Laravel HTTP fake 覆盖：预发布导入、分页、幂等、已有/停用记录不变、缺少或非法资产、网络失败无写入、成员禁止及冷却限制。运行 Pint、SQLite 与 PostgreSQL 全量测试和前端构建，并在真实页面验证同步结果。生产发布前完成一致性备份及隔离恢复检查，保留上一 release 供回退。
