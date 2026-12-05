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

    public function legacyKey(): string
    {
        return $this->secret('ucenter_legacy_key');
    }

    public function syncOrigins(): array
    {
        return $this->syncOriginList('ucenter_sync_origins');
    }

    public function topLevelSyncOrigins(): array
    {
        return array_intersect($this->syncOriginList('ucenter_top_level_sync_origins'), $this->syncOrigins());
    }

    public function hasRestSecret(): bool
    {
        return (string) option('ucenter_rest_secret', '', true) !== '';
    }

    public function hasLegacyKey(): bool
    {
        return (string) option('ucenter_legacy_key', '', true) !== '';
    }

    public function client(): Client
    {
        return new Client(
            $this->url(),
            $this->restAppId(),
            $this->secret('ucenter_rest_secret'),
            CaBundle::getSystemCaRootBundlePath(),
            Cache::store(),
        );
    }

    private function syncOriginList(string $key): array
    {
        $serialized = option($key, '[]', true);
        if (is_file(storage_path('options.php'))) {
            // Blessing Skin's generated options file is not refreshed when a plugin saves options.
            $serialized = DB::table('options')->where('option_name', $key)->value('option_value') ?? $serialized;
        }

        $origins = json_decode((string) $serialized, true);

        return is_array($origins) ? $origins : [];
    }

    private function secret(string $key): string
    {
        $stored = (string) option($key, '', true);

        return $stored === '' ? '' : Crypt::decryptString($stored);
    }
}
