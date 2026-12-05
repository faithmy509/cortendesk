# 本机 Windows 部署 CortenDesk 全套（局域网测试）

目标：在 Windows 本机用 Docker Desktop 跑完整镜像（控制台 + hbbs + hbbr），局域网里的 Windows / Android 原生 RustDesk 客户端连上来测试。

本机当前检测到的局域网 IP 是 `192.168.128.87`（换网络后要改）。

## 1. 先装 Docker Desktop

本机目前**没有 Docker**，也没有 hbbs/hbbr 的 Windows 版，所以必须装 Docker Desktop（WSL2 后端）：

1. 下载：<https://www.docker.com/products/docker-desktop/>
2. 安装时勾选 **Use WSL 2 instead of Hyper-V**，一路默认。
3. 安装完成后**重启电脑**，然后验证：

```bash
docker --version
docker compose version
```

如果更新过 WSL，先执行 `wsl --update`。

## 2. 放行 Windows 防火墙

用**管理员身份**打开 PowerShell，执行：

```powershell
cd E:\frp_net\cortendesk\deploy\local
powershell -ExecutionPolicy Bypass -File .\firewall.ps1
```

这会放行 TCP 8080、21115、21116、21117 和 UDP 21116。Docker Desktop 首次发布端口时也可能弹窗询问，选「允许访问专用网络」。

## 3. 启动

在 Git Bash 里执行（若局域网 IP 变了，把新 IP 作为参数传入）：

```bash
cd E:/frp_net/cortendesk/deploy/local
CORTENDESK_ADMIN_PASSWORD='改成强密码' bash deploy.sh 192.168.128.87
```

脚本会生成 `.env`、拉镜像、启动容器。控制台：<http://192.168.128.87:8080>，账号 `admin` / 你设置的密码。

验证：

```bash
curl http://192.168.128.87:8080/health/live
curl http://192.168.128.87:8080/health/ready
docker compose logs -f cortendesk
```

## 4. 客户端配置

拿到 Key：

```bash
docker exec cortendesk cat /data/rustdesk/id_ed25519.pub
```

**Windows 客户端**（本机或局域网另一台 PC 都填同样值）：

| 字段 | 值 |
|---|---|
| ID 服务器 | `192.168.128.87:21116` |
| 中继服务器 | `192.168.128.87:21117` |
| Key | 上面命令输出的 Public Key |
| API 服务器 | `http://192.168.128.87:8080` |

**Android 客户端**（连同一个 Wi-Fi，设置 → 网络）：

| 字段 | 值 |
|---|---|
| ID 服务器 | `192.168.128.87:21116` |
| 中继服务器 | `192.168.128.87:21117` |
| Key | 同一个 Public Key |
| API 服务器 | `http://192.168.128.87:8080` |

手机记得加电池优化白名单，否则后台被杀会离线。

## 5. 说明

- 这是**局域网 HTTP**，原生客户端完全正常；浏览器 Web 客户端的视频只能用 H.264 兼容模式（WebCodecs 需要 HTTPS）。
- 同一局域网内通常会走直连，延迟很低；中继端口仍要开着，备不住 NAT 场景。
- 数据存在 Docker 卷 `cortendesk-data` 里，删容器不会丢设备。
- 停止：`docker compose down`；重启：`docker compose up -d`。
- 以后要上公网，把 `APP_URL` 改成公网地址，并在路由器/云安全组放行对应端口。
