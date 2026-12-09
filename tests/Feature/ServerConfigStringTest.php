<?php

/*
 * RustDesk's shareable server config blob. The format is owned by the client
 * (flutter/lib/common.dart, ServerConfig.encode): JSON(host, relay, api, key)
 * -> URL-safe base64 -> reversed characters. If we drift from it, the buyer's
 * "Import Server Config" silently does nothing.
 */

use App\Models\Setting;
use App\Support\ServerConfigString;

function seedServerSettings(): void
{
    Setting::put('id_server', 'ourdesk.example.com:21116');
    Setting::put('relay_server', 'ourdesk.example.com:21117');
    Setting::put('public_key', 'a-public-key-with+symbols/and==');
}

beforeEach(function () {
    // A bundled server would override public_key from config(); pin it so the
    // assertions below are deterministic in every environment.
    config()->set('ourdesk.embedded_server', false);
    seedServerSettings();
});

it('round trips a config string back to its four fields', function () {
    $blob = ServerConfigString::make('https://ourdesk.example.com');

    expect(ServerConfigString::decode($blob))->toBe([
        'host' => 'ourdesk.example.com:21116',
        'relay' => 'ourdesk.example.com:21117',
        'api' => 'https://ourdesk.example.com',
        'key' => 'a-public-key-with+symbols/and==',
    ]);
});

it('uses the api url passed by the caller without a trailing slash', function () {
    $blob = ServerConfigString::make('https://ourdesk.example.com/');

    expect(ServerConfigString::decode($blob)['api'])->toBe('https://ourdesk.example.com');
});

it('puts the fields in the order the upstream encoder uses', function () {
    $blob = ServerConfigString::make('https://ourdesk.example.com');
    $json = base64_decode(strtr(strrev($blob), '-_', '+/'), true);

    expect(substr((string) $json, 0, 9))->toBe('{"host":"');
});

it('builds a config deep link with the configured scheme', function () {
    Setting::put('client_url_scheme', 'ourdesk');

    // scheme() is memoised per request; a fresh app instance clears it.
    $this->refreshApplication();

    $link = ServerConfigString::deepLink('ABC123');

    expect($link)->toBe('ourdesk://config/ABC123');
});

it('rejects a blob that is not a config string', function () {
    expect(ServerConfigString::decode('not-a-config'))->toBeNull();
});
