# CortenDesk 自定义镜像：基于官方 1.23.2，增量覆盖本次改动的 Laravel 文件。
#
# 为什么不用项目的根 Dockerfile：
#   根目录那个会从 ghcr.io 拉 cortendesk-server、用 composer 镜像装依赖、编译 PHP
#   扩展——在国内服务器上要 15 分钟以上且吃内存。本次改动只涉及 app/、lang/、
#   resources/views/、routes/、database/migrations/，vendor 和二进制完全没动，
#   所以在官方镜像基础上覆盖这几处即可，构建通常在 30 秒内完成。
#
# 前置条件：服务器上已拉取 ghcr.io/marcpope/cortendesk:1.23.2（你目前就在跑它）。

FROM ghcr.io/marcpope/cortendesk:1.23.2

# 改动的 PHP 代码（含新增服务、命令、迁移）
COPY app/ /app/app/
COPY database/migrations/ /app/database/migrations/
COPY routes/ /app/routes/

# 界面与语言包
COPY resources/views/ /app/resources/views/
COPY lang/ /app/lang/

# 注意：不要 COPY vendor/、.env、storage/、public/rdclient/。
# vendor 与官方镜像一致；.env 由环境变量注入；storage 是运行时数据；
# webclient 本次未改动。
