<?php

namespace App\Support;

use App\Models\Setting;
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

    /** Settings key holding the operator-editable delivery message. */
    public const TEMPLATE_KEY = 'quick_message_template';

    /** Placeholders shown in the template editor, with operator-facing labels. */
    public const VARIABLES = [
        'username' => '账号',
        'password' => '密码',
        'console' => '控制台地址',
        'setup' => '一键配置页链接',
        'valid_until' => '有效期（北京时间）',
        'plan' => '套餐（单月/一年）',
        'device_limit' => '设备额度',
        'max_sessions' => '同时在线数',
        'order_no' => '订单号/备注',
    ];

    /** Lines containing one of these placeholders vanish when its value is blank. */
    private const OPTIONAL_VARIABLES = ['order_no', 'device_limit', 'max_sessions', 'setup'];

    /** Shipped template; used until the operator edits it on the Users screen. */
    private const DEFAULT_TEMPLATE = <<<'TXT'
【OurDesk已开通】{plan_suffix}
账号：{username}
密码：{password}
有效期：{valid_until}（北京时间）
控制台：{console}
配置页：{setup}
首次使用：打开配置页，照两步提示操作，再用账号密码登录。
TXT;

    /** The template currently in effect (saved value, else the shipped one). */
    public static function template(): string
    {
        try {
            $saved = Setting::get(self::TEMPLATE_KEY);
        } catch (\Throwable) {
            // Pure-function callers (CLI scripts, unit tests) may have no DB.
            $saved = null;
        }

        return $saved !== null && trim($saved) !== '' ? $saved : self::DEFAULT_TEMPLATE;
    }

    /**
     * Render a template into a buyer-facing message ready to paste into
     * Xianyu/Taobao chat. Unknown placeholders are left as-is so a typo in an
     * edited template stays visible instead of silently disappearing.
     *
     * $values keys: username, password, console, setup, valid_until, plan,
     * device_limit, max_sessions, order_no (optional).
     */
    public static function message(array $values, ?string $template = null): string
    {
        return self::render($template ?? self::template(), $values);
    }

    public static function render(string $template, array $values): string
    {
        $normalized = [];
        foreach ($values as $key => $value) {
            $normalized[$key] = is_scalar($value) ? (string) $value : '';
        }
        // Legacy callers used '0' to mean "no concurrent-session line".
        if (($normalized['max_sessions'] ?? null) === '0') {
            $normalized['max_sessions'] = '';
        }
        $plan = $normalized['plan'] ?? '';
        $normalized['plan_suffix'] = $plan !== '' ? '（'.$plan.'）' : '';

        $lines = preg_split('/\r\n|\r|\n/', $template) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            foreach (self::OPTIONAL_VARIABLES as $var) {
                if (($normalized[$var] ?? '') === '' && str_contains($line, '{'.$var.'}')) {
                    continue 2; // blank optional field: drop the whole line
                }
            }
            $kept[] = self::substitute($line, $normalized);
        }

        while ($kept !== [] && trim($kept[0]) === '') {
            array_shift($kept);
        }
        while ($kept !== [] && trim($kept[array_key_last($kept)]) === '') {
            array_pop($kept);
        }

        $out = [];
        $previousBlank = false;
        foreach ($kept as $line) {
            $blank = trim($line) === '';
            if ($blank && $previousBlank) {
                continue;
            }
            $out[] = $line;
            $previousBlank = $blank;
        }

        return implode("\n", $out);
    }

    private static function substitute(string $line, array $values): string
    {
        return preg_replace_callback('/\{([a-z_]+)\}/', function (array $m) use ($values) {
            return array_key_exists($m[1], $values) ? $values[$m[1]] : $m[0];
        }, $line) ?? $line;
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
