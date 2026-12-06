# 自动发货中间层

买家在淘宝付款后，由发卡平台/自动发货工具调用本服务，本服务在 CortenDesk 里建一个账号、设好有效期，再把账号密码作为发货内容返回。同一订单重复回调不会重复建号。

## 工作流

1. 买家付款 → 淘宝自动发货工具把订单推给发卡平台（或工具自身）
2. 发卡平台按「API 供货」模式，POST 到本服务的 `/fulfill`
3. 本服务查 `order_no`：
   - 新订单 → 生成账号密码 → 调 CortenDesk `POST /api/v1/users`（带有效期）→ 存订单映射 → 返回文案
   - 老订单 → 直接返回第一次生成的账号密码（幂等）
4. 发卡平台把返回的 `message` 发给买家

## 一次性准备（在 CortenDesk 后台）

1. 用**超级管理员**登录控制台 → **Settings → API Tokens** → 新建 token
2. 权限矩阵只给 `user` 勾 `rw`（读写），其余 `none`，过期时间留空或设很长
3. 复制明文 token（`cdk_` 开头，只显示一次）

## 部署到服务器

```bash
# 本机上传整个目录
scp -r E:/frp_net/cortendesk/deploy/billing ubuntu@114.132.173.68:~/

cd ~/billing
cp config.example.php config.php
nano config.php          # 填 api_key、admin_api.token、delivery.*、plans
bash deploy.sh
```

`deploy.sh` 会构建镜像并启动容器，监听 **8090** 端口。防火墙需放行 8090 给发卡平台访问。

验证：
```bash
curl http://127.0.0.1:8090/health
docker logs --tail 50 cortendesk-billing
```

## 接口约定

所有接口（除 `/health`）都要带请求头 `X-Api-Key: <config.php 里的 api_key>`。

### POST /fulfill — 付款回调

请求：
```json
{
  "order_no": "TB202612060001",
  "sku": "month",
  "buyer": "买家昵称"
}
```

- `order_no`：订单号，**必须全局唯一**，幂等就靠它。用淘宝订单号即可。
- `sku`：规格，`month` / `year`，或商品标题含「单月」「一年」「12个月」也能自动识别。
- `buyer`：可选，只写进备注。

响应（`code=0` 为成功）：
```json
{
  "code": 0,
  "data": {
    "order_no": "TB202612060001",
    "duplicate": false,
    "username": "u7k2x9m4q",
    "password": "A3f...",
    "plan": "单月",
    "valid_from": "2026-12-06 21:35:00",
    "valid_until": "2027-01-06 21:35:00",
    "message": "远程桌面服务已开通（单月）\n账号：...\n密码：...\n..."
  },
  "message": "ok"
}
```

把 `data.message` 配成发卡平台的发货模板内容即可。

### POST /renew — 续费

```json
{"order_no": "TB202612060001", "sku": "month"}
```
或 `{"order_no": "...", "months": 12}`。从当前到期日顺延；若已过期则从现在起算。

### POST /refund — 退款停用

```json
{"order_no": "TB202612060001", "reason": "七天无理由"}
```
会调用 CortenDesk 的 disable 接口，立刻撤销该账号的客户端令牌和会话。

### GET /orders、GET /events?order_no=... — 排查用

## 配置要点

- `api_key`：自己生成一串长随机串，发卡平台回调时带上，防止被人白嫖建号。
- `admin_api.base_url`：同机 Docker 用 `http://host.docker.internal:8080/api/v1`；若把本容器和 cortendesk 放进同一个 compose 网络，可改成 `http://cortendesk:8080/api/v1`。
- `admin_api.token`：上面后台生成的 `cdk_` token。
- `delivery.*`：发给买家的服务器信息。RustDesk 原生客户端需要 ID 服务器、中继服务器和 Key；网页客户端只需要 `console_url`。
- `plans`：规格别名。默认 `month` / `year`，可加中文 key。

## 为什么不用预存卡密

淘宝的自动发货工具大多只支持「预存卡密」：事先生好账号密码存进去，买家付款时发出去。但你的有效期是**付款那一刻起算**，预存会把起算点提前到生成时刻，买家到手就少几天。所以要用「API 供货」模式——付款时才回调本服务现场建号。

选发卡平台时确认它支持「自有 API / API 供货 / 接口取卡」，不支持就只能用兑换码方案（预存一串兑换码，买家到你的兑换页换账号）。

## 平台合规提醒

闲鱼明确禁售虚拟商品/会员/账号类权益，处罚可到限发 365 天甚至封号，不建议把本系统接到闲鱼。淘宝需使用虚拟类目并按规定发货。

## 安全

- 订单映射表 `data/billing.sqlite` 含明文密码，别提交到 Git，别公开目录。
- `config.php` 含 API token，同样不要外泄。
- 建议 8090 端口只放行发卡平台来源 IP（如果平台能提供固定 IP）。
