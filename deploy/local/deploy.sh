#!/usr/bin/env bash
set -euo pipefail

# 默认用当前检测到的局域网 IP；换网络后请显式传入新 IP
IP="${1:-192.168.128.87}"
RAW="${IP}"
IP="${RAW%%:*}"
if [ "$RAW" != "$IP" ]; then
  echo "[warn] 参数里带了端口，已忽略；脚本会自己加 :8080。" >&2
fi

ADMIN_USER="${CORTENDESK_ADMIN_USER:-admin}"
ADMIN_PASSWORD="${CORTENDESK_ADMIN_PASSWORD:-change-me-please}"

cat > .env <<EOF
APP_URL=http://${IP}:8080
CORTENDESK_ADMIN_USER=${ADMIN_USER}
CORTENDESK_ADMIN_PASSWORD=${ADMIN_PASSWORD}
EOF

if [ "$ADMIN_PASSWORD" = "change-me-please" ]; then
  echo "[warn] 正在使用默认管理员密码，请设置 CORTENDESK_ADMIN_PASSWORD。" >&2
fi

if command -v docker-compose >/dev/null 2>&1 && ! docker compose version >/dev/null 2>&1; then
  COMPOSE="docker-compose"
elif docker compose version >/dev/null 2>&1; then
  COMPOSE="docker compose"
else
  echo "[error] 找不到 Docker Compose。" >&2
  exit 1
fi

$COMPOSE pull
$COMPOSE up -d
$COMPOSE ps

echo
echo "局域网 IP:   ${IP}"
echo "控制台:      http://${IP}:8080"
echo "ID 服务器:   ${IP}:21116"
echo "中继服务器:  ${IP}:21117"
echo "API 服务器:  http://${IP}:8080"
echo
echo "客户端 Key:"
echo "  docker exec cortendesk cat /data/rustdesk/id_ed25519.pub"
