#!/usr/bin/env bash
# 在本机（Windows Git Bash）运行：把 OurDesk 品牌版的所有改动打包成上传服务器的 tar.gz。
# 与旧版的区别：这次连容器启动层（entrypoint/nginx/supervisord/php.ini）一起打包。
# 因为环境变量名从 CORTENDESK_* 改成了 OURDESK_*，基础镜像里的旧启动脚本不认识新变量，
# 只覆盖 app/ 会导致新代码读不到配置、nginx 模板变量不替换、容器起不来。
# 用法：bash pack.sh [输出路径]
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
OUT="${1:-$HERE/ourdesk-upgrade.tar.gz}"
# Git Bash 里传 E:/... 会被 tar 当成远程主机语法，统一转成 /e/... 形式。
if command -v cygpath >/dev/null 2>&1; then
  OUT="$(cygpath -u "$OUT")"
fi
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE" 2>/dev/null || true' EXIT

echo "[1/3] 复制改动目录到临时目录 ..."
mkdir -p "$STAGE/database" "$STAGE/resources" "$STAGE/public" "$STAGE/docker"
cp -a "$ROOT/app"                "$STAGE/app"
cp "$ROOT/artisan"               "$STAGE/artisan"
cp -a "$ROOT/config"             "$STAGE/config"
cp -a "$ROOT/database/migrations" "$STAGE/database/migrations"
cp -a "$ROOT/database/seeders"   "$STAGE/database/seeders"
cp -a "$ROOT/lang"               "$STAGE/lang"
cp -a "$ROOT/public/assets"      "$STAGE/public/assets"
cp -a "$ROOT/public/rdclient"    "$STAGE/public/rdclient"
cp -a "$ROOT/resources/views"    "$STAGE/resources/views"
cp -a "$ROOT/routes"             "$STAGE/routes"
cp "$ROOT/docker/entrypoint.sh"        "$STAGE/docker/entrypoint.sh"
cp "$ROOT/docker/nginx.conf.template"  "$STAGE/docker/nginx.conf.template"
cp "$ROOT/docker/supervisord.conf"     "$STAGE/docker/supervisord.conf"
cp "$ROOT/docker/rustdesk-server.conf" "$STAGE/docker/rustdesk-server.conf"
cp "$ROOT/docker/php.ini"              "$STAGE/docker/php.ini"
cp "$HERE/Dockerfile"                  "$STAGE/Dockerfile"

echo "[2/3] 打压缩包 ..."
tar -czf "$OUT" -C "$STAGE" .

echo "[3/3] 完成：$OUT"
echo "       大小：$(du -h "$OUT" | cut -f1)"
echo
echo "下一步：把 ourdesk-upgrade.tar.gz 和 deploy.sh 传到服务器，执行 bash deploy.sh。"
