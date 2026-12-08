# Telegram Bot

> T45—T50 基础通知与 T52—T55 成员通知、自助菜单和绑定反馈已验收，见[开发交接](../agent-handoff.md)。
> 范围：本文描述站点 Bot 接入、Webhook、投递基础、成员绑定、通知偏好、公告目标发现、每日用量、流量预警、套餐到期提醒、成员自助菜单及公告推送。

## 入口与权限

- 管理入口：`GET /settings/telegram`，侧栏「Telegram Bot」。仅 `is_admin` 且账号有效的管理员可访问；普通成员 403，未登录跳转登录。
- 写操作都需要 CSRF：导入/重新核验、更换 Token、启停、注册/删除 Webhook、只读诊断。
- 打开页面不会主动外呼 Telegram。所有网络动作都由管理员点击按钮明确触发。
- Token 与 Webhook 来源密钥只显示“已配置/未配置”，页面、操作记录、日志都不回显内容。

## 环境变量

| 变量 | 用途 | 规则 |
| --- | --- | --- |
| `TELEGRAM_BOT_TOKEN` | 首次导入或更换 Token 的来源 | 只在明确点击导入/更换时读取；核验成功后加密保存到数据库。之后修改环境变量不会覆盖已保存 Token |
| `TELEGRAM_GROUP_ID` | 首次导入时的初始公告目标 | 必须是非 0 整数（私密群为负数）；导入时只读 `getChat` 记录类型、标题和 chat ID。值为 0 或非法时忽略 |
| `TELEGRAM_SERVICE_ENABLE` | 服务总开关 | 严格布尔：`true`/`1`/`on`/`yes` 为开，其余（含空值和非法值）为关。只认环境变量，面板不能绕过 |
| `TELEGRAM_WEBHOOK_BASE_URL` | 可选的公网 HTTPS Webhook 源站地址 | 留空时沿用面板地址。使用独立主机时只转发 `POST /api/telegram/webhook`，注册和诊断共用这一配置 |

判定顺序：`config('telegram.enabled') && telegram_settings.is_enabled` 同时为真才处理更新和发送消息。环境开关关闭时，合请求仍会进行来源校验与去重入账，但不生成回复、日报或公告；面板关闭同理。

`config/telegram.php` 固定 API 地址、Webhook 路径、队列名、HTTP 超时、最大尝试次数与请求体上限。默认日报时间由 `TelegramSetting` / 迁移定义，公告摘要上限由 `TelegramAnnouncementService` 定义；API 域名不允许管理员自定义。

## 数据结构

| 表 | 作用 |
| --- | --- |
| `telegram_settings` | 单例（id=1）。加密 `token`、加密 `webhook_secret`、`bot_id`/`bot_username`/`bot_name`、`is_enabled`、`daily_report_time`、`announcement_chat_id`/`announcement_chat_title`/`announcement_chat_type`、`version`、`verified_at`、`last_error_code` |
| `telegram_setting_operations` | 管理员导入、换 Token、启停、Webhook 注册/删除的审计；不保存 Token 或密钥 |
| `telegram_updates` | 按 `bot_id + update_id` 唯一去重；只存 kind 和时间，不存原始 Update 或聊天内容 |
| `telegram_deliveries` | 去重键、类型、状态、chat ID、绑定/配置/日报/公告关联、文本快照和可选的 `reply_markup`、尝试次数、`queued_at` 入队租约、`telegram_message_id`、安全错误码 |
| `telegram_bindings` | 成员与私聊的一对一绑定：`user_id`、`telegram_user_id`、`chat_id` 三者各自唯一；`daily_enabled`、`announcement_enabled`、`quota_alerts_enabled`、`expiry_reminders_enabled`、`version`、时间戳 |
| `telegram_binding_tickets` | 10 分钟一次性票据：只存 `token_hash`，记录发起成员、`expires_at`、`scanned_at`、`used_at` 与私聊授权时写入的 Telegram ID / chat ID |
| `telegram_chats` | 已发现的群组/频道候选：数字 `chat_id` 唯一、类型、标题/用户名、Bot 状态、`can_post_messages`、升级目标、来源、最近事件/核验时间与安全错误码；是否启用由 `telegram_settings.announcement_chat_id` 单独决定 |

`version` 在启停、换 Bot、Token 失效停发等会改变发送前提的动作中自增。旧投递在发送前比对 `setting_version`，不匹配就取消，避免旧任务转投新身份或新目标。

## 管理员流程

1. **导入 / 重新核验**：读取环境 Token，调用 `getMe`；若配置了群 ID，再调用 `getChat`。成功后保存 Bot 身份、加密 Token、目标快照和核验时间。失败不改变任何已有配置。
2. **更换 Token**：先核验新 Token 的 `getMe`。同一 Bot 保留目标、绑定和版本；不同 Bot 则停用站点、清空公告目标与 Webhook、清空绑定（T46 起），并取消所有待发/发送中记录。
3. **启用 / 停用**：启用要求已完成身份核验；停用会取消待发记录。环境总开关关闭时面板开关保留，但服务不工作。
4. **注册 / 删除 Webhook**：URL 由 `APP_URL` 生成 `api/telegram/webhook`，密钥为随机 48 位十六进制并加密保存。同一 Bot 同时只能有一个 Webhook；切换站点前必须先删除旧地址或直接覆盖。
5. **只读诊断**：读取 `getMe` 与 `getWebhookInfo`，显示 Bot 是否正常、Webhook 是否可读、待处理更新数，不重新注册 Webhook，也不发消息。

页面底部的“最近投递”只显示类型、目标 chat ID、状态、尝试次数、时间和安全错误码。

## Webhook 入口

- `POST /api/telegram/webhook`，使用 `api` 中间件，另加 `telegram-webhook` 限流（每 IP 每分钟 240 次）。
- 校验顺序：来源密钥（`hash_equals`）→ Bot 身份存在 → 请求体不超过 `max_webhook_bytes`（默认 64 KiB）→ `update_id` 必须是整数。失败分别返回 403 / 403 / 413 / 400。
- 有效请求在事务内 `insertOrIgnore` 收据；只有首次插入且环境与面板都开启时才处理。有效请求始终返回 `200 {"ok":true}`，让 Telegram 不重试；处理异常由应用日志与后续任务兜底。
- 私聊接受真实成员发出的命令和菜单按钮。带票据的 `/start` 记录授权并引导成员回网页确认。个人查询和偏好修改同时核对 chat ID、发送者和有效账号。群组与频道消息只记录收据。
- 绑定票据只保存 SHA-256 哈希；原始票据只出现在生成后的网页和 Telegram `?start=` 深链中，不写日志、不写收据。
- `my_chat_member` 交给公告目标服务记录 Bot 加入、提升、降权、移除，不回复消息；`message.migrate_to_chat_id` 记录普通群升级目标，不自动切换。
- 不保存原始 Update、聊天正文、Bot Token 或 Telegram 错误描述。


## 成员绑定与通知偏好

1. **生成票据**：成员在 `GET /telegram` 点击生成，服务端创建 10 分钟票据，删除该成员之前未使用的票据，把原始 token 放进会话供页面展示。页面给出 `https://t.me/<bot>?start=<token>` 和可复制的 `/start <token>`。
2. **私聊授权**：成员用本人 Telegram 私聊 Bot 发送 `/start <token>`。服务端按哈希查票据，校验未使用、未过期，且该 `chat_id`/`telegram_user_id` 未被其他成员占用；只记录 `scanned_at`、Telegram ID 与 chat ID，不直接建立绑定。
3. **网页确认**：成员回到 `/telegram` 刷新，页面显示脱敏的 Telegram ID（末四位）；点击确认后，服务端在事务内复核票据、chat 占用与成员状态，建立或替换绑定，标记票据已用，并清理该成员其他未使用票据。
4. **一对一**：`user_id`、`chat_id`、`telegram_user_id` 都有唯一约束。换绑会删除旧绑定、取消旧绑定的待发记录，新绑定 `version` 从旧值加一；旧待发不会转给新 chat。
5. 日报、公告、流量预警和套餐到期提醒各有独立开关。首次绑定默认开启日报和公告，换绑沿用全部通知偏好。关闭一类会取消该类待发记录。
6. 网页解绑会删除绑定并取消待发。私聊 `/stop` 关闭全部私人推送并保留绑定，成员可通过 `/notifications` 或网页重新开启。
7. 个人查询回复和私人投递在发送前核对原绑定、chat 和成员状态。分类推送还会核对开关及相应的绑定版本、流量周期或到期时间。
8. 绑定完成后，成员可在网页发送测试通知。同一绑定每分钟最多新建一条，页面显示最近一次的发送状态。测试通知使用当前绑定，发送前会再检查该绑定和成员状态。


## 公告目标发现与配置

1. **自动发现**：`my_chat_member` 只处理 `new_chat_member.user.id` 等于当前 Bot 的事件，记录群组、超级群或频道的数字 ID、标题、用户名、Bot 状态与频道 `can_post_messages`。发现只增加候选，绝不自动选中或启用。
2. **手动补录**：管理员可填写数字 chat ID 或公开 `@username`；服务端用 `getChat` 取真实类型和数字 ID，再用 `getChatMember` 核验 Bot 身份。显示名、邀请链接、私聊和其他类型都被拒绝。
3. **按类型核验**：群组和超级群要求 Bot 是创建者或管理员；频道还要求 `can_post_messages=true`。群组没有该字段是正常的，不能误判为失权。
4. **单一目标**：管理员在面板明确选择一个候选后，才写入 `telegram_settings.announcement_chat_id` 快照并递增配置版本；旧候选保留但不再是目标。选择前会重新调用 Telegram，不复用过期页面数据。
5. **权限变化**：被移除、降权或频道失去发消息权限时，事件立即清空当前目标、递增版本并取消未发公告；恢复权限后候选仍保留，但必须由管理员重新选择，不自动恢复。`getChatMember` 超时、限流、5xx 或其他非明确响应只提示稍后重试，不清空目标、不改候选状态，也不取消待发公告。
6. **旧事件与升级**：事件时间不晚于最近一次显式核验或成员事件时忽略，避免延迟事件覆盖新结果；普通群升级只记录 `migrated_to_chat_id` 并停用旧目标，不按标题或新 ID 自动转投。
7. **误投防护**：群组/频道公告在 HTTP 发送前校验目标仍是当前 `announcement_chat_id`、绑定版本一致且候选仍可用；永久 400/403 会停用当前目标。旧任务不会改发到新目标。


## 每日用量与主动查询

1. **统一时间口径**：日报使用 `site_reset_settings.business_timezone`，默认 09:00，管理员可在 Telegram 设置页改为任意 `HH:MM`。只有当地业务时间到达配置时间后，才为“昨天”生成日报；不会在跨日瞬间或服务刚启动时误发。修改时间不重发已发日期。
2. **昨日账本**：只读 `traffic_daily_usages.usage_date = 昨天`，按成员汇总上传、下载与合计。沿用“首次成功入账业务日期”，迟到批次不去改节点采样日期或重分历史。
3. **当前余额**：当前周期已用、剩余、权益状态与下次重置来自 `member_assignments`，与网页用量页共用 `MemberUsageService`。无分配、不限流量、到期、撤销、超额、额度用尽和待重置检查分别展示真实状态，不把无分配当作不限流量。
4. **精确整数**：每日合计用 `brick/math` 的 `BigInteger` 累加；GiB 以整数做两位小数半入舍入，小额剩余同时给出原始字节，避免 SQL `SUM` 溢出或浮点误差。
5. **去重与补发**：dedupe key 为 `daily:{bot_id}:{binding_id}:{report_date}`，同一绑定同一日期只建一条 delivery。生成新一期时，更早日期仍待发的日报改为 `cancelled / superseded`；离线恢复只补最近一期，不批量补历史。
6. **发送边界**：停用成员、关闭日报的绑定、以及报告日结束后才创建的绑定都不生成；`telegram:daily-report` 每分钟运行，`withoutOverlapping` 防止重叠。
7. 私聊 `/usage` 查询本人的套餐名、有效期、今日入账、本周期已用和剩余、权益状态及下次重置。


## 流量预警

- 成员在「Telegram 通知」打开流量预警后，系统按分钟检查本人已入账的有限额度。剩余低于 10% 和用尽是两个档位，每档每周期最多生成一条私聊提醒。
- 周期沿用流量入账采用的清零操作编号，覆盖手动重置、自动重置和换套餐时清零。待重置期间暂停检查。停用成员、未分配套餐、不限额度、撤销及到期的分配跳过。
- `telegram:quota-alerts` 使用原有投递队列。发送前复核当前档位。直接用尽时只送用尽提醒，已失效的待发提醒取消。同一档已取消的提醒在本周期保留去重记录。
- 消息显示当前剩余额度、站点时区的下次重置时间及个人用量页入口。

## 套餐到期提醒

- 成员可在网页或 Bot 中开启到期提醒。系统按分钟扫描未来 72 小时内到期的有效分配。开启后如果已进入提醒窗口，会在下一次扫描时检查。
- 每个分配的同一到期时刻最多生成一条提醒。待发前重新核对到期时刻，延期、撤销或已到期的旧任务会取消。
- 私聊显示站点业务时区的到期时间、延期指引和本人用量页入口。

## Bot 自助菜单

- 已绑定成员发送 `/start` 或 `/menu` 可打开「查用量」「管理订阅」「通知设置」。按钮以文本消息进入已有的私聊 Webhook。 [Telegram 回复键盘](https://core.telegram.org/bots/api#replykeyboardmarkup)
- 「管理订阅」或 `/subscription` 在绑定私聊展示授权节点的名称、协议、倍率及所属 VPS 已填写的线路和整机带宽，每页最多 8 个节点。发送 `/subscription 2` 可查第二页。队列实际发送时按当前权益取数。获取订阅地址需通过消息内的按钮登录面板。
- 「通知设置」显示各类提醒的状态。开启和关闭按钮分别提交该分类的期望状态，成员也可发送 `/notifications` 打开设置。个人菜单及回复只发给仍有效的原绑定。

## 公告推送

1. **发布即事件**：实际把公告从草稿改为已发布时，创建一条 `published` 操作记录，并以该操作 ID 作为本次推送事件。重复点击发布在状态未变化时直接返回，不新增操作或投递。
2. **两个显式选项**：发布表单提供“推送给已订阅成员的私聊”和“推送到选定群组/频道”，默认都不勾选。成员私聊只要求账号有效、已绑定且开启公告，不要求有效套餐或访问组；群组/频道要求当前目标已核验且可用。
3. **快照**：发布事务内生成纯文本快照，标题 + 正文摘要 + 站内公告入口（`/announcements#announcement-{id}`），合计不超过 1000 个字符，超长截断并加省略号。之后的编辑不会改写已生成快照；旧事件未发记录始终使用发布时文本。
4. **纯文本**：不设置 `parse_mode`，关闭链接预览；正文中的 HTML 标签按字面显示，不会被 Telegram 解释。
5. **去重**：dedupe key 为 `announcement:{operation_id}:member:{binding_id}` 或 `announcement:{operation_id}:target:{chat_id}`，同一事件同一目标只建一条。成员投递记录 binding 版本、chat 与配置版本；目标投递 binding 为空。
6. **撤回与重新发布**：撤回只取消该公告仍 `pending/sending` 的记录，已发送消息保留且站内撤回不声称撤回外部消息；重新发布会取消更早操作未发记录，以新操作生成新投递，不复用旧事件。
7. **发送前复核**：成员投递复核账号、绑定版本、chat 与公告订阅；目标投递复核目标仍是当前 `announcement_chat_id` 且候选可用。永久 400/403 停用目标；旧任务不会改发到新目标。
8. **关闭期间**：总开关、站点开关、Token 或核验不满足时不生成公告投递，避免恢复后补发历史公告。

## 投递与失败规则

1. 先写 `telegram_deliveries`，提交后入队 `telegram` 队列。入队前原子写入 `queued_at` 租约，开始发送时清除，重试释放时重建，入队失败时清空；`telegram:scan` 每分钟补推丢失的队列消息。
2. `SendTelegramMessage` 每次只尝试一次，原子领取记录（`pending → sending`），复核环境/面板开关、Bot、配置版本和受众；私聊日报/公告还复核绑定存在、绑定版本、chat、成员状态与分类开关。HTTP 请求超时 10 秒、作业超时 30 秒，最多 6 次。
3. 结果分类：
   - 成功：`sent` + `telegram_message_id`。
   - `429`：恢复 `pending`，按 `retry_after` 重新入队，worker 内不睡眠。
   - 5xx 或明确可重试：`pending` + 退避，到上限后 `failed` / `telegram_unavailable`。
   - `401`：停用站点、`version + 1`、取消其他待发记录，当前记录 `failed` / `token_invalid`。
   - `403` / `400`：`failed`，分别记为 `blocked` / `rejected`；T47 会在此停用对应目标。
   - 请求已发出但超时/断线：`unknown` / `unknown_result`，绝不自动重发。
4. 限流：每个 chat 1 秒 1 条、每个 Bot 每秒 25 条，使用缓存原子计数；命中限流时恢复 `pending` 并延迟 1 秒。
5. `telegram:scan`：把 `sending` 超过 120 秒的记录标记为 `unknown / worker_interrupted`；只处理 `pending` 超过 60 秒且没有租约或租约已超过 10 分钟的记录，前 500 条重新入队。新鲜租约对应的延迟任务或排队任务不会重复入队。
6. 日志、Horizon、`failed_jobs` 中不得出现 Token、含 Token 的 URL、请求头或聊天载荷。

## 队列与定时

- 专用队列 `telegram`，Horizon `supervisor-telegram` 单进程；`waits` 里登记了 `redis:telegram => 60`。
- `routes/console.php` 注册 `telegram:scan` 与 `telegram:daily-report`，均每分钟执行并 `withoutOverlapping(5)`；两者的失败都会写入安全计划任务摘要。
- 正式面板由 `nanmonee-horizon.service` 与 `nanmonee-schedule.timer` 常驻；T46 起已包含 `supervisor-telegram`，Horizon 重启后生效。
- 隔离站点的历史验收仍由 `nanmonee-debug-horizon.service` 与 `nanmonee-debug-schedule.timer` 承载，但同一 Bot 的 Webhook 只能指向一个地址。

## 部署要点

### 正式面板（panel-host）

- T46 发布目录：`/srv/nanmonee/releases/t46`；T47 发布目录：`/srv/nanmonee/releases/t47`；T48 发布目录：`/srv/nanmonee/releases/t48`；T49 发布目录：`/srv/nanmonee/releases/t49`；T50 发布目录：`/srv/nanmonee/releases/t50`。`current` 原子切换；`current/storage -> /srv/nanmonee/shared/storage`，`.env` 指向 `shared/.env`。
- 发布前备份数据库到 `/root/nanmonee-backups/<UTC 时间>/database.dump` 与 `env`；在副本 release 内先跑迁移、重建 config/view 缓存，再切换 `current` 并 reload `php8.5-fpm`，最后重启 Horizon 让 `supervisor-telegram` 生效。
- 生产 `.env` 已加入 `TELEGRAM_BOT_TOKEN`、`TELEGRAM_GROUP_ID`、`TELEGRAM_SERVICE_ENABLE=true`；新增变量后必须重建配置缓存。
- 生产 Webhook 为 `https://panel.example.com/api/telegram/webhook`；切换站点前必须删除或覆盖旧 Webhook。

### node-host 隔离（历史）

- 历史发布目录：`/opt/nanmonee-debug/releases/t45`，`current` 原子切换，`shared/.env`、`shared/storage`、SQLite 备份保留。T46 未在该隔离站点继续部署，Webhook 已由正式站覆盖。
- **不要跨 release 复用 vendor 符号链接**：Composer 的 autoload 用真实路径推导 `baseDir`，符号链接会让应用加载旧 release 的 `app/`，表现为新路由类找不到。必须复制 vendor，或执行完整 `composer install`。
- 切换前备份 `shared/database/database.sqlite`；切换后 `php artisan config:cache`、`view:cache`，重新加载 `php8.5-fpm`。路由不缓存。
- 三个 Telegram 变量写入 `shared/.env` 后必须重新 `config:cache`；Token 不允许出现在命令历史、文档或截图里。
- 两台站点共用同一个 Bot，任何时刻只能有一个 Webhook；正式站接管后，隔离站不会再收到真实回调。

## T51 审计修复验收

- 临时 `getChatMember` 失败不再被当成 Bot 已离开；503 回归确认当前目标、候选管理员状态与待发公告均保留。
- 旧成员事件现在同时参考最近核验与最近事件；修复前旧 `administrator` 覆盖新 `member` 的回归在修复后通过。
- `queued_at` 十分钟租约防止补扫重复入队，过期租约恢复也有回归；日报不再直接分派作业，而是复用统一投递入口。
- `telegram:daily-report` 已加入计划任务失败摘要；三个无读取方的配置项已删除。
- 新增回归均先在旧实现上失败；全量 799 项 PHP 测试 / 6964 断言、Pint 206 文件及 4 项 JS 通过。只完成本地迁移和自动化验收，未发布生产，也未做真实私聊或频道终端验收。

## T50 验收

- 全量 795 项 / 6949 断言、Pint 205 文件通过；Vite 产物 `app-BbLunEJ2.css`、`app-BfUrYGvq.js`。
- 正式站 `getWebhookInfo`：`@example_test_bot`，唯一 URL `https://panel.example.com/api/telegram/webhook`，0 待处理更新、无最近错误；错误来源密钥 403，正确密钥 `/help` 200。
- 真实调度器每分钟执行 `telegram:scan` / `telegram:daily-report`；回填报告日前的临时绑定后由 timer 自动生成 2026-11-02 日报，合成 chat 投递 `failed / rejected` 符合预期。
- 停止 Horizon 后发布公告得到 `pending`；启动 Horizon 后自动发送到真实群，`sent`，message_id 7。
- 1280×900 与 390×844 的设置页、公告编辑页页面横向溢出均为 0；候选/投递表格在自身滚动区域。见桌面设置（本地记录）、窄屏设置（本地记录）、桌面公告（本地记录）、窄屏公告（本地记录）。
- 秘密扫描无 Token、来源密钥或受控 `.env`；生产 `.env` 为 640 `root:nanmonee`。
- 发布前 `pg_dump` 到 `/srv/nanmonee/shared/backups/t50-pre-rollback-20261103.dump`；切回 `t49` 后 `/up` 200，恢复 T50 后 `/up`、`/login` 200。
- 隔离站 `TELEGRAM_SERVICE_ENABLE=false`，0 待发；唯一 Webhook 在正式站。
- 生产清理后仅 1 个管理员、1 个真实群目标；绑定、投递、公告、分配、测试成员与合成候选均为 0/已删除。
- **限制**：没有真实成员私聊 chat，私聊绑定、日报、`/usage`、公告私聊收件仍由合成 update/chat 与行为测试覆盖；没有真实频道，频道发帖仅有行为测试。真实私密群公告推送已通过。

验收清单见 t50-telegram-final.json（本地记录）。

## T49 验收

- 本地：新增 `tests/Feature/TelegramAnnouncementTest.php` 11 项 / 62 断言；全量 795 项 / 6949 断言；Pint 205 文件通过。
- 正式站无新迁移；重建缓存并切换后 `/up` 200。
- 面板新建公告的编辑页显示“发布时推送”、`验收群组`（超级群）、纯文本预览与站内入口；正文含 `<b>` 时预览保持字面文本。
- 勾选群组/频道推送并发布：生成 1 条 announcement delivery，真实发送到 `-1000000000001`，Telegram 返回 message_id 5，状态 `sent`。
- 重复点击发布：投递数仍为 1；编辑已发布公告：投递数仍为 1 且快照仍是旧正文。
- 撤回保留已发送；重新发布生成新操作与第 2 条发送（message_id 6），旧记录仍 `sent`。
- 测试公告、操作与投递已清理；生产公告清空。
- 生产无绑定，成员私聊未做真实收件；无真实频道，频道发帖仍由行为测试覆盖；真实私密群推送已通过。

验收清单见 t49-telegram-announcement.json（本地记录）。

## T48 验收

- 本地：新增 `tests/Feature/TelegramUsageTest.php` 12 项 / 53 断言；全量 784 项 / 6887 断言；Pint 203 文件通过。
- 正式站无新迁移；重建配置/视图缓存并切换后 `/up` 200，`schedule:list` 含每分钟 `telegram:scan` 与 `telegram:daily-report`。
- 设置页默认 09:00、站点时区 `Asia/Singapore`；页面改 08:30 成功，再恢复 09:00 成功。
- 临时成员绑定后手工执行 `telegram:daily-report`：生成 `2026-11-02` 日报 1 条，文本中的昨日合计 0.00 GiB、当前已用 0.00 GiB、剩余 100.00 GiB / 100.00 GiB、分配有效、下次重置 2026-12-01 与网页/账本一致。
- 再次执行返回 0 条，验证绑定 + 日期去重；合成 `/usage` Webhook 返回 200，回复文本与网页一致。
- 测试投递因合成 chat 不存在记录 `failed / rejected`，属预期；临时绑定与测试投递已清理。
- 暂无真实成员私聊 chat，因此真实收件与真实定时端到端留到 T50；当前生产没有 Telegram 绑定。

验收清单见 t48-telegram-daily-usage.json（本地记录）。

## T47 验收

- 本地：新增 `tests/Feature/TelegramChatTest.php` 16 项 / 68 断言；全量 772 项 / 6834 断言；Pint 198 文件通过。
- 正式站迁移 `telegram_chats` 成功；页面把环境初始目标显示为未核验候选，未在打开页面时调用 Telegram。
- 真实私密超级群 `验收群组`（`-1000000000001`）刷新后 `getChat`/`getChatMember` 返回管理员，目标保持选中，页面显示“核验通过”。
- 手动补录公开频道 `@telegram`：`getChat` 成功、`getChatMember` 返回非成员，候选记录为 `left` 且不可选，页面提示“Bot 尚未加入”。
- 真实 Webhook 合成 `my_chat_member` 频道提升事件返回 200，新增候选（管理员、可发布）但当前目标不变。
- 合成降权事件把已选私密群清空（版本 +1，候选标记 `target_unavailable`）；随后真实刷新恢复管理员，管理员重新选择后版本再 +1，目标恢复。
- 普通群升级、旧事件覆盖和频道管理员路径由行为测试覆盖；暂无由 Bot 管理的真实频道目标，因此未做真实频道发帖。

验收清单见 t47-telegram-targets.json（本地记录）。

## T46 验收

- 本地：新增 `tests/Feature/TelegramBindingTest.php` 13 项 / 116 断言；全量 756 项 / 6766 断言；`composer format:check` 194 文件通过。
- 正式站：临时管理员生成票据后，向 `https://panel.example.com/api/telegram/webhook` 发送带固定来源密钥的合成 `/start <票据>`，返回 200；票据写入 `scanned_at` 与 chat ID，未直接绑定。
- 网页确认后建立 `telegram_bindings`（成员、chat、两类偏好、`version=1`），票据 `used_at` 写入；页面反馈“Telegram 已绑定”。
- 偏好关闭日报后 `version=2`；私聊 `/stop` 后两类关闭、`version=3`；网页解绑后绑定行数为 0，待发被取消。
- 合成 Update 的回复投递因目标 chat 不存在记录为 `failed / rejected`，Dispatcher 分类正确；真实 Telegram 客户端的最终绑定留待 T50 或用户本人测试。
- 正式站诊断：Bot `@example_test_bot` 已核验、站点已启用、Webhook 已设置来源密钥、待处理更新 0、无最近错误。

验收清单见 t46-telegram-binding.json（本地记录）。

## T45 验收

- 本地：`tests/Feature/TelegramBotTest.php` 28 项 / 170 断言；全量 743 项 / 6650 断言；`composer format:check` 188 文件通过。
- 真实身份：`getMe` 返回 `@example_test_bot`（id `9000000001`）；`getChat` 解析到私密超级群 `验收群组`。
- 真实 Webhook：`setWebhook` 成功，`getWebhookInfo` 可读、待处理 0 条、URL 正确。
- 真实回环：操作者私聊发送 `/start` 与 `/help`，两条投递均为 `sent`、各尝试 1 次、无错误码，Telegram 返回了消息 ID。
- 安全：缺失/错误来源密钥 403 且不写入收据；签名合成 Update 可入队并得到 200；向不存在的私聊发送得到 400，记录为 `failed / rejected`；数据库原始列、页面、操作记录和应用日志都不含 Token 或密钥。
- 开关：环境关闭或面板关闭时，有效更新只入账、不生成投递；重复 Update 只回复一次。

验收清单见 t45-telegram-foundation.json（本地记录）。

## 自主决策

- 一个安装只维护一个站点 Bot；公告目标仍可在 T47 从已发现目标中选择一个。
- 一个 Telegram chat 与一个站点成员一对一；换绑是替换而非并存，旧绑定任务一律取消。
- 发现候选与启用目标分离：事件、手动补录和外部加 Bot 都不能自动启用，只有站内管理员选择才生效。
- 群组没有 `can_post_messages` 字段不代表失权；频道必须以该字段为准。
- 权限丢失立即停用并取消未发公告，恢复后由管理员重新选择，不自动恢复。
- 群/频道命令暂不回复；T47 负责群组/频道行为，因此群里发 `/help` 静默是预期结果。
- 公告“发布”的定义与日期窗口推迟到 T49，与现有公告发布事件对齐。
- 使用独立 `telegram` 队列和独立 Horizon supervisor，不共享 default worker。
- 先写待发记录再入队；开关/Bot/版本变化时取消而不是删除待发记录；扫描器负责补偿。
- 结果未知不自动重发，即使消息可能已经送达。

## 限制

- Telegram 没有“列出 Bot 已加入的全部聊天”的接口；T47 只能依赖 `my_chat_member` 事件与管理员手动补录。
- T46 已实现 `/start`、`/start <票据>` 与 `/stop`；T47 已实现公告目标发现与选择；用量查询、日报和公告在 T48—T49。
- 绑定确认需要登录成员本人点击；仅凭 Telegram 消息不会自动绑定，避免票据被转发后直接占用账号。
- `/stop` 只关闭私人推送，不删除绑定；需要彻底解绑时回网页操作。
- 正式站使用临时验收管理员（T50 清理）；凭据不写文档。T46 的合成 Update 使用不存在的 chat ID，因此回复记录为 `rejected`，属于预期分类结果。T47 合成的频道候选用 `T47 合成频道` 标记，T50 清理。
- 隔离站点仍保留 `nanmonee_debug_admin` 历史数据；T50 一并清理临时管理员、绑定和测试消息。
- T50 已发布 panel-host 正式面板（`t50`），Go 节点未改；Telegram 阶段收口，后续新需求另行立项。
- 没有由 Bot 管理的真实频道，频道管理员/发帖路径仅有行为测试；T49 真实群/频道推送前需要补充一个真实频道目标。
