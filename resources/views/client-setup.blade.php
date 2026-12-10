@extends('layouts.guest')

@section('title', __('client_setup.page_title'))

@section('content')
<style>
.rd-setup-step { border: 1px solid var(--bs-border-color); border-radius: 10px; padding: 14px; }
.rd-setup-step-head { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; font-size: 15px; }
.rd-setup-num { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; flex: 0 0 22px;
    border-radius: 50%; background: var(--bs-primary); color: #fff; font-size: 12px; font-weight: 600; }
.rd-setup-blob { font-size: 11px; word-break: break-all; resize: vertical; }
.rd-setup-fields { display: flex; flex-direction: column; gap: 10px; }
.rd-setup-label { display: block; font-size: 12px; color: var(--bs-secondary-color); margin-bottom: 3px; }
.rd-setup-field .form-control { font-size: 11px; }
.rd-dl-card { border: 1px solid var(--bs-border-color); border-radius: 10px; padding: 14px; background: var(--bs-tertiary-bg); }
.rd-dl-link { display: flex; align-items: center; gap: 6px; font-size: 13px; text-decoration: none; }
.rd-setup-title { display: flex; align-items: center; gap: 10px; margin-top: 1.5rem; margin-bottom: 4px; font-size: 15px; }
.rd-setup-title-hint { margin-left: 32px; }
</style>

<div class="card">
    <div class="card-header rd-auth-head py-3 text-center d-flex align-items-center justify-content-center">
        <a href="{{ url('/') }}" class="rd-auth-brand mb-0">
            <img src="{{ \App\Support\Asset::url('assets/images/ourdesk-sm.svg') }}" alt="{{ __('common.ourdesk') }}" width="60" height="60" class="rd-auth-brand-logo">
            <span class="rd-auth-brand-wordmark">Our<span>Desk</span></span>
        </a>
    </div>

    <div class="card-body p-4">
        <div class="text-center mb-4">
            <h4 class="rd-auth-title">{{ __('client_setup.heading') }}</h4>
            <p class="rd-auth-sub mb-0">{{ __('client_setup.intro') }}</p>
        </div>

        {{-- Step 1: get the client first. The share code is part of the URL. --}}
        @if ($mirrorUrl !== '' || $officialUrl !== '' || $downloads->isNotEmpty())
        <div class="rd-dl-card">
            <div class="rd-setup-step-head">
                <span class="rd-setup-num"><i class="ri-download-2-line" style="font-size:12px"></i></span>
                <strong>{{ __('client_setup.download_title') }}</strong>
            </div>
            @if ($mirrorUrl !== '' || $officialUrl !== '')
                <p class="rd-auth-note mb-3">{{ __('client_setup.download_hint', ['version' => $mirrorVersion]) }}</p>
            @endif
            @if ($mirrorUrl !== '')
                <a href="{{ $mirrorUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-primary w-100 mb-2">
                    <i class="ri-cloud-line me-1"></i>{{ __('client_setup.download_baidu', ['version' => $mirrorVersion]) }}
                </a>
            @endif
            @if ($officialUrl !== '')
                <a href="{{ $officialUrl }}" target="_blank" rel="noopener noreferrer" class="rd-dl-link text-secondary mt-2">
                    <i class="ri-github-line"></i>{{ __('client_setup.download_official') }}
                </a>
                <p class="rd-auth-note mb-0 mt-1">{{ __('client_setup.download_official_hint') }}</p>
            @endif
            @if ($downloads->isNotEmpty())
                <hr class="my-3">
                <p class="rd-auth-note mb-2"><strong>{{ __('client_setup.downloads_more_title') }}</strong></p>
                @foreach ($downloads->groupBy('platform') as $platform => $group)
                    <p class="rd-dl-group">
                        <x-platform-icon :platform="$platform" size="fs-16" class="me-1" />
                        {{ \App\Support\ClientPlatform::label($platform) }}
                    </p>
                    <x-client-download-links :downloads="$group" class="mb-2" />
                @endforeach
            @endif
        </div>
        @endif

        {{-- Step 2: configure the client. 1 / 2 / 3 are alternative methods. --}}
        <div class="rd-setup-title">
            <span class="rd-setup-num"><i class="ri-settings-3-line" style="font-size:12px"></i></span>
            <strong>{{ __('client_setup.config_title') }}</strong>
        </div>
        <p class="rd-auth-note rd-setup-title-hint mb-3">{{ __('client_setup.config_hint') }}</p>

        {{-- Method 1: one-click copy --}}
        <div class="rd-setup-step">
            <div class="rd-setup-step-head">
                <span class="rd-setup-num">1</span>
                <strong>{{ __('client_setup.step_import_title') }}</strong>
            </div>
            <p class="rd-auth-note mb-2">{{ __('client_setup.step_import_hint') }}</p>
            <div class="rd-setup-copy">
                <textarea id="rd-config-string" class="form-control rd-mono rd-setup-blob" rows="3" readonly>{{ $configString }}</textarea>
                <button type="button" class="btn btn-primary w-100 mt-2" id="rd-copy-config">
                    <i class="ri-file-copy-line me-1"></i>{{ __('client_setup.copy_config') }}
                </button>
            </div>
            <div class="alert alert-success mt-2 d-none" id="rd-copy-ok" role="status">
                <i class="ri-check-line me-1"></i>{{ __('client_setup.copied_hint') }}
            </div>
            <p class="rd-auth-note mt-2 mb-0">
                {{ __('client_setup.desktop_path') }}
            </p>
        </div>

        {{-- Method 2: mobile deep link --}}
        <div class="rd-setup-step mt-4">
            <div class="rd-setup-step-head">
                <span class="rd-setup-num">2</span>
                <strong>{{ __('client_setup.step_mobile_title') }}</strong>
            </div>
            <p class="rd-auth-note mb-2">{{ __('client_setup.step_mobile_hint') }}</p>
            <a href="{{ $deepLink }}" class="btn btn-outline-primary w-100">
                <i class="ri-smartphone-line me-1"></i>{{ __('client_setup.open_on_mobile') }}
            </a>
        </div>

        {{-- Method 3: manual values --}}
        <div class="rd-setup-step mt-4">
            <div class="rd-setup-step-head">
                <span class="rd-setup-num">3</span>
                <strong>{{ __('client_setup.step_manual_title') }}</strong>
            </div>
            <p class="rd-auth-note mb-3">{{ __('client_setup.step_manual_hint') }}</p>

            <div class="rd-setup-fields">
                <div class="rd-setup-field">
                    <label class="rd-setup-label">{{ __('client_setup.field_id') }}</label>
                    <div class="input-group">
                        <input class="form-control rd-mono" value="{{ $idServer }}" readonly>
                        <button class="btn btn-outline-secondary rd-copy-btn" type="button" data-copy-value="{{ $idServer }}" title="{{ __('client_setup.copy') }}"><i class="ri-file-copy-line"></i></button>
                    </div>
                </div>
                <div class="rd-setup-field">
                    <label class="rd-setup-label">{{ __('client_setup.field_relay') }}</label>
                    <div class="input-group">
                        <input class="form-control rd-mono" value="{{ $relayServer }}" readonly>
                        <button class="btn btn-outline-secondary rd-copy-btn" type="button" data-copy-value="{{ $relayServer }}" title="{{ __('client_setup.copy') }}"><i class="ri-file-copy-line"></i></button>
                    </div>
                </div>
                <div class="rd-setup-field">
                    <label class="rd-setup-label">{{ __('client_setup.field_api') }}</label>
                    <div class="input-group">
                        <input class="form-control rd-mono" value="{{ $apiServer }}" readonly>
                        <button class="btn btn-outline-secondary rd-copy-btn" type="button" data-copy-value="{{ $apiServer }}" title="{{ __('client_setup.copy') }}"><i class="ri-file-copy-line"></i></button>
                    </div>
                </div>
                <div class="rd-setup-field">
                    <label class="rd-setup-label">{{ __('client_setup.field_key') }}</label>
                    <div class="input-group">
                        <input class="form-control rd-mono" value="{{ $publicKey }}" readonly>
                        <button class="btn btn-outline-secondary rd-copy-btn" type="button" data-copy-value="{{ $publicKey }}" title="{{ __('client_setup.copy') }}"><i class="ri-file-copy-line"></i></button>
                    </div>
                </div>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="{{ route('login') }}" class="rd-auth-quiet">{{ __('downloads.console_sign_in') }}</a>
        </div>
    </div>
</div>

<script>
(function () {
    var ok = document.getElementById('rd-copy-ok');
    var timer;
    function flash() {
        if (!ok) return;
        ok.classList.remove('d-none');
        clearTimeout(timer);
        timer = setTimeout(function () { ok.classList.add('d-none'); }, 2500);
    }
    function copy(text) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(flash, fallback);
        } else {
            fallback();
        }
        function fallback() {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); flash(); } catch (e) {}
            document.body.removeChild(ta);
        }
    }
    var main = document.getElementById('rd-copy-config');
    if (main) {
        main.addEventListener('click', function () {
            copy(document.getElementById('rd-config-string').value);
        });
    }
    document.querySelectorAll('.rd-copy-btn').forEach(function (btn) {
        btn.addEventListener('click', function () { copy(btn.getAttribute('data-copy-value') || ''); });
    });
})();
</script>
@endsection
