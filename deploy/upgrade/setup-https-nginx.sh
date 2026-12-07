#!/usr/bin/env bash
# OurDesk 域名 + HTTPS —— 复用服务器上已有的 nginx（含宝塔面板）
#
# 什么时候用这个脚本：
#   服务器上 80/443 已经被 nginx 占用，且那个 nginx 还在跑别的站点，不能停。
#   如果 80/443 空闲，请改用 setup-https.sh（Caddy 方案，更简单）。
#
# 用法：
#   bash setup-https-nginx.sh rd.example.com        # 配置 HTTPS
#   bash setup-https-nginx.sh --rollback            # 回滚
#
# 可选环境变量：
#   TRIAL_DIR=/实际部署目录
#   HTTPS_PORT=8080                 # 容器内控制台端口
#   NGINX_CONF=/实际/配置文件路径    # 自动探测，通常不用设
#   LE_EMAIL=you@example.com        # Let's Encrypt 通知邮箱（可选）
#
# 做的事：
#   1. 探测 nginx 配置目录（标准 /etc/nginx/conf.d 或宝塔 /www/server/panel/vhost/nginx）
#   2. 用 certbot webroot 模式申请 Let's Encrypt 证书（不改动现有站点）
#   3. 写一个独立的 ourdesk 站点配置：443 SSL + 反代 127.0.0.1:8080 + WebSocket 透传
#   4. 备份并改 .env 的 APP_URL 为 https://域名，重建容器
#   5. 验证 https://域名/health/live，打印客户端填写和回滚命令

set -euo pipefail

if [ "$(id -u)" -eq 0 ]; then SUDO=""; else SUDO="sudo"; fi

log()  { echo "[info] $*"; }
warn() { echo "[warn] $*"; }
die()  { echo "[error] $*" >&2; exit 1; }

# HTTPS 接管公网访问后，把 8080 端口绑定收紧到本机（nginx 反代仍走 127.0.0.1:8080）。
# 不改的话 8080 仍暴露公网，等于 HTTPS 白配；也不能直接删映射，否则反代访问不到容器。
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

# --- 部署目录探测 ------------------------------------------------------------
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
STAMP="$(date +%Y%m%d-%H%M%S)"

# --- nginx 配置路径探测（标准 vs 宝塔） --------------------------------------
detect_conf() {
    if [ -n "${NGINX_CONF:-}" ]; then
        echo "$NGINX_CONF"; return
    fi
    # 宝塔面板：vhost 目录 + include 已在 nginx.conf 里
    if [ -d /www/server/panel/vhost/nginx ]; then
        echo "/www/server/panel/vhost/nginx/ourdesk-https.conf"; return
    fi
    # 标准 nginx：conf.d 通常被 include
    for d in /etc/nginx/conf.d /etc/nginx/sites-enabled; do
        if [ -d "$d" ]; then
            case "$d" in
                */sites-enabled) echo "$d/ourdesk-https.conf" ;;
                *)               echo "$d/ourdesk-https.conf" ;;
            esac
            return
        fi
    done
    echo ""
}
CONF="$(detect_conf)"
[ -n "$CONF" ] || die "找不到 nginx 配置目录。用 NGINX_CONF=/完整路径/ourdesk-https.conf 指定。"

# nginx 可执行文件与 reload 命令
if [ -x /www/server/nginx/sbin/nginx ]; then
    NGINX_BIN="/www/server/nginx/sbin/nginx"
elif command -v nginx >/dev/null 2>&1; then
    NGINX_BIN="$(command -v nginx)"
else
    die "找不到 nginx 可执行文件"
fi
if command -v systemctl >/dev/null 2>&1 && systemctl is-active nginx >/dev/null 2>&1; then
    RELOAD="systemctl reload nginx"
elif [ -x /etc/init.d/nginx ]; then
    RELOAD="/etc/init.d/nginx reload"
else
    RELOAD="$NGINX_BIN -s reload"
fi
log "nginx 配置：$CONF"
log "nginx 程序：$NGINX_BIN"

# --- 安全护栏：不碰现有站点 --------------------------------------------------
# 目标配置文件若已存在但不是本脚本生成的，绝不覆盖（可能是 example.com 等站点）。
if [ -e "$CONF" ] && ! grep -q "setup-https-nginx.sh" "$CONF" 2>/dev/null; then
    die "目标文件已存在且不是本脚本生成，拒绝覆盖：$CONF。请用 NGINX_CONF=/另一个/独立路径.conf 指定新文件。"
fi

# --- 回滚 -------------------------------------------------------------------
if [ "${1:-}" = "--rollback" ]; then
    ENV_BAK="$(ls -1t "$TRIAL"/.env.before-https-nginx-* 2>/dev/null | head -1 || true)"
    [ -n "$ENV_BAK" ] || die "找不到 .env.before-https-nginx-* 备份，无法自动回滚"
    cp -a "$ENV_BAK" "$TRIAL/.env"
    log "已还原 .env：$ENV_BAK"
    # 删掉我们写的站点配置（先备份）
    if [ -f "$CONF" ]; then
        mv -f "$CONF" "${CONF}.disabled-${STAMP}" 2>/dev/null || $SUDO mv -f "$CONF" "${CONF}.disabled-${STAMP}"
        log "已停用 ourdesk nginx 配置：${CONF}.disabled-${STAMP}"
    fi
    $SUDO sh -c "$RELOAD" || warn "nginx reload 失败，请手动检查"
    # 还原 8080 端口绑定为对公网开放（回到配 HTTPS 前的状态）
    PORT_BAK="$(ls -1t "$TRIAL"/docker-compose.yml.before-localhost-* 2>/dev/null | head -1 || true)"
    if [ -n "$PORT_BAK" ]; then
        cp -a "$PORT_BAK" "$TRIAL/docker-compose.yml"
        log "已还原 docker-compose.yml 端口绑定：$PORT_BAK"
    fi
    cd "$TRIAL" && $COMPOSE up -d --force-recreate
    log "回滚完成。原 APP_URL：$(grep '^APP_URL=' "$TRIAL/.env" || true)"
    exit 0
fi

# --- 参数校验 ----------------------------------------------------------------
DOMAIN="${1:-}"
[ -n "$DOMAIN" ] || die "用法：bash setup-https-nginx.sh <域名>"
case "$DOMAIN" in
    -*|--*) die "用法：bash setup-https-nginx.sh <域名>" ;;
esac
DOMAIN="$(echo "$DOMAIN" | sed -E 's#^https?://##; s#/.*$##')"
echo "$DOMAIN" | grep -qE '^[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}$' || die "域名格式不对：$DOMAIN"

if command -v getent >/dev/null 2>&1; then
    RESOLVED="$(getent hosts "$DOMAIN" | awk 'NR==1{print $1}' || true)"
else
    RESOLVED=""
fi
[ -n "$RESOLVED" ] && log "域名解析：$DOMAIN -> $RESOLVED" || warn "域名解析不到本机，请确认 A 记录已生效"

# 检查域名是否已被现有 server 块占用（避免与 example.com 等站点 server_name 冲突）
CONF_DIR="$(dirname "$CONF")"
if grep -rlE "server_name[^;]*\b${DOMAIN}\b" "$CONF_DIR" 2>/dev/null | grep -vF "$CONF" | grep -q .; then
    DUP="$(grep -rlE "server_name[^;]*\b${DOMAIN}\b" "$CONF_DIR" 2>/dev/null | grep -vF "$CONF" | tr '\n' ' ')"
    die "域名 $DOMAIN 已被现有 nginx 配置占用：$DUP。请先处理冲突再运行。"
fi

# --- 1. 安装 certbot ---------------------------------------------------------
echo
echo "[1/5] 安装 certbot"
if command -v certbot >/dev/null 2>&1; then
    log "certbot 已安装：$(certbot --version 2>&1 | head -1)"
else
    # ondrej/php 等 PPA 把仓库 Label 改成 "(deprecated)" 时，apt 会拒绝 update。
    # 只放行 Label 变更（这是无害的元数据变化），不放松其他安全检查。
    $SUDO apt-get update -qq -o Acquire::AllowReleaseInfoChange::Label=true
    DEBIAN_FRONTEND=noninteractive $SUDO apt-get install -y -qq certbot
fi

ACME_ROOT="/var/www/certbot"
$SUDO mkdir -p "$ACME_ROOT/.well-known/acme-challenge"

# --- 2. 先写仅 80 的验证配置并申请证书 --------------------------------------
echo
echo "[2/5] 申请 Let's Encrypt 证书（webroot，不改动现有站点）"
TMP_CONF="$(mktemp)"
cat > "$TMP_CONF" <<EOF
# managed by setup-https-nginx.sh (OurDesk) — safe to overwrite on re-run
server {
    listen 80;
    server_name $DOMAIN;

    location ^~ /.well-known/acme-challenge/ {
        root $ACME_ROOT;
        default_type "text/plain";
        try_files \$uri =404;
    }
}
EOF
$SUDO install -m 0644 "$TMP_CONF" "$CONF"
rm -f "$TMP_CONF" 2>/dev/null || true
$SUDO "$NGINX_BIN" -t >/dev/null 2>&1 || die "nginx 配置校验失败（阶段一），请检查 $CONF"
$SUDO sh -c "$RELOAD"

EMAIL_ARGS=""
[ -n "${LE_EMAIL:-}" ] && EMAIL_ARGS="--email $LE_EMAIL" || EMAIL_ARGS="--register-unsafely-without-email"
# shellcheck disable=SC2086
$SUDO certbot certonly --webroot -w "$ACME_ROOT" -d "$DOMAIN" \
    --agree-tos --non-interactive --keep-until-expiring $EMAIL_ARGS \
    || die "证书申请失败。检查：域名解析、80 端口可达、安全组放行、$CONF 是否被其他 server 块覆盖"

CERT_DIR="/etc/letsencrypt/live/$DOMAIN"
# letsencrypt 目录默认仅 root 可读，普通用户 test -f 会误判为“证书未生成”。
$SUDO test -f "$CERT_DIR/fullchain.pem" || die "证书未生成：$CERT_DIR/fullchain.pem"
log "证书已生成：$CERT_DIR"

# certbot 续期只更新证书文件，nginx 不 reload 就仍用内存里的旧证书，到期当天会断。
# 装一个 deploy hook：每次成功续期后重载 nginx（幂等，不覆盖已有 hook）。
HOOK_DIR="/etc/letsencrypt/renewal-hooks/deploy"
HOOK="$HOOK_DIR/ourdesk-nginx-reload.sh"
$SUDO mkdir -p "$HOOK_DIR"
if [ ! -e "$HOOK" ]; then
    $SUDO tee "$HOOK" >/dev/null <<'HOOKEOF'
#!/bin/sh
# OurDesk: reload nginx after certbot renews the certificate.
systemctl reload nginx 2>/dev/null || /etc/init.d/nginx reload 2>/dev/null || /usr/sbin/nginx -s reload 2>/dev/null || true
HOOKEOF
    $SUDO chmod +x "$HOOK"
    log "已安装证书续期 hook：$HOOK（续期后自动 reload nginx）"
else
    log "续期 hook 已存在：$HOOK（保留原样）"
fi

# --- 3. 写完整的 443 反代配置 ------------------------------------------------
echo
echo "[3/5] 写 443 反代配置（WebSocket + X-Forwarded-Proto）"
TMP_CONF="$(mktemp)"
cat > "$TMP_CONF" <<EOF
# managed by setup-https-nginx.sh (OurDesk) — safe to overwrite on re-run
map \$http_upgrade \$ourdesk_connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 80;
    server_name $DOMAIN;

    location ^~ /.well-known/acme-challenge/ {
        root $ACME_ROOT;
        default_type "text/plain";
        try_files \$uri =404;
    }
    location / {
        return 301 https://\$host\$request_uri;
    }
}

server {
    listen 443 ssl http2;
    server_name $DOMAIN;

    ssl_certificate     $CERT_DIR/fullchain.pem;
    ssl_certificate_key $CERT_DIR/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:ourdesk_ssl:10m;

    client_max_body_size 64m;

    location = /ws/id {
        proxy_pass http://127.0.0.1:$APP_PORT/ws/id;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$ourdesk_connection_upgrade;
        proxy_set_header Host \$host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }

    location = /ws/relay {
        proxy_pass http://127.0.0.1:$APP_PORT/ws/relay;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$ourdesk_connection_upgrade;
        proxy_set_header Host \$host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }

    location / {
        proxy_pass http://127.0.0.1:$APP_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
    }
}
EOF
$SUDO install -m 0644 "$TMP_CONF" "$CONF"
rm -f "$TMP_CONF" 2>/dev/null || true
$SUDO "$NGINX_BIN" -t || die "nginx 配置校验失败（阶段二），请检查 $CONF"
$SUDO sh -c "$RELOAD"
log "nginx 已加载新配置"

# --- 4. 修改 .env ------------------------------------------------------------
echo
echo "[4/5] 修改 .env 的 APP_URL"
cp -a "$TRIAL/.env" "$TRIAL/.env.before-https-nginx-${STAMP}"
log "已备份 .env：$TRIAL/.env.before-https-nginx-${STAMP}"
if grep -q '^APP_URL=' "$TRIAL/.env"; then
    sed -i "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" "$TRIAL/.env"
else
    printf '\nAPP_URL=https://%s\n' "$DOMAIN" >> "$TRIAL/.env"
fi
log "$(grep '^APP_URL=' "$TRIAL/.env")"

for key in OURDESK_ID_SERVER OURDESK_RELAY_SERVER; do
    if grep -q "^${key}=" "$TRIAL/.env"; then
        warn ".env 里显式设了 $key=$(grep "^${key}=" "$TRIAL/.env" | head -1 | cut -d= -f2-)"
        warn "  它不会随 APP_URL 变域名。若仍是旧 IP，请改成 $DOMAIN:21116 / $DOMAIN:21117"
    fi
done

# 收紧 8080：反代仍走 127.0.0.1:8080，但公网不再直达容器
tighten_8080

cd "$TRIAL"
$COMPOSE up -d --force-recreate

# --- 5. 验证 -----------------------------------------------------------------
echo
echo "[5/5] 验证 HTTPS"
OK=0
for i in $(seq 1 30); do
    CODE="$(curl -ksS --noproxy '*' --max-time 5 -o /dev/null -w '%{http_code}' "https://$DOMAIN/health/live" 2>/dev/null || true)"
    [ "$CODE" = "200" ] && { OK=1; break; }
    sleep 3
done
if [ "$OK" != "1" ]; then
    warn "HTTPS 健康检查未通过，最后状态码：${CODE:-无响应}"
    warn "排查：sudo tail -50 /var/log/nginx/error.log"
    warn "      cd $TRIAL && docker logs --tail 50 ourdesk"
    warn "确认后可回滚：bash setup-https-nginx.sh --rollback"
    exit 1
fi
log "https://$DOMAIN/health/live -> 200 OK"

echo
echo "=== 完成 ==="
echo "控制台   : https://$DOMAIN"
echo
echo "客户端填写："
echo "  API 服务器 : https://$DOMAIN"
echo "  ID 服务器  : $DOMAIN:21116   （原生模式，放行 21115-21117）"
echo "            或 $DOMAIN + 勾选「使用 WebSocket」（只走 443）"
echo "  中继服务器 : $DOMAIN:21117   （原生模式）；WebSocket 模式留空"
echo "  Key        : 控制台 Settings → Server 复制，不变"
echo
echo "证书续期：certbot systemd timer 自动续期（到期前 30 天），并已装 deploy hook 自动 reload nginx。"
echo "  预览续期时间：sudo certbot certificates"
echo "  模拟续期自检：sudo certbot renew --dry-run"
echo "  查看 timer   ：systemctl list-timers | grep certbot"
echo "回滚：cd $TRIAL && bash setup-https-nginx.sh --rollback"
