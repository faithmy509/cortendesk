<?php

namespace App\Http\Controllers;

use App\Models\ClientDownload;
use App\Models\Setting;
use App\Support\ClientLink;
use App\Support\ClientPlatform;
use App\Support\ServerConfigString;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The buyer-facing "connect your RustDesk client" page.
 *
 * Unauthenticated on purpose — the operator sends this link to a buyer who
 * has no console account yet. It publishes only values a RustDesk client
 * already needs to connect (id/relay hostnames and the public key), so there
 * is no secret here to leak. The account password is never part of it.
 */
class ClientSetupController extends Controller
{
    public function show(Request $request): View
    {
        // The API server must be what the buyer actually reached, scheme and
        // all. TrustProxies has already applied X-Forwarded-Proto from the
        // HTTPS reverse proxy, so getSchemeAndHttpHost() is https:// here.
        $apiServer = $request->getSchemeAndHttpHost();

        $config = ServerConfigString::make($apiServer);

        return view('client-setup', [
            'apiServer' => $apiServer,
            'idServer' => trim(Setting::server('id_server')),
            'relayServer' => trim(Setting::server('relay_server')),
            'publicKey' => trim(Setting::server('public_key')),
            'configString' => $config,
            'deepLink' => ServerConfigString::deepLink($config),
            'scheme' => ClientLink::scheme(),
            'mirrorVersion' => trim((string) config('ourdesk.client_download_version')),
            'mirrorUrl' => trim((string) config('ourdesk.client_download_baidu')),
            'mirrorCode' => trim((string) config('ourdesk.client_download_baidu_code')),
            'officialUrl' => trim((string) config('ourdesk.client_download_official')),
            'downloads' => ClientDownload::published()->ordered()->get()
                ->sortBy(fn (ClientDownload $d) => array_search($d->platform, ClientPlatform::PLATFORMS, true))
                ->values(),
        ]);
    }
}
