#!/usr/bin/env bash
# 在服务器上部署自动发货中间层。用法：bash deploy.sh
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"

if [ ! -f "$HERE/config.php" ]; then
    cp "$HERE/config.example.php" "$HERE/config.php"
    echo "已生成 config.php，请先填写 api_key 和 admin_api.token，再重新运行本脚本。"
    exit 1
fi

if grep -q 'change-this-to-a-long-random-string\|cdk_replace_me' "$HERE/config.php"; then
    echo "config.php 里的 api_key 或 admin_api.token 还是占位符，请先改掉再运行。"
    exit 1
fi

mkdir -p "$HERE/data"

echo "[1/3] 构建镜像 ..."
docker build -t cortendesk-billing:latest "$HERE"

echo "[2/3] 启动容器 ..."
(cd "$HERE" && (docker compose up -d --force-recreate 2>/dev/null || docker-compose up -d --force-recreate))

echo "[3/3] 健康检查 ..."
for i in 1 2 3 4 5; do
    if curl -fsS http://127.0.0.1:8090/health >/dev/null 2>&1; then
        echo "OK: http://127.0.0.1:8090/health"
        echo "回调地址: http://<服务器IP>:8090/fulfill"
        exit 0
    fi
    sleep 2
done

echo "健康检查未通过，查看日志：docker logs --tail 50 cortendesk-billing"
exit 1
