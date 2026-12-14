# iLykChat Go WebSocket Push Gateway

超轻量、零第三方依赖的实时推送网关（Go 标准库实现，单文件编译，1,000 并发连接仅占约 10MB 内存，**PHP 并发进程占用为 0**）。

## 编译与运行

```bash
# 本机运行
go build -ldflags="-s -w" -o ilykchat-ws main.go

# 交叉编译 FreeBSD amd64（Serv00）
GOOS=freebsd GOARCH=amd64 CGO_ENABLED=0 go build -ldflags="-s -w" -o ilykchat-ws main.go

# 启动（自动从 data/config.php 读取 jwt_secret）
./ilykchat-ws -listen 127.0.0.1:18080 -config /path/to/public_html/data/config.php
```

## 后台配置

在管理后台 `admin.php` →「**站点设置 → 离线推送**」填入：
- **公网 WebSocket 地址**：如 `wss://ws.yourdomain.com/ws`（经 Nginx / Serv00 反代到 `127.0.0.1:18080`）
- **内网通知地址**：`http://127.0.0.1:18080/notify`

未配置网关时，原生安卓 App 会自动无缝降级使用 `sync_ping.php`（零数据库连接 `<2ms` 信号心跳）。
