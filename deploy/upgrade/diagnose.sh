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
