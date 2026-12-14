import { defineConfig } from 'vitepress'

export default defineConfig({
  lang: 'zh-CN',
  title: 'nanmonee',
  description: '从安装面板、开通成员到导入订阅，查阅 nanmonee 的操作与维护方法。',
  base: '/nanmonee/',
  rewrites: { 'README.md': 'index.md' },
  transformPageData(page) {
    if (page.filePath === 'README.md') page.frontmatter.pageClass = 'guide-home'
  },
  themeConfig: {
    nav: [
      { text: '使用手册', link: '/' },
      { text: '常用命令', link: '/commands' },
      { text: '故障排查', link: '/troubleshooting' },
    ],
    socialLinks: [{ icon: 'github', link: 'https://github.com/arukas/nanmonee' }],
    sidebar: [
      { text: '开始使用', items: [
        { text: '手册首页', link: '/' },
        { text: '本地安装', link: '/install' },
        { text: '生产部署', link: '/deploy' },
      ] },
      { text: '面板与客户端', items: [
        { text: '管理员操作', link: '/admin' },
        { text: 'VPS 与节点接入', link: '/nodes' },
        { text: '成员与订阅', link: '/member' },
      ] },
      { text: '日常维护', items: [
        { text: '常用命令', link: '/commands' },
        { text: '升级与备份', link: '/maintenance' },
        { text: '故障排查', link: '/troubleshooting' },
      ] },
    ],
    outline: { label: '本页目录', level: [2, 3] },
    docFooter: { prev: '上一篇', next: '下一篇' },
    sidebarMenuLabel: '目录',
    returnToTopLabel: '回到顶部',
    darkModeSwitchLabel: '外观',
    lightModeSwitchTitle: '切换到浅色模式',
    darkModeSwitchTitle: '切换到深色模式',
    skipToContentLabel: '跳到正文',
    notFound: {
      title: '没有找到这篇文档',
      quote: '试试搜索关键词，或从目录选择一篇指南。',
      linkText: '回到手册首页',
      linkLabel: '回到手册首页',
    },
    search: {
      provider: 'local',
      options: {
        miniSearch: {
          options: {
            // Keep command names searchable and index Chinese without relying on spaces.
            tokenize: (value) => value.match(/[\p{Script=Han}]|[a-zA-Z0-9_]+/gu) ?? [],
          },
          searchOptions: { combineWith: 'AND', fuzzy: false },
        },
        translations: {
          button: { buttonText: '搜索文档', buttonAriaLabel: '搜索文档' },
          modal: {
            displayDetails: '显示详情', resetButtonTitle: '清空搜索',
            backButtonTitle: '返回', noResultsText: '没有找到相关内容',
            footer: { selectText: '选择', navigateText: '切换', closeText: '关闭' },
          },
        },
      },
    },
  },
})
