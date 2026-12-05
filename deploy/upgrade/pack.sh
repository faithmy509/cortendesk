#!/usr/bin/env bash
# 在本机（Windows Git Bash）运行：把本次改动打包成上传服务器的 tar.gz。
# 用法：bash pack.sh [输出路径]
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
OUT="${1:-$HERE/cortendesk-upgrade.tar.gz}"
# Git Bash 里传 E:/... 会被 tar 当成远程主机语法，统一转成 /e/... 形式。
if command -v cygpath >/dev/null 2>&1; then
  OUT="$(cygpath -u "$OUT")"
fi
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

echo "[1/3] 复制改动目录到临时目录 ..."
mkdir -p "$STAGE/database" "$STAGE/resources"
cp -a "$ROOT/app"                "$STAGE/app"
cp -a "$ROOT/lang"               "$STAGE/lang"
cp -a "$ROOT/resources/views"    "$STAGE/resources/views"
cp -a "$ROOT/routes"             "$STAGE/routes"
cp -a "$ROOT/database/migrations" "$STAGE/database/migrations"
cp "$HERE/Dockerfile"            "$STAGE/Dockerfile"

# 构建上下文是干净的临时目录（只含上面这几个目录），无需 .dockerignore。

echo "[2/3] 打压缩包 ..."
tar -czf "$OUT" -C "$STAGE" .

echo "[3/3] 完成：$OUT"
echo "       大小：$(du -h "$OUT" | cut -f1)"
echo
echo "下一步：把这个包传到服务器，然后执行服务器上的 deploy.sh。"
