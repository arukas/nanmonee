@extends('layouts.app')
@section('title', '使用说明')
@section('description', '导入客户端配置，了解个人额度、重置日期和常见问题。')

@section('header-action')
    @if (auth()->user()->is_admin)
        <a class="button button-secondary" href="{{ route('members.index') }}">前往成员管理</a>
    @else
        <a class="button button-primary" href="{{ route('subscription.show') }}#subscription-link">获取我的订阅</a>
    @endif
@endsection

@section('content')
    <div class="client-guide">
        <section class="panel" aria-labelledby="before-start">
            <h2 id="before-start">开始之前</h2>
            <p class="usage-description muted">以下步骤已在 Debian 13 amd64 命令行验收：Mihomo v1.19.32 使用 YAML，sing-box v1.14.3 使用 JSON。客户端版本分别固定；其他版本、系统和图形客户端需要另行确认兼容性。</p>
            <p class="usage-description muted">先确认账号、套餐、剩余额度和有效期正常。订阅链接与下载文件包含个人访问凭证，请只保存在自己可读取的目录，不要分享、公开截图或提交给第三方转换服务。</p>
            <p class="usage-description muted">在「我的订阅」复制「通用订阅链接」，粘贴到需要自动更新的客户端。Mihomo / Clash 获取 YAML，sing-box 获取 JSON，Quantumult X 获取节点资源，v2rayN 获取 Base64 节点列表，Shadowrocket（小火箭）获取带分流规则的 YAML。age 加密订阅请使用各自的专属链接。</p>
            <p class="usage-description muted">浏览器和未识别的客户端默认获取 v2rayN Base64。未开启 v2rayN 时，这两类请求会被拒绝。如需其他格式，请展开「手动下载配置」并选择对应文件。</p>
            @if (auth()->user()->is_admin)
                <p class="page-note">管理员可阅读本说明；订阅由成员在自己的「我的订阅」页获取，需要协助时请从成员管理查看权益与凭证状态。</p>
            @else
                <div class="form-actions usage-description">
                    <a class="button button-secondary" href="{{ route('usage') }}">检查我的用量</a>
                    <a class="button button-secondary" href="{{ route('announcements.index') }}">查看站内公告</a>
                </div>
            @endif
            <nav class="form-actions usage-description" aria-label="说明目录">
                <a class="button button-secondary" href="#mihomo">Mihomo 导入</a>
                <a class="button button-secondary" href="#sing-box">sing-box 导入</a>
                <a class="button button-secondary" href="#qx">Quantumult X 导入</a>
                <a class="button button-secondary" href="#v2rayn">v2rayN 导入</a>
                <a class="button button-secondary" href="#shadowrocket">Shadowrocket（小火箭）导入</a>
                <a class="button button-secondary" href="#quota">额度与重置</a>
                <a class="button button-secondary" href="#faq">常见问题</a>
            </nav>
        </section>

        <section id="mihomo" class="panel" aria-labelledby="mihomo-title">
            <h2 id="mihomo-title">Mihomo · v1.19.32 · YAML</h2>
            <ol class="guide-steps">
                <li>
                    <strong>准备对应版本</strong>
                    <p class="muted">从 <a href="https://github.com/MetaCubeX/mihomo/releases/tag/v1.19.32" rel="noreferrer">Mihomo 官方 v1.19.32 发布页</a>下载 Linux amd64-v1 压缩包，解压后将程序命名为 mihomo，放入仅供本人使用的目录。以下命令在该目录执行，确认版本为 v1.19.32。</p>
                    <pre><code>chmod +x ./mihomo
./mihomo -v</code></pre>
                </li>
                <li>
                    <strong>取得 YAML 完整配置</strong>
                    <p class="muted">在「我的订阅」展开「手动下载配置」，下载 nanmonee-mihomo.yaml，放在程序同一目录。</p>
                    @if (! auth()->user()->is_admin)
                        <a class="button button-primary" href="{{ route('subscription.show') }}#subscription-link">获取 Mihomo 配置</a>
                    @endif
                </li>
                <li>
                    <strong>先校验，再启动</strong>
                    <p class="muted">校验成功后执行最后一行启动。保持终端运行，按 Ctrl+C 停止。</p>
                    <pre><code>chmod 600 ./nanmonee-mihomo.yaml
./mihomo -t -d . -f ./nanmonee-mihomo.yaml
./mihomo -d . -f ./nanmonee-mihomo.yaml</code></pre>
                </li>
                <li>
                    <strong>让应用使用本地代理</strong>
                    <p class="muted">此配置提供本机 127.0.0.1:7890 的 HTTP / SOCKS5 代理。可在另一个终端执行下面的命令，响应应包含 Success。</p>
                    <pre><code>curl --fail --show-error --proxy socks5h://127.0.0.1:7890 https://www.apple.com/library/test/success.html</code></pre>
                </li>
            </ol>
        </section>

        <section id="sing-box" class="panel" aria-labelledby="sing-box-title">
            <h2 id="sing-box-title">sing-box · v1.14.3 · JSON</h2>
            <ol class="guide-steps">
                <li>
                    <strong>准备对应版本</strong>
                    <p class="muted">从 <a href="https://github.com/SagerNet/sing-box/releases/tag/v1.14.3" rel="noreferrer">sing-box 官方 v1.14.3 发布页</a>下载 Linux amd64 压缩包，解压后把 sing-box 程序放入另一个仅供本人使用的目录。以下命令在该目录执行，确认版本为 1.14.3，构建包含 with_utls。</p>
                    <pre><code>chmod +x ./sing-box
./sing-box version</code></pre>
                </li>
                <li>
                    <strong>取得 JSON 完整配置</strong>
                    <p class="muted">在「我的订阅」展开「手动下载配置」，下载 nanmonee-sing-box.json，放在程序同一目录。</p>
                    @if (! auth()->user()->is_admin)
                        <a class="button button-primary" href="{{ route('subscription.show') }}#subscription-link">获取 sing-box 配置</a>
                    @endif
                </li>
                <li>
                    <strong>先校验，再启动</strong>
                    <p class="muted">校验成功后执行最后一行启动。保持终端运行，按 Ctrl+C 停止。</p>
                    <pre><code>chmod 600 ./nanmonee-sing-box.json
./sing-box check -c ./nanmonee-sing-box.json
./sing-box run -c ./nanmonee-sing-box.json</code></pre>
                </li>
                <li>
                    <strong>让应用使用本地代理</strong>
                    <p class="muted">此配置提供本机 127.0.0.1:1080 的 HTTP / SOCKS5 代理。可在另一个终端执行下面的命令，响应应包含 Success。</p>
                    <pre><code>curl --fail --show-error --proxy socks5h://127.0.0.1:1080 https://www.apple.com/library/test/success.html</code></pre>
                </li>
            </ol>
        </section>

        <section id="qx" class="panel" aria-labelledby="qx-title">
            <h2 id="qx-title">Quantumult X · {{ \App\Subscriptions\SubscriptionFormat::QuantumultX->versionLabel() }}</h2>
            <p class="usage-description muted">可用协议为 VLESS Reality/Vision、AnyTLS 和 Hysteria2。<a href="https://t.me/QuanXNews/447" rel="noreferrer">查看 Hysteria2 版本公告</a></p>
            <ol class="guide-steps">
                <li><strong>向已有配置添加节点</strong><p class="muted">把「通用订阅链接」添加到「节点资源」，或写入当前配置的 <code>[server_remote]</code>。定期刷新只更新节点。</p></li>
                <li><strong>导入完整配置</strong><p class="muted">在「我的订阅」展开「手动下载配置」，下载 nanmonee-qx.conf 后从文件导入。修改模板后请重新下载并导入。</p></li>
            </ol>
            @unless (auth()->user()->is_admin)
                <a class="button button-primary" href="{{ route('subscription.show') }}#subscription-link">获取 Quantumult X 订阅</a>
            @endunless
        </section>

        <section id="v2rayn" class="panel" aria-labelledby="v2rayn-title">
            <h2 id="v2rayn-title">v2rayN · {{ \App\Subscriptions\SubscriptionFormat::V2rayN->versionLabel() }} · TXT</h2>
            <p class="usage-description muted">标准 Base64 节点订阅，仅包含授权节点（VLESS Reality/Vision、Hysteria2、AnyTLS 与 TUIC v5），不含分流规则。使用 Hysteria2、AnyTLS 或 TUIC 节点时请在 v2rayN 中配合 sing-box 内核。</p>
            <ol class="guide-steps">
                <li><strong>添加订阅链接</strong><p class="muted">在「我的订阅」复制「通用订阅链接」，打开 v2rayN 的「订阅分组 → 订阅分组设置 → 添加」，填入备注与订阅地址并保存，然后执行「更新当前订阅」。离线导入时，展开「手动下载配置」，下载 nanmonee-v2rayn.txt。</p></li>
                <li><strong>配置本地分流规则</strong><p class="muted">v2rayN 订阅仅下发节点；分流规则请在客户端的「设置 → 路由设置」中选择内置规则集（如绕过大陆）或自行维护。</p></li>
            </ol>
            @unless (auth()->user()->is_admin)
                <a class="button button-primary" href="{{ route('subscription.show') }}#subscription-link">获取 v2rayN 订阅</a>
            @endunless
        </section>

        <section id="shadowrocket" class="panel" aria-labelledby="shadowrocket-title">
            <h2 id="shadowrocket-title">Shadowrocket（小火箭） · {{ \App\Subscriptions\SubscriptionFormat::Shadowrocket->versionLabel() }} · YAML</h2>
            <p class="usage-description muted">一次导入节点和分流规则。默认局域网、.cn 域名及中国大陆 IP 直连，其他流量走所选节点。</p>
            <ol class="guide-steps">
                <li><strong>下载配置</strong><p class="muted">在「我的订阅」确认已开启 Shadowrocket，复制通用订阅链接。打开小火箭底部「配置」，点右上角「＋」，粘贴链接并下载。保留默认 User-Agent（UA）。</p></li>
                <li><strong>启用分流</strong><p class="muted">点刚下载的文件，选择「使用配置」，将「全局路由」设为「配置」，在 PROXY 组里选节点。以前从首页添加过节点订阅，也要在「配置」中导入一次才能启用规则。</p></li>
                <li><strong>更新配置</strong><p class="muted">修改模板后在小火箭更新配置。也可在「手动下载配置」下载 nanmonee-shadowrocket.yaml 后导入，离线文件需重新下载。</p></li>
            </ol>
            @unless (auth()->user()->is_admin)
                <a class="button button-primary" href="{{ route('subscription.show') }}#subscription-link">获取 Shadowrocket 订阅</a>
            @endunless
        </section>

        <section class="panel" aria-labelledby="refresh-title">
            <h2 id="refresh-title">更新配置与选择节点</h2>
            <p class="usage-description muted">Mihomo 和 sing-box 的命令行运行方式需要手动更新配置，默认使用 PROXY 组中排序第一的节点。应用可通过各自的本地代理端口使用节点。</p>
            <p class="usage-description muted">节点参数或连接凭证变化后，先按 Ctrl+C 停止客户端，再从「我的订阅」下载对应格式，替换原同名文件，重新校验并启动。保留自己修改过的配置副本，确认替换的是正在加载的文件。使用带订阅管理功能的图形客户端时，先核对实际内核版本和完整配置导入方式，具体菜单不在本次验收范围。</p>
        </section>

        <section id="quota" class="panel" aria-labelledby="quota-title">
            <h2 id="quota-title">个人额度与重置</h2>
            <p class="usage-description muted">1 GiB = 1,073,741,824 字节。已用量按上传 + 下载、统一 1 倍计算，所有授权节点合并消耗本人的额度；其他成员独立核算。剩余最低为 0；0 GiB 表示没有可用流量，「不限流量」仍记录用量，并受账号状态、有效期和访问组约束。</p>
            <dl class="detail-list">
                <div><dt>跟随站点默认</dt><dd>按管理员选择的具体模式执行；当前生效规则以成员用量页为准。</dd></div>
                <div><dt>每月 1 日</dt><dd>业务时区的每月 1 日进入新周期。</dd></div>
                <div><dt>按分配日期每月</dt><dd>按原分配日进入新周期；例如 31 日遇到短月取月末，下个月仍保留原来的 31 日锚点。</dd></div>
                <div><dt>不重置</dt><dd>当前用量持续累计；需要清零时请联系管理员手动重置，也可单独申请调整额度。</dd></div>
                <div><dt>每年 1 月 1 日</dt><dd>业务时区的每年 1 月 1 日进入新周期。</dd></div>
                <div><dt>按分配日期每年</dt><dd>按原分配月日进入新周期；2 月 29 日遇到非闰年取 2 月末，保留原日期锚点。</dd></div>
            </dl>
            <p class="muted">重置精度到业务日期，系统每小时检查，允许晚于当天零点清零；漏跑或调度服务未运行会延迟，请以实际计数为准，持续未重置请联系管理员。有效期精确到分钟，到达重置日期不会自动延长有效期。</p>
            <p class="usage-description muted">重置只清当前周期计数，历史流量保留。调整额度或延期会保留当期已用量；管理员更换套餐模板时可选择继承当期流量或重置为 0。用量由节点上报，页面可能晚于客户端；超额、到期、停用或撤销后，实际停权等待节点成功同步，通信故障会延迟生效。</p>
            @if (! auth()->user()->is_admin)
                <a class="button button-secondary usage-description" href="{{ route('usage') }}">查看我的规则、业务时区与日期</a>
            @endif
        </section>

        <section id="faq" class="panel" aria-labelledby="faq-title">
            <h2 id="faq-title">常见问题</h2>
            <dl class="detail-list">
                <div><dt>为什么没有订阅或节点？</dt><dd>先看「我的订阅」的具体状态。未分配、到期、撤销、额度用尽、凭证尚未准备或没有授权节点时，请联系管理员；恢复权益后原有效链接可继续使用。节点通信在线仅说明近期有通信，不能保证代理可用。</dd></div>
                <div><dt>订阅下载提示 401、403、409 或 429？</dt><dd>401：从「我的订阅」重新取得完整链接，旧链接可能已重置，勿追加参数。403：检查本人权益与授权节点。409：检查授权节点是否有客户端支持的协议。429：请求过于频繁，请稍后重试。</dd></div>
                <div><dt>下载成功，客户端却校验失败或连不上？</dt><dd>先核对文件格式和客户端版本。使用个人模板时，可恢复全站默认后重新下载。端口被占用时先停止同端口的旧客户端，校验成功仍不可达时联系管理员检查节点。</dd></div>
                <div><dt>重置后，旧配置为什么还能短暂连接？</dt><dd>旧订阅链接立即失效，旧连接身份会在节点成功同步后撤销。通信故障会延迟生效。</dd></div>
                <div><dt>链接或配置泄露了怎么办？</dt><dd>在「我的订阅」重置订阅及连接凭证，再用新链接重新导入客户端。</dd></div>
            </dl>
        </section>
    </div>
@endsection
