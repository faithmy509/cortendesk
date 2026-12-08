#!/usr/bin/env bash
# 在服务器上把 OurDesk 从 SQLite 迁到 MySQL（mysql:8.4 容器）。
# 需要停机几分钟：现有登录会话会失效，买家需重新登录一次。
#
# 用法：把本脚本、sqlite-to-mysql-dump.py、deploy.sh、ourdesk-upgrade.tar.gz
#       一起放到服务器部署目录（~/cortendesk-trial）的上传目录，然后：
#       bash migrate-to-mysql.sh
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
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

command -v docker >/dev/null 2>&1 || { echo "[error] 找不到 docker" >&2; exit 1; }
command -v python3 >/dev/null 2>&1 || { echo "[error] 需要 python3（导出 SQLite 数据用）" >&2; exit 1; }
[ -f "$HERE/sqlite-to-mysql-dump.py" ] || { echo "[error] 缺少 sqlite-to-mysql-dump.py" >&2; exit 1; }
[ -f "$TRIAL/.env" ] || { echo "[error] 找不到 $TRIAL/.env" >&2; exit 1; }
[ -d "$TRIAL" ] || { echo "[error] 找不到部署目录" >&2; exit 1; }

if command -v docker-compose >/dev/null 2>&1; then
  COMPOSE="docker-compose"
elif docker compose version >/dev/null 2>&1; then
  COMPOSE="docker compose"
else
  echo "[error] 找不到 Docker Compose" >&2; exit 1
fi

docker inspect ourdesk >/dev/null 2>&1 || { echo "[error] 没找到运行中的 ourdesk 容器" >&2; exit 1; }
if grep -q '^DB_CONNECTION=mysql' "$TRIAL/.env"; then
  echo "[error] .env 已经是 mysql 模式，无需重复迁移" >&2
  exit 1
fi

echo
echo "即将从 SQLite 迁移到 MySQL："
echo "  - 停服约 5 分钟，所有登录会话失效"
echo "  - 会备份 .env、compose 和 SQLite 数据库"
echo
read -r -p "确认继续请输入 yes: " ans
[ "$ans" = "yes" ] || exit 1

cd "$TRIAL"
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DIR="$TRIAL/backups/sqlite-to-mysql-$STAMP"
mkdir -p "$BACKUP_DIR"
cp .env "$BACKUP_DIR/.env.bak"
cp docker-compose.yml "$BACKUP_DIR/docker-compose.yml.bak"
echo "[info] 备份目录：$BACKUP_DIR"

# HTTPS 配好后 8080 只绑本机，升级/迁移都不能把它重新暴露到公网。
# 不能只看当前 compose：旧脚本可能已把它改回 0.0.0.0，此时若宿主机有 HTTPS
# 反代配置，仍要主动收紧回来。可用 OURDESK_HTTP_BIND 显式覆盖。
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
elif grep -Eq '127\.0\.0\.1:8080:8080' docker-compose.yml; then
  HTTP_BIND="127.0.0.1:8080:8080"
elif ourdesk_reverse_proxy_present; then
  HTTP_BIND="127.0.0.1:8080:8080"
fi

echo "[1/7] 停止 ourdesk（让 SQLite 完成 checkpoint）..."
$COMPOSE stop ourdesk >/dev/null 2>&1 || true

echo "[2/7] 备份 SQLite 数据库..."
docker cp ourdesk:/data/cortendesk.sqlite "$BACKUP_DIR/cortendesk.sqlite"
[ -s "$BACKUP_DIR/cortendesk.sqlite" ] || { echo "[error] SQLite 备份为空" >&2; exit 1; }
ls -lh "$BACKUP_DIR/cortendesk.sqlite"

echo "[3/7] 导出数据为 MySQL SQL..."
python3 "$HERE/sqlite-to-mysql-dump.py" "$BACKUP_DIR/cortendesk.sqlite" "$BACKUP_DIR/seed.sql"
[ -s "$BACKUP_DIR/seed.sql" ] || { echo "[error] 导出文件为空" >&2; exit 1; }
ls -lh "$BACKUP_DIR/seed.sql"

echo "[4/7] 更新 .env 的数据库连接..."
DB_PASSWORD="$(openssl rand -hex 16 2>/dev/null || head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
sed -i '/^DB_CONNECTION=/d; /^DB_HOST=/d; /^DB_PORT=/d; /^DB_DATABASE=/d; /^DB_USERNAME=/d; /^DB_PASSWORD=/d' .env
{
  echo ''
  echo '# MySQL（由 SQLite 迁移而来）'
  echo 'DB_CONNECTION=mysql'
  echo 'DB_HOST=db'
  echo 'DB_PORT=3306'
  echo 'DB_DATABASE=cortendesk'
  echo 'DB_USERNAME=cortendesk'
  echo "DB_PASSWORD=$DB_PASSWORD"
} >> .env
echo "       新密码已写入 .env（不回显，请妥善保管备份）"

echo "[5/7] 生成 MySQL 版 compose 并启动数据库..."
cat > "$TRIAL/docker-compose.yml.new" <<YAML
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
      DB_CONNECTION: mysql
      DB_HOST: db
      DB_PORT: "3306"
      DB_DATABASE: \${DB_DATABASE:-cortendesk}
      DB_USERNAME: \${DB_USERNAME:-cortendesk}
      DB_PASSWORD: \${DB_PASSWORD:?set DB_PASSWORD in .env}
    volumes:
      - cortendesk-data:/data
    ulimits:
      nofile:
        soft: 65536
        hard: 65536
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy

  db:
    image: mysql:8.4
    command: --binlog-expire-logs-seconds=259200
    environment:
      MYSQL_DATABASE: \${DB_DATABASE:-cortendesk}
      MYSQL_USER: \${DB_USERNAME:-cortendesk}
      MYSQL_PASSWORD: \${DB_PASSWORD:?set DB_PASSWORD in .env}
      MYSQL_RANDOM_ROOT_PASSWORD: "1"
    volumes:
      - cortendesk-db:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "127.0.0.1", "-u\${DB_USERNAME:-cortendesk}", "-p\${DB_PASSWORD:?set DB_PASSWORD in .env}"]
      interval: 5s
      timeout: 3s
      retries: 30
    restart: unless-stopped

volumes:
  cortendesk-data:
  cortendesk-db:
YAML
mv "$TRIAL/docker-compose.yml.new" "$TRIAL/docker-compose.yml"
$COMPOSE up -d --force-recreate --remove-orphans

# 等 entrypoint 在空 MySQL 里跑完 migrate 建表。
echo "[6/7] 导入数据..."
for i in $(seq 1 45); do
  if docker exec ourdesk php artisan tinker --execute='echo \Illuminate\Support\Facades\Schema::hasTable("users") ? "SCHEMA_OK" : "WAIT";' 2>/dev/null | grep -q SCHEMA_OK; then
    break
  fi
  sleep 2
done
$COMPOSE stop ourdesk >/dev/null 2>&1 || true
$COMPOSE exec -T -e MYSQL_PWD="$DB_PASSWORD" db mysql -ucortendesk cortendesk < "$BACKUP_DIR/seed.sql"
$COMPOSE start ourdesk

echo "[7/7] 验证..."
for i in $(seq 1 30); do
  if curl -fsS http://127.0.0.1:8080/health/live >/dev/null 2>&1; then break; fi
  sleep 2
done
if ! curl -fsS http://127.0.0.1:8080/health/live >/dev/null 2>&1; then
  docker logs --tail 80 ourdesk
  echo "[error] 健康检查失败，见上方日志" >&2
  exit 1
fi
COUNT="$(docker exec ourdesk php artisan tinker --execute='echo \App\Models\User::count();' 2>/dev/null | tail -1)"
echo "       健康检查 OK，用户数：$COUNT"

echo
echo "迁移完成。数据库现在跑在 mysql:8.4 容器里（卷 cortendesk-db）。"
echo "回滚方法："
echo "  cd $TRIAL"
echo "  cp '$BACKUP_DIR/.env.bak' .env"
echo "  cp '$BACKUP_DIR/docker-compose.yml.bak' docker-compose.yml"
echo "  $COMPOSE down && $COMPOSE up -d"
echo "  注意：回滚会回到迁移前的 SQLite 数据，MySQL 里之后的改动不会带回去。"
