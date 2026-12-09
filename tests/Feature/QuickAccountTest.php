<?php

use App\Support\QuickAccount;
use App\Support\ValidityWindow;

/*
 * The one-click account action must follow the same rules as the standalone
 * billing layer: username/password shape, Beijing-based validity counted from
 * "now", and a buyer message that carries the one-click setup link.
 */

it('knows the two plans and their month counts', function () {
    expect(QuickAccount::isPlan('month'))->toBeTrue()
        ->and(QuickAccount::isPlan('year'))->toBeTrue()
        ->and(QuickAccount::isPlan('week'))->toBeFalse()
        ->and(QuickAccount::months('month'))->toBe(1)
        ->and(QuickAccount::months('year'))->toBe(12)
        ->and(QuickAccount::months('unknown'))->toBe(1);
});

it('generates unambiguous usernames and strong passwords', function () {
    $username = QuickAccount::username();
    $password = QuickAccount::password();

    expect($username)->toStartWith('u')
        ->and(strlen($username))->toBe(10)
        ->and($username)->toMatch('/^u[abcdefghjkmnpqrstuvwxyz23456789]{9}$/')
        ->and(strlen($password))->toBe(16)
        ->and($password)->toMatch('/[a-z]/')
        ->and($password)->toMatch('/[A-Z]/')
        ->and($password)->toMatch('/[0-9]/');
});

it('counts validity from now in Beijing time for a month plan', function () {
    $now = Illuminate\Support\Carbon::parse('2026-12-09 10:30:00', 'UTC');
    $window = QuickAccount::window('month', $now);

    // 10:30 UTC = 18:30 Beijing; stored-naive window must show Beijing.
    expect($window['from'])->toBe('2026-12-09T18:30')
        ->and($window['until'])->toBe('2027-01-09T18:30');

    // The naive value round-trips through the app's UTC converter.
    expect(ValidityWindow::toUtc($window['from'])->format('Y-m-d H:i'))->toBe('2026-12-09 10:30');
});

it('counts a full year without overflowing a leap day', function () {
    $now = Illuminate\Support\Carbon::parse('2028-02-29 12:00:00', 'Asia/Shanghai');
    $window = QuickAccount::window('year', $now);

    expect($window['from'])->toBe('2028-02-29T12:00')
        ->and($window['until'])->toBe('2029-02-28T12:00'); // addMonthsNoOverflow
});

it('renders a buyer message with credentials, validity and the setup link', function () {
    $message = QuickAccount::message([
        'username' => 'uabc234xyz',
        'password' => 'Str0ng!Pass',
        'console' => 'https://ourdesk.vshangda.com',
        'setup' => 'https://ourdesk.vshangda.com/client-setup',
        'valid_until' => '2027-01-09 18:30',
        'plan' => '单月',
        'device_limit' => '150',
        'max_sessions' => '5',
        'order_no' => 'XY1207',
    ]);

    expect($message)->toContain('uabc234xyz')
        ->and($message)->toContain('Str0ng!Pass')
        ->and($message)->toContain('https://ourdesk.vshangda.com/client-setup')
        ->and($message)->toContain('2027-01-09 18:30')
        ->and($message)->toContain('XY1207')
        ->and($message)->toContain('设备额度：150 台')
        ->and($message)->toContain('同时在线：5 台');
});

it('omits optional lines when values are blank', function () {
    $message = QuickAccount::message([
        'username' => 'uabc234xyz',
        'password' => 'Str0ng!Pass',
        'console' => 'https://ourdesk.example.com',
        'setup' => '',
        'valid_until' => '2027-01-09 18:30',
        'max_sessions' => '0',
    ]);

    expect($message)->not->toContain('设备额度')
        ->and($message)->not->toContain('同时在线')
        ->and($message)->not->toContain('订单：');
});
