<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title>@yield('title') · nanmonee</title>
    <link rel="icon" type="image/png" href="{{ asset('images/nanmonee-logo.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
@auth
    <a class="skip-link" href="#page-title">跳到主要内容</a>
    <div class="app-shell">
        <aside class="sidebar" data-sidebar>
            <div class="sidebar-header">
                <a class="brand" href="{{ route('home') }}">
                    <img class="brand-mark" src="{{ asset('images/nanmonee-logo.png') }}" alt="" width="40" height="40">
                    <span>nanmonee<small>PRIVATE SPACE</small></span>
                </a>
                <button class="nav-toggle" type="button" data-navigation-toggle aria-controls="sidebar-drawer" aria-expanded="false" hidden>
                    <x-icon name="menu" class="nav-toggle-icon" />
                    <span>菜单</span>
                </button>
            </div>
            <div class="sidebar-drawer" id="sidebar-drawer">
                <nav aria-label="主要导航">
                    @if (! auth()->user()->is_admin)
                        <div class="nav-group" data-nav-group @if (request()->routeIs('usage', 'subscription.*')) data-current @endif>
                            <button class="sidebar-label nav-group-toggle" type="button" data-nav-group-toggle aria-expanded="true" aria-controls="nav-my-space"><span>我的空间</span><x-icon name="chevron" class="nav-group-chevron" /></button>
                            <div class="nav-group-links" id="nav-my-space">
                                <a @class(['nav-link', 'is-current' => request()->routeIs('usage')]) href="{{ route('usage') }}" @if(request()->routeIs('usage')) aria-current="page" @endif><x-icon name="traffic" /><span>我的用量</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('subscription.*')]) href="{{ route('subscription.show') }}" @if(request()->routeIs('subscription.*')) aria-current="page" @endif><x-icon name="templates" /><span>我的订阅</span></a>
                            </div>
                        </div>
                    @endif
                    @if (auth()->user()->is_admin)
                        <div class="nav-group" data-nav-group @if (request()->routeIs('members.*', 'plans.*', 'access-groups.*')) data-current @endif>
                            <button class="sidebar-label nav-group-toggle" type="button" data-nav-group-toggle aria-expanded="true" aria-controls="nav-members"><span>成员与权限</span><x-icon name="chevron" class="nav-group-chevron" /></button>
                            <div class="nav-group-links" id="nav-members">
                                <a @class(['nav-link', 'is-current' => request()->routeIs('members.*')]) href="{{ route('members.index') }}" @if(request()->routeIs('members.*')) aria-current="page" @endif><x-icon name="members" /><span>成员管理</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('plans.*')]) href="{{ route('plans.index') }}" @if(request()->routeIs('plans.*')) aria-current="page" @endif><x-icon name="plans" /><span>套餐模板</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('access-groups.*')]) href="{{ route('access-groups.index') }}" @if(request()->routeIs('access-groups.*')) aria-current="page" @endif><x-icon name="access-groups" /><span>访问组</span></a>
                            </div>
                        </div>
                        <div class="nav-group" data-nav-group @if (request()->routeIs('vps.*', 'nodes.*', 'rule-sets.*', 'certificates.*', 'probes.*', 'releases.*')) data-current @endif>
                            <button class="sidebar-label nav-group-toggle" type="button" data-nav-group-toggle aria-expanded="true" aria-controls="nav-infrastructure"><span>基础设施</span><x-icon name="chevron" class="nav-group-chevron" /></button>
                            <div class="nav-group-links" id="nav-infrastructure">
                                <a @class(['nav-link', 'is-current' => request()->routeIs('vps.*')]) href="{{ route('vps.index') }}" @if(request()->routeIs('vps.*')) aria-current="page" @endif><x-icon name="vps" /><span>VPS 管理</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('nodes.*')]) href="{{ route('nodes.index') }}" @if(request()->routeIs('nodes.*')) aria-current="page" @endif><x-icon name="nodes" /><span>全部节点</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('rule-sets.*')]) href="{{ route('rule-sets.index') }}" @if(request()->routeIs('rule-sets.*')) aria-current="page" @endif><x-icon name="templates" /><span>规则集管理</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('certificates.*')]) href="{{ route('certificates.index') }}" @if(request()->routeIs('certificates.*')) aria-current="page" @endif><x-icon name="certificates" /><span>证书管理</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('probes.*')]) href="{{ route('probes.index') }}" @if(request()->routeIs('probes.*')) aria-current="page" @endif><x-icon name="probes" /><span>探针地址</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('releases.*')]) href="{{ route('releases.index') }}" @if(request()->routeIs('releases.*')) aria-current="page" @endif><x-icon name="releases" /><span>版本登记</span></a>
                            </div>
                        </div>
                        <div class="nav-group" data-nav-group @if (request()->routeIs('settings.*', 'operations.*')) data-current @endif>
                            <button class="sidebar-label nav-group-toggle" type="button" data-nav-group-toggle aria-expanded="true" aria-controls="nav-site"><span>站点管理</span><x-icon name="chevron" class="nav-group-chevron" /></button>
                            <div class="nav-group-links" id="nav-site">
                                <a @class(['nav-link', 'is-current' => request()->routeIs('settings.reset.*')]) href="{{ route('settings.reset.edit') }}" @if(request()->routeIs('settings.reset.*')) aria-current="page" @endif><x-icon name="reset" /><span>站点重置</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('settings.subscription-domains.*')]) href="{{ route('settings.subscription-domains.edit') }}" @if(request()->routeIs('settings.subscription-domains.*')) aria-current="page" @endif><x-icon name="domains" /><span>订阅域名</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('settings.subscription-templates.*')]) href="{{ route('settings.subscription-templates.edit', 'mihomo') }}" @if(request()->routeIs('settings.subscription-templates.*')) aria-current="page" @endif><x-icon name="templates" /><span>订阅模板</span></a>
                                @if (config('admin-mcp.enabled') === true)
                                    <a @class(['nav-link', 'is-current' => request()->routeIs('settings.mcp.*')]) href="{{ route('settings.mcp.index') }}" @if(request()->routeIs('settings.mcp.*')) aria-current="page" @endif><x-icon name="templates" /><span>MCP 接入</span></a>
                                @endif
                                <a @class(['nav-link', 'is-current' => request()->routeIs('settings.telegram.*')]) href="{{ route('settings.telegram.edit') }}" @if(request()->routeIs('settings.telegram.*')) aria-current="page" @endif><x-icon name="bot" /><span>Telegram Bot</span></a>
                                <a @class(['nav-link', 'is-current' => request()->routeIs('operations.*')]) href="{{ route('operations.index') }}" @if(request()->routeIs('operations.*')) aria-current="page" @endif><x-icon name="operations" /><span>操作与任务记录</span></a>
                            </div>
                        </div>
                    @endif
                    <div class="nav-group" data-nav-group @if (request()->routeIs('traffic.history', 'announcements.*', 'telegram.*', 'help')) data-current @endif>
                        <button class="sidebar-label nav-group-toggle" type="button" data-nav-group-toggle aria-expanded="true" aria-controls="nav-support"><span>数据与支持</span><x-icon name="chevron" class="nav-group-chevron" /></button>
                        <div class="nav-group-links" id="nav-support">
                            <a @class(['nav-link', 'is-current' => request()->routeIs('traffic.history')]) href="{{ route('traffic.history') }}" @if(request()->routeIs('traffic.history')) aria-current="page" @endif><x-icon name="traffic" /><span>{{ auth()->user()->is_admin ? '流量汇总' : '历史流量' }}</span></a>
                            <a @class(['nav-link', 'is-current' => request()->routeIs('announcements.*')]) href="{{ route('announcements.index') }}" @if(request()->routeIs('announcements.*')) aria-current="page" @endif><x-icon name="announcements" /><span>站内公告</span></a>
                            <a @class(['nav-link', 'is-current' => request()->routeIs('telegram.*')]) href="{{ route('telegram.show') }}" @if(request()->routeIs('telegram.*')) aria-current="page" @endif><x-icon name="telegram" /><span>Telegram 通知</span></a>
                            <a @class(['nav-link', 'is-current' => request()->routeIs('help')]) href="{{ route('help') }}" @if(request()->routeIs('help')) aria-current="page" @endif><x-icon name="help" /><span>使用说明</span></a>
                        </div>
                    </div>
                    <div class="nav-group" data-nav-group @if (request()->routeIs('account', 'password.*')) data-current @endif>
                        <button class="sidebar-label nav-group-toggle" type="button" data-nav-group-toggle aria-expanded="true" aria-controls="nav-account"><span>账号</span><x-icon name="chevron" class="nav-group-chevron" /></button>
                        <div class="nav-group-links" id="nav-account">
                            <a @class(['nav-link', 'is-current' => request()->routeIs('account')]) href="{{ route('account') }}" @if(request()->routeIs('account')) aria-current="page" @endif><x-icon name="account" /><span>我的账号</span></a>
                            <a @class(['nav-link', 'is-current' => request()->routeIs('password.*')]) href="{{ route('password.edit') }}" @if(request()->routeIs('password.*')) aria-current="page" @endif><x-icon name="password" /><span>修改密码</span></a>
                        </div>
                    </div>
                </nav>
            </div>
            <div class="sidebar-footer">
                <div class="account-meta">
                    <span class="account-avatar" aria-hidden="true">{{ auth()->user()->is_admin ? 'A' : 'M' }}</span>
                    <div class="account-text">
                        <span class="role-label">{{ auth()->user()->is_admin ? '管理员' : '成员' }}</span>
                        <strong>{{ auth()->user()->name }}</strong>
                        <span class="muted">{{ auth()->user()->username }}</span>
                    </div>
                </div>
                <form method="post" action="{{ route('logout') }}">
                    @csrf
                    <button class="button button-quiet button-full" type="submit">退出登录</button>
                </form>
            </div>
        </aside>
        <main class="main-content" id="main">
            <header class="page-header">
                <div>
                    <p class="eyebrow">NANMONEE / {{ auth()->user()->is_admin ? '管理空间' : '个人空间' }}</p>
                    <h1 id="page-title" tabindex="-1">@yield('title')</h1>
                    <p class="muted">@yield('description')</p>
                </div>
                @yield('header-action')
            </header>
            @if (auth()->user()->must_change_password && ! request()->routeIs('password.*'))
                <div class="notice">你正在使用管理员配发的初始密码。可以继续使用，也可以<a href="{{ route('password.edit') }}">现在设置自己的密码</a>。</div>
            @endif
            @include('partials.feedback')
            @yield('content')
        </main>
    </div>
@else
    <main class="login-shell">
        <section class="login-intro">
            <a class="brand" href="{{ route('home') }}">
                <img class="brand-mark" src="{{ asset('images/nanmonee-logo.png') }}" alt="" width="40" height="40">
                <span>nanmonee<small>PRIVATE SPACE</small></span>
            </a>
            <div>
                <p class="eyebrow">PRIVATE SHARING</p>
                <h1>小范围共享，<br><span class="accent">简单一点。</span></h1>
                <p class="muted">属于熟悉的人，一个安静的共享空间。</p>
                <ul class="login-features" aria-label="服务特点">
                    <li>四种协议</li>
                    <li>多客户端</li>
                    <li>独立额度</li>
                </ul>
            </div>
            <p class="muted">免费使用 · 管理员配发账号</p>
        </section>
        <section class="login-content" aria-label="账号登录">
            <div class="panel panel-raised login-panel">
                @include('partials.feedback')
                @yield('content')
            </div>
        </section>
    </main>
@endauth
</body>
</html>
