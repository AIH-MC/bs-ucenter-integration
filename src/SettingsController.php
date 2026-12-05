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
        $secrets = $request->only('rest_secret', 'legacy_key');
        $request->replace($request->except('rest_secret', 'legacy_key'));
        Validator::make($secrets, [
            'rest_secret' => ['nullable', 'string', 'max:255'],
            'legacy_key' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $data = $request->validate([
            'url' => ['required', 'url:https', 'max:255'],
            'rest_app_id' => ['required', 'regex:/^[0-9]+$/D', 'max:20'],
            'legacy_app_id' => ['nullable', 'integer', 'min:1'],
            'registration_closed' => ['required', 'boolean'],
            'registration_url' => ['nullable', 'required_if:registration_closed,1', 'url:https', 'max:255'],
            'sync_origins' => ['nullable', 'string', 'max:2000'],
            'top_level_sync_origins' => ['nullable', 'string', 'max:2000'],
        ]);

        $parts = parse_url($data['url']);
        foreach (['user', 'pass', 'query', 'fragment'] as $component) {
            if (isset($parts[$component])) {
                throw ValidationException::withMessages(['url' => '请输入不含账号、查询参数或片段的 UCenter HTTPS 地址。']);
            }
        }

        $origins = $this->parseOrigins($data, 'sync_origins');
        $topLevelOrigins = $this->parseOrigins($data, 'top_level_sync_origins');
        if (array_diff($topLevelOrigins, $origins) !== []) {
            throw ValidationException::withMessages(['top_level_sync_origins' => '顶层跳转站点必须已列入同步登录允许站点。']);
        }

        $options = [
            'ucenter_url' => rtrim($data['url'], '/'),
            'ucenter_rest_app_id' => $data['rest_app_id'],
            'ucenter_legacy_app_id' => (string) ($data['legacy_app_id'] ?? ''),
            'ucenter_registration_closed' => $data['registration_closed'] ? '1' : '0',
            'ucenter_registration_url' => (string) ($data['registration_url'] ?? ''),
            'ucenter_sync_origins' => json_encode($origins, JSON_THROW_ON_ERROR),
            'ucenter_top_level_sync_origins' => json_encode($topLevelOrigins, JSON_THROW_ON_ERROR),
        ];
        foreach (['rest_secret', 'legacy_key'] as $name) {
            if (!empty($secrets[$name])) {
                $options['ucenter_'.$name] = Crypt::encryptString($secrets[$name]);
            }
        }
        option($options);

        return back()->with('status', 'UCenter 设置已保存。');
    }

    private function parseOrigins(array $data, string $field): array
    {
        $origins = [];
        foreach (preg_split('/\R/', $data[$field] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $value) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }

            $origin = SyncTargets::origin($value);
            if ($origin === null || !in_array(parse_url($value, PHP_URL_PATH), [null, '/'], true)
                || parse_url($value, PHP_URL_QUERY) !== null) {
                throw ValidationException::withMessages([$field => '每行填写一个 HTTPS 站点源地址，包含主机和可选端口。']);
            }
            $origins[$origin] = $origin;
        }

        return array_values($origins);
    }
}
