#!/usr/bin/env bash
# 升级后自检：确认镜像、迁移、视图缓存、代码是否真的生效。
# 用法：bash diagnose.sh
echo "=== 1. 当前容器用的镜像（应为 cortendesk:quota-validity）==="
docker inspect cortendesk --format '{{.Config.Image}}' 2>/dev/null || echo "容器不存在"

echo
echo "=== 2. 容器状态与启动时间 ==="
docker ps -a --filter name=cortendesk --format 'table {{.Status}}\t{{.Image}}'

echo
echo "=== 3. 本地有哪些 cortendesk 镜像 ==="
docker images --format '{{.Repository}}:{{.Tag}} {{.CreatedSince}}' | grep -i cortendesk

echo
echo "=== 4. 数据库迁移：users 表是否有 device_limit 列 ==="
docker exec cortendesk php artisan tinker --execute='echo \Illuminate\Support\Facades\Schema::hasColumn("users","device_limit") ? "YES" : "NO";' 2>&1 | tail -3

echo
echo "=== 5. 编译后的视图是否含新字段（应为多行命中）==="
docker exec cortendesk sh -c 'grep -rl "ul-device-limit" /app/storage/framework/views/ 2>/dev/null | wc -l' || echo "无法检查"

echo
echo "=== 6. 源码视图是否含新字段（应为 1）==="
docker exec cortendesk sh -c 'grep -l "ul-device-limit" /app/resources/views/livewire/user-list.blade.php 2>/dev/null || echo MISSING'

echo
echo "=== 7. 新定时命令是否注册 ==="
docker exec cortendesk php artisan list 2>/dev/null | grep enforce-user-validity || echo "未注册"

echo
echo "=== 8. 最近日志（找 migration / error）==="
docker logs --tail 40 cortendesk 2>&1 | grep -iE "migrat|error|exception|ready" | tail -15

echo
echo "=== 9. 是否包含最新登录提示/时区修复 ==="
docker exec cortendesk sh -c 'test -f /app/app/Support/ValidityWindow.php && grep -q "account_outside_validity" /app/app/Http/Controllers/Api/ClientAuthController.php && echo "YES (2026-12-05 fix present)" || echo "NO — 仍在旧镜像，需上传最新 tar.gz 并跑 deploy.sh"'

USERNAME="${1:-}"
if [ -n "$USERNAME" ]; then
    echo
    echo "=== 10. 用户 $USERNAME 的实时状态与最近登录记录 ==="
    docker exec -e CD_USER="$USERNAME" cortendesk php artisan tinker --execute='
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
    echo "=== 10. 跳过用户检查。用法：bash diagnose.sh <用户名> ==="
fi
