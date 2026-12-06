<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SettingsController
{
    public function save(Request $request): RedirectResponse
    {
        $secrets = $request->only('rest_secret');
        $request->replace($request->except('rest_secret', 'legacy_key'));
        Validator::make($secrets, [
            'rest_secret' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $data = $request->validate([
            'url' => ['required', 'url:https', 'max:255'],
            'rest_app_id' => ['required', 'regex:/^[0-9]+$/D', 'max:20'],
            'legacy_app_id' => ['nullable', 'integer', 'min:1'],
            'registration_closed' => ['required', 'boolean'],
            'registration_url' => ['nullable', 'required_if:registration_closed,1', 'url:https', 'max:255'],
            'sync_callback_urls' => ['nullable', 'string', 'max:2000'],
            'sync_background' => ['nullable', 'string', 'max:2048'],
        ]);

        $parts = parse_url($data['url']);
        foreach (['user', 'pass', 'query', 'fragment'] as $component) {
            if (isset($parts[$component])) {
                throw ValidationException::withMessages(['url' => '请输入不含账号、查询参数或片段的 UCenter HTTPS 地址。']);
            }
        }

        $urls = array_filter(array_map('trim', preg_split('/\R/', $data['sync_callback_urls'] ?? '')));
        $callbacks = SyncTargets::callbacks($urls);
        if ($callbacks === null) {
            throw ValidationException::withMessages(['sync_callback_urls' => '每行填写一个完整的 HTTPS 回调 URL。同一站点源只能填写一次。']);
        }

        $background = trim($data['sync_background'] ?? '');
        if ($background !== '' && Settings::backgroundPath($background, url('/')) === null) {
            throw ValidationException::withMessages(['sync_background' => '背景地址须为 HTTPS URL 或站点相对路径。']);
        }
        $options = [
            'ucenter_sync_background' => $background,
            'ucenter_url' => rtrim($data['url'], '/'),
            'ucenter_rest_app_id' => $data['rest_app_id'],
            'ucenter_legacy_app_id' => (string) ($data['legacy_app_id'] ?? ''),
            'ucenter_registration_closed' => $data['registration_closed'] ? '1' : '0',
            'ucenter_registration_url' => (string) ($data['registration_url'] ?? ''),
            'ucenter_sync_callback_urls' => json_encode(array_values($callbacks), JSON_THROW_ON_ERROR),
        ];
        if (!empty($secrets['rest_secret'])) {
            $options['ucenter_rest_secret'] = Crypt::encryptString($secrets['rest_secret']);
        }
        option($options);

        return back()->with('status', 'UCenter 设置已保存。');
    }
}
