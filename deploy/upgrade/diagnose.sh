#!/usr/bin/env bash
# 升级后自检：确认镜像、品牌、迁移、视图缓存、代码是否真的生效。
# 用法：bash diagnose.sh [用户名]
echo "=== 1. 当前容器用的镜像（应为 ourdesk:brand）==="
docker inspect ourdesk --format '{{.Config.Image}}' 2>/dev/null || echo "容器不存在"

echo
echo "=== 2. 容器状态与启动时间 ==="
docker ps -a --filter name=ourdesk --format 'table {{.Status}}\t{{.Image}}'

echo
echo "=== 3. 本地有哪些 ourdesk 镜像 ==="
docker images --format '{{.Repository}}:{{.Tag}} {{.CreatedSince}}' | grep -i ourdesk

echo
echo "=== 4. 品牌是否生效（应为 OurDesk，配置键 ourdesk.php 存在）==="
docker exec ourdesk sh -c 'grep -q "OurDesk" /app/config/app.php && echo "APP_NAME default: OurDesk" || echo "APP_NAME default: 仍是旧品牌"' 2>/dev/null || echo "无法检查"
docker exec ourdesk sh -c 'test -f /app/config/ourdesk.php && echo "config/ourdesk.php: YES" || echo "config/ourdesk.php: NO（仍是旧镜像）"' 2>/dev/null || echo "无法检查"
docker exec ourdesk sh -c 'test -f /app/public/assets/css/ourdesk.css && echo "ourdesk.css: YES" || echo "ourdesk.css: NO"' 2>/dev/null || echo "无法检查"
docker exec ourdesk sh -c 'grep -rq "sponsor_cortendesk" /app/resources/views /app/lang 2>/dev/null && echo "赞助文案: 仍存在" || echo "赞助文案: 已移除"' 2>/dev/null || echo "无法检查"

echo
echo "=== 5. 关键环境变量是否已切换 ==="
docker exec ourdesk sh -c 'env | grep -E "^(OURDESK_ADMIN_USER|OURDESK_ADMIN_PASSWORD|OURDESK_EMBEDDED_SERVER|OURDESK_SERVER_VERSION)=" | sed -E "s/(PASSWORD=).*/\1***hidden***/"' 2>/dev/null || echo "无法检查"
echo "       （注：基础镜像烘焙的 CORTENDESK_DOCKER / EMBEDDED_SERVER 等旧变量可能仍在，"
echo "        但只读新 OURDESK_* 变量，不影响运行）"

echo
echo "=== 6. 数据库迁移：users 表是否有 device_limit 列 ==="
docker exec ourdesk php artisan tinker --execute='echo \Illuminate\Support\Facades\Schema::hasColumn("users","device_limit") ? "YES" : "NO";' 2>&1 | tail -3

echo
echo "=== 7. 编译后的视图是否含新字段（应为多行命中）==="
docker exec ourdesk sh -c 'grep -rl "ul-device-limit" /app/storage/framework/views/ 2>/dev/null | wc -l' || echo "无法检查"

echo
echo "=== 8. 新定时命令是否注册 ==="
docker exec ourdesk php artisan list 2>/dev/null | grep enforce-user-validity || echo "未注册"

echo
echo "=== 9. 最近日志（找 migration / error）==="
docker logs --tail 40 ourdesk 2>&1 | grep -iE "migrat|error|exception|ready|ourdesk" | tail -15

echo
echo "=== 10. 是否包含最新登录提示/时区修复 ==="
docker exec ourdesk sh -c 'test -f /app/app/Support/ValidityWindow.php && grep -q "account_outside_validity" /app/app/Http/Controllers/Api/ClientAuthController.php && echo "YES (2026-12-05 fix present)" || echo "NO — 仍在旧镜像，需上传最新 tar.gz 并跑 deploy.sh"' 2>/dev/null || echo "无法检查"

USERNAME="${1:-}"
if [ -n "$USERNAME" ]; then
    echo
    echo "=== 11. 用户 $USERNAME 的实时状态与最近登录记录 ==="
    docker exec -e CD_USER="$USERNAME" ourdesk php artisan tinker --execute='
$name = getenv("CD_USER");
$u = App\Models\User::where("username", $name)->first();
if (! $u) {
    echo "NOT_FOUND: {$name}\n";
} else {
    dump([
        "is_active" => $u->is_active,
        "is_admin" => $u->is_admin,
        "device_limit" => $u->device_limit,
        "valid_from" => $u->valid_from ? $u->valid_from->toIso8601String() : null,
        "valid_until" => $u->valid_until ? $u->valid_until->toIso8601String() : null,
        "now_utc" => now()->toIso8601String(),
        "canConnect" => App\Services\UserEntitlement::canConnect($u),
        "devices" => App\Services\UserEntitlement::deviceCount($u),
    ]);
    App\Models\LoginLog::where("username", $name)->latest()->take(5)
        ->get(["created_at", "successful", "note", "client", "ip"])
        ->each(fn ($l) => dump($l->toArray()));

    echo "\n--- devices / hbbs policy ---\n";
    $policy = (new App\Services\ServerLink())->policy();
    echo "server mode: " . $policy["mode"] . "\n";
    App\Models\Device::withTrashed()->where("user_id", $u->id)->get()
        ->each(function ($d) use ($policy) {
            dump([
                "rustdesk_id" => $d->rustdesk_id,
                "status" => $d->status,
                "can_initiate" => $d->can_initiate,
                "deleted_at" => $d->deleted_at ? $d->deleted_at->toIso8601String() : null,
                "in_allow" => in_array($d->rustdesk_id, $policy["allow"], true),
                "in_incoming_only" => in_array($d->rustdesk_id, $policy["incoming_only"], true),
            ]);
        });
    App\Models\ClientToken::where("user_id", $u->id)->latest()->take(3)->get()
        ->each(function ($t) use ($policy) {
            dump([
                "token_device_id" => $t->device_id,
                "expires_at" => $t->expires_at ? $t->expires_at->toIso8601String() : null,
                "token_in_policy" => isset($policy["tokens"]->{hash("sha256", $t->token)}),
            ]);
        });
}
' 2>&1 | tail -80
else
    echo
    echo "=== 11. 跳过用户检查。用法：bash diagnose.sh <用户名> ==="
fi
