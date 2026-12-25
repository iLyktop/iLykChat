<div align="center">

<img src="logo.jpeg" alt="iLykChat Logo" width="96" style="border-radius: 22px;" />

# iLykChat

**轻量、私密、高颜值的实时网页即时通讯与轻社交系统**

[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Database](https://img.shields.io/badge/Database-SQLite%20%7C%20MySQL-07C160?logo=sqlite&logoColor=white)](#-双数据库引擎)
[![PWA](https://img.shields.io/badge/PWA-Web%20Push%20Ready-5A0FC8?logo=pwa&logoColor=white)](#-核心特性)
[![UI](https://img.shields.io/badge/UI-Liquid%20Glass%20%7C%20Modern%20%7C%20Simple-0EA5E9)](#-界面风格)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

🌐 **在线演示站**：[**https://chat.ilyk.top**](https://chat.ilyk.top)

</div>

---

## ✨ 项目简介

**iLykChat** 是一套基于纯 **PHP 8.1+ & 原生 HTML/CSS/JS** 构建的开箱即用网页即时通讯应用，无需重型框架与构建流程，上传即可通过图形化 `install.php` 完成部署。

系统采用**源码与隐私数据彻底分离**的架构设计：所有数据库凭据、JWT 密钥、AI / 图床 API Key、用户数据与上传文件全部独立存放在私有数据目录及数据库中，**日常更新源码只需 `git pull` 或覆盖代码文件，绝不覆盖任何个人数据与站点配置**。

---

## 🚀 核心特性

| 模块 | 能力亮点 |
|---|---|
| 💬 **实时私聊 & 群聊** | 基于 **SSE + 文件信号零轮询唤醒**（空闲零数据库查询、延迟 `<0.5s`）；支持文本/图片（10KB 缩略图占位 + 点击加载原图）、引用回复、消息编辑、消息撤回、会话置顶、消息免打扰 |
| 👥 **通讯录 & 扫码名片** | 账号 ID 搜索、好友备注、拉黑/解封、拼音首字母分组与拼音搜索；支持生成个人与群聊二维码，站内扫一扫直达加好友/入群，外部扫码自动引导落地页（`qr.php`） |
| 🌐 **朋友圈社交** | 最多 9 图动态、5 种细粒度可见范围（完全公开 / 仅好友 / 给谁看 / 不给谁看 / 私密）、全局黑/白名单、动态置顶、自定义主页背景、点赞与附图评论 |
| 🤖 **流式 AI 助手** | 兼容任意 OpenAI 格式接口，支持流式输出、**深度思考过程与耗时展示**（`reasoning_content`）、多模态识图、新建对话、编辑重发与自定义 System Prompt |
| 🔔 **双模式实时推送 & PWA** | Web 端支持 PWA + Web Push；移动端内置 **Go 零依赖 WebSocket 推送网关（`gateway/`，零 PHP 进程占用）** + **2ms 无库信号端点（`sync_ping.php`）** 双模式推送，并可选 Google FCM HTTP v1 与 ntfy 通道 |
| 🎨 **三套界面风格** | 内置 **简洁（Simple）**、**新潮（Modern 毛玻璃）**、**液态玻璃（Liquid Glass WebGL / Android AGSL 实时折射）** 三套主题，可选必应每日壁纸与聊天背景模糊 |
| 📢 **弹窗公告 & 站内文档** | 后台可视化发布弹窗公告（支持次数限制、有效时长、允许/禁止「不再提示」、触达与展示统计）；站内公告板、服务条款、推送指南均可在线编辑 |
| 🛠️ **全能后台与数据导出** | 图形化 `install.php` 安装 + 统一 `admin.php` 后台；支持 **SQLite / MySQL**、**本地 / ImgBB / 自定义图床 API**、**全库 ZIP / SQL / SQLite / 单表 CSV & JSON / 配置 JSON 导入导出** |
| ⚡ **首屏加速 & SW 秒开** | 内置 **Service Worker App Shell 缓存（`sw.js`）**（二次打开绕过境外源站延迟本地秒开，后台静默更新并预热新版资源）、**`.min.*` 压缩资源按 `filemtime` 自动选用与源码兜底**、30 天静态资源长缓存与首屏请求错峰 |

---

## ⚡ 双数据库引擎

安装向导 `install.php` 支持两种模式一键切换：

- **SQLite（推荐 · 零配置）**：自动开启 `WAL` 并发模式与 `busy_timeout`，本地磁盘直连、读取极快、单文件极易迁移备份；若上级目录可写，向导会自动推荐将库文件存放在网站公开目录之外。
- **MySQL / MariaDB**：标准 PDO 预处理连接，空闲长连接自动释放数据库连接，适配共享主机与独立数据库服务器。

---

## 🚀 前端性能与秒开优化

针对跨区 / 境外服务器访问延迟做了多层首屏优化，同时保持零构建门槛：

- **Service Worker App Shell 缓存（`sw.js`）**：面向全部访客延迟注册（完整保留 Web Push 离线推送）。
  - 页面壳（`/`、`index.php`）采用 **Stale-While-Revalidate**：二次打开直接从本地 Cache Storage 瞬时渲染，后台静默校验更新并自动预热新版 `?v=` 资源（仅当返回包含 `id="app"` 的正常 HTML 时才写入缓存）；
  - 带 `?v=` 版本号的 `.css` / `.js` 采用 **Cache-First**；图片/图标等静态媒体采用 **Stale-While-Revalidate**；
  - 所有 `/api`、`/sse`、`/ai_*`、`/notice`、`/captcha`、`/bing`、`/qr`、`/admin`、`/install`、`/download/`、`/data/` 等动态与下载路径严格绕过缓存；`.htaccess` 对 `sw.js` 禁用缓存（`no-store, no-cache, must-revalidate, max-age=0`），确保更新即时生效。
- **生产压缩包自动选用与免构建回退（`*.min.*`）**：仓库同时保留可读源码（`app.js`、`style.css`、`notice_popup.js`）与预构建压缩包（`app.min.js`、`style.min.css`、`notice_popup.min.js`，Brotli 传输减少约 **28%**）。`index.php` 会自动对比 `filemtime`，仅在 `.min.*` 不早于源文件时选用压缩版；**直接修改源文件不重新构建也会自动回退源码生效**。二次开发后如需更新压缩包：
  ```bash
  npx terser app.js --compress --mangle --output app.min.js
  npx terser notice_popup.js --compress --mangle --output notice_popup.min.js
  npx esbuild style.css --minify --outfile=style.min.css
  ```
- **关键路径与静态资源瘦身**：已将 `lggc.min.css` 合并进主样式表消除阻塞请求、重排 `<head>` 关键路径并延迟非核心脚本、大幅压缩 `logo.jpeg` / `favicon.ico`、错峰首屏非关键请求，并通过 `.htaccess` 为静态资源启用 30 天长缓存。

---

## 🖼️ 可插拔图床 / 图片上传 API

在后台「**站点设置 → 图床 / 上传 API**」中可随时切换，无需改代码：

1. **本地存储（默认免配置）**：直接保存到私有 `uploads/` 目录，通过 `upload_serve.php` 安全输出（严格防目录穿越 + ETag 强缓存）。
2. **ImgBB 图床**：填入你的 ImgBB API Key 即可使用。
3. **自定义通用图床 API**：支持自定义上传 URL、请求方法（POST/PUT）、文件字段名（如 `image` / `file`）、自定义请求头（如 `Authorization: Bearer ...`）、额外表单 JSON、返回 JSON 路径（如 `data.url` / `data.links.url`），并可配置外链图片代理域名白名单（内置 SSRF 防护）与 Referer。

---

## 🧩 站点设置「留空即默认」机制

后台「站点设置」支持修改几乎全部站点信息：
- 网站名称、副标题、版本号、主题色、默认皮肤、Logo（支持上传图片或填外链）、Favicon、关于页署名与链接；
- 站内公告板（`about.md`）、隐私政策与服务条款（`tos.md`）、离线推送指南（`push_guide.txt`）、AI 系统提示词（支持 `{{SITE_NAME}}` / `{{AI_NAME}}` 变量）。

**所有品牌与文档项留空时，系统均会自动回退到内置默认配置与 `defaults/` 默认模板**，无需担心改坏页面。

---

## 📂 目录结构（源码与隐私分离）

```text
iLykChat/
├── index.php              # 主聊天应用入口（动态注入站点配置与品牌，按 mtime 自动选用 .min.*）
├── app.js / style.css     # 前端可读源码（含 notice_popup.js）
├── *.min.js / *.min.css   # 预构建生产压缩包（app.min.js / style.min.css / notice_popup.min.js）
├── sw.js                  # Service Worker（App Shell 秒开缓存 + 静态资源缓存 + Web Push）
├── install.php            # 图形化安装向导（支持 SQLite / MySQL，安装后自动锁定）
├── admin.php              # 统一管理后台（数据管理 / 弹窗公告 / 全站设置 / 备份导出）
├── api.php                # 统一 REST API 路由与业务逻辑
├── sse.php                # Server-Sent Events 实时消息推送
├── sync_ping.php          # 移动端超轻量 <2ms 无库信号心跳端点（防打爆 PHP 进程）
├── gateway/               # 可选 Go 零依赖 WebSocket 推送网关（单二进制承载万级长连接）
├── ai_chat.php            # 流式 AI 助手端点（支持识图与深度思考）
├── notice.php             # 用户端弹窗公告 API
├── manifest.php           # 动态 PWA Manifest
├── upload_serve.php       # 本地存储图片与自定义图标安全输出
├── qr.php                 # 个人 / 群聊二维码名片落地页
├── bing.php               # 必应每日壁纸缓存代理
├── captcha.php            # 无状态签名图形验证码
├── push_fix.php           # Web Push 离线推送诊断与测试
├── push_guide.php         # 各平台离线推送教程接口
├── config.php             # 薄引导入口（不含任何密码或密钥）
├── config.example.php     # data/config.php 结构参考模板
├── includes/              # 核心后端模块（db / schema / settings / helpers / upload / export）
├── defaults/              # 默认文档模板（about.md / tos.md / push_guide.txt / ai_prompt.txt）
└── data/                  # 【已加入 .gitignore】私有部署配置、本地数据、缓存、上传与安装锁
```

---

## 🛠️ 快速部署

### 环境要求

- **PHP >= 8.1**
- **必选扩展**：`PDO`、`fileinfo`、`json`、`mbstring`、`openssl`，以及 `pdo_sqlite` 或 `pdo_mysql` 之一
- **推荐扩展**：`curl`（AI 助手 / 第三方图床）、`gd`（图形验证码）、`zip`（后台一键 ZIP 打包备份）

### 安装步骤

1. **获取源码**
   ```bash
   git clone https://github.com/iLyktop/iLykChat.git
   cd iLykChat
   ```
2. **（可选）安装 Web Push 离线推送依赖**
   ```bash
   composer install --no-dev
   ```
   > 若暂不需要浏览器离线推送，可跳过此步，聊天、朋友圈、AI 等其余全部功能均可直接运行。
3. **运行图形化安装向导**
   - 将项目根目录指向 Web 服务根目录，在浏览器访问：`https://你的域名/install.php`
   - 选择 **SQLite**（可自定义存储路径，推荐放在公开目录外）或 **MySQL**，测试连接
   - 设置管理员账号密码（网站名称可留空使用默认），点击一键安装
4. **进入后台个性化配置**
   - 访问 `https://你的域名/admin.php`，按需配置网站名称/Logo、图床 API、AI 接口、离线推送与公告

---

## 🔒 Web 服务器安全配置

Apache / OpenLiteSpeed 已通过内置 `.htaccess` 自动禁止访问私有目录与敏感文件。

如果你使用 **Nginx**，强烈建议在站点配置中加入以下规则：

```nginx
location ~ ^/(data|includes|defaults|backup)/ {
    deny all;
    return 403;
}

location ~* \.(sqlite|sqlite-wal|sqlite-shm|sql|pem|lock|log|zip|tar|gz|bak)$ {
    deny all;
    return 403;
}
```

> 💡 **最佳实践**：安装 SQLite 模式时，将数据库文件与 `data_dir` 设置在网站公开目录之外（例如 `../chatapp_data/`），可从根本上杜绝任何 Web 服务器误配导致的数据泄露。

---

## 🔄 如何更新版本

由于 `data/` 已加入 `.gitignore` 且全部动态配置保存在数据库中，日后升级代码非常简单：

```bash
git pull
```

（或直接用新版源码覆盖除 `data/` 之外的文件）—— 首次访问时系统会自动执行幂等的数据库结构迁移，你的用户、聊天记录、站点设置与密钥全部完整保留。

---

## 📄 开源协议

本项目基于 [MIT License](LICENSE) 开源，欢迎 Star、Fork 与二次开发！
