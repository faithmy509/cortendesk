# 把 OurDesk 品牌版部署到现有服务器

你现在服务器上跑的是 `ourdesk:quota-validity`（基于官方 1.23.2 的自定义镜像）。本次品牌重命名改的不只是界面文案，还包括**容器启动层**：环境变量从 `CORTENDESK_*` 改成 `OURDESK_*`，入口脚本、nginx 模板、supervisord 配置都换了名字，`cortendesk.css/js/logo` 也改成了 `ourdesk-*`。所以升级包必须连这些一起覆盖，不能只换应用代码。整包仍在官方镜像上增量构建，服务器约 1 分钟完成，不动 `vendor`、hbbs/hbbr 二进制和数据卷。

## 前提

- 服务器：现有部署目录是 `~/cortendesk-trial/`，里面有 `.env`（含正确的 `APP_URL` 和管理员密码）和 `docker-compose.yml`
- 服务器已能运行 `docker`，并有 `docker-compose` 或 `docker compose`
- 本机：Git Bash（打包脚本用）

> **不要新建 `ourdesk-trial` 目录，也不要给旧目录改名。**
> Docker Compose 的数据卷全名是 `<项目名>_cortendesk-data`，而项目名默认取自**部署目录名**。
> 你现在的数据在 `cortendesk-trial_cortendesk-data` 卷里；如果新建 `ourdesk-trial` 目录再部署，
> Compose 会挂一个全新的空卷 `ourdesk-trial_cortendesk-data`，控制台像"数据全丢了"，其实旧数据还在原卷里。
> 品牌改名只是镜像和文案的事，跟目录名无关——沿用 `~/cortendesk-trial/` 即可。
> 如果你的目录不叫 `cortendesk-trial`，用 `TRIAL_DIR=/实际路径 bash deploy.sh` 指定，别新建目录。

## 第 1 步：本机打包（约 2 秒）

```bash
cd E:/frp_net/cortendesk
bash deploy/upgrade/pack.sh
```

产出 `deploy/upgrade/ourdesk-upgrade.tar.gz`，包含：应用代码、配置、语言包、视图、路由、迁移、seeder、静态资源（css/js/logo/rdclient）、容器启动层（entrypoint / nginx 模板 / supervisord / rustdesk-server.conf / php.ini）。

## 第 2 步：上传到服务器

```bash
scp E:/frp_net/cortendesk/deploy/upgrade/ourdesk-upgrade.tar.gz <user>@<server>:~/cortendesk-trial/
scp E:/frp_net/cortendesk/deploy/upgrade/deploy.sh  <user>@<server>:~/cortendesk-trial/
scp E:/frp_net/cortendesk/deploy/upgrade/diagnose.sh <user>@<server>:~/cortendesk-trial/
```

## 第 3 步：服务器执行升级

```bash
cd ~/cortendesk-trial
bash deploy.sh
```

脚本依次做 7 件事：

1. **备份 `/data` 卷**（数据库、密钥、策略、审计）到 `backup-before-upgrade-<时间戳>.tar.gz`
2. **迁移 `.env`**：把 `CORTENDESK_*` 变量名改成 `OURDESK_*`，`APP_NAME` 改成 `OurDesk`；只改行首变量名，不动 `DB_DATABASE=/data/cortendesk.sqlite` 这类持久化值。旧 `.env` 另存为 `.env.before-brand-<时间戳>`
3. 解压构建上下文
4. `docker build -t ourdesk:brand .`（基于已有的官方镜像，不联网装依赖）
5. 备份旧 compose，换成使用新镜像的版本（内置内容，**不要单独上传 docker-compose.yml**）
6. `up -d --force-recreate`，入口脚本会自动跑新迁移并清缓存
7. 健康检查 + 品牌/资源/迁移验证

**数据不会丢**：同一个 `cortendesk-data` 卷，新列沿用上一版已建好的 `device_limit` 等，现有用户和设备不受影响。

## 第 4 步：验证

浏览器打开 <http://<服务器IP>:8080>，侧边栏应显示 OurDesk，且**不再有“赞助 CortenDesk”入口**。

如果异常，把自检结果贴出来：

```bash
bash diagnose.sh          # 镜像、品牌、环境变量、迁移、视图缓存、定时命令
bash diagnose.sh <用户名>  # 额外打印该用户的有效期、canConnect、登录记录、设备审批/hbbs 白名单
```

常见原因：

- **镜像仍是 `ourdesk:quota-validity`**：上传的是旧包，或 `deploy.sh` 中途退出。重新上传最新 `ourdesk-upgrade.tar.gz` 和 `deploy.sh` 再跑一遍。
- **`Bind for 0.0.0.0:8080 failed: port is already allocated`**：旧容器 `cortendesk`（官方 compose 起的）还活着占着端口，新 compose 改用 `ourdesk` 后它成了孤儿容器。最新版 `deploy.sh` 第 6 步会自动停掉并移除它（数据在卷里不丢）。如果升级已经跑到这一步才失败，手动补两条即可：
  ```bash
  docker stop cortendesk && docker rm cortendesk
  cd ~/cortendesk-trial && docker-compose up -d --force-recreate --remove-orphans
  ```
  之后 `bash diagnose.sh` 验证。
- **容器起不来、nginx 报变量未替换**：用了旧包——旧包没带新的 `nginx.conf.template` / `entrypoint.sh`，新代码读不到 `OURDESK_*`，必须重新打包含启动层的完整包。
- **登录后样式丢失 / logo 不显示**：`public/assets` 没覆盖到，确认包里有 `ourdesk.css`、`ourdesk.js`、`ourdesk-logo-*.svg`。
- **管理员密码登不上**：检查第 2 步迁移后的 `.env`，`OURDESK_ADMIN_PASSWORD` 是否与原 `CORTENDESK_ADMIN_PASSWORD` 一致；必要时用 `.env.before-brand-<时间戳>` 核对。
- **视图缓存未刷新**：`docker exec ourdesk php artisan optimize:clear && cd ~/cortendesk-trial && docker-compose restart ourdesk`。

## 第 5 步（可选）：域名 + HTTPS

域名已备案并做好 A 记录指向服务器后，用一键脚本配 HTTPS。控制台和 Web 客户端走 `https://域名`，浏览器才能用 WebCodecs 硬件解码；原生客户端登录/地址簿也走同一 HTTPS 域名，避免混合内容拦截。

**前提**：域名备案通过、A 记录指向本机、云安全组放行 80/443（80 用于 Caddy 自动申请证书）。

**先看 80/443 是不是空的**（服务器上常已有 nginx 或宝塔面板占着）：

```bash
ss -ltnp | grep -E ':(80|443)[[:space:]]'
```

- **没有输出** → 用下面的 `setup-https.sh`（Caddy 方案，最简单）。
- **有输出** → 看那个 nginx 有没有在跑别的站点：
  - 还跑着别的站点，不能停 → 用 `setup-https-nginx.sh`（复用现有 nginx，不动其他站点）。
  - 没在跑别的站点 → `sudo systemctl stop nginx && sudo systemctl disable nginx`，再用 `setup-https.sh`。

```bash
# 上传脚本（一次性）
scp E:/frp_net/cortendesk/deploy/upgrade/setup-https.sh <user>@<server>:~/cortendesk-trial/

# 服务器执行，参数传你的域名
cd ~/cortendesk-trial
bash setup-https.sh rd.example.com
```

脚本依次做 5 件事：检查域名解析和 80/443 → apt 装 Caddy 并写反代（`127.0.0.1:8080`，透传 WebSocket、设置 `X-Forwarded-Proto`）→ 备份并改 `.env` 的 `APP_URL=https://域名` → `up -d --force-recreate` 让 entrypoint 重推 ID/中继域名 → 等 `https://域名/health/live` 返回 200。

完成后客户端这样填：

| 字段 | 原生模式值 | WebSocket 模式值 |
| --- | --- | --- |
| ID 服务器 | `rd.example.com:21116` | `rd.example.com`（不带端口） |
| 中继服务器 | `rd.example.com:21117` | **留空**（hbbs 自动下发 `wss://域名/ws/relay`） |
| API 服务器 | `https://rd.example.com` | `https://rd.example.com` |
| 使用 WebSocket | 关 | **开** |
| Key | 控制台 Settings → Server 复制，不变 | 同左 |

原生模式安全组放行 21115-21117（21116 需 TCP + UDP）；WebSocket 模式只走 443，2111x 端口不用对外开。中继服务器是 RustDesk 原生字段，只认 `域名:端口` 或域名，不要填 `https://` / `wss://`。

**几点说明**：

- ID/中继服务器是 RustDesk 原生协议，不能直接写 `https://`。写域名可以；想只走 443 就在客户端开 WebSocket，你这套 nginx 已桥接 `/ws/id`、`/ws/relay` 到 hbbs 的 21118/21119（容器内，不对公网暴露）。
- 若 `.env` 里显式设了 `OURDESK_ID_SERVER` / `OURDESK_RELAY_SERVER`，它们**不会**随 `APP_URL` 自动变域名，脚本会提醒你手动改成 `域名:21116` / `域名:21117`。没设就不用管。
- 用 Cloudflare 等从公网 IP 回源的代理时，要在 `.env` 加 `TRUSTED_PROXIES=<代理IP段>`；同机 Caddy 走 127.0.0.1，默认已信任，无需配置。
- **HTTPS 稳定后收紧 8080**：脚本会自动把 `docker-compose.yml` 的 `8080:8080` 改成 `127.0.0.1:8080:8080`（反代仍走 `127.0.0.1:8080`，容器不丢），你还需在**云安全组关闭 8080 入站规则**。注意不能直接删掉 compose 里的 8080 映射——那是 nginx/Caddy 访问容器的通道，删了反代就连不上。回滚时脚本会把端口绑定还原为 `8080:8080`。

回滚 HTTPS（不动品牌升级和数据）：

```bash
cd ~/cortendesk-trial
bash setup-https.sh --rollback
```

它会还原 `.env` 和 Caddyfile 的备份并重建容器。

### 80/443 被 nginx 占用（宝塔面板等）

如果那个 nginx 还在跑别的站点、不能停，改用复用 nginx 的脚本——它用 certbot webroot 申请证书，只新增一个独立的 ourdesk 站点配置，不动现有站点：

```bash
scp E:/frp_net/cortendesk/deploy/upgrade/setup-https-nginx.sh <user>@<server>:~/cortendesk-trial/
cd ~/cortendesk-trial && bash setup-https-nginx.sh rd.example.com
```

自动探测配置目录：标准 nginx 用 `/etc/nginx/conf.d/ourdesk-https.conf`，宝塔面板用 `/www/server/panel/vhost/nginx/ourdesk-https.conf`（也可用 `NGINX_CONF=/完整路径` 指定）。脚本会：certbot webroot 签证书 → 写 443 SSL 反代（`X-Forwarded-Proto: https` + `/ws/id`、`/ws/relay` WebSocket 透传）→ 改 `APP_URL` → 重建容器 → 验证。

**主站已占域名时，用它的子域名最稳妥**：例如主站是 `example.com`，给 OurDesk 用 `ourdesk.example.com`——只需加一条 A 记录指向本机，证书独立签发，主站完全不受影响。不要复用主域名本身（两个 443 server 块抢同一 `server_name` 会冲突）。脚本有两道护栏：目标配置文件若已存在且不是本脚本生成的会拒绝覆盖；域名若已被别的 `server_name` 占用会直接报错退出，不会写坏现有站点。

**证书续期**：certbot 的 systemd timer 会在**到期前 30 天**自动续期（Let's Encrypt 证书 90 天有效期）。脚本还装了 deploy hook `/etc/letsencrypt/renewal-hooks/deploy/ourdesk-nginx-reload.sh`，续期后自动 reload nginx——否则证书文件更新了但 nginx 仍用内存里的旧证书，到期当天会断。可随时提前自检：

```bash
sudo certbot certificates                  # 看当前证书有效期
sudo certbot renew --dry-run               # 模拟续期，不真正签发
systemctl list-timers | grep certbot       # 看 timer 下次触发时间
```

回滚用 `bash setup-https-nginx.sh --rollback`。

品牌版回滚仍用下面这节。

## SQLite → MySQL 迁移

零配置部署用的是 SQLite（`/data/cortendesk.sqlite`）。用户和并发上来后，登录会话、连接审计、设备心跳都写同一个文件，容易成为瓶颈。官方镜像已内置 `pdo_mysql`，不用改代码或重建应用层，只需把数据库换成 MySQL 容器。

**什么时候做**：出现后台卡顿、写库等待，或用户数上百时。在此之前 SQLite 完全够用。

把以下四个文件传到服务器（例如 `~/cortendesk-trial/`）：

```bash
scp deploy/upgrade/migrate-to-mysql.sh \
    deploy/upgrade/sqlite-to-mysql-dump.py \
    deploy/upgrade/deploy.sh \
    deploy/upgrade/ourdesk-upgrade.tar.gz \
    <user>@<server>:~/cortendesk-trial/
cd ~/cortendesk-trial && bash migrate-to-mysql.sh
```

脚本会：备份 `.env` / compose / SQLite → 停服 → 用 Python 导出数据与表结构无关（由 Laravel 在 MySQL 里重新建表）→ 改 `.env` 的 `DB_*` → 生成带 `mysql:8.4` 服务的 compose → 建表、导入、重启并验证。停机约 5 分钟，所有登录会话失效。

注意：

- 服务器需要 `python3`；国内服务器首次拉 `mysql:8.4` 可能较慢，可先手动 `docker pull mysql:8.4`。
- 迁移后 `deploy.sh` 会读取 `.env` 的 `DB_CONNECTION`，以后升级自动保留 MySQL 服务和 `cortendesk-db` 卷，不会覆盖回单容器版本。
- 它还会保留 HTTPS 脚本设的 `127.0.0.1:8080:8080` 绑定，升级不会把后台重新暴露到公网。
- MySQL 数据卷是 `cortendesk-db`，和原来的 `cortendesk-data` 分开；备份要同时带上两个卷。

回滚（回到迁移前的 SQLite 数据，MySQL 之后的改动不会带回去）：

```bash
cd ~/cortendesk-trial
cp backups/sqlite-to-mysql-<时间戳>/.env.bak .env
cp backups/sqlite-to-mysql-<时间戳>/docker-compose.yml.bak docker-compose.yml
docker-compose down && docker-compose up -d
```

## 回滚

```bash
cd ~/cortendesk-trial
cp docker-compose.yml.bak-<时间戳> docker-compose.yml
cp .env.before-brand-<时间戳> .env
docker-compose up -d --force-recreate
```

镜像不用删，回滚只是把 compose 指回 `ourdesk:quota-validity`、`.env` 改回 `CORTENDESK_*`。数据卷里的品牌无关表结构对旧代码无害。若连数据库一起恢复，用 `backup-before-upgrade-<时间戳>.tar.gz` 解包回卷（会丢升级期间的数据，谨慎）。

## 常见问题

- **构建提示找不到基础镜像**：先 `docker pull ghcr.io/marcpope/cortendesk:1.23.2`。
- **`docker-compose` 不识别**：脚本已兼容 `docker-compose` 与 `docker compose` 两种。
- **`docker.sock` 权限拒绝**：把用户加入 `docker` 组，或用 `sudo env TRIAL_DIR=$HOME/cortendesk-trial bash deploy.sh`。
- **想确认品牌文案彻底清干净**：`docker exec ourdesk sh -c 'grep -ri "cortendesk" /app/config /app/resources/views /app/lang | head'`；外部仓库地址、Docker 卷名、`/data/cortendesk.sqlite` 这些是刻意保留的兼容性标识，属正常。
