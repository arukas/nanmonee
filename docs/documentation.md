# 维护使用手册

[在线手册](https://arukas.github.io/nanmonee/)的正文在 [`docs/guide/`](guide/README.md)。GitHub 直接渲染目录里的 `README.md`，VitePress 将同一篇文件映射到站点首页。修改手册无需安装 PHP、启动面板或连接数据库。

## 本地预览

准备 Node.js 24 和 npm。在仓库根目录执行以下命令，按终端输出打开 `/nanmonee/` 路径。文档依赖和面板依赖各自使用独立的锁文件。

```sh
npm --prefix docs/guide ci --ignore-scripts
npm --prefix docs/guide run dev
```

交付前运行完整构建和静态预览。构建会检查 Markdown 内部链接。检查中文搜索、页面跳转、手机目录和代码复制，完成后用 `Ctrl+C` 停止预览。

```sh
npm --prefix docs/guide run build
npm --prefix docs/guide run preview
```

新增页面时，在 [GitHub 目录](guide/README.md)和[侧栏配置](guide/.vitepress/config.mts)各添加一个入口。正文使用 `./文件名.md` 形式的相对链接。手册目录以外的项目资料使用 GitHub 完整链接，访问私有仓库的链接需要登录并拥有读取权限。

## GitHub Pages

[Documentation 工作流](../.github/workflows/docs.yml)在 `master` 上的手册、品牌图片或工作流变更时自动运行，也支持手动运行。它只检出手册目录和项目 Logo。仓库未启用 Pages 时仅验证构建，GitHub 内的阅读权限跟随仓库。

**决定发布前先确认读者范围。** 个人私有仓库使用 Pages 需要支持该功能的 GitHub 方案。即使源码私有，发布的网站也可能对互联网公开。请先阅读 [GitHub Pages 的访问说明](https://docs.github.com/zh/pages/getting-started-with-github-pages/what-is-github-pages)，只把适合公开的材料放进 `docs/guide/`。站点会包含正文、图片、站内搜索索引和源仓库链接。

需要发布且已确认允许公开时，按以下步骤处理。

1. 在仓库的 **Settings → Pages → Build and deployment** 中将 **Source** 设为 **GitHub Actions**。不要选择从 `master` 的整个 `/docs` 目录发布，那里还有开发计划和历史材料。
2. 进入 **Actions → Documentation → Run workflow**，选择 `master`。工作流仅在仓库已启用 Pages 且分支为 `master` 时上传 `docs/guide/.vitepress/dist/` 并部署。
3. 从 `deploy` 的环境链接打开站点，检查首页、中文搜索和任一内页的直接刷新。默认站点前缀为 `/nanmonee/`，若改为独立域名或仓库改名，先在站点配置中同步 `base`。

后续只提交手册源文件及锁文件。`node_modules/`、构建缓存和静态产物由 `.gitignore` 排除。私密部署记录、真实账号、凭据、截图和备份请保留在站点目录外。
