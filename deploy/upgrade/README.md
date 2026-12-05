# 把配额 + 有效期功能部署到现有服务器

你现在服务器上的 CortenDesk 是官方镜像 `1.23.2`，跑得好好的。本次改动全在 Laravel 应用层（PHP 代码、Blade 界面、语言包、数据库迁移），`vendor`、hbbs/hbbr 二进制、nginx 配置都没动。所以**不用从头构建镜像**——在官方镜像基础上覆盖改动文件即可，服务器上 30 秒内完成。

## 前提

- 服务器：`~/cortendesk-trial/` 是现有部署目录，`.env` 里已有正确的 `APP_URL` 和管理员密码
- 服务器已能运行 `docker`，并有 `docker-compose` 或 `docker compose`
- 本机：Git Bash（打包脚本用）

## 第 1 步：本机打包（约 2 秒）

```bash
cd E:/frp_net/cortendesk
bash deploy/upgrade/pack.sh
```

产出 `deploy/upgrade/cortendesk-upgrade.tar.gz`（约 3–5 MB），只包含改动目录。

## 第 2 步：上传到服务器

```bash
scp E:/frp_net/cortendesk/deploy/upgrade/cortendesk-upgrade.tar.gz <user>@114.132.173.68:~/cortendesk-trial/
scp E:/frp_net/cortendesk/deploy/upgrade/deploy.sh <user>@114.132.173.68:~/cortendesk-trial/

# 注意：不要单独上传 docker-compose.yml。deploy.sh 已内置正确的 compose 内容，
# 由脚本写入；如果脚本和 compose 都在同一个目录，旧版脚本会「自我复制」而切不过镜像。
```

## 第 3 步：服务器执行升级

```bash
cd ~/cortendesk-trial
bash deploy.sh
```

脚本会依次做 6 件事：

1. **备份整个 `/data` 卷**（数据库、服务器密钥、策略、审计），存为 `backup-before-upgrade-<时间戳>.tar.gz`
2. 解压构建上下文
3. `docker build -t cortendesk:quota-validity .`（基于本地已有的官方镜像，不联网拉依赖）
4. 备份旧 compose，换成使用新镜像的版本
5. `docker-compose up -d --force-recreate`
6. 健康检查 + 迁移验证

**关键**：容器启动时的 entrypoint 会自动执行 `php artisan migrate`，新加的 `device_limit` / `valid_from` / `valid_until` 三列会自动建好。已有用户被填成 150 台、有效期不限，**现有设备和连接不会中断**。

## 第 4 步：验证

控制台打开 <http://114.132.173.68:8080> → **用户 → 编辑任意用户**，应该能看到新增的三个字段：

- 最多管理设备数（默认 150）
- 有效期开始 / 结束

如果字段没出现，先跑自检脚本把结果贴出来定位：

```bash
# 上传 diagnose.sh 后
bash diagnose.sh
bash diagnose.sh <用户名>   # 额外打印该用户的有效期、canConnect、最近登录记录，以及设备审批/hbbs 白名单状态
```

它一次性检查：容器用的镜像、数据库迁移是否执行、视图缓存/源码是否含新字段、定时命令是否注册、是否包含 2026-12-05 的登录提示/时区修复、最近日志；带用户名时还能看出账号是否被拒，以及该用户的设备是否处于 `active`、是否进入 hbbs 的 allow/incoming_only 白名单、令牌是否在策略里。常见原因：

- **登录的不是超管**：新字段只有 `is_admin=true` 的账号能看到，普通角色看不到（这是设计如此）。用 `admin` 账号登录再看。
- **看错地方**：字段在「用户 → 点某个用户 → 编辑」弹窗里，用户列表页不显示。
- **清空有效期后反而密码错了**：编辑用户时密码框被浏览器/密码管理器自动填入内容，保存时会把密码一起改掉。已把密码框改成 `autocomplete="off"` 并加上常见密码管理器的忽略标记；**旧镜像需重新打包升级**。先用 `bash diagnose.sh <用户名>` 看最近登录记录，再到编辑框里手动重设一次密码。
- **客户端仍显示密码错误**：如果诊断里 `canConnect=true`、`is_active=true`、`valid_until=null`，但最近登录记录全是 `successful=false`，就是密码真的不对，重设一次即可。
- **登录记录成功但仍连不上**：账号登录已通过，问题在连接阶段。看诊断末尾的设备状态：`status=pending` 表示设备还没审批，需在「设备」页批准；`in_allow` / `in_incoming_only` 都为 `false` 表示 hbbs 不会放行该设备；如果都正常，则提示的可能是被控端 RustDesk 的**连接密码**（在 Windows 客户端「安全设置」里设的临时/永久密码），不是平台账号密码。
- **脚本中途退出**：老版 `deploy.sh` 的备份步骤会因拉不到 `alpine:3.20` 而中断，容器根本没换镜像。已修复，重新上传 `deploy.sh` 跑一遍。
- **镜像还是官方 1.23.2**：旧版 `deploy.sh` 放在 `~/cortendesk-trial/` 时会把旧 compose 备份后原样拷回自己（`cp .../docker-compose.yml .../docker-compose.yml`），镜像切不过去。现在脚本已内置 compose 内容，重新上传 `deploy.sh` 再跑一遍即可。
- **视图缓存**：确认源码新字段在、但缓存不在时，执行下面命令清缓存后重启：
  ```bash
  docker exec cortendesk php artisan optimize:clear
  cd ~/cortendesk-trial && docker-compose restart cortendesk
  ```

服务器日志确认迁移和定时命令：

```bash
docker logs --tail 80 cortendesk | grep -iE "migrat|ready|error"
docker exec cortendesk php artisan list | grep enforce-user-validity
```

## 回滚（如果需要）

```bash
cd ~/cortendesk-trial
# 脚本会打印本次的备份文件名，用那个时间戳
cp docker-compose.yml.bak-<时间戳> docker-compose.yml
docker-compose up -d --force-recreate
```

镜像本身不用删；回滚只是把 compose 指回官方镜像。数据卷里的新列对旧代码无害（Laravel 忽略多余字段）。

如果想连数据库也恢复到升级前：

```bash
# 停容器 → 清空卷 → 解包备份 → 重启
docker-compose stop cortendesk
docker run --rm -v cortendesk-trial_cortendesk-data:/data -v "$PWD":/backup alpine:3.20 \
  sh -c 'rm -rf /data/* && tar -xzf /backup/backup-before-upgrade-<时间戳>.tar.gz -C /data'
docker-compose start cortendesk
```

⚠️ 只有在确认升级彻底失败时才做这一步，会丢失升级期间产生的数据。

## 常见问题

- **构建时提示 `pull access denied` 或找不到基础镜像**：服务器本地还没有官方镜像，先手动拉一次：
  ```bash
  docker pull ghcr.io/marcpope/cortendesk:1.23.2
  ```
  国内慢就配镜像加速或用 `docker save/load` 从本机传。
- **`docker build` 卡在 COPY app/**：`pack.sh` 必须在项目根目录的父层执行（脚本已自动处理路径），不要在 `deploy/upgrade/` 里手动改路径。
- **升级后设备全部离线**：检查 `docker logs --tail 100 cortendesk`，大概率是迁移失败；按上面的回滚步骤退回，并把日志发我。
- **想改默认值 150**：改迁移文件 `database/migrations/2026_12_04_000010_add_entitlement_to_users_table.php` 里的 `default(150)`，重新打包升级。**已经建好的用户不会被改**，需要单独在控制台编辑。

## 关于代码提交

功能代码已提交为 `975fa09 feat: per-user device quota and connection validity window`，并推送到 `origin/dev/quota-validity`。本次部署脚本的修复也会一并提交；部署包本身从工作区打包，不依赖 Git。
