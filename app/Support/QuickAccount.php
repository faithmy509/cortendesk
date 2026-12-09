<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Helper for the operator's "one-click account" action on the Users screen.
 *
 * It mirrors the rules already used by the standalone billing layer
 * (deploy/billing/FulfillmentService) so hand-made accounts and automated
 * deliveries stay consistent: u + 9 chars username, 16-char strong password,
 * validity counted from "now" in Beijing time but stored as UTC.
 */
class QuickAccount
{
    /** SKU key => billing months. Keep in sync with deploy/billing/config.php. */
    public const PLANS = [
        'month' => 1,
        'year' => 12,
    ];

    /** Unambiguous lowercase + digits (no 0/o/1/l/I). */
    private const USERNAME_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** Strong alphabet: mixed case, digits, a few safe symbols. */
    private const PASSWORD_ALPHABET = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$%';

    public static function isPlan(string $plan): bool
    {
        return array_key_exists($plan, self::PLANS);
    }

    public static function months(string $plan): int
    {
        return self::PLANS[$plan] ?? 1;
    }

    /** Plan label (Beijing/Chinese operator UI). */
    public static function label(string $plan): string
    {
        return $plan === 'year' ? '一年' : '单月';
    }

    /** A fresh username candidate; uniqueness is guaranteed by the caller. */
    public static function username(): string
    {
        return 'u'.self::randomString(self::USERNAME_ALPHABET, 9);
    }

    public static function password(): string
    {
        return self::randomString(self::PASSWORD_ALPHABET, 16);
    }

    /**
     * Validity window counted from "now", in Beijing time, formatted for
     * <input type="datetime-local">. ValidityWindow::toUtc() converts these
     * naive values to UTC before persistence — the same path save() uses.
     *
     * Uses addMonthsNoOverflow so a Feb 29 / Jan 31 "now" can't roll into the
     * following month.
     *
     * @return array{from: string, until: string}
     */
    public static function window(string $plan, ?Carbon $now = null): array
    {
        $base = ($now ?? Carbon::now())->copy()->timezone(ValidityWindow::DISPLAY_TIMEZONE);
        $until = $base->copy()->addMonthsNoOverflow(self::months($plan));

        return [
            'from' => $base->format('Y-m-d\TH:i'),
            'until' => $until->format('Y-m-d\TH:i'),
        ];
    }

    /**
     * The buyer-facing message, ready to paste into Xianyu/Taobao chat.
     *
     * $values keys: username, password, console, setup, valid_until, plan,
     * device_limit, max_sessions, order_no (optional).
     */
    public static function message(array $values): string
    {
        $username = (string) ($values['username'] ?? '');
        $password = (string) ($values['password'] ?? '');
        $console = trim((string) ($values['console'] ?? ''));
        $setup = trim((string) ($values['setup'] ?? ''));
        $until = (string) ($values['valid_until'] ?? '');
        $plan = (string) ($values['plan'] ?? '');
        $devices = (string) ($values['device_limit'] ?? '');
        $sessions = (string) ($values['max_sessions'] ?? '');
        $order = trim((string) ($values['order_no'] ?? ''));

        $lines = [
            '【OurDesk 远程桌面 · 已开通】'.($plan !== '' ? '（'.$plan.'）' : ''),
            '',
        ];
        if ($order !== '') {
            $lines[] = '订单：'.$order;
        }
        $lines = array_merge($lines, [
            '控制台：'.$console,
            '账号：'.$username,
            '密码：'.$password,
            '有效期至：'.$until.'（北京时间）',
        ]);
        if ($devices !== '') {
            $lines[] = '设备额度：'.$devices.' 台';
        }
        if ($sessions !== '' && $sessions !== '0') {
            $lines[] = '同时在线：'.$sessions.' 台';
        }

        $lines[] = '';
        $lines[] = '━━━━━━━━━━━━━━━';
        $lines[] = '第一次使用，按这 3 步来：';
        $lines[] = '① 打开一键配置页：';
        if ($setup !== '') {
            $lines[] = '   '.$setup;
        }
        $lines[] = '② 点「一键复制配置字符串」，然后打开 RustDesk 客户端：';
        $lines[] = '   设置 → 网络 → 解锁 → 导入服务器配置 → 粘贴 → 应用';
        $lines[] = '③ 用上面的账号密码登录，就能看到你的设备了。';
        $lines[] = '';
        $lines[] = '手机端：配置页里点对应系统的按钮，会自动唤起 App 导入。';
        $lines[] = '网页版：不用装客户端，直接打开控制台用账号密码登录即可。';
        $lines[] = '━━━━━━━━━━━━━━━';
        $lines[] = '小提示：';
        $lines[] = '· 想画质清楚、速度快，被控端尽量用电信/联通家宽并开启 IPv6，别用手机热点';
        $lines[] = '· 客户端「图像质量」选「清晰」效果更好';
        $lines[] = '· 账号请勿外借，多人同时登录会互相挤下线';
        $lines[] = '';
        $lines[] = '有问题随时找我。';

        return implode("\n", $lines);
    }

    private static function randomString(string $alphabet, int $length): string
    {
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }
}
