# OurDesk 全套试用部署（公网 IP + HTTP）

目标：在腾讯云轻量 Ubuntu 上跑一个**完整**的 OurDesk——控制台 + 内置 ID 服务器(hbbs) + 中继(hbbr) + Web 客户端，然后用**原生 Windows 和 Android RustDesk 客户端**连上来验证。

这套配置用 SQLite，适合几台设备的试用；数据都存在 `cortendesk-data` 卷里。

## 1. 服务器安全组

在腾讯云轻量服务器的「防火墙 / 安全组」放通以下端口，来源 `0.0.0.0/0`（试用即可）：

| 端口    | 协议        | 用途            |
| ----- | --------- | ------------- |
| 8080  | TCP       | 控制台 + 客户端 API |
| 21115 | TCP       | NAT 测试        |
| 21116 | TCP + UDP | ID 服务器 / 信令   |
| 21117 | TCP       | 中继            |

21118/21119 **不要**对外开放，容器内 nginx 已经桥接 `/ws/id` 和 `/ws/relay`。

## 2. 安装 Docker

```bash
curl -fsSL https://get.docker.com | sudo bash
sudo usermod -aG docker "$USER"
newgrp docker
docker compose version
```

如果官方脚本在国内太慢，也可以：

```bash
sudo apt-get update
sudo apt-get install -y docker.io docker-compose-plugin
sudo systemctl enable --now docker
```

如果执行脚本时报 `permission denied while trying to connect to the Docker API at unix:///var/run/docker.sock`，说明当前用户没进 docker 组。二选一：

```bash
# A. 把用户加进 docker 组，然后重新登录 SSH（或执行 newgrp docker）
sudo usermod -aG docker "$USER"
newgrp docker
docker info >/dev/null && echo OK

# B. 不想改组，直接用 sudo 跑脚本（注意用 sudo env 传环境变量）
sudo env OURDESK_ADMIN_PASSWORD='改成强密码' bash deploy.sh <公网IP>
```

如果 `docker compose version` 报 `unknown command: docker compose`，说明只装了 Docker 引擎、没装 Compose 插件。补装：

```bash
sudo apt-get update
sudo apt-get install -y docker-compose-plugin
docker compose version
```

Ubuntu 自带的 apt 源里经常没有 `docker-compose-plugin`（会报 `Unable to locate package`），那就直接装独立版 v2：

```bash
sudo curl -L "https://github.com/docker/compose/releases/latest/download/docker-compose-$(uname -s)-$(uname -m)" -o /usr/local/bin/docker-compose
# 国内下载慢或超时时改用镜像：
# sudo curl -L "https://gh-proxy.com/https://github.com/docker/compose/releases/latest/download/docker-compose-$(uname -s)-$(uname -m)" -o /usr/local/bin/docker-compose
sudo chmod +x /usr/local/bin/docker-compose
docker-compose version
```

注意：把二进制放在 `/usr/local/bin/docker-compose` 只会得到 `docker-compose`（带连字符）这个独立命令，**不会**让 `docker compose`（带空格）变成 Docker 子命令。所以：

- 直接用 `docker-compose` 即可，本文里的 `docker compose` 都换成 `docker-compose`；`deploy.sh` 会自动识别两种写法。
- 如果一定要让 `docker compose` 也能用，把同一个二进制复制进 Docker 插件目录：

```bash
sudo mkdir -p /usr/local/lib/docker/cli-plugins
sudo cp /usr/local/bin/docker-compose /usr/local/lib/docker/cli-plugins/docker-compose
sudo chmod +x /usr/local/lib/docker/cli-plugins/docker-compose
docker compose version
```

## 3. 部署

把本目录传到服务器，例如：

```bash
scp -r deploy/trial <user>@<server>:~/ourdesk-trial
```

然后在服务器上执行（把 IP 换成你的**纯公网 IP，不要带 :8080**）：

```bash
cd ~/ourdesk-trial
OURDESK_ADMIN_PASSWORD='改成强密码' bash deploy.sh 123.45.67.89
```

脚本会生成 `.env`、拉取镜像并启动容器。控制台地址：`http://<公网IP>:8080`，登录账号 `admin` / 你设置的密码。新脚本会自动剥掉误传的端口，但请按纯 IP 填写。

如果你之前已经生成过带双端口的 `.env`（例如 `http://1.2.3.4:8080:8080`），用纯 IP 重新跑一次脚本即可覆盖。

如果脚本没设 `OURDESK_ADMIN_PASSWORD`，会退回默认 `changeme`，并在终端告警。

## 4. 拿到客户端 Key

```bash
docker exec ourdesk cat /data/rustdesk/id_ed25519.pub
```

或者在控制台 **Settings → Server** 页面直接复制 Public Key。这是一串很长的字符串，后面客户端要填。

## 5. Windows 原生客户端

下载官方 RustDesk 安装包（建议 1.5.x，至少 1.4.1+）：<https://github.com/rustdesk/rustdesk/releases>

安装后打开 **设置 → 网络**，填：

| 字段      | 值                    |
| ------- | -------------------- |
| ID 服务器  | `<公网IP>:21116`       |
| 中继服务器   | `<公网IP>:21117`       |
| Key     | 第 4 步拿到的 Public Key  |
| API 服务器 | `http://<公网IP>:8080` |

保存后等一个心跳（约 15 秒），控制台 **设备** 页面应该出现这台机器。

**API 服务器必须填**，否则 ID/中继虽然能连通，但设备不会注册到控制台，地址簿、审计、策略也拿不到。

## 6. Android 原生客户端

安装官方 RustDesk Android 版（GitHub Releases 里的 APK，或 F-Droid）。打开 **设置 → 网络 / 高级设置**，同样填四项：

| 字段      | 值                    |
| ------- | -------------------- |
| ID 服务器  | `<公网IP>:21116`       |
| 中继服务器   | `<公网IP>:21117`       |
| Key     | 同一个 Public Key       |
| API 服务器 | `http://<公网IP>:8080` |

手机端注意两点：

- 把 RustDesk 加入电池优化白名单，否则后台被杀后心跳断掉，控制台显示离线。
- 被控时需要在手机上点「接受」；主控时输入对方设备的 RustDesk ID。

## 7. 验证

```bash
bash check.sh <公网IP>
```

应该看到 `live: OK` 和 `ready: OK`，后者会检查 ID 服务器和中继是否正常。

然后：

1. 控制台设备页看到 Windows 和 Android 两台设备。
2. 用 Windows 客户端输入手机 ID 发起连接，手机上接受。
3. 用手机反连 Windows，验证中继路径。
4. 控制台 **审计日志 → 连接** 里能看到连接记录，以及走的是 LAN / 直连 / 中继。

## 8. 常见问题

- **`check.sh` 报 Connection refused**：先在服务器上跑 `bash diagnose.sh`，它会打印公网 IP、`.env` 的 `APP_URL`、容器状态、端口监听和最近日志。最常见原因是容器没起来，或者用了错误的公网 IP。
- **Key mismatch**：Public Key 复制错了，或者服务器数据卷被重建过。重新从 Settings → Server 复制。
- **设备一直不出现**：检查 API 服务器是否填了、`APP_URL` 是否等于 `http://<公网IP>:8080`。
- **连接卡在中继**：UDP 21116 没放通，或者运营商/云厂商限制了 UDP；TCP 中继仍应可用，但直连会失败。
- **登录不上控制台 / 忘了管理员密码**：密码不是自动生成的，来自执行 `deploy.sh` 时传入的 `OURDESK_ADMIN_PASSWORD`，脚本把它写进服务器 `~/ourdesk-trial/.env`，容器首次启动时由 `DockerSeeder` 读取并创建 `admin` 账号（未传则用默认值 `change-me-please`）。找回：
  ```bash
  grep ADMIN_PASSWORD ~/ourdesk-trial/.env
  history | grep deploy.sh
  ```
  注意 `DockerSeeder` 是幂等的（用户已存在就跳过），所以**改 `.env` 再重启不会改密码**。真要重置：
  ```bash
  docker exec -it ourdesk sh
  php artisan tinker
  # $u = App\Models\User::where('username','admin')->first();
  # $u->password = '新密码';   // 模型有 hashed cast，会自动 bcrypt
  # $u->save();
  ```
- **想看日志**：`docker compose logs -f ourdesk`。
- **`Bind for 0.0.0.0:21115 failed: port is already allocated`**：服务器上已有别的服务占了端口（常见是之前装过 rustdesk-server / hbbs）。先查占用者：

  ```bash
  sudo ss -tulpn | grep -E ':(8080|21115|21116|21117) '
  docker ps -a
  ```

  如果是旧容器就 `docker stop <名字> && docker rm <名字>`；如果是 systemd 服务就 `sudo systemctl stop hbbs hbbr rustdesk-server`。需要保留旧设备 ID 时，把它的 `/data/rustdesk` 挂到 OurDesk 的 `/data/rustdesk` 再启动。

- **`ourdesk` 状态是 `Created`、8080 没有任何监听、日志为空**：这是之前端口冲突失败留下的残留容器，它从未真正启动过。先把旧服务和残留容器清掉，再用 compose 重新创建：

  ```bash
  docker stop rustdesk-server && docker rm rustdesk-server   # 释放 21115/21116/21117
  docker rm -f ourdesk                                     # 删除 Created 残留，数据卷不受影响
  cd ~/ourdesk-trial
  docker-compose up -d
  docker ps
  bash check.sh <公网IP>
  ```

  注意：如果那个旧 `rustdesk-server` 上已经有真实设备，删掉后设备需要重新配置 Key；想平滑迁移就先把它的密钥对拷到 OurDesk 数据卷的 `/data/rustdesk/` 下。

## 9. 域名 + HTTPS

现在用公网 IP + HTTP，原生客户端完全正常，只是浏览器 Web 客户端的视频会走 H.264 兼容模式（WebCodecs 要求安全上下文）。域名备案并通过 A 记录指向本机后，建议切 HTTPS：

1. 云安全组放行 80/443（80 给 Caddy 自动申请证书）。先确认 80/443 是否被占用：

   ```bash
   ss -ltnp | grep -E ':(80|443)[[:space:]]'
   ```

   - 无输出 → 用 `setup-https.sh`（Caddy）。
   - 被 nginx/宝塔占用且还跑着别的站点 → 改用 `setup-https-nginx.sh`（复用现有 nginx，不停别的服务）：
     ```bash
     scp E:/frp_net/cortendesk/deploy/upgrade/setup-https-nginx.sh ubuntu@<server>:~/cortendesk-trial/
     cd ~/cortendesk-trial && bash setup-https-nginx.sh outdesk.example.com
     ```
     主站已占域名时用它的子域名（如主站 `example.com` → OurDesk 用 `ourdesk.example.com`），加一条 A 记录即可，主站不受影响；脚本会拒绝覆盖非本脚本生成的 nginx 配置，也不会抢已被占用的 `server_name`。
   - 被占用但没跑别的站点 → `sudo systemctl stop nginx && sudo systemctl disable nginx`，再用 `setup-https.sh`。
2. 在 `~/cortendesk-trial` 执行一键脚本，参数传你的域名：

   ```bash
   scp E:/frp_net/cortendesk/deploy/upgrade/setup-https.sh ubuntu@<server>:~/cortendesk-trial/
   cd ~/cortendesk-trial && bash setup-https.sh rd.example.com
   ```

   脚本会装 Caddy、写反代到 `127.0.0.1:8080` 并透传 WebSocket、把 `.env` 的 `APP_URL` 改成 `https://rd.example.com`、重建容器、验证 `https://rd.example.com/health/live`。

3. 客户端填写：

   | 字段 | 原生模式值 | WebSocket 模式值 |
   | --- | --- | --- |
   | ID 服务器 | `rd.example.com:21116` | `rd.example.com`（不带端口） |
   | 中继服务器 | `rd.example.com:21117` | **留空**（hbbs 自动下发 `wss://域名/ws/relay`） |
   | API 服务器 | `https://rd.example.com` | `https://rd.example.com` |
   | 使用 WebSocket | 关 | **开** |
   | Key | 控制台 Settings → Server 复制，不变 | 同左 |

   原生模式安全组放行 21115-21117（21116 需 TCP + UDP）；WebSocket 模式只走 443。中继服务器是原生字段，只认 `域名:端口` 或域名，不要填 `https://` / `wss://`。

**注意**：

- ID/中继服务器是 RustDesk 原生协议，不能直接写 `https://`。填域名可以；只走 443 要开客户端的 WebSocket 模式（nginx 已桥接 `/ws/id`、`/ws/relay`）。
- API 服务器必须和控制台同协议同域名，否则 HTTPS 页面会被浏览器拦截成混合内容。
- 证书自动续期：certbot systemd timer 在到期前 30 天续期，脚本已装 deploy hook 续期后自动 reload nginx。自检：`sudo certbot certificates`、`sudo certbot renew --dry-run`、`systemctl list-timers | grep certbot`。
- HTTPS 稳定后收紧 8080：脚本会把 compose 的 `8080:8080` 改成 `127.0.0.1:8080:8080`（反代仍走本机 8080），你还要在云安全组关掉 8080 入站。**不能直接删 8080 映射**，否则反代访问不到容器。回滚会自动还原端口绑定。
- 回滚：`bash setup-https.sh --rollback` / `bash setup-https-nginx.sh --rollback`（还原域名、APP_URL 和端口绑定，不动数据）。
- 更多细节见 `deploy/upgrade/README.md` 第 5 步。
