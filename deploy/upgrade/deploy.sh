#!/usr/bin/env bash
# 在服务器上运行：备份数据 → 迁移 .env 变量名 → 构建 OurDesk 品牌镜像 → 切换 compose → 验证。
# 用法：bash deploy.sh
#   - 需先把 pack.sh 打出的 ourdesk-upgrade.tar.gz 放到本脚本同目录
#   - 需在原有部署目录里执行（复用现有 .env 和同一个数据卷）
#   - 目录名不用改：默认自动识别 ~/cortendesk-trial 或 ~/ourdesk-trial，
#     也可用 TRIAL_DIR=/实际路径 显式指定。切勿新建空目录，见下方说明。
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
# 关键：沿用原来的部署目录，不要为了品牌去新建一个空目录。
# Docker Compose 的 volume 全名 = <项目名>_cortendesk-data，而项目名默认取自
# 部署目录名。新建 ourdesk-trial 会生成 ourdesk-trial_cortendesk-data 这个空卷，
# 容器挂到空库上——看起来像"数据丢了"，其实旧数据还在 cortendesk-trial_cortendesk-data。
if [ -n "${TRIAL_DIR:-}" ]; then
  TRIAL="$TRIAL_DIR"
elif [ -d "$HOME/cortendesk-trial" ]; then
  TRIAL="$HOME/cortendesk-trial"
elif [ -d "$HOME/ourdesk-trial" ]; then
  TRIAL="$HOME/ourdesk-trial"
else
  TRIAL="$HOME/cortendesk-trial"
fi
echo "[info] 部署目录：$TRIAL"
IMAGE="ourdesk:brand"
TAR="$HERE/ourdesk-upgrade.tar.gz"
BUILD_DIR="$HERE/build-context"
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_FILE="$HERE/backup-before-upgrade-$STAMP.tar.gz"
ENV_BACKUP="$HERE/.env.before-brand-$STAMP"

command -v docker >/dev/null 2>&1 || { echo "[error] 找不到 docker" >&2; exit 1; }
[ -f "$TAR" ] || { echo "[error] 找不到 $TAR，请先把 pack.sh 打出的包传上来" >&2; exit 1; }
[ -d "$TRIAL" ] || { echo "[error] 找不到 $TRIAL，请在原有部署目录里升级" >&2; exit 1; }

if command -v docker-compose >/dev/null 2>&1; then
  COMPOSE="docker-compose"
elif docker compose version >/dev/null 2>&1; then
  COMPOSE="docker compose"
else
  echo "[error] 找不到 Docker Compose" >&2; exit 1
fi

# --- 1. 备份数据卷（最关键的一步）---------------------------------------------
echo "[1/7] 备份现有数据卷 ..."
# 旧部署的容器可能叫 cortendesk（官方 compose），也可能叫 ourdesk（上一版升级），
# 两个名字都试，别因为名字对不上就跳过备份。
SOURCE_CONTAINER=""
for c in ourdesk cortendesk; do
  if docker inspect "$c" >/dev/null 2>&1; then SOURCE_CONTAINER="$c"; break; fi
done
VOLUME=""
if [ -n "$SOURCE_CONTAINER" ]; then
  VOLUME="$(docker inspect "$SOURCE_CONTAINER" --format '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' 2>/dev/null || true)"
fi
if [ -n "$VOLUME" ] && [ "$VOLUME" != "<no value>" ]; then
  echo "       现有容器：$SOURCE_CONTAINER，数据卷：$VOLUME"
  # 用容器自带的 tar，不依赖 alpine 镜像（国内服务器可能拉不到导致脚本中断）。
  docker exec "$SOURCE_CONTAINER" tar -czf /tmp/ourdesk-backup.tar.gz -C /data .
  docker cp "$SOURCE_CONTAINER:/tmp/ourdesk-backup.tar.gz" "$BACKUP_FILE"
  docker exec "$SOURCE_CONTAINER" rm -f /tmp/ourdesk-backup.tar.gz
  echo "       备份完成：$BACKUP_FILE"
else
  echo "[warn] 无法自动识别数据卷，跳过备份。请手动执行："
  echo "       docker run --rm -v <卷名>:/data -v \$PWD:/backup alpine tar -czf /backup/bak.tar.gz -C /data ."
  echo "       输入 yes 确认继续，其它输入退出："
  read -r ans
  [ "$ans" = "yes" ] || exit 1
fi

# --- 2. 迁移 .env：CORTENDESK_* → OURDESK_* -----------------------------------
# 新代码全部读 OURDESK_*，旧 .env 里的管理员账号密码、嵌入服务器开关等要改名。
# 只改变量名前缀（行首），不动 DB_DATABASE=/data/cortendesk.sqlite 这类持久化值。
echo "[2/7] 迁移 .env 变量名 ..."
if [ -f "$TRIAL/.env" ]; then
  cp "$TRIAL/.env" "$ENV_BACKUP"
  sed -i 's/^CORTENDESK_/OURDESK_/' "$TRIAL/.env"
  # APP_NAME 也换成新品牌（若原来显式写了 CortenDesk）。
  if grep -q '^APP_NAME=' "$TRIAL/.env"; then
    sed -i 's/^APP_NAME=.*/APP_NAME=OurDesk/' "$TRIAL/.env"
  else
    printf '\nAPP_NAME=OurDesk\n' >> "$TRIAL/.env"
  fi
  echo "       旧 .env 备份：$ENV_BACKUP"
  grep -E '^(APP_NAME|OURDESK_ADMIN_USER|OURDESK_ADMIN_PASSWORD)=' "$TRIAL/.env" \
    | sed -E 's/^(OURDESK_ADMIN_PASSWORD=).*/\1***hidden***/'
else
  echo "[warn] 没有找到 $TRIAL/.env，将使用 compose 里的默认值"
fi

# --- 3. 解压构建上下文 ---------------------------------------------------------
echo "[3/7] 解压构建上下文 ..."
rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR"
tar -xzf "$TAR" -C "$BUILD_DIR"

# --- 4. 构建自定义镜像 ---------------------------------------------------------
echo "[4/7] 构建 $IMAGE（基于本地已有的 1.23.2 官方镜像，约 1 分钟）..."
docker build -t "$IMAGE" "$BUILD_DIR"

# --- 5. 切换 compose -----------------------------------------------------------
echo "[5/7] 切换到 OurDesk 品牌镜像 ..."
# HTTPS 脚本会把 8080 收紧为 127.0.0.1:8080:8080（公网只留 443）。升级时必须
# 沿用这个绑定，否则后台又被暴露到公网。不能只看当前 compose：旧版本可能已经
# 把它改回 0.0.0.0，此时若宿主机存在 HTTPS 反代配置，仍要主动收紧回来。
ourdesk_reverse_proxy_present() {
  local f
  for f in /etc/nginx/conf.d/ourdesk-https.conf \
           /etc/nginx/sites-enabled/ourdesk-https.conf \
           /www/server/panel/vhost/nginx/ourdesk-https.conf; do
    if [ -r "$f" ] || sudo -n test -f "$f" 2>/dev/null; then
      return 0
    fi
  done
  return 1
}

HTTP_BIND="8080:8080"
if [ -n "${OURDESK_HTTP_BIND:-}" ]; then
  HTTP_BIND="$OURDESK_HTTP_BIND"
  echo "       按 OURDESK_HTTP_BIND 覆盖：$HTTP_BIND"
elif grep -Eq '127\.0\.0\.1:8080:8080' "$TRIAL/docker-compose.yml" 2>/dev/null; then
  HTTP_BIND="127.0.0.1:8080:8080"
  echo "       保留 8080 的本机绑定（HTTPS 反代仍走 127.0.0.1）"
elif ourdesk_reverse_proxy_present; then
  HTTP_BIND="127.0.0.1:8080:8080"
  echo "       检测到 HTTPS 反代配置，收紧 8080 为本机绑定"
fi

# 数据库模式由 .env 决定：sqlite（默认，单容器）或 mysql（追加 mysql:8.4 服务）。
# 这样以后再跑 deploy.sh 不会把已经迁好的 MySQL 配置覆盖掉。
DB_MODE="$(grep -E '^DB_CONNECTION=' "$TRIAL/.env" 2>/dev/null | tail -1 | cut -d= -f2 | tr -d '\r[:space:]')"
DB_MODE="${DB_MODE:-sqlite}"
echo "       数据库模式：$DB_MODE"

DB_ENV=""
DB_DEPENDS=""
DB_SERVICE=""
DB_VOLUME=""
if [ "$DB_MODE" = "mysql" ]; then
  DB_ENV='      DB_CONNECTION: mysql
      DB_HOST: db
      DB_PORT: "3306"
      DB_DATABASE: ${DB_DATABASE:-cortendesk}
      DB_USERNAME: ${DB_USERNAME:-cortendesk}
      DB_PASSWORD: ${DB_PASSWORD:?set DB_PASSWORD in .env}'
  DB_DEPENDS='    depends_on:
      db:
        condition: service_healthy'
  DB_SERVICE='
  db:
    image: mysql:8.4
    # 单机不需要 30 天 binlog，默认会占满小磁盘并卡住所有写入。
    command: --binlog-expire-logs-seconds=259200
    environment:
      MYSQL_DATABASE: ${DB_DATABASE:-cortendesk}
      MYSQL_USER: ${DB_USERNAME:-cortendesk}
      MYSQL_PASSWORD: ${DB_PASSWORD:?set DB_PASSWORD in .env}
      MYSQL_RANDOM_ROOT_PASSWORD: "1"
    volumes:
      - cortendesk-db:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "127.0.0.1", "-u${DB_USERNAME:-cortendesk}", "-p${DB_PASSWORD:?set DB_PASSWORD in .env}"]
      interval: 5s
      timeout: 3s
      retries: 30
    restart: unless-stopped'
  DB_VOLUME='
  cortendesk-db:'
fi

NEW_COMPOSE="$(mktemp "$TRIAL/.docker-compose.ourdesk.XXXXXX")"
cleanup() { rm -f "$NEW_COMPOSE"; }
trap cleanup EXIT
cat > "$NEW_COMPOSE" <<YAML
services:
  ourdesk:
    image: ourdesk:brand
    container_name: ourdesk
    ports:
      - "$HTTP_BIND"
      - "21115:21115"
      - "21116:21116"
      - "21116:21116/udp"
      - "21117:21117"
    environment:
      APP_URL: \${APP_URL:?set APP_URL in .env}
      OURDESK_ADMIN_USER: \${OURDESK_ADMIN_USER:-admin}
      OURDESK_ADMIN_PASSWORD: \${OURDESK_ADMIN_PASSWORD:?set a strong password in .env}
      OURDESK_UPDATE_CHECK: "false"
$DB_ENV
    volumes:
      - cortendesk-data:/data
    ulimits:
      nofile:
        soft: 65536
        hard: 65536
    restart: unless-stopped
$DB_DEPENDS
$DB_SERVICE
volumes:
  cortendesk-data:$DB_VOLUME
YAML
cp "$TRIAL/docker-compose.yml" "$TRIAL/docker-compose.yml.bak-$STAMP"
mv "$NEW_COMPOSE" "$TRIAL/docker-compose.yml"
trap - EXIT

# --- 6. 重建容器 ---------------------------------------------------------------
echo "[6/7] 重建容器（entrypoint 会自动迁移并清缓存）..."
cd "$TRIAL"
# 官方 compose 的服务名/容器名是 cortendesk，新 compose 换成 ourdesk。旧容器会变成
# "orphan" 继续占着 8080 / 21115-21117，导致新容器 Bind for 0.0.0.0:8080 failed。
# 数据在具名卷 cortendesk-data 里（两个 compose 同目录、同项目名，卷名一致），
# 删掉旧容器不会丢数据，备份已在第 1 步完成。
if docker inspect cortendesk >/dev/null 2>&1; then
  echo "       发现旧容器 cortendesk（占用端口），停止并移除；数据卷 cortendesk-data 保留"
  docker stop cortendesk >/dev/null 2>&1 || true
  docker rm cortendesk >/dev/null 2>&1 || true
fi
$COMPOSE up -d --force-recreate --remove-orphans
$COMPOSE ps

# --- 7. 验证 -------------------------------------------------------------------
echo "[7/7] 验证 ..."
for i in $(seq 1 30); do
  if curl -fsS http://127.0.0.1:8080/health/live >/dev/null 2>&1; then break; fi
  sleep 2
done
curl -fsS http://127.0.0.1:8080/health/live >/dev/null && echo "       live: OK" || { echo "       live: FAILED"; docker logs --tail 80 ourdesk; exit 1; }
curl -fsS http://127.0.0.1:8080/health/ready >/dev/null && echo "       ready: OK" || echo "       ready: FAILED（检查 ID 服务器/中继）"

# 品牌与新配置键验证
if docker exec ourdesk sh -c 'test -f /app/config/ourdesk.php && grep -q "OurDesk" /app/config/app.php' 2>/dev/null; then
  echo "       品牌配置: OK"
else
  echo "       品牌配置: 检查失败（可能仍是旧镜像）"
fi
if docker exec ourdesk sh -c 'test -f /app/public/assets/css/ourdesk.css && test ! -f /app/public/assets/css/cortendesk.css' 2>/dev/null; then
  echo "       静态资源: OK（ourdesk.css 已就位，旧文件已清）"
else
  echo "       静态资源: 检查失败"
fi
if docker exec ourdesk sh -c '! grep -rq "sponsor_cortendesk\|cortendesk.com/sponsor" /app/resources/views /app/lang' 2>/dev/null; then
  echo "       赞助入口: 已移除"
else
  echo "       赞助入口: 仍存在"
fi

# 迁移验证：users 表 device_limit 列来自上一版，仍应在
if docker exec ourdesk php artisan tinker --execute='echo \Illuminate\Support\Facades\Schema::hasColumn("users","device_limit") ? "SCHEMA_OK" : "SCHEMA_MISSING";' 2>/dev/null | grep -q SCHEMA_OK; then
  echo "       配额迁移: OK"
else
  echo "       配额迁移: 需手动确认 → docker exec ourdesk php artisan migrate --force"
fi

echo
echo "升级完成。控制台：http://<服务器IP>:8080"
echo "回滚方法："
echo "  cd $TRIAL"
echo "  cp docker-compose.yml.bak-$STAMP docker-compose.yml"
echo "  cp $ENV_BACKUP .env"
echo "  $COMPOSE up -d --force-recreate"
echo "  数据备份：$BACKUP_FILE"
