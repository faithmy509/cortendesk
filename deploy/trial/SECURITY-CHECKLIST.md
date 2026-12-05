# CortenDesk 公网部署安全加固清单

适用：腾讯云 Ubuntu + 公网 IP + HTTP，`http://114.132.173.68:8080`。

目标：即使 RustDesk 服务器 Key 泄露，陌生人也无法用你的服务器远程控制设备、无法消耗中继流量。

---

## 前置检查（先做，30 秒）

1. 浏览器登录控制台 `http://114.132.173.68:8080`。
2. 左侧菜单 **Settings（设置）** → 切到 **Server（服务器）** 标签页。
3. 拉到该页最底部，看 **ID 服务器链接：...** 这一行的状态：
   - 绿色/正常 → 控制台能下发策略给 hbbs，可以继续。
   - 红色/异常 → 先别改，检查容器日志 `docker logs --tail 50 cortendesk`，确认 server-link 通了再往下做。

三个开关都在 **Settings → Server** 这个标签页，**属于同一个表单**，最后只需点一次 **Save settings（保存设置）**。

---

## 第 1 步：开启「要求设备审批」

1. 在 **Server** 标签页找到 **Require device approval（要求设备审批）**。
2. 把开关拨到**开**。
3. 说明：开启后新发现的设备状态为 **Pending（待审批）**，不会出现在设备列表，也不能被控制。
4. 同一区块下面还有 **Approve when device's user signs in（设备用户登录时自动批准）**：
   - 如果希望"只有你能放行" → 保持**关**。
   - 如果希望客户用自己的账号登录后设备自动上线 → 打开。
   - 建议：先保持关，你自己放行几台验证流程，再决定是否打开。

## 第 2 步：开启「新设备仅被控」

1. 找到 **Default group for new devices（新设备默认组）** 区块。
2. 该区块内的 **New devices incoming only（新设备仅被控）** 开关拨到**开**。
3. 效果：首次出现的设备只能被控制，不能主动发起会话；现有设备不受影响。
4. 逐台放行发起会话：设备详情 → 编辑 → 勾选 **Can initiate（可发起会话）**；或在设备列表批量勾选后开启。

## 第 3 步：切换「服务器访问」为「仅限已批准的设备」

1. 找到 **Server access（服务器访问）** 下拉框。
2. 从 **Open: any device with the key（开放：任何持有 Key 的设备）** 改为
   **Approved devices only（仅限已批准的设备）**。
3. 说明：这是最关键的一道防线，由 hbbs 强制执行。改完后待审批、已回收、未知 ID 仍会显示在线，但**无法发起或接收会话**。
4. **不要**同时打开下面的 **Identify signed-out devices by IP（通过 IP 地址识别未登录的设备）**：共用公网 IP 或经过代理/NAT 的设备会互相冒充，安全性反而下降。

## 第 4 步：保存

点该页底部的 **Save settings（保存设置）**。三个改动一起生效。

---

## 验证是否生效（服务器上执行）

```bash
# 1. 看 hbbs 收到的策略，应该出现 mode=approved
docker logs --tail 200 cortendesk | grep -i "Policy:" | tail -5

# 2. 控制台设备页：新接入一台没放行过的设备，状态应为 Pending
# 3. 用一台陌生 RustDesk 客户端（新 ID + 你的 Key）尝试连接：
#    应该连不上 / 会话无法建立，这就是预期结果
```

预期日志形态：

```
Policy: mode=approved allow=... incoming_only=...
```

如果仍是 `mode=open`，说明保存没成功或 server-link 没通，回到前置检查。

---

## 如果 Key 已经泄露：轮换密钥对

改上面三个设置只是挡住陌生人接入；要让已泄露的 Key 彻底作废，必须换密钥对：

```bash
cd ~/cortendesk-trial
docker exec cortendesk sh -c 'rm -f /data/rustdesk/id_ed25519 /data/rustdesk/id_ed25519.pub'
docker restart cortendesk
docker exec cortendesk cat /data/rustdesk/id_ed25519.pub
```

然后**所有 Windows / Android 客户端**：设置 → 网络 → Key，改成新输出的这一串。旧 Key 立即失效。

注意：轮换期间设备会短暂离线；`/data/rustdesk/db_v2.sqlite3`（设备数据库）不要删，否则设备 ID 和策略全丢。

---

## 另外两种 credential 的处理

| 泄露物 | 补救 | 位置 |
|---|---|---|
| API token（`cdk_...`） | 立即 Revoke，重新签发；设置过期天数 | Settings → Security → API Tokens |
| 管理员密码 | 用 tinker 改密码（改 `.env` 重启无效，seeder 幂等） | 见 README 常见问题 |

建议给管理员账号开 **2FA**：Settings → Security 或用户详情页的 TOTP，恢复码离线保存。

---

## 公网端口复核

安全组只放通这些，**21118/21119 不要对外开**：

- 8080（控制台，建议后续换 443 + 反代）
- 21115 TCP
- 21116 TCP **和 UDP**
- 21117 TCP（中继）

镜像里 hbbs/hbbr 已用 `-k _` 强制 Key 校验，不会成为完全开放的中继代理；但配合 `Approved only` 才能真正限制谁可以用。
