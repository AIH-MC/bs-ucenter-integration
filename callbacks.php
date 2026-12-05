<?php

declare(strict_types=1);

use App\Events\PluginWasEnabled;
use App\Services\Plugin;
use App\Services\PluginManager;
use Illuminate\Support\Facades\Schema;

return [
    PluginWasEnabled::class => static function (Plugin $plugin, PluginManager $plugins): void {
        try {
            $migration = require __DIR__.'/database/migrations/2026_12_05_000000_create_ucenter_bindings.php';
            if (!Schema::hasTable('ucenter_bindings')) {
                $migration->up();
            }
            if (!Schema::hasTable('ucenter_sync_receipts')) {
                $migration = require __DIR__.'/database/migrations/2026_12_05_000001_create_ucenter_sync_receipts.php';
                $migration->up();
            }
        } catch (\Throwable $error) {
            $plugins->disable($plugin);
            throw $error;
        }
    },
];
