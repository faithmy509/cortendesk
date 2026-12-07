#!/usr/bin/env bash
# OurDesk 域名 + HTTPS 一键配置（在服务器上执行）
#
# 用法：
#   bash setup-https.sh rd.example.com        # 配置 HTTPS
#   bash setup-https.sh --rollback            # 回滚到配置前
#
# 可选环境变量：
#   TRIAL_DIR=/实际部署目录                    # 默认自动探测 ~/cortendesk-trial
#   HTTPS_PORT=8080                            # 容器内控制台 HTTP 端口，默认 8080
#   CADDY_EMAIL=you@example.com                # 可选的 Let's Encrypt 通知邮箱
#
# 做的事：
#   1. 检查域名解析、80/443 端口、部署目录
#   2. 安装 Caddy，写反代配置（含 WebSocket 透传），自动申请证书
#   3. 备份并修改 .env 的 APP_URL 为 https://域名
#   4. 重建容器，让 entrypoint 按新 APP_URL 推导 ID/中继服务器域名
#   5. 等待健康检查通过，打印客户端填写方式和回滚命令
#
# 注意：
#   - 域名必须已备案并有 A 记录指向本机；80/443 需在云安全组放行
#   - API 服务器（控制台）走 HTTPS；ID/中继服务器仍是 RustDesk 原生协议
#   - 想让原生客户端也只走 443，在客户端打开「使用 WebSocket」

set -euo pipefail

if [ "$(id -u)" -eq 0 ]; then SUDO=""; else SUDO="sudo"; fi

log()  { echo "[info] $*"; }
warn() { echo "[warn] $*"; }
die()  { echo "[error] $*" >&2; exit 1; }

# HTTPS 接管公网访问后，把 8080 端口绑定收紧到本机（Caddy 反代仍走 127.0.0.1:8080）。
tighten_8080() {
    local f="$TRIAL/docker-compose.yml"
    [ -f "$f" ] || { warn "找不到 $f，跳过 8080 收紧"; return; }
    if grep -qE '^[[:space:]]*-[[:space:]]*"127\.0\.0\.1:8080:8080"' "$f"; then
        log "8080 已绑定本机，无需改动"
        return
    fi
    if grep -qE '^[[:space:]]*-[[:space:]]*"8080:8080"' "$f"; then
        cp -a "$f" "$f.before-localhost-${STAMP}"
        sed -i -E 's|^([[:space:]]*-[[:space:]]*)"8080:8080"|\1"127.0.0.1:8080:8080"|' "$f"
        log "8080 已收紧为本机绑定（备份：$f.before-localhost-${STAMP}）"
        log "记得在云安全组关闭 8080 入站规则"
    else
        warn "未在 compose 里找到标准的 8080:8080 映射，请手动检查 $f"
    fi
}

# --- 部署目录探测（与 deploy.sh 一致，避免挂到新空卷） ------------------------
if [ -n "${TRIAL_DIR:-}" ]; then
    TRIAL="$TRIAL_DIR"
elif [ -d "$HOME/cortendesk-trial" ]; then
    TRIAL="$HOME/cortendesk-trial"
elif [ -d "$HOME/ourdesk-trial" ]; then
    TRIAL="$HOME/ourdesk-trial"
else
    die "找不到部署目录。用 TRIAL_DIR=/实际路径 指定。"
fi
[ -f "$TRIAL/.env" ] || die "$TRIAL/.env 不存在"
[ -f "$TRIAL/docker-compose.yml" ] || die "$TRIAL/docker-compose.yml 不存在"
log "部署目录：$TRIAL"

if command -v docker-compose >/dev/null 2>&1; then
    COMPOSE="docker-compose"
elif docker compose version >/dev/null 2>&1; then
    COMPOSE="docker compose"
else
    die "既没有 docker-compose 也没有 docker compose"
fi

APP_PORT="${HTTPS_PORT:-8080}"
CADDY_FILE="/etc/caddy/Caddyfile"
STAMP="$(date +%Y%m%d-%H%M%S)"

# --- 回滚 -------------------------------------------------------------------
if [ "${1:-}" = "--rollback" ]; then
    ENV_BAK="$(ls -1t "$TRIAL"/.env.before-https-* 2>/dev/null | head -1 || true)"
    [ -n "$ENV_BAK" ] || die "找不到 .env.before-https-* 备份，无法自动回滚"
    cp -a "$ENV_BAK" "$TRIAL/.env"
    log "已还原 .env：$ENV_BAK"

    CADDY_BAK="$(ls -1t /etc/caddy/Caddyfile.before-ourdesk-* 2>/dev/null | head -1 || true)"
    if [ -n "$CADDY_BAK" ]; then
        $SUDO cp -a "$CADDY_BAK" "$CADDY_FILE"
        log "已还原 Caddyfile：$CADDY_BAK"
    else
        warn "没有 Caddyfile 备份，请手动停用站点：sudo rm -f $CADDY_FILE && sudo systemctl restart caddy"
    fi
    $SUDO systemctl restart caddy 2>/dev/null || warn "caddy 重启失败，请手动检查"

    # 还原 8080 端口绑定为对公网开放（回到配 HTTPS 前的状态）
    PORT_BAK="$(ls -1t "$TRIAL"/docker-compose.yml.before-localhost-* 2>/dev/null | head -1 || true)"
    if [ -n "$PORT_BAK" ]; then
        cp -a "$PORT_BAK" "$TRIAL/docker-compose.yml"
        log "已还原 docker-compose.yml 端口绑定：$PORT_BAK"
    fi
    cd "$TRIAL"
    $COMPOSE up -d --force-recreate
    log "回滚完成，容器已重建。原 APP_URL：$(grep '^APP_URL=' "$TRIAL/.env" || true)"
    exit 0
fi

# --- 参数校验 ----------------------------------------------------------------
DOMAIN="${1:-}"
[ -n "$DOMAIN" ] || die "用法：bash setup-https.sh <域名>  例如 bash setup-https.sh rd.example.com"
case "$DOMAIN" in
    -*|--*) die "用法：bash setup-https.sh <域名>" ;;
esac
echo "$DOMAIN" | grep -qE '^[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}$' || die "域名格式不对：$DOMAIN"
# 去掉可能的协议和路径，只保留主机名
DOMAIN="$(echo "$DOMAIN" | sed -E 's#^https?://##; s#/.*$##')"

# 域名必须解析到本机，否则 Let's Encrypt 签不到证书
if command -v getent >/dev/null 2>&1; then
    RESOLVED="$(getent hosts "$DOMAIN" | awk 'NR==1{print $1}' || true)"
elif command -v python3 >/dev/null 2>&1; then
    RESOLVED="$(python3 -c "import socket;print(socket.gethostbyname('$DOMAIN'))" 2>/dev/null || true)"
else
    RESOLVED=""
fi
if [ -n "$RESOLVED" ]; then
    log "域名解析：$DOMAIN -> $RESOLVED"
else
    warn "域名 $DOMAIN 当前解析不到本机。请确认 A 记录已生效（备案+解析可能需要时间）。"
    printf '仍要继续吗？输入 yes 继续，其它输入退出：'
    read -r ans
    [ "$ans" = "yes" ] || exit 1
fi

# 80/443 端口检查（Caddy 用 80 做 HTTP-01 验证、443 对外）
BUSY=""
for p in 80 443; do
    if command -v ss >/dev/null 2>&1; then
        LISTEN="$(ss -ltnp 2>/dev/null | grep -E "[:.]${p}([[:space:]]|\$)" || true)"
    elif command -v netstat >/dev/null 2>&1; then
        LISTEN="$(netstat -ltnp 2>/dev/null | grep -E "[:.]${p}([[:space:]]|\$)" || true)"
    else
        LISTEN=""
    fi
    [ -z "$LISTEN" ] || BUSY="${BUSY}${LISTEN}\n"
done
if [ -n "$BUSY" ]; then
    echo "------------------------------------------------------------------------" >&2
    echo "端口 80/443 已被占用，Caddy 无法启动。占用进程：" >&2
    printf '%b' "$BUSY" >&2
    echo >&2
    echo "两条路，按你的情况选：" >&2
    echo "  A) 那个 nginx/apache 上还有别的站点要保留（宝塔面板常见）：" >&2
    echo "     改用复用现有 nginx 的脚本（不占 80/443，不动现有站点）：" >&2
    echo "       bash setup-https-nginx.sh $DOMAIN" >&2
    echo "  B) 那个服务没在跑别的站点，可以让它停下：" >&2
    echo "       sudo systemctl stop nginx && sudo systemctl disable nginx" >&2
    echo "     再重新执行本脚本。" >&2
    echo "------------------------------------------------------------------------" >&2
    die "端口冲突，未做任何改动"
fi

# --- 1. 安装 Caddy -----------------------------------------------------------
echo
echo "[1/5] 安装 Caddy"
if command -v caddy >/dev/null 2>&1; then
    log "已安装：$(caddy version 2>/dev/null | head -1)"
else
    log "通过 apt 安装 caddy ..."
    # ondrej/php 等 PPA 把仓库 Label 改成 "(deprecated)" 时，apt 会拒绝 update。
    # 只放行 Label 变更（这是无害的元数据变化），不放松其他安全检查。
    $SUDO apt-get update -qq -o Acquire::AllowReleaseInfoChange::Label=true
    DEBIAN_FRONTEND=noninteractive $SUDO apt-get install -y -qq caddy
fi

# --- 2. 写 Caddyfile ---------------------------------------------------------
echo
echo "[2/5] 写 Caddyfile（反代到 127.0.0.1:$APP_PORT）"
$SUDO mkdir -p /etc/caddy
if [ -f "$CADDY_FILE" ]; then
    $SUDO cp -a "$CADDY_FILE" "${CADDY_FILE}.before-ourdesk-${STAMP}"
    log "已备份原 Caddyfile：${CADDY_FILE}.before-ourdesk-${STAMP}"
fi

TMP_CADDY="$(mktemp)"
{
    printf '%s {\n' "$DOMAIN"
    printf '    encode zstd gzip\n'
    printf '    reverse_proxy 127.0.0.1:%s {\n' "$APP_PORT"
    printf '        header_up X-Forwarded-Proto https\n'
    printf '        flush_interval -1\n'
    printf '    }\n'
    printf '}\n'
} > "$TMP_CADDY"
$SUDO install -m 0644 "$TMP_CADDY" "$CADDY_FILE"
rm -f "$TMP_CADDY" 2>/dev/null || true
$SUDO caddy validate --config "$CADDY_FILE" --adapter caddyfile >/dev/null 2>&1 || die "Caddyfile 校验失败，请检查 $CADDY_FILE"
$SUDO systemctl enable caddy >/dev/null 2>&1 || true
$SUDO systemctl restart caddy
log "Caddy 已启动，正在申请 Let's Encrypt 证书（首次可能需要 1-2 分钟）"

# --- 3. 修改 .env ------------------------------------------------------------
echo
echo "[3/5] 修改 .env 的 APP_URL"
cp -a "$TRIAL/.env" "$TRIAL/.env.before-https-${STAMP}"
log "已备份 .env：$TRIAL/.env.before-https-${STAMP}"

if grep -q '^APP_URL=' "$TRIAL/.env"; then
    sed -i "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" "$TRIAL/.env"
else
    printf '\nAPP_URL=https://%s\n' "$DOMAIN" >> "$TRIAL/.env"
fi
log "$(grep '^APP_URL=' "$TRIAL/.env")"

# 显式设置的 ID/中继地址不会从 APP_URL 推导，提醒用户检查
for key in OURDESK_ID_SERVER OURDESK_RELAY_SERVER; do
    if grep -q "^${key}=" "$TRIAL/.env"; then
        warn ".env 里显式设了 $key=$(grep "^${key}=" "$TRIAL/.env" | head -1 | cut -d= -f2-)"
        warn "  它不会随 APP_URL 自动变域名。若仍是旧 IP，请改成 $DOMAIN:21116 / $DOMAIN:21117"
    fi
done
# 外部 CDN 场景需要信任代理，否则 Laravel 生成 http:// 资源导致混合内容拦截
if ! grep -q '^TRUSTED_PROXIES=' "$TRIAL/.env"; then
    log "未设置 TRUSTED_PROXIES：同机 Caddy 走 127.0.0.1，默认已信任，无需改动"
else
    log "TRUSTED_PROXIES=$(grep '^TRUSTED_PROXIES=' "$TRIAL/.env" | cut -d= -f2-)"
fi

# 收紧 8080：反代仍走 127.0.0.1:8080，但公网不再直达容器
tighten_8080

# --- 4. 重建容器 -------------------------------------------------------------
echo
echo "[4/5] 重建容器（entrypoint 按新 APP_URL 推导 ID/中继域名）"
cd "$TRIAL"
$COMPOSE up -d --force-recreate

# --- 5. 验证 -----------------------------------------------------------------
echo
echo "[5/5] 验证 HTTPS"
OK=0
for i in $(seq 1 40); do
    CODE="$(curl -ksS --noproxy '*' --max-time 5 -o /dev/null -w '%{http_code}' "https://$DOMAIN/health/live" 2>/dev/null || true)"
    if [ "$CODE" = "200" ]; then
        OK=1
        break
    fi
    sleep 3
done
if [ "$OK" != "1" ]; then
    warn "HTTPS 健康检查未通过，最后状态码：${CODE:-无响应}"
    warn "排查：sudo journalctl -u caddy -n 50 --no-pager"
    warn "      cd $TRIAL && docker logs --tail 50 ourdesk"
    warn "确认无误后可回滚：bash setup-https.sh --rollback"
    exit 1
fi
log "https://$DOMAIN/health/live -> 200 OK"

echo
echo "=== 完成 ==="
echo "控制台   : https://$DOMAIN"
echo
echo "客户端填写："
echo "  API 服务器 : https://$DOMAIN"
echo "  ID 服务器  : $DOMAIN:21116   （原生模式，需在安全组放行 21115-21117）"
echo "            或 $DOMAIN + 勾选「使用WebSocket」（只走 443，推荐）"
echo "  Key        : 控制台 Settings → Server 里复制，保持不变"
echo
echo "证书到期/续期由 Caddy 自动处理；云安全组请放行 80/443。"
echo "建议确认 HTTPS 稳定后，把安全组里的 8080 对公网关闭（只留 127.0.0.1 反代用）。"
echo
echo "回滚：cd $TRIAL && bash setup-https.sh --rollback"
