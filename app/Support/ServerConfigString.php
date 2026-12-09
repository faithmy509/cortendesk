<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The shareable "server config string" understood by RustDesk's
 * Settings -> Network -> Import Server Config (and `--config`).
 *
 * Wire format, mirrored from rustdesk/flutter/lib/common.dart ServerConfig:
 *   1. a JSON map with keys host, relay, api, key (in that order)
 *   2. URL-safe base64 of its UTF-8 bytes, with padding
 *   3. every character reversed
 *
 * The decoder reverses first, normalises the base64 alphabet, then JSON
 * decodes. Reversing is not cryptography — it is just how the client marks
 * the blob — so the string must be treated as public: it contains only the
 * hostnames and the *public* key.
 */
class ServerConfigString
{
    /**
     * Build the blob from the console's own server settings.
     *
     * $apiServer must be the externally reachable console URL, e.g.
     * https://ourdesk.example.com. The caller derives it from the request so
     * the scheme/host match what the buyer actually sees behind the proxy.
     */
    public static function make(string $apiServer): string
    {
        $payload = [
            'host' => trim(Setting::server('id_server')),
            'relay' => trim(Setting::server('relay_server')),
            'api' => trim(rtrim($apiServer, '/')),
            'key' => trim(Setting::server('public_key')),
        ];

        // Slashes are common in the API URL and the public key; leaving them
        // escaped would still decode fine, but keep it byte-identical to the
        // Dart encoder for anyone comparing strings.
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $base64 = strtr(base64_encode((string) $json), '+/', '-_');

        return strrev($base64);
    }

    /**
     * The deep link RustDesk mobile follows to import a config on tap.
     *
     * Desktop clients deliberately ignore this URL (see upstream
     * urlLinkToCmdArgs): only Android/iOS with the deep-link option enabled
     * import from it. Desktop buyers use the copied string instead.
     */
    public static function deepLink(string $configString): string
    {
        return ClientLink::scheme().'://config/'.$configString;
    }

    /**
     * Decode a blob — used by the tests to prove the round trip against the
     * upstream format. Returns null for anything that is not our JSON map.
     *
     * @return array{host: string, relay: string, api: string, key: string}|null
     */
    public static function decode(string $blob): ?array
    {
        $normalised = strtr(strrev($blob), '-_', '+/');
        $json = base64_decode($normalised, true);

        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);

        if (! is_array($data)) {
            return null;
        }

        return [
            'host' => (string) ($data['host'] ?? ''),
            'relay' => (string) ($data['relay'] ?? ''),
            'api' => (string) ($data['api'] ?? ''),
            'key' => (string) ($data['key'] ?? ''),
        ];
    }
}
