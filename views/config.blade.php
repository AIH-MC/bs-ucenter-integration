@extends('admin.master')

@section('title', 'UCenter 对接设置')

@section('content')
@php
    $settings = app(\Integration\UCenter\Settings::class);
    $registrationClosed = (string) old('registration_closed', $settings->registrationClosed() ? '1' : '0') === '1';
    $legacyAppId = old('legacy_app_id', $settings->legacyAppId() > 0 ? (string) $settings->legacyAppId() : '');
    $syncCallbackUrls = old('sync_callback_urls', implode("\n", array_values($settings->syncCallbacks())));
    $syncBackgroundValue = (string) option('ucenter_sync_background', '', true);
    if (is_file(storage_path('options.php'))) {
        $syncBackgroundValue = (string) (\Illuminate\Support\Facades\DB::table('options')->where('option_name', 'ucenter_sync_background')->value('option_value') ?? $syncBackgroundValue);
    }
    $syncBackground = old('sync_background', $syncBackgroundValue);
@endphp

<div class="content-wrapper">
    <div class="content-header">
        <div class="container-fluid">
            <div class="d-flex justify-content-between flex-wrap align-items-center">
                <h1 class="m-0">UCenter 对接设置</h1>
            </div>
        </div>
    </div>

    <section class="content">
        <div class="container-fluid">
            @if (session('status'))
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="icon fas fa-check mr-1"></i>
                    {{ session('status') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <div class="font-weight-bold mb-1">
                        <i class="icon fas fa-exclamation-triangle mr-1"></i>
                        保存失败，请检查以下配置项：
                    </div>
                    <ul class="mb-0 pl-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="row">
                <div class="col-lg-8">
                    <div class="card card-primary card-outline">
                        <div class="card-header">
                            <h3 class="card-title">基础与凭据配置</h3>
                        </div>
                        <form method="post" action="{{ route('ucenter.settings.save') }}">
                            @csrf
                            <div class="card-body">
                                <div class="form-group">
                                    <label for="ucenter-url">UCenter 服务地址 <span class="text-danger">*</span></label>
                                    <input
                                        id="ucenter-url"
                                        name="url"
                                        type="url"
                                        class="form-control @error('url') is-invalid @enderror"
                                        value="{{ old('url', $settings->url()) }}"
                                        placeholder="https://uc.example.com"
                                        required
                                    >
                                    <small class="form-text text-muted">仅支持 HTTPS 地址，请勿包含账号、查询参数或片段。</small>
                                    @error('url')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <hr>
                                <h5 class="mb-3">REST API 凭据（登录与注册）</h5>

                                <div class="form-row">
                                    <div class="form-group col-md-6">
                                        <label for="ucenter-rest-app-id">REST 应用 ID <span class="text-danger">*</span></label>
                                        <input
                                            id="ucenter-rest-app-id"
                                            name="rest_app_id"
                                            type="text"
                                            inputmode="numeric"
                                            class="form-control @error('rest_app_id') is-invalid @enderror"
                                            value="{{ old('rest_app_id', $settings->restAppId()) }}"
                                            placeholder="例如：1"
                                            required
                                        >
                                        @error('rest_app_id')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>

                                    <div class="form-group col-md-6">
                                        <label for="ucenter-rest-secret">
                                            REST 密钥
                                            @if ($settings->hasRestSecret())
                                                <span class="badge badge-success ml-1">已保存</span>
                                            @else
                                                <span class="badge badge-secondary ml-1">未设置</span>
                                            @endif
                                        </label>
                                        <input
                                            id="ucenter-rest-secret"
                                            name="rest_secret"
                                            type="password"
                                            class="form-control @error('rest_secret') is-invalid @enderror"
                                            value=""
                                            autocomplete="new-password"
                                            placeholder="{{ $settings->hasRestSecret() ? '已加密保存，留空则保持不变' : '请输入 REST 密钥' }}"
                                        >
                                        @error('rest_secret')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>

                                <hr>
                                <h5 class="mb-3">传统通信配置（同步登录与通信探测）</h5>

                                <div class="form-group">
                                    <label for="ucenter-legacy-app-id">传统应用 ID</label>
                                    <input
                                        id="ucenter-legacy-app-id"
                                        name="legacy_app_id"
                                        type="number"
                                        min="1"
                                        step="1"
                                        class="form-control @error('legacy_app_id') is-invalid @enderror"
                                        value="{{ $legacyAppId }}"
                                        placeholder="留空则不启用同步登录"
                                    >
                                    <small class="form-text text-muted">传统回调共用上方 REST 密钥，在 UCenter 传统应用中配置的通信密钥必须与本插件的 REST 密钥一致。</small>
                                    @error('legacy_app_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="form-group">
                                    <label for="ucenter-sync-callback-urls">同步登录回调地址（每行一个完整 HTTPS URL）</label>
                                    <textarea
                                        id="ucenter-sync-callback-urls"
                                        name="sync_callback_urls"
                                        rows="4"
                                        class="form-control @error('sync_callback_urls') is-invalid @enderror"
                                        placeholder="https://bbs.example.com/api/uc-sync&#10;https://portal.example.com:8443/api/sync"
                                    >{{ $syncCallbackUrls }}</textarea>
                                    <small class="form-text text-muted">每行填写一个完整的 HTTPS 回调 URL，每个站点源（origin）最多填写一条；这些地址同时用于顶层跳转同步登录。</small>
                                    @error('sync_callback_urls')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="form-group">
                                    <label for="ucenter-sync-background">同步跳转背景</label>
                                    <input
                                        id="ucenter-sync-background"
                                        name="sync_background"
                                        type="text"
                                        class="form-control @error('sync_background') is-invalid @enderror"
                                        value="{{ $syncBackground }}"
                                        placeholder="留空使用内置背景图"
                                    >
                                    <small class="form-text text-muted">可选，支持完整 HTTPS 图片地址或站内相对路径；留空时使用插件内置背景图。</small>
                                    @error('sync_background')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <hr>
                                <h5 class="mb-3">注册策略</h5>

                                <div class="form-group">
                                    <input type="hidden" name="registration_closed" value="0">
                                    <div class="custom-control custom-switch">
                                        <input
                                            id="ucenter-registration-closed"
                                            name="registration_closed"
                                            type="checkbox"
                                            value="1"
                                            class="custom-control-input"
                                            @if ($registrationClosed) checked @endif
                                        >
                                        <label class="custom-control-label" for="ucenter-registration-closed">
                                            关闭站内注册，仅引导至外部注册页面
                                        </label>
                                    </div>
                                    @error('registration_closed')
                                        <div class="text-danger small mt-1">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="form-group mb-0">
                                    <label for="ucenter-registration-url">外部注册地址</label>
                                    <input
                                        id="ucenter-registration-url"
                                        name="registration_url"
                                        type="url"
                                        class="form-control @error('registration_url') is-invalid @enderror"
                                        value="{{ old('registration_url', $settings->registrationUrl()) }}"
                                        placeholder="https://bbs.example.com/member.php?mod=register"
                                    >
                                    <small class="form-text text-muted">开启“关闭站内注册”时必填，需为 HTTPS 地址。</small>
                                    @error('registration_url')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>

                            <div class="card-footer">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save mr-1"></i>
                                    保存设置
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="card card-info card-outline">
                        <div class="card-header">
                            <h3 class="card-title">配置说明</h3>
                        </div>
                        <div class="card-body small">
                            <p class="font-weight-bold mb-1">1. 凭据与通信配置说明</p>
                            <ul class="pl-3 mb-3">
                                <li><strong>REST API 凭据</strong>（REST 应用 ID 与密钥）：用于皮肤站向 UCenter 发起登录校验与账号注册，为必填项；REST 密钥同时用于校验传统通信回调。</li>
                                <li><strong>传统应用 ID</strong>：用于同步登录分发与接收 UCenter 通信探测，按需配置。在 UCenter 传统应用中配置的通信密钥必须与本插件的 REST 密钥一致。</li>
                            </ul>

                            <p class="font-weight-bold mb-1">2. 通信探测与同步接收地址</p>
                            <p class="mb-2">在 UCenter 应用管理中配置本站点通信接口时，请指向以下地址：</p>
                            <div class="bg-light border rounded p-2 mb-2 text-break">
                                <code>{{ route('ucenter.sync.receive') }}</code>
                            </div>
                            <p class="text-muted mb-0">保存 REST 密钥并确保其与 UCenter 传统应用通信密钥一致后，UCenter 发起 <code>test</code> 通信探测将返回 <code>1</code>；密钥加密存储，页面不会回显明文。</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection
