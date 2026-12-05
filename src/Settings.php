<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Composer\CaBundle\CaBundle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class Settings
{
    public function url(): string
    {
        return (string) option('ucenter_url', '', true);
    }

    public function instance(): string
    {
        $url = rtrim($this->url(), '/');
        if (str_ends_with($url, '/api')) {
            $url = substr($url, 0, -4);
        }

        return hash('sha256', $url);
    }

    public function restAppId(): string
    {
        return (string) option('ucenter_rest_app_id', '', true);
    }

    public function legacyAppId(): int
    {
        return (int) option('ucenter_legacy_app_id', '', true);
    }

    public function registrationClosed(): bool
    {
        return (string) option('ucenter_registration_closed', '0', true) === '1';
    }

    public function registrationUrl(): string
    {
        return (string) option('ucenter_registration_url', '', true);
    }

    public function syncOrigins(): array
    {
        return array_keys($this->syncCallbacks());
    }

    public function syncCallbacks(): array
    {
        $key = 'ucenter_sync_callback_urls';
        $serialized = option($key, '[]', true);
        if (is_file(storage_path('options.php'))) {
            // Blessing Skin's generated options file is not refreshed when a plugin saves options.
            $serialized = DB::table('options')->where('option_name', $key)->value('option_value') ?? $serialized;
        }

        $urls = json_decode((string) $serialized, true);

        return is_array($urls) && array_is_list($urls) ? (SyncTargets::callbacks($urls) ?? []) : [];
    }

    public function hasRestSecret(): bool
    {
        return (string) option('ucenter_rest_secret', '', true) !== '';
    }

    public function restSecret(): string
    {
        $stored = (string) option('ucenter_rest_secret', '', true);

        return $stored === '' ? '' : Crypt::decryptString($stored);
    }

    public function client(): Client
    {
        return new Client(
            $this->url(),
            $this->restAppId(),
            $this->restSecret(),
            CaBundle::getSystemCaRootBundlePath(),
            Cache::store(),
        );
    }
}
