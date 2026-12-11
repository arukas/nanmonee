# UI Accessibility Refinement Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 修正全站关键颜色对比度，改善复制反馈、触屏目标与文字阅读体验，同时保留所有现有业务流程。

**Architecture:** 在现有单一 CSS 入口集中调整设计令牌，在现有原生 JavaScript 入口复用一个小型复制按钮状态函数。用 Node 原生测试先做静态对比度和异步交互回归，再以 Laravel 双数据库测试和真实浏览器验收兜底。

**Tech Stack:** CSS、Laravel Blade、Tailwind CSS 4、原生 JavaScript、Node test runner、Vite 8、PHPUnit、SQLite、PostgreSQL。

**Spec:** `docs/superpowers/specs/2026-12-11-ui-accessibility-refinement-design.md`

## Global Constraints

- 不新增依赖、前端框架、浅色主题或业务功能，不改路由、字段、CSRF、校验和敏感链接规则。
- 所有 Shell 命令以 `rtk` 开头；PHP 与 Composer 使用 tamadock `workspace`。
- 保留现有响应式表格、键盘焦点、减少动态效果和强制色彩模式。
- 剪贴板成功与拒绝路径必须保持异步状态可观察，后台浏览器的权限提示不得被绕过。

## Review Focus

- 主按钮渐变最浅端点：白字不得低于 4.5:1，由 Task 1 静态对比度测试固定。
- 输入与编辑器默认边界：对 `#11141b` 背景不得低于 3:1，由 Task 1 测试固定。
- 剪贴板权限长期未决：立即显示等待状态并禁止重复点击，由 Task 2 延迟 Promise 测试固定。
- 剪贴板未定义或拒绝：显示并选中文本，恢复可操作按钮且链接显隐状态一致，由 Task 2 测试固定。
- 粗指针与窄屏：44px 目标、卡片表格及普通文本不横向溢出，由 Task 3 浏览器检查固定。

---

### Task 1: Color, Typography and Touch Targets

**Files:**
- Create: `tests/js/color-contrast.test.mjs`
- Modify: `resources/css/app.css`

**Interfaces:**
- Produces: 主色 `--purple: #6f50df`、`--purple-hover: #7656df`；悬停端点 `#704fd9`、`#795bdc`；输入边界 `#626b81`、悬停边界 `#81899c`。

- [ ] **Step 1: Write failing contrast tests.** 从 CSS 读取上述令牌和渐变端点，用 WCAG 相对亮度公式断言白字均至少 4.5:1；断言输入边框对 `#11141b` 至少 3:1，并检查 CodeMirror 使用同一边界色。
- [ ] **Step 2: Run `rtk node --test tests/js/color-contrast.test.mjs`; expect failure on the old light purple endpoints and old `#454c5e` border.**
- [ ] **Step 3: Implement the tokens and states.** 更新主按钮默认/悬停渐变、输入及编辑器边框；表头和徽标为 12px、导航组标签为 11px；标题使用 `text-wrap: balance`，段落和列表使用 `text-wrap: pretty`；在 `pointer: coarse` 下把导航组和内联折叠入口提高到至少 44px。
- [ ] **Step 4: Run `rtk node --test tests/js/color-contrast.test.mjs && rtk npm run build`; expect both to pass.**
- [ ] **Step 5: Commit the tested CSS and regression test as the color refinement task.**

### Task 2: Observable Copy Feedback

**Files:**
- Modify: `resources/js/app.js`
- Modify: `tests/js/subscription-links.test.mjs`

**Interfaces:**
- Produces: `setCopyButtonState(button, 'pending'|'success'|'error')`，同步更新文字、`disabled`、`aria-busy` 与 `data-copy-state`；订阅及通用复制按钮共用该函数。

- [ ] **Step 1: Write failing asynchronous tests.** 用延迟 Promise 断言点击后立即出现「复制中…」、按钮禁用且 `aria-busy=true`；成功后出现「已复制」并恢复；未定义/拒绝后出现「请手动复制」、文本选中且 `aria-pressed` 保持正确。为 `data-copy-value` 添加同一状态回归。
- [ ] **Step 2: Run `rtk node --test tests/js/subscription-links.test.mjs`; expect failure because the current buttons remain unchanged while clipboard access is pending.**
- [ ] **Step 3: Implement one shared state helper.** `pending` 设置「复制中…」、禁用和忙碌状态，`success` 设置「已复制」，`error` 设置「请手动复制」；保留原 aria-label 上下文、各调用方现有状态区域文案和手动复制回退，不增加定时器。
- [ ] **Step 4: Run `rtk npm test && rtk npm run build`; expect all tests and the production build to pass.**
- [ ] **Step 5: Commit the tested copy interaction task.**

### Task 3: Full Verification and Cleanup

**Files:**
- Verify only; do not modify product behavior in this task.

**Interfaces:**
- Consumes: Tasks 1–2 的 CSS 与复制交互。

- [ ] **Step 1: Run Pint fix/check, SQLite and PostgreSQL suites, Node tests and Vite build; all must pass.**
- [ ] **Step 2: Rebuild the isolated HTTPS review assets and exercise login, members, nodes, traffic filters, usage and subscription reveal/copy states at desktop and 390px.** Check visible focus, 44px touch targets, no page-level horizontal overflow and unchanged sensitive-link concealment. Do not bypass the browser clipboard permission prompt.
- [ ] **Step 3: Inspect `git diff` and `git status`, remove only this run's temporary database/router/container, revert the temporary Caddy handle and reload, then record any unverified permission limitation in the final handoff.**
