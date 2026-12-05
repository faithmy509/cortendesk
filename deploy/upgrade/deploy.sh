#!/usr/bin/env bash
# 在服务器上运行：构建自定义镜像 → 备份数据 → 切换 compose → 验证。
# 用法：bash deploy.sh
#   - 需先把 pack.sh 打出的 cortendesk-upgrade.tar.gz 放到本脚本同目录
#   - 需在 ~/cortendesk-trial/ 目录里执行（复用现有 .env 和同一个数据卷）
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
TRIAL="${TRIAL_DIR:-$HOME/cortendesk-trial}"
IMAGE="cortendesk:quota-validity"
TAR="$HERE/cortendesk-upgrade.tar.gz"
BUILD_DIR="$HERE/build-context"
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_FILE="$HERE/backup-before-upgrade-$STAMP.tar.gz"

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
echo "[1/6] 备份现有数据卷 ..."
VOLUME="$(docker inspect cortendesk --format '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' 2>/dev/null || true)"
if [ -n "$VOLUME" ] && [ "$VOLUME" != "<no value>" ]; then
  echo "       数据卷：$VOLUME"
  # 用容器自带的 tar，不依赖 alpine 镜像（国内服务器可能拉不到导致脚本中断）。
  docker exec cortendesk tar -czf /tmp/cortendesk-backup.tar.gz -C /data .
  docker cp "cortendesk:/tmp/cortendesk-backup.tar.gz" "$BACKUP_FILE"
  docker exec cortendesk rm -f /tmp/cortendesk-backup.tar.gz
  echo "       备份完成：$BACKUP_FILE"
else
  echo "[warn] 无法自动识别数据卷，跳过备份。请手动执行："
  echo "       docker run --rm -v <卷名>:/data -v \$PWD:/backup alpine tar -czf /backup/bak.tar.gz -C /data ."
  echo "       输入 yes 确认继续，其它输入退出："
  read -r ans
  [ "$ans" = "yes" ] || exit 1
fi

# --- 2. 解压构建上下文 ---------------------------------------------------------
echo "[2/6] 解压构建上下文 ..."
rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR"
tar -xzf "$TAR" -C "$BUILD_DIR"

# --- 3. 构建自定义镜像 ---------------------------------------------------------
echo "[3/6] 构建 $IMAGE（基于本地已有的 1.23.2 镜像，约 30 秒）..."
docker build -t "$IMAGE" "$BUILD_DIR"

# --- 4. 切换 compose -----------------------------------------------------------
# 不要从 "$HERE/docker-compose.yml" 复制：当脚本本身就放在 $TRIAL 目录里时，
# 这会变成「备份后把旧文件原样拷回自己」，镜像永远不会切换。
# 这里直接写入已知的、与 trial 版本一致但 image 指向新镜像的 compose。
echo "[4/6] 切换到自定义镜像 ..."
NEW_COMPOSE="$(mktemp "$TRIAL/.docker-compose.quota-validity.XXXXXX")"
cleanup() { rm -f "$NEW_COMPOSE"; }
trap cleanup EXIT
cat > "$NEW_COMPOSE" <<'YAML'
services:
  cortendesk:
    image: cortendesk:quota-validity
    container_name: cortendesk
    ports:
      - "8080:8080"
      - "21115:21115"
      - "21116:21116"
      - "21116:21116/udp"
      - "21117:21117"
    environment:
      APP_URL: ${APP_URL:?set APP_URL in .env}
      CORTENDESK_ADMIN_USER: ${CORTENDESK_ADMIN_USER:-admin}
      CORTENDESK_ADMIN_PASSWORD: ${CORTENDESK_ADMIN_PASSWORD:?set a strong password in .env}
      CORTENDESK_UPDATE_CHECK: "false"
    volumes:
      - cortendesk-data:/data
    ulimits:
      nofile:
        soft: 65536
        hard: 65536
    restart: unless-stopped

volumes:
  cortendesk-data:
YAML
cp "$TRIAL/docker-compose.yml" "$TRIAL/docker-compose.yml.bak-$STAMP"
mv "$NEW_COMPOSE" "$TRIAL/docker-compose.yml"
trap - EXIT

# --- 5. 重启容器（entrypoint 会自动执行新迁移）---------------------------------
echo "[5/6] 重建容器 ..."
cd "$TRIAL"
$COMPOSE up -d --force-recreate
$COMPOSE ps

# --- 6. 验证 -------------------------------------------------------------------
echo "[6/6] 验证 ..."
for i in $(seq 1 30); do
  if curl -fsS http://127.0.0.1:8080/health/live >/dev/null 2>&1; then break; fi
  sleep 2
done
curl -fsS http://127.0.0.1:8080/health/live >/dev/null && echo "       live: OK" || { echo "       live: FAILED"; docker logs --tail 50 cortendesk; exit 1; }
curl -fsS http://127.0.0.1:8080/health/ready >/dev/null && echo "       ready: OK" || echo "       ready: FAILED（检查 ID 服务器/中继）"

# 迁移验证：users 表应出现 device_limit 列
if docker exec cortendesk php artisan tinker --execute='echo \Illuminate\Support\Facades\Schema::hasColumn("users","device_limit") ? "SCHEMA_OK" : "SCHEMA_MISSING";' 2>/dev/null | grep -q SCHEMA_OK; then
  echo "       迁移: OK（device_limit 列已存在）"
else
  echo "       迁移: 需手动确认 → docker exec cortendesk php artisan migrate --force"
fi

echo
echo "升级完成。回滚方法："
echo "  cd $TRIAL && cp docker-compose.yml.bak-$STAMP docker-compose.yml && $COMPOSE up -d --force-recreate"
echo "  备份文件：$BACKUP_FILE"
