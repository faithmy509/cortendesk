# OurDesk 增量镜像：基于官方 1.23.2，覆盖本次品牌重命名的全部改动。
#
# 为什么不只是覆盖 app/ 等应用目录：
#   官方镜像的 /entrypoint.sh、nginx.conf.template、supervisord.conf 里写死了
#   CORTENDESK_* 环境变量名和 cortendesk-utils 二进制名。本次把代码和配置全部
#   改成了 OURDESK_*，所以容器启动层也必须一起换掉，否则：
#     - 新代码读 OURDESK_EMBEDDED_SERVER 等变量时拿不到入口脚本导出的值；
#     - 入口脚本调用 cortendesk-utils，而新镜像的旧路径 /etc/cortendesk/... 已改名。
#   vendor / PHP 扩展 / hbbs-hbbr 二进制未动，所以仍在官方镜像上增量覆盖，构建约 1 分钟。
#
# 前置条件：服务器上已拉取 ghcr.io/marcpope/cortendesk:1.23.2（你目前就在跑它）。

FROM ghcr.io/marcpope/cortendesk:1.23.2

# 官方镜像烘焙的是 CORTENDESK_DOCKER=1 等旧变量；新 artisan 靠 OURDESK_DOCKER
# 判断自己是否运行在容器里（root 时要降权到 www-data，否则缓存文件属主错）。
ENV OURDESK_DOCKER=1 \
    OURDESK_SERVER_VERSION=1.5.1 \
    OURDESK_NATIVE_WEBCLIENT=true

# 健康检查跟随新端口变量（默认仍是 8080）。
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s \
    CMD curl -fsS --noproxy '*' -o /dev/null "http://127.0.0.1:${OURDESK_HTTP_PORT:-8080}/health/live" || exit 1

# 入口脚本用新名字调用二进制；官方镜像里叫 cortendesk-utils，做个软链兼容。
RUN [ -x /usr/bin/cortendesk-utils ] && ln -sf /usr/bin/cortendesk-utils /usr/bin/ourdesk-utils || true

# Laravel 应用层（新增 / 改动的服务、命令、配置键、迁移、seeder）
COPY app/ /app/app/
COPY artisan /app/artisan
COPY config/ /app/config/
COPY database/migrations/ /app/database/migrations/
COPY database/seeders/ /app/database/seeders/
COPY routes/ /app/routes/

# 界面、语言包、静态资源（css/js/logo 已改名为 ourdesk-*）
COPY resources/views/ /app/resources/views/
COPY lang/ /app/lang/
COPY public/assets/ /app/public/assets/
COPY public/rdclient/ /app/public/rdclient/

# 容器启动层：整套换成读 OURDESK_* 的新版本。
COPY docker/entrypoint.sh /entrypoint.sh
COPY docker/nginx.conf.template /etc/nginx/nginx.conf.template
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/rustdesk-server.conf /etc/ourdesk/rustdesk-server.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/ourdesk.ini
RUN chmod +x /entrypoint.sh

# 清掉官方镜像里遗留的旧品牌配置和重复 ini，避免 config:cache 把旧键也读进去。
RUN rm -f /app/config/cortendesk.php \
    && rm -f /app/public/assets/css/cortendesk.css /app/public/assets/js/cortendesk.js \
    && rm -f /app/public/assets/images/cortendesk-*.svg \
    && rm -f /usr/local/etc/php/conf.d/cortendesk.ini

# 新入口脚本在启动时自己跑 config:cache / route:cache / view:cache。
