<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SyncReceipts
{
    private const TABLE = 'ucenter_sync_receipts';

    public function claim(string $code): bool
    {
        $this->ensureTable();
        $now = time();
        DB::table(self::TABLE)->where('expires_at', '<=', $now)->delete();

        return DB::table(self::TABLE)->insertOrIgnore([
            'digest' => hash('sha256', $code),
            'expires_at' => $now + LegacyCode::VALIDITY_SECONDS * 2,
        ]) === 1;
    }

    private function ensureTable(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        $migration = require dirname(__DIR__).'/database/migrations/2026_12_05_000001_create_ucenter_sync_receipts.php';
        try {
            $migration->up();
        } catch (QueryException $error) {
            // The plugin can be updated in place. Another callback may have installed the table first.
            if (!Schema::hasTable(self::TABLE)) {
                throw $error;
            }
        }
    }
}
