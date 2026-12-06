<?php

declare(strict_types=1);

/**
 * 自动发货中间层配置。复制为 config.php 后按实际情况修改。
 * 所有时间均按北京时间（UTC+8）计算，与 CortenDesk 有效期字段保持一致。
 */
return [
    // 发卡平台回调时必须在请求头带上 X-Api-Key: <这个值>
    'api_key' => 'change-this-to-a-long-random-string',

    // CortenDesk Admin API。同机 Docker 部署用 host.docker.internal；
    // 若中间层与 cortendesk 在同一 compose 网络，可改成 http://cortendesk:8080/api/v1
    'admin_api' => [
        'base_url' => 'http://host.docker.internal:8080/api/v1',
        // 后台 Settings → API Tokens 创建，权限勾 user: rw，明文只显示一次
        'token' => 'cdk_replace_me',
        'timeout' => 15,
    ],

    // 发给买家的信息。id_server / relay_server / key 填 RustDesk 客户端里那套服务器配置；
    // 只用网页客户端的话前三项可留空。
    'delivery' => [
        'console_url' => 'http://114.132.173.68:8080',
        'id_server' => '',
        'relay_server' => '',
        'key' => '',
        'client_download' => '',
    ],

    // 规格映射。key 是发卡平台商品规格，value 的 months 是有效期月数。
    // 也支持中文/别名模糊匹配：含「年」= 12 个月，含「月」= 1 个月。
    'plans' => [
        'month' => ['months' => 1, 'label' => '单月'],
        'year' => ['months' => 12, 'label' => '一年'],
    ],

    'defaults' => [
        'device_limit' => 150,
        'timezone' => 'Asia/Shanghai',
    ],

    // 发货文案。可用占位符：{username} {password} {console} {id_server}
    // {relay_server} {key} {client_download} {valid_until} {plan} {order_no}
    'message_template' => implode("\n", [
        '远程桌面服务已开通（{plan}）',
        '账号：{username}',
        '密码：{password}',
        '控制台：{console}',
        '有效期至：{valid_until}（北京时间）',
        '{id_server_line}',
        '{relay_server_line}',
        '{key_line}',
        '{client_download_line}',
        '请在 RustDesk 客户端中填写上述服务器信息，用本账号密码登录。',
    ]),
];
