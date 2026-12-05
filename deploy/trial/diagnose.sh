#!/usr/bin/env bash
set -uo pipefail

if command -v docker-compose >/dev/null 2>&1 && ! docker compose version >/dev/null 2>&1; then
  COMPOSE="docker-compose"
elif docker compose version >/dev/null 2>&1; then
  COMPOSE="docker compose"
else
  COMPOSE="docker compose"
fi

echo "=== 1. 服务器公网 IP（以云服务控制台为准）==="
curl -fsS --max-time 5 https://ifconfig.me 2>/dev/null && echo || echo "(ifconfig.me 不可用)"

echo
echo "=== 2. .env 里的 APP_URL ==="
grep '^APP_URL=' .env 2>/dev/null || echo "(没有 .env)"

echo
echo "=== 3. 容器状态 ==="
docker ps -a --format 'table {{.Names}}\t{{.Status}}\t{{.Ports}}' 2>&1

echo
echo "=== 4. Compose 状态 ==="
$COMPOSE ps 2>&1

echo
echo "=== 5. 端口监听 ==="
sudo ss -tulpn 2>/dev/null | grep -E ':(8080|21115|21116|21117) ' || echo "(没有发现监听)"

echo
echo "=== 6. 容器内本机探测 ==="
curl -sS -m 3 -o /dev/null -w 'live:  %{http_code}\n' http://127.0.0.1:8080/health/live 2>&1 || true
curl -sS -m 3 -o /dev/null -w 'ready: %{http_code}\n' http://127.0.0.1:8080/health/ready 2>&1 || true

echo
echo "=== 7. 最近日志 ==="
docker logs --tail 50 cortendesk 2>&1 || true
